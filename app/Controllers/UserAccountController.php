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
use App\Services\UserAccountService;

/**
 * Console « Utilisateurs & Comptes » (/utilisateurs), réservée aux administrateurs
 * d'entreprise (rôle company_admin, imposé par RoleMiddleware dans les routes).
 *
 * Liste filtrable des comptes (rôle, recherche nom/email), création de compte
 * (compte + rôle + rattachement éventuel à une fiche chauffeur, en une seule
 * transaction SQL), réinitialisation du mot de passe et activation/désactivation
 * de l'accès — sans jamais supprimer de fiche ni d'historique. Un chauffeur, un
 * comptable ou un rôle lecture seule y reçoit un 403 ; les comptes/fiches d'une
 * autre entreprise sont introuvables (404).
 */
final class UserAccountController
{
    use ParcHelpers;

    private const CREATE_LABELS = [
        'first_name' => 'Le prénom',
        'last_name'  => 'Le nom',
        'email'      => "L'adresse email",
        'password'   => 'Le mot de passe',
        'role'       => 'Le rôle',
        'driver_id'  => 'La fiche chauffeur',
    ];

    private const RESET_LABELS = [
        'password' => 'Le nouveau mot de passe',
    ];

    private const CODE_FIELDS = [
        'USER_ACCOUNT_EMAIL_TAKEN'   => 'email',
        'USER_ACCOUNT_DRIVER_TAKEN'  => 'driver_id',
        'USER_ACCOUNT_ROLE_INVALID'  => 'role',
        'USER_ACCOUNT_ROLE_FORBIDDEN' => 'role',
        'USER_ACCOUNT_SELF_DISABLE'  => '_global',
    ];

    public function index(Request $request): Response
    {
        [$roleFilter, $query] = $this->filtersFromQuery($request);

        return $this->page([], [], $roleFilter, $query, 200);
    }

    /**
     * Ancienne page « Comptes chauffeurs » (/chauffeurs/comptes, lot précédent) :
     * redirige vers la console unifiée, filtrée sur les chauffeurs (compatibilité
     * des anciens liens/favoris ; la garde company_admin reste appliquée).
     */
    public function legacyDriversAccountsRedirect(Request $request): Response
    {
        return Response::redirect('/utilisateurs?role=driver');
    }

    /** Crée un compte (formulaire en tête de page, transaction unique côté service). */
    public function store(Request $request): Response
    {
        $service  = new UserAccountService();
        $roleCodes = array_map(static fn (array $r): string => (string) $r['code'], $service->creatableRoles());

        $check  = Validator::make($request->all(), [
            'first_name' => ['required', 'max:80'],
            'last_name'  => ['required', 'max:80'],
            'email'      => ['required', 'email', 'max:190'],
            'password'   => ['required', 'password', 'confirmed'],
            'role'       => ['required', 'in:' . implode(',', $roleCodes)],
            'driver_id'  => ['nullable', 'int'],
        ], self::CREATE_LABELS);
        $old    = $this->oldFromRequest($request, ['first_name', 'last_name', 'email', 'role', 'driver_id']);
        $errors = $check->errors();
        if ($errors !== []) {
            return $this->page($old, $errors, 'all', '', 422);
        }
        $v = $check->validated();

        $driverId = isset($v['driver_id']) && $v['driver_id'] !== null ? (int) $v['driver_id'] : null;
        try {
            $userId = $service->createAccount(
                (string) $v['first_name'],
                (string) $v['last_name'],
                (string) $v['email'],
                (string) $v['password'],
                (string) $v['role'],
                $driverId
            );
        } catch (BusinessRuleException $e) {
            return $this->page($old, $this->ruleErrors($e, self::CODE_FIELDS), 'all', '', 422);
        }

        $linkedDriverId = ((string) $v['role'] === 'driver' && $driverId !== null) ? $driverId : null;
        Audit::log('user.account_created', 'users', $userId, null, [
            'email'     => strtolower(trim((string) $v['email'])),
            'role'      => (string) $v['role'],
            'driver_id' => $linkedDriverId,
        ]);
        Session::flash('success', 'Le compte utilisateur a été créé : l\'utilisateur peut se connecter avec cet email et le mot de passe défini.');
        return Response::redirect($this->listUrl($this->categoryOf((string) $v['role']), ''));
    }

    /** Réinitialise le mot de passe d'un compte (confirmation par case à cocher). */
    public function resetPassword(Request $request, int $userId): Response
    {
        [$roleFilter, $query] = $this->filtersFromPost($request);
        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour réinitialiser ce mot de passe.', $this->listUrl($roleFilter, $query));
        }

