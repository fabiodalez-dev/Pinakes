<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\BookVisibility;
use App\Support\SchemaInfo;
use mysqli;

/** Ordered references only. Re-evaluate visibility on every read, including staff previews. */
final class CuratedPaths
{
    public function __construct(private mysqli $db)
    {
    }

    public function listing(bool $staff = false): array
    {
        if (!SchemaInfo::hasTable($this->db, 'curated_paths')) {
            return [];
        }
        $where = $staff ? '' : ' WHERE published = 1';
        return $this->db->query("SELECT id, title, introduction, published FROM curated_paths$where ORDER BY title, id")->fetch_all(MYSQLI_ASSOC);
    }

    public function read(int $id, bool $staff = false): ?array
    {
        if (!SchemaInfo::hasTable($this->db, 'curated_paths')) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT * FROM curated_paths WHERE id = ?' . ($staff ? '' : ' AND published = 1'));
        $stmt->execute([$id]);
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) {
            return null;
        }
        $keys = json_decode($row['entries'], true, 4, JSON_THROW_ON_ERROR);
        $records = $this->records($keys);
        $row['entries'] = [];
        foreach ($keys as $key) {
            if ($staff || isset($records[$key])) {
                $row['entries'][$key] = $records[$key] ?? null;
            }
        }
        return $row;
    }

    private function records(array $keys): array
    {
        $records = [];
        $visible = BookVisibility::catalogue($this->db, 'l');
        foreach (['book', 'article'] as $kind) {
            $ids = [];
            foreach ($keys as $key) {
                if (str_starts_with($key, $kind . ':')) {
                    $ids[] = (int) explode(':', $key)[1];
                }
            }
            if (!$ids || ($kind === 'article' && !(new UnifiedCatalogService($this->db))->enabled())) {
                continue;
            }
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $sql = $kind === 'book'
                ? "SELECT l.id, l.titolo, l.sottotitolo, l.copertina_url, l.tipo_media, l.anno_pubblicazione, l.stato,
                       l.isbn13, l.isbn10, l.copie_disponibili, l.catalog_author_display autore, e.nome editore
                   FROM libri l LEFT JOIN editori e ON e.id=l.editore_id
                   WHERE l.deleted_at IS NULL AND $visible AND l.id IN ($marks)"
                : "SELECT c.*, c.autori autore, t.titolo testata_titolo, COALESCE(NULLIF(c.copertina_url,''),NULLIF(f.copertina_url,''),t.logo_url) copertina_url
                   FROM emeroteca_contributi c LEFT JOIN emeroteca_testate t ON t.id=c.testata_id
                   LEFT JOIN emeroteca_fascicoli f ON f.id=c.fascicolo_id WHERE c.pubblico=1 AND c.id IN ($marks)";
            $stmt = $this->db->prepare($sql);
            $stmt->execute($ids);
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            if ($kind === 'article') {
                $rows = (new ArticleAuthorService($this->db))->hydrate($rows);
            }
            foreach ($rows as $item) {
                $records[$kind . ':' . $item['id']] = ['_record_kind' => $kind] + $item;
            }
        }
        return $records;
    }

    public function search(string $query): array
    {
        if (trim($query) === '' || mb_strlen($query) > 160) {
            return [];
        }
        $pattern = '%' . strtr(trim($query), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $visible = BookVisibility::catalogue($this->db, 'l');
        $stmt = $this->db->prepare("SELECT CONCAT('book:',l.id) AS ref, l.titolo, l.catalog_author_display AS autore, l.anno_pubblicazione AS anno
            FROM libri l WHERE l.deleted_at IS NULL AND $visible AND (l.titolo LIKE ? ESCAPE '!' OR l.isbn13 = ? OR l.isbn10 = ?)
            ORDER BY l.titolo, l.id LIMIT 20");
        $stmt->execute([$pattern, $query, $query]);
        $found = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        if ((new UnifiedCatalogService($this->db))->enabled()) {
            $stmt = $this->db->prepare("SELECT CONCAT('article:',id) AS ref, titolo, autori AS autore FROM emeroteca_contributi
                WHERE pubblico=1 AND titolo LIKE ? ESCAPE '!' ORDER BY titolo, id LIMIT 20");
            $stmt->execute([$pattern]);
            $found = array_merge($found, $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        }
        return $found;
    }

    public function save(array $input): ?int
    {
        $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        $revision = filter_var($input['revision'] ?? 0, FILTER_VALIDATE_INT);
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        $intro = is_string($input['introduction'] ?? null) ? trim(str_replace("\r\n", "\n", $input['introduction'])) : '';
        $keys = $input['entries'] ?? [];
        $publish = ($input['action'] ?? '') === 'publish' ? 1 : 0;
        if ($id === false || $id < 0 || $revision === false || $title === '' || mb_strlen($title) > 160 || mb_strlen($intro) > 2000
            || !is_array($keys) || count($keys) > 100 || ($publish && !$keys)) {
            return null;
        }
        foreach ($keys as $key) {
            if (!is_string($key) || !preg_match('/^(book|article):[1-9][0-9]{0,9}$/D', $key)) {
                return null;
            }
        }
        $keys = array_values(array_unique($keys));
        $available = $this->records($keys);
        // Keep unavailable items in an existing draft, but never publish a hidden record.
        if (count($keys) !== count($available)) {
            $old = $id ? $this->read($id, true) : null;
            if ($publish || array_diff($keys, array_keys($available), array_keys($old['entries'] ?? []))) {
                return null;
            }
        }
        $values = [$title, $intro, json_encode($keys, JSON_THROW_ON_ERROR), $publish];
        if ($id === 0) {
            $stmt = $this->db->prepare('INSERT INTO curated_paths(title,introduction,entries,published) VALUES(?,?,?,?)');
            $stmt->execute($values);
            return (int) $this->db->insert_id;
        }
        $stmt = $this->db->prepare('UPDATE curated_paths SET title=?,introduction=?,entries=?,published=?,revision=revision+1 WHERE id=? AND revision=?');
        $stmt->execute([...$values, $id, $revision]);
        return $stmt->affected_rows === 1 ? $id : null;
    }
}
