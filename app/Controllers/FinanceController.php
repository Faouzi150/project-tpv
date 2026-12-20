<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\ParcHelpers;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Exceptions\BusinessRuleException;
use App\Repositories\DepartureRepository;
use App\Repositories\FinanceRepository;
use App\Repositories\RouteRepository;
use App\Repositories\TransactionCategoryRepository;
use App\Repositories\TransactionRepository;
use DateTimeImmutable;

/**
 * Espace Finances (Lot 7, Partie 2) : tableau de bord et KPIs en DZD, transactions
 * manuelles (recettes et dépenses), catégories, exports CSV (bilan par bus / par ligne).
 *
 * Permissions (imposées aussi par les routes) :
 *  - tableau de bord et exports : finances.view, stats.view_all ou stats.view_finance ;
 *  - transactions et catégories : finances.view (lecture), finances.create / finances.edit /
 *    finances.delete pour les écritures.
 *
 * Les transactions générées automatiquement (pleins, maintenances terminées) ne sont jamais
 * modifiables ici : elles sont en lecture seule, on modifie la source (FinanceSyncService
 * resynchronise la transaction dans la même transaction SQL — Lot 7, Partie 1).
 * Tous les chiffres proviennent de FinanceRepository, la même source que les exports CSV.
 */
final class FinanceController
{
    use ParcHelpers;

    private const TX_FIELDS = ['category_id', 'payment_method_id', 'amount', 'transaction_date', 'description', 'reference', 'bus_id', 'route_id', 'departure_id'];

    private const TX_LABELS = [
        'category_id'       => 'La catégorie',
        'payment_method_id' => 'Le moyen de paiement',
        'amount'            => 'Le montant',
        'transaction_date'  => 'La date',
        'description'       => 'La description',
        'reference'         => 'La référence',
        'bus_id'            => 'Le bus',
        'route_id'          => 'La ligne',
        'departure_id'      => 'Le départ',
    ];

    private const TX_CODE_FIELDS = [
        'FINANCE_CATEGORY_TYPE_MISMATCH'  => 'category_id',
        'FINANCE_PAYMENT_METHOD_INVALID'  => 'payment_method_id',
        'FINANCE_PAYMENT_METHOD_INACTIVE' => 'payment_method_id',
    ];

    private const CAT_LABELS = [
        'name' => 'Le nom de la catégorie',
        'type' => 'Le type',
    ];

    // ------------------------------------------------------------ tableau de bord

    public function dashboard(Request $request): Response
    {
        [$from, $to, $month] = $this->period($request);
        $fin = new FinanceRepository();
        try {
            $data = [
                'overview'   => $fin->overview($from, $to),
                'byBus'      => $fin->byBus($from, $to),
                'byRoute'    => $fin->byRoute($from, $to),
                'byCategory' => $fin->byCategory($from, $to),
                'monthly'    => $fin->monthlySeries($from, $to),
            ];
        } catch (BusinessRuleException $e) {
            // p. ex. période de plus de 120 mois (FINANCE_PERIOD_INVALID)
            return $this->flashError($e->getMessage(), '/finances');
        }

        return Response::html(View::render('finances/dashboard', [
            'title'   => 'Finances - Tableau de bord',
            'user'    => Auth::user(),
            'can'     => $this->canFinances(),
            'period'  => ['from' => $from, 'to' => $to, 'month' => $month],
        ] + $data));
    }

    // ------------------------------------------------------------ transactions

    public function transactions(Request $request): Response
    {
        $from = $this->validDate($this->text($request->query('date_from')))
            ?? (new DateTimeImmutable($this->today()))->modify('-30 days')->format('Y-m-d');
        $to = $this->validDate($this->text($request->query('date_to'))) ?? $this->today();
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }

