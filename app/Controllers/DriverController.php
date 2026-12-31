<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Tenant;
use App\Core\Validator;
use App\Core\View;
use App\Exceptions\QuotaExceededException;
use App\Repositories\DriverRepository;
use App\Repositories\SubscriptionRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;

/** Gestion des chauffeurs de l'entreprise courante (liste, ajout, modification, suppression logique). */
final class DriverController
{
    private const STATUS_LABELS = [
        'active' => 'Actif', 'on_leave' => 'En congé', 'suspended' => 'Suspendu', 'left' => 'Parti',
    ];

    private const RULES = [
        'first_name'         => 'required|string|min:2|max:80',
        'last_name'          => 'required|string|min:2|max:80',
        'phone'              => 'nullable|string|max:30',
        'license_number'     => 'required|string|min:3|max:40',
        'license_category'   => 'nullable|string|max:10',
        'license_expires_on' => 'required|date',
        'hired_on'           => 'nullable|date',
        'status'             => 'required|in:active,on_leave,suspended,left',
    ];

    private const LABELS = [
        'first_name'         => 'Le prénom',
        'last_name'          => 'Le nom',
        'phone'              => 'Le téléphone',
        'license_number'     => 'Le numéro de permis',
        'license_category'   => 'La catégorie du permis',
        'license_expires_on' => 'La date d\'expiration du permis',
        'hired_on'           => 'La date d\'embauche',
        'status'             => 'Le statut',
    ];

    public function index(Request $request): Response
    {
        $filters = [
            'q'      => $this->text($request->query('q')),
            'status' => $this->text($request->query('status')),
        ];
        $page   = max(1, (int) $this->text($request->query('page', '1')));
        $result = (new DriverRepository())->search($filters, $page, 20);
        $usage  = (new SubscriptionRepository())->usage();

        $zone  = new DateTimeZone(Tenant::current()?->timezone() ?? 'UTC');
        $today = new DateTimeImmutable('now', $zone);

        return Response::html(View::render('drivers/index', [
            'title'        => 'Chauffeurs - Flotte',
            'user'         => Auth::user(),
            'result'       => $result,
            'filters'      => $filters,
            'quota'        => $usage['drivers'],
            'plan'         => $usage['subscription']['plan_name'] ?? null,
            'can'          => $this->can(),
            'statusLabels' => self::STATUS_LABELS,
            'today'        => $today->format('Y-m-d'),
            'soon'         => $today->modify('+30 days')->format('Y-m-d'),
        ]));
    }

    public function create(Request $request): Response
    {
        $block = $this->quotaBlock();
        if ($block !== null) {
            Session::flash('error', $block);
            return Response::redirect('/chauffeurs');
        }

        return $this->form('create', ['status' => 'active'], [], null);
    }

    public function store(Request $request): Response
    {
        $repo = new DriverRepository();
        [$data, $errors] = $this->validate($request, null, $repo);

        if ($errors !== []) {
            return $this->form('create', $this->oldFromRequest($request), $errors, null, 422);
        }

        try {
            $id = $repo->create($data);
        } catch (QuotaExceededException $e) {
            Session::flash('error', $e->getMessage());
            return Response::redirect('/chauffeurs');
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            $errors['license_number'] = 'Ce numéro de permis est déjà utilisé par un autre chauffeur.';
            return $this->form('create', $this->oldFromRequest($request), $errors, null, 422);
        }

        Audit::log('driver.created', 'drivers', $id, null, $data);
        Session::flash('success', sprintf('Le chauffeur %s %s a été ajouté.', $data['first_name'], $data['last_name']));
        return Response::redirect('/chauffeurs');
    }

    public function edit(Request $request, int $id): Response
    {
        $driver = (new DriverRepository())->findOrFail($id);
        return $this->form('edit', $this->oldFromRow($driver), [], $id);
    }

