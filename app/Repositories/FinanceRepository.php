<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Concerns\TenantClock;

/**
 * Requêtes d'agrégation financière (KPIs de rentabilité, montants en DZD) — Lot 7, Partie 1.
 * Lecture seule : aucun écran n'est encore branché dessus (Partie 2 branchera les contrôleurs).
 *
 * Périodes : $from / $to sont des jours locaux (AAAA-MM-JJ, inclus des deux côtés) ou null
 * (pas de borne). transaction_date est une DATE locale ; filled_at / ends_at sont en UTC et
 * sont filtrés par les bornes UTC du jour local (TenantClock::utcDayRange), comme partout ailleurs.
 * Période invalide ou inversée : FINANCE_PERIOD_INVALID.
 *
 * Définitions :
 *  - overview() lit le grand livre (transactions) : recettes, dépenses, net, marge, coût/km.
 *  - byBus() ventile par bus à partir des sources opérationnelles : carburant = fuel_logs
 *    (total_amount), maintenance = maintenance_records terminées (cost), autres dépenses =
 *    transactions manuelles du bus (hors transactions générées, déjà comptées via les sources).
 *    En état synchronisé, carburant + maintenance + autres = dépenses du grand livre du bus.
 *  - byRoute() ne compte que les transactions directement affectées à la ligne (route_id) et
 *    les départs non annulés de la période.
 *  - Toute division par zéro donne null (le futur écran affichera « — », cf. les formatteurs) :
 *    marge sans recettes, coût/km sans kilomètres, conso sans relevés, moyenne par départ sans départ.
 *  - Kilomètres et consommation par bus : même algorithme que FuelLogRepository::summary()
 *    (écart entre premier et dernier relevé de kilométrage de la période ; litres des pleins
 *    suivant le premier relevé, pleins supposés « à ras »).
 */
final class FinanceRepository extends TenantRepository
{
    use TenantClock;

    protected function table(): string
    {
        return 'transactions';
    }

    /**
     * Vue d'ensemble de la période (grand livre des transactions).
     *
     * @return array{income: float, expense: float, net: float, margin_pct: float|null,
     *               income_count: int, expense_count: int, km: int|null, cost_per_km: float|null}
     */
    public function overview(?string $from = null, ?string $to = null): array
    {
        [$from, $to] = $this->normalizePeriod($from, $to);

        [$where, $params] = $this->transactionWhere('t', $from, $to);
        $row = Database::selectOne(
            "SELECT COALESCE(SUM(CASE WHEN t.type = 'income' THEN t.amount ELSE 0 END), 0) AS income,
                    COALESCE(SUM(CASE WHEN t.type = 'expense' THEN t.amount ELSE 0 END), 0) AS expense,
                    SUM(CASE WHEN t.type = 'income' THEN 1 ELSE 0 END) AS income_count,
                    SUM(CASE WHEN t.type = 'expense' THEN 1 ELSE 0 END) AS expense_count
               FROM transactions t WHERE " . implode(' AND ', $where),
            $params
        );

        $income  = round((float) ($row['income'] ?? 0), 2);
        $expense = round((float) ($row['expense'] ?? 0), 2);
        $net     = round($income - $expense, 2);

        $totalKm = 0;
        $hasKm   = false;
        foreach ($this->kmByBus($from, $to) as $stats) {
            if ($stats['km'] !== null && $stats['km'] > 0) {
                $totalKm += $stats['km'];
                $hasKm    = true;
            }
        }

        return [
            'income'       => $income,
            'expense'      => $expense,
            'net'          => $net,
            'margin_pct'   => $income > 0 ? round($net / $income * 100, 2) : null,
            'income_count' => (int) ($row['income_count'] ?? 0),
            'expense_count' => (int) ($row['expense_count'] ?? 0),
            'km'           => $hasKm ? $totalKm : null,
            'cost_per_km'  => $hasKm && $totalKm > 0 ? round($expense / $totalKm, 2) : null,
        ];
    }