        $type = $this->text($request->query('type'));
        $filters = [
            'type'            => in_array($type, TransactionRepository::TYPES, true) ? $type : '',
            'category_id'     => $this->text($request->query('category_id')),
            'bus_id'          => $this->text($request->query('bus_id')),
            'route_id'        => $this->text($request->query('route_id')),
            'date_from'       => $from,
            'date_to'         => $to,
            'q'               => $this->text($request->query('q')),
        ];
        $page = max(1, (int) $this->text($request->query('page', '1')));

        return Response::html(View::render('finances/transactions', [
            'title'      => 'Finances - Transactions',
            'user'       => Auth::user(),
            'can'        => $this->canFinances(),
            'result'     => (new TransactionRepository())->search($filters, $page, 25),
            'summary'    => (new FinanceRepository())->overview($from, $to),
            'filters'    => $filters,
            'categories' => (new TransactionCategoryRepository())->allByType(),
            'buses'      => $this->busOptions(),
            'routes'     => $this->routeOptions(),
        ]));
    }

    public function createTransaction(Request $request): Response
    {
        return $this->transactionForm('create', null, ['transaction_date' => $this->today()], [], 200);
    }

    public function storeTransaction(Request $request): Response
    {
        $check  = Validator::make($request->all(), $this->transactionRules(), self::TX_LABELS);
        $old    = $this->oldFromRequest($request, self::TX_FIELDS);
        $errors = $check->errors();
        if ($errors !== []) {
            return $this->transactionForm('create', null, $old, $errors, 422);
        }

        try {
            $id = (new TransactionRepository())->create($this->transactionData($check->validated()), Auth::id());
        } catch (BusinessRuleException $e) {
            return $this->transactionForm('create', null, $old, $this->ruleErrors($e, self::TX_CODE_FIELDS), 422);
        }

        Audit::log('finance.transaction_created', 'transactions', $id, null, $this->transactionData($check->validated()));
        Session::flash('success', 'La transaction a été enregistrée.');
        return Response::redirect('/finances/transactions');
    }

    public function editTransaction(Request $request, int $id): Response
    {
        $repo = new TransactionRepository();
        $row  = $repo->findOrFail($id);   // 404 si la transaction appartient à une autre entreprise
        if ($repo->isAutoTransaction($id)) {
            return $this->flashError(
                'Cette transaction a été générée automatiquement à partir d\'un plein ou d\'une maintenance : modifiez directement cet enregistrement, la transaction sera resynchronisée.',
                '/finances/transactions'
            );
        }

        return $this->transactionForm('edit', $id, $this->oldFromRow($row, self::TX_FIELDS), [], 200);
    }

    public function updateTransaction(Request $request, int $id): Response
    {
        $repo = new TransactionRepository();
        $repo->findOrFail($id);   // 404 si la transaction appartient à une autre entreprise
        if ($repo->isAutoTransaction($id)) {
            return $this->flashError(
                'Cette transaction a été générée automatiquement à partir d\'un plein ou d\'une maintenance : modifiez directement cet enregistrement, la transaction sera resynchronisée.',
                '/finances/transactions'
            );
        }

        $check  = Validator::make($request->all(), $this->transactionRules(), self::TX_LABELS);
        $old    = $this->oldFromRequest($request, self::TX_FIELDS);
        $errors = $check->errors();
        if ($errors !== []) {
            return $this->transactionForm('edit', $id, $old, $errors, 422);
        }

        try {
            $repo->update($id, $this->transactionData($check->validated()), Auth::id());
        } catch (BusinessRuleException $e) {
            if ($e->ruleCode() === 'FINANCE_TRANSACTION_AUTO') {
                return $this->flashError($e->getMessage(), '/finances/transactions');
            }
            return $this->transactionForm('edit', $id, $old, $this->ruleErrors($e, self::TX_CODE_FIELDS), 422);
        }

        Audit::log('finance.transaction_updated', 'transactions', $id, null, $this->transactionData($check->validated()));
        Session::flash('success', 'La transaction a été modifiée.');
        return Response::redirect('/finances/transactions');
    }

    public function destroyTransaction(Request $request, int $id): Response
    {
        try {
            (new TransactionRepository())->delete($id, Auth::id());
        } catch (BusinessRuleException $e) {
            // transaction automatique : suppression refusée ici (modifier la source)
            return $this->flashError($e->getMessage(), '/finances/transactions');
        }

        Audit::log('finance.transaction_deleted', 'transactions', $id, null, null);
        Session::flash('success', 'La transaction a été supprimée.');
        return Response::redirect('/finances/transactions');
    }

    // ------------------------------------------------------------ catégories

    public function categories(Request $request): Response
    {
        $type = $this->text($request->query('type'));
        $filters = [
            'type' => in_array($type, TransactionCategoryRepository::TYPES, true) ? $type : '',
            'q'    => $this->text($request->query('q')),
        ];
        $page = max(1, (int) $this->text($request->query('page', '1')));

        return Response::html(View::render('finances/categories', [
            'title'   => 'Finances - Catégories',
            'user'    => Auth::user(),
            'can'     => $this->canFinances(),
            'result'  => (new TransactionCategoryRepository())->search($filters, $page, 25),
            'filters' => $filters,
            'counts'  => $this->categoryCounts(),
        ]));
    }

    public function storeCategory(Request $request): Response
    {
        $check  = Validator::make($request->all(), $this->categoryRules(), self::CAT_LABELS);
        $errors = $check->errors();
        if ($errors !== []) {
            return $this->flashError((string) array_values($errors)[0], '/finances/categories');
        }
        $v = $check->validated();

        try {
            $id = (new TransactionCategoryRepository())->create([
                'name' => $this->text($v['name'] ?? ''),
                'type' => (string) $v['type'],
            ]);
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), '/finances/categories');
        }

        Audit::log('finance.category_created', 'transaction_categories', $id, null, ['name' => $this->text($v['name'] ?? ''), 'type' => (string) $v['type']]);
        Session::flash('success', 'La catégorie a été créée.');
        return Response::redirect('/finances/categories');
    }

    public function editCategory(Request $request, int $id): Response
    {
        $row = (new TransactionCategoryRepository())->findOrFail($id);   // 404 si autre entreprise
        if ((int) $row['is_system'] === 1) {
            return $this->flashError(
                'Une catégorie système ne peut pas être modifiée : son nom sert à la liaison automatique des pleins et des maintenances.',
                '/finances/categories'
            );
        }

        return $this->categoryForm($id, $this->oldFromRow($row, ['name', 'type']), [], 200);
    }

    public function updateCategory(Request $request, int $id): Response
    {
        (new TransactionCategoryRepository())->findOrFail($id);   // 404 si autre entreprise

        $check  = Validator::make($request->all(), $this->categoryRules(), self::CAT_LABELS);
        $old    = $this->oldFromRequest($request, ['name', 'type']);
        $errors = $check->errors();
        if ($errors !== []) {
            return $this->categoryForm($id, $old, $errors, 422);
        }
        $v = $check->validated();

        try {
            (new TransactionCategoryRepository())->update($id, [
                'name' => $this->text($v['name'] ?? ''),
                'type' => (string) $v['type'],
            ]);
        } catch (BusinessRuleException $e) {
            return $this->categoryForm($id, $old, $this->ruleErrors($e, ['FINANCE_CATEGORY_DUPLICATE' => 'name']), 422);
        }

        Audit::log('finance.category_updated', 'transaction_categories', $id, null, ['name' => $this->text($v['name'] ?? ''), 'type' => (string) $v['type']]);
        Session::flash('success', 'La catégorie a été modifiée.');
        return Response::redirect('/finances/categories');
    }

    public function destroyCategory(Request $request, int $id): Response
    {
        try {
            (new TransactionCategoryRepository())->delete($id, Auth::id());
        } catch (BusinessRuleException $e) {
            // catégorie système (verrouillée) ou utilisée par des transactions
            return $this->flashError($e->getMessage(), '/finances/categories');
        }

        Audit::log('finance.category_deleted', 'transaction_categories', $id, null, null);
        Session::flash('success', 'La catégorie a été supprimée.');
        return Response::redirect('/finances/categories');
    }

    // ------------------------------------------------------------ exports CSV

    /**
     * Bilan par bus (même source que l'écran : FinanceRepository::byBus).
     * CSV « ; » en UTF-8 avec BOM (ouverture directe sous Excel FR), cellules neutralisées
     * contre l'injection de formules (=, +, -, @ en tête).
     */
    public function exportBus(Request $request): Response
    {
        [$from, $to] = $this->period($request);
        $rows = [['Plaque', 'N° de parc', 'Recettes (DZD)', 'Carburant (DZD)', 'Maintenance (DZD)',
                  'Autres dépenses (DZD)', 'Dépenses totales (DZD)', 'Résultat net (DZD)', 'Marge (%)',
                  'Km parcourus', 'Litres', 'L/100 km', 'Coût/km (DZD/km)', 'Pleins']];
        foreach ((new FinanceRepository())->byBus($from, $to) as $b) {
            $rows[] = [
                $this->csvCell($b['plate_number']),
                $this->csvCell((string) ($b['fleet_number'] ?? '')),
                $this->csvNum((float) $b['income']),
                $this->csvNum((float) $b['fuel']),
                $this->csvNum((float) $b['maintenance']),
                $this->csvNum((float) $b['other_expense']),
                $this->csvNum((float) $b['expenses']),
                $this->csvNum((float) $b['net']),
                $this->csvNum($b['margin_pct'] !== null ? (float) $b['margin_pct'] : null),
                $this->csvNum($b['km'] !== null ? (float) $b['km'] : null, 0),
                $this->csvNum((float) $b['liters']),
                $this->csvNum($b['l_per_100km'] !== null ? (float) $b['l_per_100km'] : null),
                $this->csvNum($b['cost_per_km'] !== null ? (float) $b['cost_per_km'] : null),
                (string) $b['fuel_fills'],
            ];
        }

        return $this->csvResponse($rows, 'bilan-bus', $from, $to);
    }

    /** Bilan par ligne (même source que l'écran : FinanceRepository::byRoute). */
    public function exportRoutes(Request $request): Response
    {
        [$from, $to] = $this->period($request);
        $rows = [['Code', 'Ligne', 'Départs', 'Recettes (DZD)', 'Dépenses (DZD)',
                  'Résultat net (DZD)', 'Marge (%)', 'Résultat net par départ (DZD)']];
        foreach ((new FinanceRepository())->byRoute($from, $to) as $r) {
            $rows[] = [
                $this->csvCell($r['code']),
                $this->csvCell($r['name']),
                (string) $r['departures'],
                $this->csvNum((float) $r['income']),
                $this->csvNum((float) $r['expenses']),
                $this->csvNum((float) $r['net']),
                $this->csvNum($r['margin_pct'] !== null ? (float) $r['margin_pct'] : null),
                $this->csvNum($r['net_per_departure'] !== null ? (float) $r['net_per_departure'] : null),
            ];
        }

        return $this->csvResponse($rows, 'bilan-lignes', $from, $to);
    }

    // ------------------------------------------------------------ formulaires (rendus)

    /**
     * @param array<string, string>   $old
     * @param array<string, string>   $errors
     */
    private function transactionForm(string $mode, ?int $id, array $old, array $errors, int $status): Response
    {
        $departureId = isset($old['departure_id']) && (string) $old['departure_id'] !== '' ? (int) $old['departure_id'] : null;

        return Response::html(View::render('finances/transaction_form', [
            'title'          => $mode === 'create' ? 'Finances - Nouvelle transaction' : 'Finances - Modifier la transaction',
            'user'           => Auth::user(),
            'can'            => $this->canFinances(),
            'mode'           => $mode,
            'id'             => $id,
            'old'            => $old,
            'errors'         => $errors,
            'categories'     => (new TransactionCategoryRepository())->allByType(),
            'paymentMethods' => (new TransactionRepository())->paymentMethods(),
            'buses'          => $this->busOptions(),
            'routes'         => $this->routeOptions(),
            'departures'     => $this->departureOptions($departureId),
        ]), $status);
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function categoryForm(int $id, array $old, array $errors, int $status): Response
    {
        return Response::html(View::render('finances/category_form', [
            'title'  => 'Finances - Modifier la catégorie',
            'user'   => Auth::user(),
            'can'    => $this->canFinances(),
            'id'     => $id,
            'old'    => $old,
            'errors' => $errors,
        ]), $status);
    }

    // ------------------------------------------------------------ outils internes

    /** @return array<string, bool> */
    private function canFinances(): array
    {
        return [
            'view'   => Auth::can('finances.view'),
            'create' => Auth::can('finances.create'),
            'edit'   => Auth::can('finances.edit'),
            'delete' => Auth::can('finances.delete'),
        ];
    }

    /**
     * Période demandée : le mois (AAAA-MM) prime sur les dates explicites ; à défaut,
     * date_from/date_to ; à défaut, le mois en cours (du 1er à aujourd'hui).
     *
     * @return array{0: ?string, 1: ?string, 2: string} [from, to, valeur du champ « mois »]
     */
    private function period(Request $request): array
    {
        $month = $this->text($request->query('month'));
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1) {
            $start = new DateTimeImmutable($month . '-01');
            return [$start->format('Y-m-d'), $start->format('Y-m-t'), $month];
        }

        $from = $this->validDate($this->text($request->query('date_from')));
        $to   = $this->validDate($this->text($request->query('date_to')));
        if ($from === null && $to === null) {
            $start = (new DateTimeImmutable($this->today()))->modify('first day of this month');
            return [$start->format('Y-m-d'), $this->today(), $start->format('Y-m')];
        }
        if ($from !== null && $to !== null && $to < $from) {
            [$from, $to] = [$to, $from];
        }

        return [$from, $to, ''];
    }

    /** Date locale stricte AAAA-MM-JJ, ou null si absente/invalide. */
    private function validDate(string $value): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return ($d !== false && $d->format('Y-m-d') === $value) ? $value : null;
    }

    /** @return list<array<string, mixed>> lignes actives (listes déroulantes) */
    private function routeOptions(): array
    {
        return (new RouteRepository())->search([], 1, 200)['items'];
    }

    /**
     * Départs récents pour la liste déroulante (les 6 derniers mois + le mois à venir),
     * plus le départ déjàSelected s'il n'y figure pas (édition d'une vieille transaction).
     *
     * @return list<array<string, mixed>>
     */
    private function departureOptions(?int $selectedId): array
    {
        $repo = new DepartureRepository();
        $from = (new DateTimeImmutable($this->today()))->modify('-6 months')->format('Y-m-d');
        $to   = (new DateTimeImmutable($this->today()))->modify('+1 month')->format('Y-m-d');
        $items = $repo->search(['date_from' => $from, 'date_to' => $to], 1, 200)['items'];

        if ($selectedId !== null && $selectedId > 0) {
            $found = false;
            foreach ($items as $it) {
                if ((int) $it['id'] === $selectedId) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $one = $repo->find($selectedId);
                if ($one !== null) {
                    array_unshift($items, $one);
                }
            }
        }

        return $items;
    }

    /** Nombre de transactions par catégorie (affichage de la liste, verrouillage « en usage »). @return array<int, int> */
    private function categoryCounts(): array
    {
        $companyId = Auth::user()?->companyId();
        if ($companyId === null) {
            return [];
        }
        $counts = [];
        foreach (Database::select(
            'SELECT category_id, COUNT(*) AS total FROM transactions WHERE company_id = ? GROUP BY category_id',
            [$companyId]
        ) as $r) {
            $counts[(int) $r['category_id']] = (int) $r['total'];
        }

        return $counts;
    }

    /** @return array<string, list<string>> */
    private function transactionRules(): array
    {
        return [
            'category_id'       => ['required', 'int'],
            'payment_method_id' => ['required', 'int'],
            'amount'            => ['required', 'decimal', 'min:0.01', 'max:9999999999.99'],
            'transaction_date'  => ['required', 'date'],
            'description'       => ['nullable', 'max:500'],
            'reference'         => ['nullable', 'max:100'],
            'bus_id'            => ['nullable', 'int'],
            'route_id'          => ['nullable', 'int'],
            'departure_id'      => ['nullable', 'int'],
        ];
    }

    /** @return array<string, list<string>> */
    private function categoryRules(): array
    {
        return [
            'name' => ['required', 'max:100'],
            'type' => ['required', 'in:income,expense'],
        ];
    }

    /**
     * Données validées -> données du repository (les identifiants absents valent 0 :
     * le repository les convertit en NULL, ce qui permet aussi de détacher bus/ligne/départ).
     *
     * @param  array<string, mixed> $v
     * @return array<string, mixed>
     */
    private function transactionData(array $v): array
    {
        return [
            'category_id'       => (int) ($v['category_id'] ?? 0),
            'payment_method_id' => (int) ($v['payment_method_id'] ?? 0),
            'amount'            => (string) ($v['amount'] ?? ''),
            'transaction_date'  => (string) ($v['transaction_date'] ?? ''),
            'description'       => $this->text($v['description'] ?? ''),
            'reference'         => $this->text($v['reference'] ?? ''),
            'bus_id'            => !empty($v['bus_id']) ? (int) $v['bus_id'] : 0,
            'route_id'          => !empty($v['route_id']) ? (int) $v['route_id'] : 0,
            'departure_id'      => !empty($v['departure_id']) ? (int) $v['departure_id'] : 0,
        ];
    }

    // ------------------------------------------------------------ CSV

    /**
     * @param list<list<string>> $rows cellules déjà formatées/neutralisées
     */
    private function csvResponse(array $rows, string $base, ?string $from, ?string $to): Response
    {
        $fh = fopen('php://temp', 'r+b');
        if ($fh === false) {
            throw new \RuntimeException('Impossible de préparer l\'export CSV.');
        }
        foreach ($rows as $row) {
            fputcsv($fh, $row, ';', '"', '\\');
        }
        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);

        $filename = $base . ($from !== null && $to !== null ? "_{$from}_{$to}" : '') . '.csv';

        return new Response("\xEF\xBB\xBF" . $csv, 200, [
            'Content-Type'           => 'text/csv; charset=UTF-8',
            'Content-Disposition'    => 'attachment; filename="' . $filename . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'no-store',
        ]);
    }

    /** Nombre pour CSV : virgule décimale (Excel FR), cellule vide si indéfini (null). */
    private function csvNum(?float $value, int $decimals = 2): string
    {
        return $value === null ? '' : number_format($value, $decimals, ',', '');
    }

    /**
     * Neutralise l'injection de formules CSV : une cellule texte commençant (après espaces)
     * par =, +, @ — ou par - suivi d'autre chose qu'un chiffre — est préfixée d'une apostrophe,
     * ce qui la force en texte dans les tableurs. Les nombres négatifs formatés (-123,45)
     * ne sont pas concernés.
     */
    private function csvCell(string $value): string
    {
        $probe = ltrim($value, " \t\r\n");
        if ($probe === '') {
            return $value;
        }
        $first  = $probe[0];
        $second = $probe[1] ?? '';
        if (in_array($first, ['=', '+', '@'], true)
            || ($first === '-' && $second !== '' && !ctype_digit($second) && $second !== ',')) {
            return "'" . $value;
        }

        return $value;
    }
}