        $check  = Validator::make($request->all(), [
            'password' => ['required', 'password', 'confirmed'],
        ], self::RESET_LABELS);
        $errors = $check->errors();
        if ($errors !== []) {
            return $this->flashError((string) array_values($errors)[0], $this->listUrl($roleFilter, $query));
        }

        (new UserAccountService())->resetPassword($userId, (string) $check->validated()['password']);   // 404 si autre entreprise

        Audit::log('user.password_reset', 'users', $userId, null, null);
        Session::flash('success', 'Le mot de passe a été réinitialisé.');
        return Response::redirect($this->listUrl($roleFilter, $query));
    }

    /** Active ou désactive l'accès d'un compte (fiche et historique conservés ; auto-désactivation refusée). */
    public function toggleStatus(Request $request, int $userId): Response
    {
        [$roleFilter, $query] = $this->filtersFromPost($request);
        $status = $this->text($request->input('status'));
        if (!in_array($status, ['active', 'disabled'], true)) {
            return $this->flashError('Statut de compte invalide.', $this->listUrl($roleFilter, $query));
        }

        try {
            (new UserAccountService())->setStatus($userId, $status, (int) (Auth::id() ?? 0));   // 404 si autre entreprise
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), $this->listUrl($roleFilter, $query));
        }

        Audit::log('user.account_toggled', 'users', $userId, null, ['status' => $status]);
        Session::flash(
            'success',
            $status === 'active'
                ? 'Le compte est réactivé : la connexion est à nouveau possible.'
                : 'Le compte est désactivé : la connexion est refusée. La fiche et l’historique sont conservés.'
        );
        return Response::redirect($this->listUrl($roleFilter, $query));
    }

    /** Supprime un compte utilisateur (suppression logique ; délie la fiche chauffeur éventuelle). */
    public function destroy(Request $request, int $userId): Response
    {
        [$roleFilter, $query] = $this->filtersFromPost($request);

        try {
            (new UserAccountService())->deleteAccount($userId, (int) (Auth::id() ?? 0));
        } catch (BusinessRuleException $e) {
            return $this->flashError($e->getMessage(), $this->listUrl($roleFilter, $query));
        }

        Audit::log('user.account_deleted', 'users', $userId, null, null);
        Session::flash('success', 'Le compte utilisateur a été supprimé. La fiche chauffeur éventuelle a été conservée et déliée.');
        return Response::redirect($this->listUrl($roleFilter, $query));
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function page(array $old, array $errors, string $roleFilter, string $query, int $status): Response
    {
        $service = new UserAccountService();

        return Response::html(View::render('users/index', [
            'title'        => 'Utilisateurs & Comptes',
            'user'         => Auth::user(),
            'users'        => $service->listUsers($roleFilter, $query),
            'roles'        => $service->creatableRoles(),
            'driverSheets' => $service->availableDriverSheets(),
            'filterRole'   => $roleFilter,
            'filterQuery'  => $query,
            'old'          => $old,
            'errors'       => $errors,
        ]), $status);
    }

    /** @return array{0: string, 1: string} filtre de rôle et recherche, lus dans la requête (GET) */
    private function filtersFromQuery(Request $request): array
    {
        $role  = $this->scalar($request->query('role'));
        $query = $this->scalar($request->query('q'));

        return [
            in_array($role, UserAccountService::FILTERS, true) ? $role : 'all',
            mb_substr($query, 0, 100),
        ];
    }

    /** @return array{0: string, 1: string} filtre de rôle et recherche, relus depuis les champs cachés des formulaires */
    private function filtersFromPost(Request $request): array
    {
        $role  = $this->scalar($request->input('list_role'));
        $query = $this->scalar($request->input('list_q'));

        return [
            in_array($role, UserAccountService::FILTERS, true) ? $role : 'all',
            mb_substr($query, 0, 100),
        ];
    }

    /** URL de la liste avec ses filtres (redirections après action, pour revenir à la vue filtrée). */
    private function listUrl(string $roleFilter, string $query): string
    {
        $params = [];
        if ($roleFilter !== 'all') {
            $params['role'] = $roleFilter;
        }
        if ($query !== '') {
            $params['q'] = $query;
        }

        return '/utilisateurs' . ($params === [] ? '' : '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    }

    /** Catégorie de filtre correspondant à un rôle créé (chauffeur, comptable, autre). */
    private function categoryOf(string $roleCode): string
    {
        return $roleCode === 'driver' || $roleCode === 'accountant' ? $roleCode : 'other';
    }
}
