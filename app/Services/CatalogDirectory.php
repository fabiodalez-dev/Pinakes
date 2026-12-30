<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\AuthorName;
use App\Support\BookVisibility;
use App\Support\SchemaInfo;
use mysqli;

final class CatalogDirectory
{
    public const SIZE = 36;

    public static function labels(): array
    {
        return ['authors' => __('Autori'), 'publishers' => __('Editori'), 'series' => __('Collane')];
    }

    /** Count distinct visible titles before joining images. Never expose private contact fields. */
    public static function page(mysqli $db, string $kind, string $query, string $initial, int $page): array
    {
        $visible = BookVisibility::catalogue($db, 'l');
        $params = [];
        $where = [$visible];
        $photo = "'' AS photo";
        $extra = '';
        $roles = "''";
        if ($kind === 'authors') {
            $name = AuthorName::displaySql('a');
            $from = 'libri_autori la JOIN autori a ON a.id = la.autore_id JOIN libri l ON l.id = la.libro_id AND l.deleted_at IS NULL';
            $id = 'a.id';
            $roles = 'GROUP_CONCAT(DISTINCT la.ruolo ORDER BY la.ruolo)';
            $search = AuthorName::searchSql($query);
            $where = array_merge($where, $search['conditions']);
            $params = $search['params'];
            $extra = 'JOIN autori art ON art.id = items.id';
            $photo = 'art.foto AS photo';
        } elseif ($kind === 'publishers') {
            $name = 'a.nome';
            $id = 'a.id';
            $from = 'editori a JOIN libri l ON l.editore_id = a.id AND l.deleted_at IS NULL';
            if (SchemaInfo::hasLibriEditori($db)) {
                $from = '(SELECT id AS libro_id, editore_id FROM libri WHERE deleted_at IS NULL AND editore_id IS NOT NULL
                    UNION ALL SELECT libro_id, editore_id FROM libri_editori) j
                    JOIN editori a ON a.id = j.editore_id JOIN libri l ON l.id = j.libro_id AND l.deleted_at IS NULL';
            }
            if (SchemaInfo::hasTable($db, 'publisher_profiles')) {
                $extra = 'LEFT JOIN publisher_profiles art ON art.editore_id = items.id';
                $photo = 'art.logo_png AS photo';
            }
        } elseif ($kind === 'series') {
            $name = 'a.nome';
            $id = '0';
            $members = "SELECT id AS libro_id, collana AS nome FROM libri WHERE deleted_at IS NULL AND collana <> ''";
            if (SchemaInfo::hasTable($db, 'libri_collane') && SchemaInfo::hasTable($db, 'collane')) {
                $members .= ' UNION ALL SELECT lc.libro_id, c.nome FROM libri_collane lc JOIN collane c ON c.id = lc.collana_id';
            }
            $from = "($members) a JOIN libri l ON l.id = a.libro_id AND l.deleted_at IS NULL";
        } else {
            return [];
        }
        if ($kind !== 'authors' && $query !== '') {
            $where[] = "a.nome LIKE ? ESCAPE '='";
            $params[] = '%' . strtr($query, ['=' => '==', '%' => '=%', '_' => '=_']) . '%';
        }
        $sortName = $kind === 'authors' ? "SUBSTRING_INDEX(" . AuthorName::preferredSql('a') . ", ' ', -1)" : $name;
        if ($initial !== '') {
            $where[] = "LEFT($sortName, 1) = ?";
            $params[] = $initial;
        }
        $filter = implode(' AND ', $where);
        $group = $kind === 'series' ? 'a.nome' : 'a.id, a.nome' . ($kind === 'authors' ? ', a.pseudonimo' : '');
        $offset = max(0, $page - 1) * self::SIZE;
        $limit = self::SIZE + 1;
        $stmt = $db->prepare("SELECT items.*, $photo FROM (
            SELECT $id AS id, $name AS label, $sortName AS sort_name, $roles AS credits, COUNT(DISTINCT l.id) AS titles
            FROM $from WHERE $filter GROUP BY $group ORDER BY sort_name, label, id LIMIT $limit OFFSET $offset
        ) items $extra ORDER BY items.sort_name, items.label, items.id");
        $stmt->execute($params);
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
}
