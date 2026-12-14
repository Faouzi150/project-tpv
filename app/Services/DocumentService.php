<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Config;
use App\Core\Tenant;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\NotFoundException;
use App\Repositories\DocumentRepository;
use Throwable;

/**
 * Stockage sécurisé des documents.
 *
 *  - fichiers hors de public/ : <stockage>/<company_id>/<nom aléatoire>.<ext> (dossier 0750, fichier 0640) ; le nom d'origine
 *    n'est qu'une donnée d'affichage (nettoyée), jamais un chemin ;
 *  - type contrôlé sur le CONTENU (finfo), pas sur le nom ni sur le type annoncé par le navigateur : PDF, JPEG, PNG, WebP ;
 *  - taille maximale (5 Mo par défaut), fichier non vide ;
 *  - empreinte SHA-256 enregistrée, recalculée après la copie (le fichier stocké est bien celui qui a été contrôlé) et
 *    vérifiable à tout moment (verifyIntegrity) ;
 *  - un même fichier (même empreinte) n'est pas rattaché deux fois à la même cible ;
 *  - suppression logique : la ligne disparaît des listes, le fichier est conservé sur le disque.
 *
 * Le téléchargement se fait par un contrôleur qui appelle open() puis envoie le fichier : jamais d'URL directe.
 */
