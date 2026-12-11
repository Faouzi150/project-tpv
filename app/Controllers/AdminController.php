<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Repositories\CompanyRepository;
use App\Repositories\PlanRepository;

final class AdminController
{
    public function dashboard(Request $request): Response
    {
        $user = Auth::user();
        $companyRepo = new CompanyRepository();
        $planRepo = new PlanRepository();

        $companiesCount = $companyRepo->count();
        $plansCount = $planRepo->count();
        $companies = $companyRepo->all([], 'created_at DESC', 5);

        return Response::html(View::render('admin/dashboard', [
            'title'          => 'Administration Plateforme - Transport SaaS',
            'user'           => $user,
            'companiesCount' => $companiesCount,
            'plansCount'     => $plansCount,
            'companies'      => $companies,
        ]));
    }
}
