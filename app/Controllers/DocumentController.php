<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\ParcHelpers;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Exceptions\BusinessRuleException;
use App\Repositories\BusRepository;
use App\Repositories\DocumentRepository;
use App\Repositories\DriverRepository;
use App\Services\DocumentService;

/**
 * Documents : envoi sécurisé, liste, consultation des informations, téléchargement protégé, vérification d'intégrité,
 * suppression logique.
 *
 * Les fichiers sont stockés hors de public/ (voir DocumentService) et ne sont JAMAIS servis par une URL directe :
 * le téléchargement passe par ce contrôleur, derrière l'authentification, le contexte entreprise et la permission
 * documents.view. Il force le téléchargement (attachment), interdit au navigateur de deviner le type (nosniff) et
 * applique une politique CSP qui neutralise tout contenu actif. Seules les images peuvent être affichées dans la page
 * (« voir ») ; un PDF est toujours téléchargé.
 */
final class DocumentController
{
    use ParcHelpers;

    private const UPLOAD_ERRORS = [
        UPLOAD_ERR_INI_SIZE   => 'Le fichier dépasse la taille autorisée par le serveur.',
        UPLOAD_ERR_FORM_SIZE  => 'Le fichier dépasse la taille autorisée.',
        UPLOAD_ERR_PARTIAL    => 'Le fichier n\'a été reçu que partiellement : réessayez.',
        UPLOAD_ERR_NO_FILE    => 'Choisissez un fichier à envoyer.',
        UPLOAD_ERR_NO_TMP_DIR => 'Le serveur ne dispose pas de dossier temporaire : contactez le support.',
        UPLOAD_ERR_CANT_WRITE => 'Le serveur n\'a pas pu écrire le fichier : contactez le support.',
        UPLOAD_ERR_EXTENSION  => 'L\'envoi a été bloqué par le serveur.',
    ];

    public const TARGET_LABELS = [
        'company' => 'Entreprise', 'bus' => 'Bus', 'driver' => 'Chauffeur', 'policy' => 'Assurance',
        'inspection' => 'Contrôle technique', 'maintenance' => 'Maintenance', 'incident' => 'Incident',
    ];

    public function index(Request $request): Response
    {
        $filters = [
            'target_type' => $this->text($request->query('target_type')),
            'doc_type'    => $this->text($request->query('doc_type')),
            'q'           => $this->text($request->query('q')),
        ];
        $page   = max(1, (int) $this->text($request->query('page', '1')));
        $result = (new DocumentRepository())->search($filters, $page, 20);
        $labels = $this->targetLabels();
        foreach ($result['items'] as $i => $d) {
            $result['items'][$i]['target_label'] = $this->targetLabel($d, $labels);
        }

        return Response::html(View::render('documents/index', [
            'title'        => 'Documents',
            'user'         => Auth::user(),
            'result'       => $result,
            'filters'      => $filters,
            'targetLabels' => self::TARGET_LABELS,
            'docTypes'     => DocumentRepository::DOC_TYPES,
            'can'          => $this->can(),
        ]));
    }

    public function show(Request $request, int $id): Response
    {
        $repo = new DocumentRepository();
        $doc  = $repo->findOrFail($id);
        $doc['target_label'] = $this->targetLabel($doc, $this->targetLabels());
        $uploader = Database::selectOne('SELECT first_name, last_name FROM users WHERE id = ? AND company_id = ?', [$doc['uploaded_by'], Auth::companyId()]);
        $doc['uploader'] = $uploader !== null ? trim($uploader['first_name'] . ' ' . $uploader['last_name']) : '';
        $doc['created_local'] = $this->toLocal($doc['created_at']);

        return Response::html(View::render('documents/show', [
            'title'    => 'Document',
            'user'     => Auth::user(),
            'doc'      => $doc,
            'docTypes' => DocumentRepository::DOC_TYPES,
            'isImage'  => str_starts_with((string) $doc['mime_type'], 'image/'),
            'can'      => $this->can(),
        ]));
    }

    public function create(Request $request): Response
    {
        $type = $this->text($request->query('target_type'));
        $tid  = $this->text($request->query('target_id'));
        $old  = ['target_type' => array_key_exists($type, DocumentRepository::TARGET_COLUMNS) ? $type : 'bus', 'doc_type' => 'autre'];
        if (in_array($old['target_type'], ['bus', 'driver'], true)) {
            $old[$old['target_type'] . '_id'] = $tid;
        } elseif ($old['target_type'] !== 'company') {
            $old['other_id'] = $tid;
        }
        return $this->form($old, [], null);
    }

