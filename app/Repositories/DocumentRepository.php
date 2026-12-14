<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Exceptions\BusinessRuleException;
use App\Repositories\Concerns\Paginates;

/**
 * Métadonnées des documents (documents) : chaque document a exactement UNE cible (entreprise, bus, chauffeur,
 * police d'assurance, contrôle technique, incident ou maintenance) de l'entreprise courante.
 * Le fichier lui-même est géré par App\Services\DocumentService (stockage hors de public/).
 */
final class DocumentRepository extends TenantRepository
{
    use Paginates;

    /** type de cible => colonne de la clé étrangère (null pour « company ») */
    public const TARGET_COLUMNS = [
        'company'     => null,
        'bus'         => 'bus_id',
        'driver'      => 'driver_id',
        'policy'      => 'policy_id',
        'inspection'  => 'inspection_id',
        'incident'    => 'incident_id',
        'maintenance' => 'maintenance_id',
    ];

    /** code => libellé */
    public const DOC_TYPES = [
        'carte_grise'        => 'Carte grise',
        'assurance'          => 'Attestation d\'assurance',
        'controle_technique' => 'Contrôle technique',
        'permis'             => 'Permis de conduire',
        'facture'            => 'Facture',
        'constat'            => 'Constat d\'accident',
        'contrat'            => 'Contrat',
        'rapport'            => 'Rapport',
        'photo'              => 'Photo',
        'autre'              => 'Autre',
    ];

    protected function table(): string
    {
        return 'documents';
    }

    /**
     * Documents d'une cible ($targetId ignoré pour « company »).
     *
     * @return list<array<string, mixed>>
     */
    public function forTarget(string $targetType, ?int $targetId): array
    {
        $this->assertTargetType($targetType);
        $column = self::TARGET_COLUMNS[$targetType];

        $sql    = 'SELECT * FROM documents WHERE company_id = ? AND deleted_at IS NULL AND target_type = ?';
        $params = [$this->tenant->id(), $targetType];
        if ($column !== null) {
            $sql .= " AND {$column} = ?";
            $params[] = (int) $targetId;
        }
        return Database::select($sql . ' ORDER BY created_at DESC, id DESC', $params);
    }

    /**
     * Liste paginée. $filters : target_type, doc_type, q (nom d'origine), bus_id, driver_id.
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    public function search(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $where  = ['d.company_id = ?', 'd.deleted_at IS NULL'];
        $params = [$this->tenant->id()];

        $target = (string) ($filters['target_type'] ?? '');
        if (array_key_exists($target, self::TARGET_COLUMNS)) {
            $where[]  = 'd.target_type = ?';
            $params[] = $target;
        }
        $docType = (string) ($filters['doc_type'] ?? '');
        if (array_key_exists($docType, self::DOC_TYPES)) {
            $where[]  = 'd.doc_type = ?';
            $params[] = $docType;
        }
        foreach (['bus_id', 'driver_id'] as $key) {
            $v = (int) ($filters[$key] ?? 0);
            if ($v > 0) {
                $where[]  = "d.{$key} = ?";
                $params[] = $v;
            }
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[]  = 'd.original_name LIKE ?';
            $params[] = $this->likeTerm($q);
        }

        return $this->paginate('d.*', 'FROM documents d', implode(' AND ', $where), $params, 'd.created_at DESC, d.id DESC', $page, $perPage);
    }

    /**
     * Document de même empreinte déjà rattaché à la même cible, ou null.
     *
     * @return array<string, mixed>|null
     */
    public function findByHash(string $sha256, string $targetType, ?int $targetId): ?array
    {
        $this->assertTargetType($targetType);
        $column = self::TARGET_COLUMNS[$targetType];

        $sql    = 'SELECT * FROM documents WHERE company_id = ? AND deleted_at IS NULL AND sha256 = ? AND target_type = ?';
        $params = [$this->tenant->id(), $sha256, $targetType];
        if ($column !== null) {
            $sql .= " AND {$column} = ?";
            $params[] = (int) $targetId;
        }
        return Database::selectOne($sql . ' LIMIT 1', $params);
    }

    /**
     * Vérifie que la cible existe dans l'entreprise courante (sinon NotFoundException).
     *
     * @throws \App\Exceptions\NotFoundException
     */
    public function assertTarget(string $targetType, ?int $targetId): void
    {
        $this->assertTargetType($targetType);
        if ($targetType === 'company') {
            return;
        }
        $id = (int) $targetId;
        match ($targetType) {
            'bus'         => (new BusRepository($this->tenant))->findOrFail($id),
            'driver'      => (new DriverRepository($this->tenant))->findOrFail($id),
            'policy'      => (new InsurancePolicyRepository($this->tenant))->findOrFail($id),
            'inspection'  => (new TechnicalInspectionRepository($this->tenant))->findOrFail($id),
            'incident'    => (new IncidentRepository($this->tenant))->findOrFail($id),
            'maintenance' => (new MaintenanceRepository($this->tenant))->findOrFail($id),
        };
    }

    /**
     * Enregistre les métadonnées d'un fichier déjà stocké, en ne renseignant que la clé de la cible.
     *
     * @param array{doc_type: string, original_name: string, stored_name: string, mime_type: string, size_bytes: int, sha256: string} $meta
     * @throws BusinessRuleException DOCUMENT_TARGET_INVALID
     * @throws \App\Exceptions\NotFoundException cible d'une autre entreprise
     */
    public function createRecord(string $targetType, ?int $targetId, array $meta, int $uploadedBy): int
    {
        $this->assertTarget($targetType, $targetId);
        $column = self::TARGET_COLUMNS[$targetType];
        if ($column !== null && (int) $targetId <= 0) {
            throw new BusinessRuleException('DOCUMENT_TARGET_INVALID', 'Cible du document invalide.');
        }

        $row = $meta + ['uploaded_by' => $uploadedBy, 'target_type' => $targetType];
        if ($column !== null) {
            $row[$column] = (int) $targetId;
        }
        return $this->insert($row);
    }

    private function assertTargetType(string $targetType): void
    {
        if (!array_key_exists($targetType, self::TARGET_COLUMNS)) {
            throw new BusinessRuleException('DOCUMENT_TARGET_INVALID', 'Type de cible de document invalide.');
        }
    }
}
