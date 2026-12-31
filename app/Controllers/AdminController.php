<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Exceptions\NotFoundException;
use App\Exceptions\HttpException;
use App\Repositories\CompanyRepository;
use App\Repositories\PlanRepository;

final class AdminController
{
    private const DEFAULT_FINANCIAL_CATEGORIES = [
        ['type' => 'income',  'name' => 'Billetterie'],
        ['type' => 'income',  'name' => 'Location / Affrètement'],
        ['type' => 'income',  'name' => 'Autres recettes'],
        ['type' => 'expense', 'name' => 'Carburant'],
        ['type' => 'expense', 'name' => 'Entretien & Réparations'],
        ['type' => 'expense', 'name' => 'Salaires & Primes'],
        ['type' => 'expense', 'name' => 'Péages & Taxes'],
        ['type' => 'expense', 'name' => 'Assurance & Contrôle technique'],
    ];

    public function dashboard(Request $request): Response
    {
        $user = Auth::user();
        $companyRepo = new CompanyRepository();
        $planRepo = new PlanRepository();

        $companiesCount = $companyRepo->count();
        $plansCount = $planRepo->count();

        $pendingCompanies = Database::select(
            "SELECT c.*, u.first_name, u.last_name, u.email AS admin_email, u.phone AS admin_phone
             FROM companies c
             JOIN users u ON u.company_id = c.id
             WHERE c.status = 'pending' AND c.deleted_at IS NULL
             ORDER BY c.created_at ASC"
        );

        $activeCompanies = $companyRepo->all(['status' => 'active'], 'created_at DESC', 20);
        $plans = $planRepo->all(['is_active' => 1], 'price_monthly ASC');

        return Response::html(View::render('admin/dashboard', [
            'title'            => 'Administration Plateforme - Transport SaaS',
            'user'             => $user,
            'companiesCount'   => $companiesCount,
            'plansCount'       => $plansCount,
            'pendingCompanies' => $pendingCompanies,
            'activeCompanies'  => $activeCompanies,
            'plans'            => $plans,
        ]));
    }

    public function activateCompany(Request $request): Response
    {
        // On utilise 'target_company_id' car 'company_id' est une clé protégée nettoyée par Request::clean()
        $check = Validator::make($request->all(), [
            'target_company_id' => 'required|int|min:1',
            'plan_code' => 'required|string|max:50',
        ]);
        if ($check->fails()) {
            Session::flash('error', 'Données d’activation invalides.');
            return Response::redirect('/admin/dashboard');
        }
        $companyId = $check->validated()['target_company_id'];
        $planCode = $check->validated()['plan_code'];

        $company = Database::selectOne(
            "SELECT * FROM companies WHERE id = ? AND deleted_at IS NULL",
            [$companyId]
        );

        if ($company === null) {
            throw new NotFoundException('Entreprise introuvable.');
        }

        if ($company['status'] === 'active') {
            Session::flash('info', 'Cette entreprise est déjà active.');
            return Response::redirect('/admin/dashboard');
        }

        $plan = Database::selectOne(
            "SELECT * FROM plans WHERE code = ? AND is_active = 1 AND deleted_at IS NULL",
            [$planCode]
        );

        if ($plan === null) {
            Session::flash('error', 'Formule d\'abonnement sélectionnée invalide.');
            return Response::redirect('/admin/dashboard');
        }

        $planId = (int) $plan['id'];

        Database::transaction(static function () use ($companyId, $company, $planId, $planCode): void {
            $changed = Database::execute(
                "UPDATE companies SET status = 'active', activated_at = CURRENT_TIMESTAMP WHERE id = ? AND status = ? AND deleted_at IS NULL",
                [$companyId, $company['status']]
            );

            if ($changed !== 1) {
                throw new HttpException(409, 'Cette demande a déjà été traitée.');
            }
            Database::execute(
                "UPDATE users SET status = 'active' WHERE company_id = ? AND status = 'pending' AND deleted_at IS NULL",
                [$companyId]
            );

            Database::execute(
                "INSERT INTO subscriptions (company_id, plan_id, status, billing_cycle, starts_at)
                 VALUES (?, ?, 'active', 'monthly', CURRENT_TIMESTAMP)",
                [$companyId, $planId]
            );

            foreach (self::DEFAULT_FINANCIAL_CATEGORIES as $cat) {
                Database::execute(
                    "INSERT IGNORE INTO transaction_categories (company_id, name, type, is_system)
                     VALUES (?, ?, ?, 1)",
                    [$companyId, $cat['name'], $cat['type']]
                );
            }

            Audit::log('company.activated', 'companies', $companyId, ['status' => $company['status']], [
                'status'    => 'active',
                'plan_code' => $planCode,
            ], true);
        });

        Session::flash('success', sprintf('L\'entreprise "%s" a été activée avec succès sur le plan "%s" !', $company['name'], $plan['name']));
        return Response::redirect('/admin/dashboard');
    }

    public function rejectCompany(Request $request): Response
    {
        $check = Validator::make($request->all(), [
            'target_company_id' => 'required|int|min:1',
            'reason' => 'nullable|string|max:500',
        ]);
        if ($check->fails()) {
            Session::flash('error', 'Données de refus invalides.');
            return Response::redirect('/admin/dashboard');
        }
        $companyId = $check->validated()['target_company_id'];
        $reason = $check->validated()['reason'] ?? 'Demande refusée par la plateforme.';

        $company = Database::selectOne(
            "SELECT * FROM companies WHERE id = ? AND deleted_at IS NULL",
            [$companyId]
        );

        if ($company === null) {
            throw new NotFoundException('Entreprise introuvable.');
        }

        Database::transaction(static function () use ($companyId, $company, $reason): void {
            $changed = Database::execute(
                "UPDATE companies SET status = 'closed', suspension_reason = ? WHERE id = ? AND status = 'pending' AND deleted_at IS NULL",
                [$reason, $companyId]
            );

            if ($changed !== 1) {
                throw new HttpException(409, 'Cette demande a déjà été traitée.');
            }
            Database::execute(
                "UPDATE users SET status = 'disabled' WHERE company_id = ? AND deleted_at IS NULL",
                [$companyId]
            );

            Audit::log('company.rejected', 'companies', $companyId, ['status' => $company['status']], [
                'status' => 'closed',
                'reason' => $reason,
            ]);
        });

        Session::flash('info', sprintf('L\'inscription de l\'entreprise "%s" a été refusée.', $company['name']));
        return Response::redirect('/admin/dashboard');
    }
}