    /**
     * Rentabilité par bus (tous les bus actifs de l'entreprise, même sans aucune activité).
     *
     * @return list<array{bus_id: int, plate_number: string, fleet_number: ?string, status: string,
     *                    income: float, fuel: float, maintenance: float, other_expense: float,
     *                    expenses: float, net: float, margin_pct: float|null,
     *                    km: int|null, liters: float, l_per_100km: float|null, cost_per_km: float|null, fuel_fills: int}>
     */
    public function byBus(?string $from = null, ?string $to = null): array
    {
        [$from, $to] = $this->normalizePeriod($from, $to);

        $buses = Database::select(
            'SELECT id, plate_number, fleet_number, status FROM buses
              WHERE company_id = ? AND deleted_at IS NULL ORDER BY plate_number ASC',
            [$this->tenant->id()]
        );

        $fuelByBus       = $this->kmByBus($from, $to);
        $maintenanceByBus = $this->maintenanceByBus($from, $to);
        $manualByBus     = $this->manualTransactionsByBus($from, $to);

        $result = [];
        foreach ($buses as $bus) {
            $busId       = (int) $bus['id'];
            $fuel        = $fuelByBus[$busId] ?? ['amount' => 0.0, 'liters' => 0.0, 'fills' => 0, 'km' => null, 'liters_after_first' => 0.0];
            $maintenance = $maintenanceByBus[$busId] ?? 0.0;
            $manual      = $manualByBus[$busId] ?? ['income' => 0.0, 'other_expense' => 0.0];

            $income   = round($manual['income'], 2);
            $expenses = round($fuel['amount'] + $maintenance + $manual['other_expense'], 2);
            $net      = round($income - $expenses, 2);
            $km       = $fuel['km'];

            $result[] = [
                'bus_id'         => $busId,
                'plate_number'   => (string) $bus['plate_number'],
                'fleet_number'   => $bus['fleet_number'],
                'status'         => (string) $bus['status'],
                'income'         => $income,
                'fuel'           => round($fuel['amount'], 2),
                'maintenance'    => round($maintenance, 2),
                'other_expense'  => round($manual['other_expense'], 2),
                'expenses'       => $expenses,
                'net'            => $net,
                'margin_pct'     => $income > 0 ? round($net / $income * 100, 2) : null,
                'km'             => $km,
                'liters'         => round($fuel['liters'], 2),
                'l_per_100km'    => ($km !== null && $km > 0) ? round($fuel['liters_after_first'] / $km * 100, 2) : null,
                'cost_per_km'    => ($km !== null && $km > 0) ? round($expenses / $km, 2) : null,
                'fuel_fills'     => (int) $fuel['fills'],
            ];
        }

        return $result;
    }

    /**
     * Rentabilité par ligne (toutes les lignes actives, même sans départ ni transaction sur la période).
     * Départs comptés : non supprimés et non annulés, service_date dans la période.
     *
     * @return list<array{route_id: int, code: string, name: string, departures: int,
     *                    income: float, expenses: float, net: float, margin_pct: float|null,
     *                    net_per_departure: float|null}>
     */
    public function byRoute(?string $from = null, ?string $to = null): array
    {
        [$from, $to] = $this->normalizePeriod($from, $to);

        [$txWhere, $txParams] = $this->transactionWhere('t', $from, $to);
        $routes = Database::select(
            'SELECT r.id, r.code, r.name FROM routes r WHERE r.company_id = ? AND r.deleted_at IS NULL ORDER BY r.code ASC',
            [$this->tenant->id()]
        );

        $depWhere  = ['d.company_id = ?', 'd.deleted_at IS NULL', "d.status <> 'cancelled'"];
        $depParams = [$this->tenant->id()];
        if ($from !== null) {
            $depWhere[]  = 'd.service_date >= ?';
            $depParams[] = $from;
        }
        if ($to !== null) {
            $depWhere[]  = 'd.service_date <= ?';
            $depParams[] = $to;
        }
        $departuresByRoute = [];
        foreach (Database::select(
            'SELECT d.route_id, COUNT(*) AS total FROM departures d WHERE ' . implode(' AND ', $depWhere) . ' GROUP BY d.route_id',
            $depParams
        ) as $r) {
            $departuresByRoute[(int) $r['route_id']] = (int) $r['total'];
        }

        $txByRoute = [];
        foreach (Database::select(
            "SELECT t.route_id,
                    COALESCE(SUM(CASE WHEN t.type = 'income' THEN t.amount ELSE 0 END), 0) AS income,
                    COALESCE(SUM(CASE WHEN t.type = 'expense' THEN t.amount ELSE 0 END), 0) AS expense
               FROM transactions t WHERE " . implode(' AND ', $txWhere) . " AND t.route_id IS NOT NULL GROUP BY t.route_id",
            $txParams
        ) as $r) {
            $txByRoute[(int) $r['route_id']] = [
                'income'  => round((float) $r['income'], 2),
                'expense' => round((float) $r['expense'], 2),
            ];
        }

        $result = [];
        foreach ($routes as $route) {
            $routeId    = (int) $route['id'];
            $income     = $txByRoute[$routeId]['income'] ?? 0.0;
            $expenses   = $txByRoute[$routeId]['expense'] ?? 0.0;
            $net        = round($income - $expenses, 2);
            $departures = $departuresByRoute[$routeId] ?? 0;

            $result[] = [
                'route_id'           => $routeId,
                'code'               => (string) $route['code'],
                'name'               => (string) $route['name'],
                'departures'         => $departures,
                'income'             => $income,
                'expenses'           => $expenses,
                'net'                => $net,
                'margin_pct'         => $income > 0 ? round($net / $income * 100, 2) : null,
                'net_per_departure'  => $departures > 0 ? round($net / $departures, 2) : null,
            ];
        }

        return $result;
    }

