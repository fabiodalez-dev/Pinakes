<?php
declare(strict_types=1);

/**
 * BookRepository::delete() on a title that is already archived.
 *
 * The soft delete rewrote deleted_at on every call: an archived title deleted
 * again (a direct repository caller, a race between two operators) got a new
 * archive date, which moves it inside the change feeds' tombstone window and
 * changes "archived on" in the history. Now only a live row is touched.
 *
 * Callers lock the row and check it is live before delete(), and treat a
 * false return as a failure (StaffBooksController throws): a no-op on an
 * archived row must still return true.
 *
 * Run: php tests/book-repository-delete-archived.unit.php
 */

use App\Models\BookRepository;

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_BRDEL_' . $t->run;
$like = $db->real_escape_string($prefix) . '%';
$t->onCleanup(static function () use ($db, $like): void {
    $db->query("DELETE FROM libri WHERE titolo LIKE '{$like}'");
});

$mk = static function (string $label, ?string $deletedAt) use ($db, $prefix): int {
    $title = $db->real_escape_string("{$prefix} {$label}");
    $deleted = $deletedAt === null ? 'NULL' : "'{$deletedAt}'";
    $db->query("INSERT INTO libri SET titolo = '{$title}', copie_totali = 1, copie_disponibili = 1, collocazione = 'A-1-01', deleted_at = {$deleted}");
    return (int) $db->insert_id;
};
$row = static fn (int $id): array => $db->query("SELECT deleted_at, collocazione FROM libri WHERE id = {$id}")->fetch_assoc() ?? [];
$repo = new BookRepository($db);

$t->section('1. an archived title deleted again');
$archived = $mk('archived', '2020-01-01 00:00:00');
$result = $repo->delete($archived);
$r = $row($archived);
$t->check($result === true, 'delete() still answers true (callers treat false as a failure)');
$t->check(($r['deleted_at'] ?? '') === '2020-01-01 00:00:00', 'its archive date does not move', (string) ($r['deleted_at'] ?? 'NULL'));
$t->check(($r['collocazione'] ?? null) === 'A-1-01', 'and the archived row is not rewritten at all', var_export($r['collocazione'] ?? null, true));

$t->section('2. a live title');
$live = $mk('live', null);
$result = $repo->delete($live);
$r = $row($live);
$t->check($result === true && ($r['deleted_at'] ?? null) !== null, 'is archived', json_encode($r));
$t->check(array_key_exists('collocazione', $r) && $r['collocazione'] === null, 'and its shelf position is freed', var_export($r['collocazione'] ?? null, true));

$t->finish();
