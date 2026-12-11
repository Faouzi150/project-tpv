<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;

final class AuthController
{
    public function showLogin(Request $request): Response
    {
        return Response::html(View::render('auth/login', [
            'title'  => 'Connexion - Transport SaaS',
            'errors' => [],
            'old'    => [],
        ]));
    }

    public function login(Request $request): Response
    {
        $input = [
            'email'    => $request->input('email'),
            'password' => $request->input('password'),
        ];

        $check = Validator::make($input, [
            'email'    => 'required|email',
            'password' => 'required|string',
        ], [
            'email'    => 'L\'adresse email',
            'password' => 'Le mot de passe',
        ]);

        if ($check->fails()) {
            return Response::html(View::render('auth/login', [
                'title'  => 'Connexion - Transport SaaS',
                'errors' => $check->errors(),
                'old'    => ['email' => (string) ($input['email'] ?? '')],
            ]), 422);
        }

        $result = Auth::attempt((string) $input['email'], (string) $input['password']);

        if (!$result['success']) {
            return Response::html(View::render('auth/login', [
                'title'  => 'Connexion - Transport SaaS',
                'errors' => ['login' => $result['error'] ?? 'Identifiants incorrects.'],
                'old'    => ['email' => (string) $input['email']],
            ]), 422);
        }

        Session::flash('success', 'Bienvenue, ' . Auth::user()?->firstName() . ' !');

        if (Auth::user()?->isPlatform()) {
            return Response::redirect('/admin/dashboard');
        }

        return Response::redirect('/dashboard');
    }

    public function logout(Request $request): Response
    {
        Auth::logout();
        Session::flash('info', 'Vous avez été déconnecté avec succès.');
        return Response::redirect('/login');
    }
}