    /**
     * Répartition par catégorie (uniquement les catégories ayant mouvementé sur la période).
     * $type : 'income', 'expense' ou null (les deux). share_pct = part dans le total de son type.
     *
     * @return list<array{category_id: int, name: string, type: string, amount: float, tx_count: int, share_pct: float|null}>
     */
    public function byCategory(?string $from = null, ?string $to = null, ?string $type = null): array
    {
        [$from, $to] = $this->normalizePeriod($from, $to);
        if ($type !== null && !in_array($type, TransactionCategoryRepository::TYPES, true)) {
            throw new BusinessRuleException('FINANCE_INVALID', 'Type invalide (income ou expense).');
        }

        [$where, $params] = $this->transactionWhere('t', $from, $to);
        if ($type !== null) {
            $where[]  = 't.type = ?';
            $params[] = $type;
        }

        $rows = Database::select(
            "SELECT c.id AS category_id, c.name, c.type,
                    COALESCE(SUM(t.amount), 0) AS amount, COUNT(*) AS tx_count
               FROM transactions t
               JOIN transaction_categories c ON c.company_id = t.company_id AND c.id = t.category_id
              WHERE " . implode(' AND ', $where) . '
              GROUP BY c.id, c.name, c.type
              ORDER BY c.type ASC, amount DESC',
            $params
        );

        $totalsByType = [];
        foreach ($rows as $r) {
            $totalsByType[(string) $r['type']] = ($totalsByType[(string) $r['type']] ?? 0.0) + (float) $r['amount'];
        }

        $result = [];
        foreach ($rows as $r) {
            $amount = round((float) $r['amount'], 2);
            $total  = $totalsByType[(string) $r['type']] ?? 0.0;
            $result[] = [
                'category_id' => (int) $r['category_id'],
                'name'        => (string) $r['name'],
                'type'        => (string) $r['type'],
                'amount'      => $amount,
                'tx_count'    => (int) $r['tx_count'],
                'share_pct'   => $total > 0 ? round($amount / $total * 100, 2) : null,
            ];
        }

        return $result;
    }

    /**
     * Série mensuelle Recettes vs Dépenses (un point par mois, mois sans mouvement à zéro).
     * Bornes par défaut : premier / dernier mois ayant des transactions ; aucune transaction = [].
     * Au plus 120 mois (FINANCE_PERIOD_INVALID au-delà).
     *
     * @return list<array{month: string, income: float, expense: float, net: float}>
     */
    public function monthlySeries(?string $from = null, ?string $to = null): array
    {
        [$from, $to] = $this->normalizePeriod($from, $to);

        if ($from === null || $to === null) {
            $bounds = Database::selectOne(
                'SELECT MIN(transaction_date) AS first_date, MAX(transaction_date) AS last_date
                   FROM transactions WHERE company_id = ? AND deleted_at IS NULL',
                [$this->tenant->id()]
            );
            $firstDate = $bounds['first_date'] ?? null;
            $lastDate  = $bounds['last_date'] ?? null;
            if ($firstDate === null || $lastDate === null) {
                if ($from === null && $to === null) {
                    return [];
                }
                // Une borne explicite sans aucune donnée : un seul mois (celui de la borne fournie).
                $from ??= (string) $to;
                $to   ??= (string) $from;
                $firstDate = $from;
                $lastDate  = $to;
            }
            $from ??= substr((string) $firstDate, 0, 8) . '01';
            $to   ??= (string) $lastDate;
        }

        $start = new \DateTimeImmutable($from);
        $end   = new \DateTimeImmutable($to);
        $months = ((int) $end->format('Y') - (int) $start->format('Y')) * 12
            + ((int) $end->format('m') - (int) $start->format('m')) + 1;
        if ($months < 1 || $months > 120) {
            throw new BusinessRuleException('FINANCE_PERIOD_INVALID', 'Période invalide (au plus 120 mois).');
        }

        [$where, $params] = $this->transactionWhere('t', $from, $to);
        $sums = [];
        foreach (Database::select(
            "SELECT DATE_FORMAT(t.transaction_date, '%Y-%m') AS month,
                    COALESCE(SUM(CASE WHEN t.type = 'income' THEN t.amount ELSE 0 END), 0) AS income,
                    COALESCE(SUM(CASE WHEN t.type = 'expense' THEN t.amount ELSE 0 END), 0) AS expense
               FROM transactions t WHERE " . implode(' AND ', $where) . ' GROUP BY month',
            $params
        ) as $r) {
            $sums[(string) $r['month']] = [
                'income'  => round((float) $r['income'], 2),
                'expense' => round((float) $r['expense'], 2),
            ];
        }

        $result = [];
        $cursor = $start->modify('first day of this month');
        for ($i = 0; $i < $months; $i++) {
            $key      = $cursor->format('Y-m');
            $income   = $sums[$key]['income'] ?? 0.0;
            $expense  = $sums[$key]['expense'] ?? 0.0;
            $result[] = [
                'month'   => $key,
                'income'  => $income,
                'expense' => $expense,
                'net'     => round($income - $expense, 2),
            ];
            $cursor = $cursor->modify('+1 month');
        }

        return $result;
    }

