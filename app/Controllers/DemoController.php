<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Exceptions\NotFoundException;

/** Page de démonstration du lot 2A. Réservée au mode debug, supprimée au lot 2B. */
final class DemoController
{
    public function __construct()
    {
        if (!Config::isDebug()) {
            throw new NotFoundException();
        }
    }

    public function index(Request $request): Response
    {
        Session::set('demo_visits', (int) Session::get('demo_visits', 0) + 1);
        return $this->page([], []);
    }

    public function submit(Request $request): Response
    {
        $input = ['name' => $request->input('name'), 'email' => $request->input('email')];
        $check = Validator::make($input, [
            'name'  => 'required|string|min:3|max:60',
            'email' => 'required|email',
        ], ['name' => 'Le nom', 'email' => "L'email"]);

        if ($check->fails()) {
            return $this->page($check->errors(), array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $input), 422);
        }
        Session::flash('success', 'Formulaire valide, merci ' . $check->validated()['name'] . '.');
        return Response::redirect('/demo');
    }

    private function page(array $errors, array $old, int $status = 200): Response
    {
        return Response::html(View::render('demo/index', [
            'title'  => 'Démonstration 2A',
            'visits' => (int) Session::get('demo_visits', 0),
            'sample' => 'Texte avec <b>HTML</b>, <script>alert(1)</script> & "guillemets"',
            'errors' => $errors,
            'old'    => $old,
        ]), $status);
    }
}
