<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

use App\Core\Database;

/** Recherche texte et pagination communes aux repositories d'exploitation. */
trait Paginates
{
    /** Motif LIKE « %terme% » avec échappement de %, _ et \. */
    protected function likeTerm(string $term): string
    {
        return '%' . addcslashes($term, '\\%_') . '%';
    }

    /**
     * @param string            $columns  colonnes du SELECT (ex. « r.*, … »)
     * @param string            $from     « FROM … JOIN … » (sans WHERE)
     * @param string            $where    conditions déjà assemblées (le filtre company_id doit y figurer)
     * @param array<int, mixed> $params
     * @param string            $order    clause ORDER BY sans le mot-clé (valeur fixe écrite par le repository)
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int, pages: int}
     */
    protected function paginate(string $columns, string $from, string $where, array $params, string $order, int $page, int $perPage): array
    {
        $page    = max(1, $page);
        $perPage = min(100, max(1, $perPage));

        $row   = Database::selectOne("SELECT COUNT(*) AS total {$from} WHERE {$where}", $params);
        $total = (int) ($row['total'] ?? 0);

        $items = Database::select(
            sprintf('SELECT %s %s WHERE %s ORDER BY %s LIMIT %d OFFSET %d', $columns, $from, $where, $order, $perPage, ($page - 1) * $perPage),
            $params
        );

        return [
            'items'   => $items,
            'total'   => $total,
            'page'    => $page,
            'perPage' => $perPage,
            'pages'   => max(1, (int) ceil($total / $perPage)),
        ];
    }
}