    // ------------------------------------------------------------------ formatage (Partie 2)

    /** Montant en DZD, ou « — » si la valeur est indéfinie (null). */
    public static function formatDzd(?float $value): string
    {
        return $value === null ? '—' : number_format($value, 2, ',', ' ') . ' DZD';
    }

    /** Pourcentage de marge, ou « — » si indéfini. */
    public static function formatMargin(?float $value): string
    {
        return $value === null ? '—' : number_format($value, 2, ',', ' ') . ' %';
    }

    /** Coût au kilomètre (DZD/km), ou « — » si indéfini. */
    public static function formatCostPerKm(?float $value): string
    {
        return $value === null ? '—' : number_format($value, 2, ',', ' ') . ' DZD/km';
    }

    // ------------------------------------------------------------------ outils

    /** @return array{0: ?string, 1: ?string} [from, to] validés (jours locaux stricts) */
    private function normalizePeriod(?string $from, ?string $to): array
    {
        $cleanFrom = ($from === null || $from === '') ? null : $this->dateOrNull($from);
        $cleanTo   = ($to === null || $to === '') ? null : $this->dateOrNull($to);
        if (($from !== null && $from !== '' && $cleanFrom === null) || ($to !== null && $to !== '' && $cleanTo === null)) {
            throw new BusinessRuleException('FINANCE_PERIOD_INVALID', 'Période invalide (AAAA-MM-JJ attendu).');
        }
        if ($cleanFrom !== null && $cleanTo !== null && $cleanTo < $cleanFrom) {
            throw new BusinessRuleException('FINANCE_PERIOD_INVALID', 'Période invalide (début après la fin).');
        }

        return [$cleanFrom, $cleanTo];
    }

    /**
     * Filtre de période sur une colonne DATE locale (ex. t.transaction_date).
     *
     * @return array{0: list<string>, 1: list<mixed>}
     */
    private function transactionWhere(string $alias, ?string $from, ?string $to): array
    {
        $where  = ["{$alias}.company_id = ?", "{$alias}.deleted_at IS NULL"];
        $params = [$this->tenant->id()];
        if ($from !== null) {
            $where[]  = "{$alias}.transaction_date >= ?";
            $params[] = $from;
        }
        if ($to !== null) {
            $where[]  = "{$alias}.transaction_date <= ?";
            $params[] = $to;
        }

        return [$where, $params];
    }

    /** Bornes UTC [début, fin[ pour filtrer les DATETIME UTC (filled_at, ends_at…). @return array{0: ?string, 1: ?string} */
    private function utcBounds(?string $from, ?string $to): array
    {
        return [
            $from !== null ? $this->utcDayRange($from)[0] : null,
            $to !== null ? $this->utcDayRange($to)[1] : null,
        ];
    }

