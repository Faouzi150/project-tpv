<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\ParcHelpers;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Exceptions\BusinessRuleException;
use App\Repositories\DriverAccountRepository;

/**
 * Page « Comptes chauffeurs » (/chauffeurs/comptes), réservée aux administrateurs
 * d'entreprise (rôle company_admin, imposé par RoleMiddleware dans les routes).
 *
 * Permet de créer les comptes de connexion des chauffeurs (compte + rôle `driver` +
 * rattachement à la fiche, en une seule transaction SQL), de réinitialiser leur mot de
 * passe et d'activer/désactiver leur accès — sans jamais toucher à la fiche chauffeur
 * ni à l'historique. Un chauffeur (ou tout rôle non administrateur) y reçoit un 403 ;
 * les fiches/comptes d'une autre entreprise sont introuvables (404).
 */
final class DriverAccountController
{
    use ParcHelpers;

    private const CREATE_LABELS = [
        'driver_id' => 'Le chauffeur',
        'email'     => "L'adresse email",
        'password'  => 'Le mot de passe',
    ];

    private const RESET_LABELS = [
        'password' => 'Le nouveau mot de passe',
    ];

    private const CODE_FIELDS = [
        'DRIVER_ACCOUNT_EMAIL_TAKEN' => 'email',
        'DRIVER_ACCOUNT_EXISTS'      => '_global',
    ];

    public function index(Request $request): Response
    {
        return $this->page([], [], 200);
    }

    /** Crée le compte d'un chauffeur sans compte (formulaire en tête de page). */
    public function store(Request $request): Response
    {
        $check  = Validator::make($request->all(), [
            'driver_id' => ['required', 'int'],
            'email'     => ['required', 'email', 'max:190'],
            'password'  => ['required', 'password', 'confirmed'],
        ], self::CREATE_LABELS);
        $old    = $this->oldFromRequest($request, ['driver_id', 'email']);
        $errors = $check->errors();
        if ($errors !== []) {
            return $this->page($old, $errors, 422);
        }
        $v = $check->validated();

        try {
            $userId = (new DriverAccountRepository())->createAccount(
                (int) $v['driver_id'],
                (string) $v['email'],
                (string) $v['password']
            );
        } catch (BusinessRuleException $e) {
            return $this->page($old, $this->ruleErrors($e, self::CODE_FIELDS), 422);
        }

        Audit::log('driver.account_created', 'users', $userId, null, [
            'driver_id' => (int) $v['driver_id'],
            'email'     => (string) $v['email'],
        ]);
        Session::flash('success', 'Le compte chauffeur a été créé : le chauffeur peut se connecter avec cet email et le mot de passe défini.');
        return Response::redirect('/chauffeurs/comptes');
    }

    /** Réinitialise le mot de passe d'un compte chauffeur (confirmation par case à cocher). */
    public function resetPassword(Request $request, int $userId): Response
    {
        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour réinitialiser ce mot de passe.', '/chauffeurs/comptes');
        }

        $check  = Validator::make($request->all(), [
            'password' => ['required', 'password', 'confirmed'],
        ], self::RESET_LABELS);
        $errors = $check->errors();
        if ($errors !== []) {
            return $this->flashError((string) array_values($errors)[0], '/chauffeurs/comptes');
        }

        (new DriverAccountRepository())->resetPassword($userId, (string) $check->validated()['password']);   // 404 si autre entreprise

        Audit::log('driver.password_reset', 'users', $userId, null, null);
        Session::flash('success', 'Le mot de passe du chauffeur a été réinitialisé.');
        return Response::redirect('/chauffeurs/comptes');
    }

    /** Active ou désactive l'accès d'un compte chauffeur (la fiche et l'historique sont conservés). */
    public function toggleStatus(Request $request, int $userId): Response
    {
        $status = $this->text($request->input('status'));
        if (!in_array($status, ['active', 'disabled'], true)) {
            return $this->flashError('Statut de compte invalide.', '/chauffeurs/comptes');
        }

        (new DriverAccountRepository())->setStatus($userId, $status);   // 404 si autre entreprise

        Audit::log('driver.account_toggled', 'users', $userId, null, ['status' => $status]);
        Session::flash(
            'success',
            $status === 'active'
                ? 'Le compte chauffeur est réactivé : la connexion est à nouveau possible.'
                : 'Le compte chauffeur est désactivé : la connexion est refusée. La fiche chauffeur et son historique sont conservés.'
        );
        return Response::redirect('/chauffeurs/comptes');
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function page(array $old, array $errors, int $status): Response
    {
        $rows      = (new DriverAccountRepository())->listWithAccounts();
        $available = array_values(array_filter($rows, static fn (array $r): bool => $r['user_id'] === null));

        return Response::html(View::render('drivers/accounts', [
            'title'     => 'Comptes chauffeurs',
            'user'      => Auth::user(),
            'rows'      => $rows,
            'available' => $available,
            'old'       => $old,
            'errors'    => $errors,
        ]), $status);
    }
}