    /** Reçoit le fichier ($_FILES['file']), le contrôle (contenu, taille, empreinte) et l'enregistre hors de public/. */
    public function store(Request $request): Response
    {
        $check = Validator::make($request->all(), [
            'target_type' => 'required|in:' . implode(',', array_keys(DocumentRepository::TARGET_COLUMNS)),
            'doc_type'    => 'required|in:' . implode(',', array_keys(DocumentRepository::DOC_TYPES)),
            'bus_id'      => 'nullable|int|min:1',
            'driver_id'   => 'nullable|int|min:1',
            'other_id'    => 'nullable|int|min:1',
        ], ['target_type' => 'La cible', 'doc_type' => 'Le type de document', 'bus_id' => 'Le bus', 'driver_id' => 'Le chauffeur', 'other_id' => 'Le numéro']);
        $old    = $this->oldFromRequest($request, ['target_type', 'doc_type', 'bus_id', 'driver_id', 'other_id']);
        $errors = $check->errors();
        $v      = $check->validated();

        $targetType = (string) ($v['target_type'] ?? '');
        $targetId   = match ($targetType) {
            'bus'    => $v['bus_id'] ?? null,
            'driver' => $v['driver_id'] ?? null,
            'company', '' => null,
            default  => $v['other_id'] ?? null,
        };
        if ($errors === [] && $targetType !== 'company' && $targetId === null) {
            $errors[$targetType === 'bus' ? 'bus_id' : ($targetType === 'driver' ? 'driver_id' : 'other_id')] = 'Choisissez l\'élément auquel rattacher le document.';
        }

        $file = $_FILES['file'] ?? null;
        $path = '';
        $name = '';
        if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) {
            $errors['file'] = 'Choisissez un fichier à envoyer.';
        } elseif ((int) $file['error'] !== UPLOAD_ERR_OK) {
            $errors['file'] = self::UPLOAD_ERRORS[(int) $file['error']] ?? 'L\'envoi du fichier a échoué.';
        } else {
            $path = (string) ($file['tmp_name'] ?? '');
            $name = (string) ($file['name'] ?? '');
        }
        if ($errors !== []) {
            return $this->form($old, $errors, null, 422);
        }

        try {
            $id = (new DocumentService())->store($path, $name, $targetType, $targetId !== null ? (int) $targetId : null, (string) $v['doc_type'], (int) Auth::id(), PHP_SAPI !== 'cli');
        } catch (BusinessRuleException $e) {
            return $this->form($old, ['file' => $e->getMessage()], null, 422);
        }