    /**
     * Statistiques carburant par bus sur la période (pleins actifs).
     *
     * @return array<int, array{fills: int, liters: float, amount: float, km: int|null, liters_after_first: float}>
     */
    private function kmByBus(?string $from, ?string $to): array
    {
        [$fromUtc, $toUtc] = $this->utcBounds($from, $to);

        $where  = ['company_id = ?', 'deleted_at IS NULL'];
        $params = [$this->tenant->id()];
        if ($fromUtc !== null) {
            $where[]  = 'filled_at >= ?';
            $params[] = $fromUtc;
        }
        if ($toUtc !== null) {
            $where[]  = 'filled_at < ?';
            $params[] = $toUtc;
        }

        $rows = Database::select(
            'SELECT bus_id, liters, total_amount, mileage_km FROM fuel_logs
              WHERE ' . implode(' AND ', $where) . ' ORDER BY bus_id ASC, filled_at ASC, id ASC',
            $params
        );

        $byBus = [];
        foreach ($rows as $r) {
            $busId = (int) $r['bus_id'];
            $byBus[$busId] ??= ['fills' => 0, 'liters' => 0.0, 'amount' => 0.0, 'readings' => []];
            $byBus[$busId]['fills']++;
            $byBus[$busId]['liters'] += (float) $r['liters'];
            $byBus[$busId]['amount'] += (float) $r['total_amount'];
            if ($r['mileage_km'] !== null) {
                $byBus[$busId]['readings'][] = ['km' => (int) $r['mileage_km'], 'liters' => (float) $r['liters']];
            }
        }

        $result = [];
        foreach ($byBus as $busId => $stats) {
            $km                  = null;
            $litersAfterFirst    = 0.0;
            $readings            = $stats['readings'];
            if (count($readings) >= 2) {
                $delta = $readings[count($readings) - 1]['km'] - $readings[0]['km'];
                $km    = $delta > 0 ? $delta : null;
                if ($km !== null) {
                    $litersAfterFirst = 0.0;
                    foreach (array_slice($readings, 1) as $reading) {
                        $litersAfterFirst += $reading['liters'];
                    }
                }
            }
            $result[$busId] = [
                'fills'             => $stats['fills'],
                'liters'            => $stats['liters'],
                'amount'            => $stats['amount'],
                'km'                => $km,
                'liters_after_first' => $litersAfterFirst,
            ];
        }

        return $result;
    }

    /**
     * Coûts de maintenance terminée par bus sur la période (date de fin, sinon début).
     *
     * @return array<int, float>
     */
    private function maintenanceByBus(?string $from, ?string $to): array
    {
        [$fromUtc, $toUtc] = $this->utcBounds($from, $to);

        $where  = ['company_id = ?', 'deleted_at IS NULL', "status = 'done'"];
        $params = [$this->tenant->id()];
        if ($fromUtc !== null) {
            $where[]  = 'COALESCE(ends_at, starts_at) >= ?';
            $params[] = $fromUtc;
        }
        if ($toUtc !== null) {
            $where[]  = 'COALESCE(ends_at, starts_at) < ?';
            $params[] = $toUtc;
        }

        $result = [];
        foreach (Database::select(
            'SELECT bus_id, COALESCE(SUM(cost), 0) AS amount FROM maintenance_records
              WHERE ' . implode(' AND ', $where) . ' GROUP BY bus_id',
            $params
        ) as $r) {
            $result[(int) $r['bus_id']] = (float) $r['amount'];
        }

        return $result;
    }

    /**
     * Recettes et autres dépenses (manuelles, hors transactions générées) par bus.
     *
     * @return array<int, array{income: float, other_expense: float}>
     */
    private function manualTransactionsByBus(?string $from, ?string $to): array
    {
        [$where, $params] = $this->transactionWhere('t', $from, $to);
        $where[] = 't.bus_id IS NOT NULL';

        $result = [];
        foreach (Database::select(
            "SELECT t.bus_id,
                    COALESCE(SUM(CASE WHEN t.type = 'income' THEN t.amount ELSE 0 END), 0) AS income,
                    COALESCE(SUM(CASE WHEN t.type = 'expense'
                        AND NOT EXISTS (SELECT 1 FROM fuel_logs f WHERE f.company_id = t.company_id AND f.transaction_id = t.id)
                        AND NOT EXISTS (SELECT 1 FROM maintenance_records m WHERE m.company_id = t.company_id AND m.transaction_id = t.id)
                        THEN t.amount ELSE 0 END), 0) AS other_expense
               FROM transactions t WHERE " . implode(' AND ', $where) . ' GROUP BY t.bus_id',
            $params
        ) as $r) {
            $result[(int) $r['bus_id']] = [
                'income'        => (float) $r['income'],
                'other_expense' => (float) $r['other_expense'],
            ];
        }

        return $result;
    }
}
