<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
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

    public function showRegister(Request $request): Response
    {
        return Response::html(View::render('auth/register', [
            'title'  => 'Inscription Entreprise - Transport SaaS',
            'errors' => [],
            'old'    => [],
        ]));
    }

    public function register(Request $request): Response
    {
        $input = [
            'company_name'    => $request->input('company_name'),
            'registration_no' => $request->input('registration_no'),
            'company_email'   => $request->input('company_email'),
            'phone'           => $request->input('phone'),
            'city'            => $request->input('city'),
            'first_name'      => $request->input('first_name'),
            'last_name'       => $request->input('last_name'),
            'email'           => $request->input('email'),
            'password'        => $request->input('password'),
            'password_confirm'=> $request->input('password_confirm'),
        ];

        $check = Validator::make($input, [
            'company_name'     => 'required|string|min:2|max:150',
            'registration_no'  => 'nullable|string|max:60',
            'company_email'    => 'required|email|max:190',
            'phone'            => 'nullable|string|max:30',
            'city'             => 'required|string|max:100',
            'first_name'       => 'required|string|min:2|max:80',
            'last_name'        => 'required|string|min:2|max:80',
            'email'            => 'required|email|max:190',
            'password'         => 'required|password',
            'password_confirm' => 'required',
        ], [
            'company_name'     => 'Le nom de l\'entreprise',
            'registration_no'  => 'Le registre du commerce (RC)',
            'company_email'    => 'L\'email de l\'entreprise',
            'city'             => 'La ville',
            'first_name'       => 'Le prénom',
            'last_name'        => 'Le nom',
            'email'            => 'Votre adresse email',
            'password'         => 'Le mot de passe',
            'password_confirm' => 'La confirmation du mot de passe',
        ]);

        $errors = $check->errors();

        // Vérification de confirmation du mot de passe
        if ($input['password'] !== $input['password_confirm']) {
            $errors['password_confirm'] = 'La confirmation ne correspond pas au mot de passe.';
        }

        // Unicité globale de l'email utilisateur
        $cleanEmail = strtolower(trim((string) $input['email']));
        if ($cleanEmail !== '') {
            $existingUser = Database::selectOne('SELECT id FROM users WHERE email = ?', [$cleanEmail]);
            if ($existingUser !== null) {
                $errors['email'] = 'Cette adresse email est déjà utilisée.';
            }
        }

        // Unicité du registre de commerce si renseigné
        $cleanRc = trim((string) ($input['registration_no'] ?? ''));
        if ($cleanRc !== '') {
            $existingCompany = Database::selectOne(
                'SELECT id FROM companies WHERE registration_no = ? AND deleted_at IS NULL',
                [$cleanRc]
            );
            if ($existingCompany !== null) {
                $errors['registration_no'] = 'Ce numéro de registre de commerce est déjà enregistré.';
            }
        }

        if ($errors !== []) {
            $old = array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $input);
            unset($old['password'], $old['password_confirm']);
            return Response::html(View::render('auth/register', [
                'title'  => 'Inscription Entreprise - Transport SaaS',
                'errors' => $errors,
                'old'    => $old,
            ]), 422);
        }

        $val = $check->validated();

        Database::transaction(static function () use ($val, $cleanEmail, $cleanRc, $input): void {
            // 1. Création de l'entreprise en statut pending
            $companyId = Database::insert(
                'INSERT INTO companies (name, registration_no, email, phone, city, country, timezone, currency, locale, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    trim((string) $val['company_name']),
                    $cleanRc !== '' ? $cleanRc : null,
                    strtolower(trim((string) $val['company_email'])),
                    trim((string) ($input['phone'] ?? '')) !== '' ? trim((string) $input['phone']) : null,
                    trim((string) $val['city']),
                    'DZ',
                    'Africa/Algiers',
                    'DZD',
                    'fr',
                    'pending',
                ]
            );

            // 2. Création de l'administrateur de l'entreprise (en statut pending)
            $passwordHash = password_hash((string) $val['password'], PASSWORD_DEFAULT);
            $userId = Database::insert(
                'INSERT INTO users (company_id, user_type, email, password_hash, first_name, last_name, phone, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $companyId,
                    'company',
                    $cleanEmail,
                    $passwordHash,
                    trim((string) $val['first_name']),
                    trim((string) $val['last_name']),
                    trim((string) ($input['phone'] ?? '')) !== '' ? trim((string) $input['phone']) : null,
                    'pending',
                ]
            );

            // 3. Attribution du rôle company_admin
            $adminRole = Database::selectOne("SELECT id FROM roles WHERE code = 'company_admin' AND scope = 'company'");
            if ($adminRole !== null) {
                Database::execute(
                    'INSERT INTO user_roles (user_id, role_id, scope) VALUES (?, ?, ?)',
                    [$userId, (int) $adminRole['id'], 'company']
                );
            }
        });

        Session::flash('success', 'Votre inscription a été enregistrée avec succès ! Votre compte sera activé après validation par le Super Administrateur.');
        return Response::redirect('/login');
    }

    public function logout(Request $request): Response
    {
        Auth::logout();
        Session::flash('info', 'Vous avez été déconnecté avec succès.');
        return Response::redirect('/login');
    }
}