        Session::flash('success', 'Le document a été enregistré.');
        return Response::redirect(sprintf('/documents/%d', $id));
    }

    /** Téléchargement protégé (toujours en pièce jointe). */
    public function download(Request $request, int $id): Response
    {
        $plan = $this->prepareDownload($id, false);
        Audit::log('document.downloaded', 'documents', $id, null, null);
        return $this->stream($request, $plan['path'], $plan['headers']);
    }

    /** Affichage dans le navigateur : images seulement ; un PDF est téléchargé. */
    public function view(Request $request, int $id): Response
    {
        $doc = (new DocumentRepository())->findOrFail($id);
        if (!str_starts_with((string) $doc['mime_type'], 'image/')) {
            return Response::redirect(sprintf('/documents/%d/telecharger', $id));
        }

        $plan = $this->prepareDownload($id, true);
        Audit::log('document.viewed', 'documents', $id, null, null);
        return $this->stream($request, $plan['path'], $plan['headers']);
    }

    /**
     * Chemin du fichier et en-têtes HTTP de l'envoi (séparé de la diffusion pour pouvoir être contrôlé par les tests).
     *
     * @return array{path: string, headers: list<string>}
     * @throws \App\Exceptions\NotFoundException document inconnu, d'une autre entreprise, ou fichier absent
     */
    public function prepareDownload(int $id, bool $inline): array
    {
        $info  = (new DocumentService())->open($id);
        $ascii = str_replace(['"', '\\'], '_', (string) preg_replace('/[^\x20-\x7E]/', '_', $info['name']));

        return [
            'path'    => $info['path'],
            'headers' => [
                'Content-Type: ' . $info['mime_type'],
                'Content-Length: ' . $info['size'],
                'Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($info['name']),
                'X-Content-Type-Options: nosniff',
                "Content-Security-Policy: default-src 'none'; sandbox",
                'Cache-Control: private, no-store',
                'Referrer-Policy: no-referrer',
            ],
        ];
    }

    /** Vérifie que le fichier stocké a toujours l'empreinte SHA-256 enregistrée. */
    public function verify(Request $request, int $id): Response
    {
        $ok = (new DocumentService())->verifyIntegrity($id);
        if ($ok) {
            Session::flash('success', 'Le fichier est intact : son empreinte SHA-256 correspond à celle enregistrée.');
        } else {
            Session::flash('error', 'ATTENTION : le fichier est absent ou a été modifié depuis son envoi (empreinte SHA-256 différente).');
        }
        Audit::log('document.verified', 'documents', $id, null, ['intact' => $ok]);
        return Response::redirect(sprintf('/documents/%d', $id));
    }

    public function destroy(Request $request, int $id): Response
    {
        (new DocumentRepository())->findOrFail($id);
        if ($this->scalar($request->input('confirm')) !== '1') {
            return $this->flashError('Cochez la case de confirmation pour supprimer ce document.', sprintf('/documents/%d', $id));
        }

        (new DocumentService())->delete($id);
        Session::flash('success', 'Le document a été supprimé (le fichier est conservé sur le serveur).');
        return Response::redirect('/documents');
    }

    // ------------------------------------------------------------------ outils

    /**
     * Diffuse le fichier puis termine la requête. En ligne de commande (tests), rien n'est diffusé : réponse 200 vide.
     *
     * @param list<string> $headers
     */
    private function stream(Request $request, string $path, array $headers): Response
    {
        if (PHP_SAPI === 'cli') {
            return Response::html('', 200);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $response = new Response();
        foreach ($headers as $header) {
            [$name, $value] = explode(': ', $header, 2);
            $response->header($name, $value);
        }
        \App\Core\SecurityHeaders::apply($response, $request)->send();
        readfile($path);
        exit;
    }

    /** @return array<string, bool> */
    private function can(): array
    {
        return ['create' => Auth::can('documents.create'), 'delete' => Auth::can('documents.delete')];
    }

    /** @return array{bus: array<int, string>, driver: array<int, string>} */
    private function targetLabels(): array
    {
        $buses = [];
        foreach ((new BusRepository())->all() as $b) {
            $buses[(int) $b['id']] = (string) $b['plate_number'];
        }
        $drivers = [];
        foreach ((new DriverRepository())->all() as $d) {
            $drivers[(int) $d['id']] = trim($d['last_name'] . ' ' . $d['first_name']);
        }
        return ['bus' => $buses, 'driver' => $drivers];
    }

    /**
     * @param array<string, mixed>                                  $doc
     * @param array{bus: array<int, string>, driver: array<int, string>} $labels
     */
    private function targetLabel(array $doc, array $labels): string
    {
        return match ($doc['target_type']) {
            'company'     => 'Entreprise',
            'bus'         => 'Bus ' . ($labels['bus'][(int) $doc['bus_id']] ?? '#' . $doc['bus_id']),
            'driver'      => 'Chauffeur ' . ($labels['driver'][(int) $doc['driver_id']] ?? '#' . $doc['driver_id']),
            'policy'      => 'Assurance n°' . $doc['policy_id'],
            'inspection'  => 'Contrôle technique n°' . $doc['inspection_id'],
            'maintenance' => 'Maintenance n°' . $doc['maintenance_id'],
            'incident'    => 'Incident n°' . $doc['incident_id'],
            default       => (string) $doc['target_type'],
        };
    }

    /**
     * @param array<string, string> $old
     * @param array<string, string> $errors
     */
    private function form(array $old, array $errors, ?int $id, int $status = 200): Response
    {
        return Response::html(View::render('documents/form', [
            'title'        => 'Envoyer un document',
            'user'         => Auth::user(),
            'old'          => $old,
            'errors'       => $errors,
            'buses'        => $this->busOptions(),
            'drivers'      => $this->driverOptions(),
            'targetLabels' => self::TARGET_LABELS,
            'docTypes'     => DocumentRepository::DOC_TYPES,
            'maxMb'        => rtrim(rtrim(number_format(DocumentService::MAX_BYTES / 1048576, 1, ',', ''), '0'), ','),
            'can'          => $this->can(),
        ]), $status);
    }
}