final class DocumentService
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** type MIME détecté => extension du fichier stocké */
    public const ALLOWED = [
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
    ];

    private Tenant $tenant;
    private DocumentRepository $documents;
    private string $baseDir;

    /**
     * @param string|null $baseDir dossier de stockage ; par défaut storage/documents du projet. Il ne doit pas se trouver dans public/.
     */
    public function __construct(?Tenant $tenant = null, ?string $baseDir = null, private readonly int $maxBytes = self::MAX_BYTES)
    {
        $tenant ??= Tenant::current();
        if ($tenant === null) {
            throw new ForbiddenException('Contexte entreprise (Tenant) manquant.');
        }
        $this->tenant    = $tenant;
        $this->documents = new DocumentRepository($tenant);
        $this->baseDir   = rtrim($baseDir ?? Config::path('storage/documents'), '/');

        $public = realpath(Config::path('public'));
        if ($public !== false) {
            $resolved = realpath($this->baseDir) ?: $this->baseDir;
            if ($resolved === $public || str_starts_with($resolved . '/', $public . '/')) {
                throw new BusinessRuleException('DOCUMENT_STORAGE_INVALID', 'Le dossier de stockage des documents ne doit pas se trouver dans public/.');
            }
        }
    }

    public function storageDir(): string
    {
        return $this->baseDir . '/' . $this->tenant->id();
    }

    /**
     * Contrôle puis enregistre un fichier.
     *
     * @param string   $sourcePath  fichier à stocker (pour un envoi HTTP : le fichier temporaire $_FILES[...]['tmp_name'])
     * @param string   $originalName nom donné par l'utilisateur (affichage uniquement)
     * @param string   $targetType  company | bus | driver | policy | inspection | incident | maintenance
     * @param bool     $httpUpload  true pour un envoi HTTP : exige is_uploaded_file() et utilise move_uploaded_file()
     * @return int identifiant du document
     * @throws BusinessRuleException DOCUMENT_TYPE_INVALID, DOCUMENT_FILE_INVALID, DOCUMENT_TOO_LARGE, DOCUMENT_MIME_REJECTED, DOCUMENT_DUPLICATE, DOCUMENT_TARGET_INVALID
     * @throws NotFoundException cible d'une autre entreprise
     */
    public function store(string $sourcePath, string $originalName, string $targetType, ?int $targetId, string $docType, int $uploadedBy, bool $httpUpload = false): int
    {
        if (!array_key_exists($docType, DocumentRepository::DOC_TYPES)) {
            throw new BusinessRuleException('DOCUMENT_TYPE_INVALID', 'Type de document invalide.');
        }
        $this->documents->assertTarget($targetType, $targetId);   // avant tout accès au disque

        if ($httpUpload && !is_uploaded_file($sourcePath)) {
            throw new BusinessRuleException('DOCUMENT_FILE_INVALID', 'Le fichier n\'a pas été reçu par un envoi valide.');
        }
        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new BusinessRuleException('DOCUMENT_FILE_INVALID', 'Fichier introuvable ou illisible.');
        }

        $size = filesize($sourcePath);
        if ($size === false || $size <= 0) {
            throw new BusinessRuleException('DOCUMENT_FILE_INVALID', 'Le fichier est vide.');
        }
        if ($size > $this->maxBytes) {
            throw new BusinessRuleException(
                'DOCUMENT_TOO_LARGE',
                sprintf('Le fichier dépasse la taille maximale de %s Mo.', rtrim(rtrim(number_format($this->maxBytes / 1048576, 1, ',', ''), '0'), ','))
            );
        }

        $mime = $this->detectMime($sourcePath);
        if ($mime === null || !isset(self::ALLOWED[$mime])) {
            throw new BusinessRuleException('DOCUMENT_MIME_REJECTED', 'Format non accepté : envoyez un PDF, une image JPEG, PNG ou WebP.');
        }
        if ($mime === 'application/pdf' && file_get_contents($sourcePath, false, null, 0, 5) !== '%PDF-') {
            throw new BusinessRuleException('DOCUMENT_MIME_REJECTED', 'Le fichier PDF est invalide.');
        }

        $hash = hash_file('sha256', $sourcePath);
        if ($hash === false) {
            throw new BusinessRuleException('DOCUMENT_FILE_INVALID', 'Impossible de lire le fichier.');
        }
        if ($this->documents->findByHash($hash, $targetType, $targetId) !== null) {
            throw new BusinessRuleException('DOCUMENT_DUPLICATE', 'Ce fichier est déjà rattaché à cet élément.');
        }

        $dir = $this->storageDir();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new BusinessRuleException('DOCUMENT_STORAGE_INVALID', 'Le dossier de stockage est inaccessible.');
        }

        $storedName = bin2hex(random_bytes(16)) . '.' . self::ALLOWED[$mime];
        $dest       = $dir . '/' . $storedName;
        $copied     = $httpUpload ? move_uploaded_file($sourcePath, $dest) : copy($sourcePath, $dest);
        if (!$copied) {
            throw new BusinessRuleException('DOCUMENT_STORAGE_INVALID', 'Impossible d\'enregistrer le fichier.');
        }
        @chmod($dest, 0640);

        try {
            if (hash_file('sha256', $dest) !== $hash) {
                throw new BusinessRuleException('DOCUMENT_FILE_INVALID', 'Le fichier a changé pendant l\'enregistrement : réessayez.');
            }
            $id = $this->documents->createRecord($targetType, $targetId, [
                'doc_type'      => $docType,
                'original_name' => $this->cleanName($originalName),
                'stored_name'   => $storedName,
                'mime_type'     => $mime,
                'size_bytes'    => (int) $size,
                'sha256'        => $hash,
            ], $uploadedBy);
        } catch (Throwable $e) {
            @unlink($dest);
            throw $e;
        }

        Audit::log('document.uploaded', 'documents', $id, null, [
            'target_type' => $targetType, 'target_id' => $targetId, 'doc_type' => $docType, 'mime_type' => $mime, 'size_bytes' => $size,
        ]);
        return $id;
    }

    /**
     * Informations pour envoyer le fichier au navigateur.
     *
     * @return array{path: string, mime_type: string, name: string, size: int}
     * @throws NotFoundException document inconnu, d'une autre entreprise, ou fichier absent du disque
     */
    public function open(int $id): array
    {
        $doc  = $this->documents->findOrFail($id);
        $path = $this->pathOf($doc);
        if (!is_file($path)) {
            throw new NotFoundException('Fichier introuvable sur le serveur.');
        }
        return ['path' => $path, 'mime_type' => (string) $doc['mime_type'], 'name' => (string) $doc['original_name'], 'size' => (int) $doc['size_bytes']];
    }

    /** Le fichier stocké a-t-il toujours l'empreinte SHA-256 enregistrée ? */
    public function verifyIntegrity(int $id): bool
    {
        $doc  = $this->documents->findOrFail($id);
        $path = $this->pathOf($doc);
        return is_file($path) && hash_equals((string) $doc['sha256'], (string) hash_file('sha256', $path));
    }

    /** Suppression logique du document (le fichier reste sur le disque). */
    public function delete(int $id): void
    {
        $doc = $this->documents->findOrFail($id);
        $this->documents->delete($id);
        Audit::log('document.deleted', 'documents', $id, ['original_name' => $doc['original_name'], 'target_type' => $doc['target_type']], null);
    }

    // ------------------------------------------------------------------ outils

    /** @param array<string, mixed> $doc */
    private function pathOf(array $doc): string
    {
        $name = (string) $doc['stored_name'];
        if (preg_match('/^[a-f0-9]{32}\.[a-z0-9]{2,5}$/', $name) !== 1) {
            throw new NotFoundException('Fichier introuvable sur le serveur.');
        }
        return $this->storageDir() . '/' . $name;
    }

    private function detectMime(string $path): ?string
    {
        if (!class_exists(\finfo::class)) {
            throw new BusinessRuleException('DOCUMENT_STORAGE_INVALID', 'L\'extension PHP fileinfo est requise pour contrôler les fichiers.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        return is_string($mime) ? $mime : null;
    }

    /** Nom d'affichage : sans chemin ni caractère de contrôle, 255 caractères maximum. */
    private function cleanName(string $name): string
    {
        $parts = preg_split('~[\\\\/]~', $name) ?: [$name];
        $base  = (string) end($parts);
        $base  = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $base));
        $base  = mb_substr($base, 0, 255);
        return $base !== '' ? $base : 'document';
    }
}