    public function update(Request $request, int $id): Response
    {
        $repo   = new DriverRepository();
        $driver = $repo->findOrFail($id);
        [$data, $errors] = $this->validate($request, $id, $repo);

        if ($errors !== []) {
            return $this->form('edit', $this->oldFromRequest($request), $errors, $id, 422);
        }

        try {
            $repo->update($id, $data);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            $errors['license_number'] = 'Ce numéro de permis est déjà utilisé par un autre chauffeur.';
            return $this->form('edit', $this->oldFromRequest($request), $errors, $id, 422);
        }

        Audit::log('driver.updated', 'drivers', $id, array_intersect_key($driver, $data), $data);
        Session::flash('success', sprintf('Le chauffeur %s %s a été modifié.', $data['first_name'], $data['last_name']));
        return Response::redirect('/chauffeurs');
    }

    public function destroy(Request $request, int $id): Response
    {
        $repo   = new DriverRepository();
        $driver = $repo->findOrFail($id);

        if (!in_array($request->input('confirm'), ['1', 1], true)) {
            Session::flash('error', 'Cochez la case de confirmation pour supprimer ce chauffeur.');
            return Response::redirect(sprintf('/chauffeurs/%d/modifier', $id));
        }

        $repo->delete($id);

        Audit::log(
            'driver.deleted',
            'drivers',
            $id,
            array_intersect_key($driver, array_flip(['first_name', 'last_name', 'license_number', 'status'])),
            null
        );
        Session::flash('success', sprintf('Le chauffeur %s %s a été supprimé.', $driver['first_name'], $driver['last_name']));
        return Response::redirect('/chauffeurs');
    }

    // ------------------------------------------------------------------ outils

    /**
     * @return array{0: array<string, mixed>, 1: array<string, string>} [données prêtes pour la base, erreurs]
     */
    private function validate(Request $request, ?int $excludeId, DriverRepository $repo): array
    {
        $check  = Validator::make($request->all(), self::RULES, self::LABELS);
        $errors = $check->errors();
        $v      = $check->validated();

        if (!isset($errors['license_number']) && $repo->findByLicense((string) $v['license_number'], $excludeId) !== null) {
            $errors['license_number'] = 'Ce numéro de permis est déjà utilisé par un autre chauffeur.';
        }

        $data = [
            'first_name'         => $v['first_name'] ?? null,
            'last_name'          => $v['last_name'] ?? null,
            'phone'              => $v['phone'] ?? null,
            'license_number'     => $v['license_number'] ?? null,
            'license_category'   => $v['license_category'] ?? null,
            'license_expires_on' => $v['license_expires_on'] ?? null,
            'hired_on'           => $v['hired_on'] ?? null,
            'status'             => $v['status'] ?? null,
        ];

        return [$data, $errors];
    }

    private function quotaBlock(): ?string
    {
        $usage = (new SubscriptionRepository())->usage();
        if ($usage['subscription'] === null) {
            return 'Aucun abonnement actif : impossible d\'ajouter des chauffeurs. Contactez le support.';
        }
        $q = $usage['drivers'];
        if ($q['limit'] !== null && $q['used'] >= $q['limit']) {
            return sprintf(
                'Le plafond de %d chauffeurs de la formule « %s » est atteint. Passez à une formule supérieure pour en ajouter.',
                $q['limit'],
                (string) $usage['subscription']['plan_name']
            );
        }
        return null;
    }

    /** @return array<string, bool> */
    private function can(): array
    {
        return [
            'create' => Auth::can('drivers.create'),
            'edit'   => Auth::can('drivers.edit'),
            'delete' => Auth::can('drivers.delete'),
        ];
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function form(string $mode, array $old, array $errors, ?int $id, int $status = 200): Response
    {
        return Response::html(View::render('drivers/form', [
            'title'        => $mode === 'create' ? 'Nouveau chauffeur' : 'Modifier le chauffeur',
            'user'         => Auth::user(),
            'mode'         => $mode,
            'id'           => $id,
            'old'          => $old,
            'errors'       => $errors,
            'can'          => $this->can(),
            'statusLabels' => self::STATUS_LABELS,
        ]), $status);
    }

    /** @return array<string, string> */
    private function oldFromRequest(Request $request): array
    {
        $old = [];
        foreach (array_keys(self::RULES) as $field) {
            $value = $request->input($field);
            $old[$field] = is_scalar($value) ? (string) $value : '';
        }
        return $old;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private function oldFromRow(array $row): array
    {
        $old = [];
        foreach (array_keys(self::RULES) as $field) {
            $old[$field] = isset($row[$field]) ? (string) $row[$field] : '';
        }
        return $old;
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
