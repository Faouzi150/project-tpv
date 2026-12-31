<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Exceptions\QuotaExceededException;
use App\Repositories\BusRepository;
use App\Repositories\SubscriptionRepository;
use PDOException;

/** Gestion des bus de l'entreprise courante (liste, ajout, modification, suppression logique). */
final class BusController
{
    private const FUEL_LABELS = [
        'diesel' => 'Diesel', 'petrol' => 'Essence', 'gas' => 'Gaz',
        'electric' => 'Électrique', 'hybrid' => 'Hybride', 'other' => 'Autre',
    ];

    private const STATUS_LABELS = [
        'active' => 'En service', 'maintenance' => 'En maintenance',
        'out_of_service' => 'Hors service', 'sold' => 'Vendu',
    ];

    private const RULES = [
        'plate_number'     => 'required|string|min:3|max:20',
        'fleet_number'     => 'nullable|string|max:30',
        'brand'            => 'nullable|string|max:60',
        'model'            => 'nullable|string|max:60',
        'manufacture_year' => 'nullable|int|min:1950|max:2100',
        'seats'            => 'required|int|min:1|max:200',
        'fuel_type'        => 'required|in:diesel,petrol,gas,electric,hybrid,other',
        'mileage_km'       => 'nullable|int|min:0|max:9999999',
        'status'           => 'required|in:active,maintenance,out_of_service,sold',
    ];

    private const LABELS = [
        'plate_number'     => 'La plaque d\'immatriculation',
        'fleet_number'     => 'Le numéro de flotte',
        'brand'            => 'La marque',
        'model'            => 'Le modèle',
        'manufacture_year' => 'L\'année de fabrication',
        'seats'            => 'Le nombre de places',
        'fuel_type'        => 'Le carburant',
        'mileage_km'       => 'Le kilométrage',
        'status'           => 'Le statut',
    ];

    public function index(Request $request): Response
    {
        $filters = [
            'q'      => $this->text($request->query('q')),
            'status' => $this->text($request->query('status')),
        ];
        $page   = max(1, (int) $this->text($request->query('page', '1')));
        $result = (new BusRepository())->search($filters, $page, 20);
        $usage  = (new SubscriptionRepository())->usage();

        return Response::html(View::render('buses/index', [
            'title'        => 'Bus - Flotte',
            'user'         => Auth::user(),
            'result'       => $result,
            'filters'      => $filters,
            'quota'        => $usage['buses'],
            'plan'         => $usage['subscription']['plan_name'] ?? null,
            'can'          => $this->can(),
            'statusLabels' => self::STATUS_LABELS,
            'fuelLabels'   => self::FUEL_LABELS,
        ]));
    }

    public function create(Request $request): Response
    {
        $block = $this->quotaBlock();
        if ($block !== null) {
            Session::flash('error', $block);
            return Response::redirect('/bus');
        }

        return $this->form('create', ['fuel_type' => 'diesel', 'status' => 'active'], [], null);
    }

    public function store(Request $request): Response
    {
        $repo = new BusRepository();
        [$data, $errors] = $this->validate($request, null, $repo);

        if ($errors !== []) {
            return $this->form('create', $this->oldFromRequest($request), $errors, null, 422);
        }

        try {
            $id = $repo->create($data);
        } catch (QuotaExceededException $e) {
            Session::flash('error', $e->getMessage());
            return Response::redirect('/bus');
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            $errors['plate_number'] = 'Cette plaque est déjà utilisée par un autre bus.';
            return $this->form('create', $this->oldFromRequest($request), $errors, null, 422);
        }

        Audit::log('bus.created', 'buses', $id, null, $data);
        Session::flash('success', sprintf('Le bus %s a été ajouté.', $data['plate_number']));
        return Response::redirect('/bus');
    }

    public function edit(Request $request, int $id): Response
    {
        $bus = (new BusRepository())->findOrFail($id);
        return $this->form('edit', $this->oldFromRow($bus), [], $id);
    }

    public function update(Request $request, int $id): Response
    {
        $repo = new BusRepository();
        $bus  = $repo->findOrFail($id);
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
            $errors['plate_number'] = 'Cette plaque est déjà utilisée par un autre bus.';
            return $this->form('edit', $this->oldFromRequest($request), $errors, $id, 422);
        }

        Audit::log('bus.updated', 'buses', $id, array_intersect_key($bus, $data), $data);
        Session::flash('success', sprintf('Le bus %s a été modifié.', $data['plate_number']));
        return Response::redirect('/bus');
    }

    public function destroy(Request $request, int $id): Response
    {
        $repo = new BusRepository();
        $bus  = $repo->findOrFail($id);

        if (!in_array($request->input('confirm'), ['1', 1], true)) {
            Session::flash('error', 'Cochez la case de confirmation pour supprimer ce bus.');
            return Response::redirect(sprintf('/bus/%d/modifier', $id));
        }

        $repo->delete($id);

        Audit::log('bus.deleted', 'buses', $id, array_intersect_key($bus, array_flip(['plate_number', 'fleet_number', 'status'])), null);
        Session::flash('success', sprintf('Le bus %s a été supprimé.', $bus['plate_number']));
        return Response::redirect('/bus');
    }

    // ------------------------------------------------------------------ outils

    /**
     * @return array{0: array<string, mixed>, 1: array<string, string>} [données prêtes pour la base, erreurs]
     */
    private function validate(Request $request, ?int $excludeId, BusRepository $repo): array
    {
        $check  = Validator::make($request->all(), self::RULES, self::LABELS);
        $errors = $check->errors();
        $v      = $check->validated();

        if (!isset($errors['plate_number']) && $repo->findByPlate((string) $v['plate_number'], $excludeId) !== null) {
            $errors['plate_number'] = 'Cette plaque est déjà utilisée par un autre bus.';
        }

        $data = [
            'plate_number'     => $v['plate_number'] ?? null,
            'fleet_number'     => $v['fleet_number'] ?? null,
            'brand'            => $v['brand'] ?? null,
            'model'            => $v['model'] ?? null,
            'manufacture_year' => $v['manufacture_year'] ?? null,
            'seats'            => $v['seats'] ?? null,
            'fuel_type'        => $v['fuel_type'] ?? null,
            'mileage_km'       => $v['mileage_km'] ?? 0,
            'status'           => $v['status'] ?? null,
        ];

        return [$data, $errors];
    }

    /** Message à afficher si l'entreprise ne peut plus ajouter de bus, sinon null. */
    private function quotaBlock(): ?string
    {
        $usage = (new SubscriptionRepository())->usage();
        if ($usage['subscription'] === null) {
            return 'Aucun abonnement actif : impossible d\'ajouter des bus. Contactez le support.';
        }
        $q = $usage['buses'];
        if ($q['limit'] !== null && $q['used'] >= $q['limit']) {
            return sprintf(
                'Le plafond de %d bus de la formule « %s » est atteint. Passez à une formule supérieure pour en ajouter.',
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
            'create' => Auth::can('buses.create'),
            'edit'   => Auth::can('buses.edit'),
            'delete' => Auth::can('buses.delete'),
        ];
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function form(string $mode, array $old, array $errors, ?int $id, int $status = 200): Response
    {
        return Response::html(View::render('buses/form', [
            'title'        => $mode === 'create' ? 'Nouveau bus' : 'Modifier le bus',
            'user'         => Auth::user(),
            'mode'         => $mode,
            'id'           => $id,
            'old'          => $old,
            'errors'       => $errors,
            'can'          => $this->can(),
            'statusLabels' => self::STATUS_LABELS,
            'fuelLabels'   => self::FUEL_LABELS,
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
