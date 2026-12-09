<?php
declare(strict_types=1);

/**
 * D3-A3, D3-A4, D3-B3 — merging and deleting authors and publishers.
 *
 * A3. A merge whose primary id no longer exists (deleted in another tab, or a
 *     hand-made request) destroyed the duplicate's links and still reported
 *     success: `UPDATE IGNORE libri_autori` / `INSERT IGNORE libri_editori`
 *     downgrade the FK error of the missing primary to a warning, then the
 *     duplicate's rows are deleted. MergeHelper also counted `0` as an id and
 *     passed a non-string `new_name` to trim() outside its try (a 500).
 * A4. AutoriApiController::bulkDelete deleted authors still credited on live
 *     books; the single delete and the publishers' bulk delete refuse.
 * B3. Deleting or merging an author left its uploaded photo on disk forever;
 *     a merge also threw away the only photo when the primary had none.
 *
 * Against the real repositories, controllers and database:
 *   A3.1 authors: a missing primary fails the merge and keeps every link;
 *   A3.2 publishers: same, for the co-publisher links of libri_editori;
 *   A3.3 MergeHelper: non-positive ids do not count, a bad new_name is not a 500;
 *   A3.4 a regular merge still re-points the books (regression);
 *   A4   bulk delete refuses authors of live books, deletes the others;
 *   B3   photo files: removed on delete / bulk delete / merge only when no
 *        author row still uses them; inherited by a primary without a photo.
 *
 * Run: php tests/flows-d3-author-publisher-merge-delete.unit.php
 */

use App\Controllers\AutoriApiController;
use App\Models\AuthorRepository;
use App\Models\PublisherRepository;
use App\Support\MergeHelper;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_D3MRG_' . $t->run;
$like = $db->real_escape_string($prefix) . '%';
$photoDir = $t->root . '/public/uploads/autori';
// Not there on a clean checkout: created for the run, removed if still empty.
$t->ensureDir($photoDir);
/** @var list<string> $files */
$files = [];
$t->onCleanup(static function () use ($db, $like, &$files): void {
    $db->query("DELETE la FROM libri_autori la JOIN libri l ON l.id = la.libro_id WHERE l.titolo LIKE '{$like}'");
    $db->query("DELETE le FROM libri_editori le JOIN libri l ON l.id = le.libro_id WHERE l.titolo LIKE '{$like}'");
    $db->query("DELETE FROM libri WHERE titolo LIKE '{$like}'");
    $db->query("DELETE FROM autori WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM editori WHERE nome LIKE '{$like}'");
    foreach ($files as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
});
$_SESSION = ['user' => ['id' => 1, 'tipo_utente' => 'admin', 'stato' => 'attivo']];

$seq = 0;
$mkAuthor = static function (string $label, ?string $foto = null) use ($db, $prefix, &$seq): int {
    $name = "{$prefix} {$label} " . (++$seq);
    $stmt = $db->prepare('INSERT INTO autori (nome, foto) VALUES (?, ?)');
    $stmt->bind_param('ss', $name, $foto);
    $stmt->execute();
    $stmt->close();
    return (int) $db->insert_id;
};
$mkPublisher = static function (string $label) use ($db, $prefix, &$seq): int {
    $name = "{$prefix} {$label} " . (++$seq);
    $stmt = $db->prepare('INSERT INTO editori (nome) VALUES (?)');
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $stmt->close();
    return (int) $db->insert_id;
};
$mkBook = static function (string $label, bool $deleted = false, ?int $publisher = null) use ($db, $prefix, &$seq): int {
    $title = "{$prefix} {$label} " . (++$seq);
    $stmt = $db->prepare('INSERT INTO libri (titolo, editore_id, copie_totali, copie_disponibili, deleted_at, created_at, updated_at) VALUES (?, ?, 1, 1, IF(?, NOW(), NULL), NOW(), NOW())');
    $flag = $deleted ? 1 : 0;
    $stmt->bind_param('sii', $title, $publisher, $flag);
    $stmt->execute();
    $stmt->close();
    return (int) $db->insert_id;
};
$credit = static function (int $book, int $author) use ($db): void {
    $db->query("INSERT INTO libri_autori (libro_id, autore_id, ruolo, ordine_credito) VALUES ({$book}, {$author}, 'principale', 1)");
};
$credits = static fn (int $book, int $author): int => (int) $t->scalar("SELECT COUNT(*) FROM libri_autori WHERE libro_id = {$book} AND autore_id = {$author}");
$authorExists = static fn (int $id): bool => $t->scalar("SELECT 1 FROM autori WHERE id = {$id}") !== null;
$publisherExists = static fn (int $id): bool => $t->scalar("SELECT 1 FROM editori WHERE id = {$id}") !== null;
$authorPhoto = static fn (int $id): string => (string) $t->scalar("SELECT COALESCE(foto, '') FROM autori WHERE id = {$id}");
$mkPhoto = static function (string $label) use ($photoDir, $prefix, &$files): string {
    $name = strtolower("{$prefix}_{$label}.jpg");
    $path = $photoDir . '/' . $name;
    file_put_contents($path, 'photo ' . $label);
    $files[] = $path;
    return '/uploads/autori/' . $name;
};
$onDisk = static fn (string $stored): bool => is_file($t->root . '/public' . $stored);
$ghostAuthor = (int) $t->scalar('SELECT COALESCE(MAX(id), 0) + 500000 FROM autori');
$ghostPublisher = (int) $t->scalar('SELECT COALESCE(MAX(id), 0) + 500000 FROM editori');

$authors = new AuthorRepository($db);
$publishers = new PublisherRepository($db);
$factory = new ServerRequestFactory();
/** @return array{status:int, body:array<string,mixed>, threw:?string} */
$mergeRequest = static function (string $entity, array $body) use ($db, $factory): array {
    try {
        $request = $factory->createServerRequest('POST', "/api/{$entity}/merge")->withParsedBody($body);
        $response = MergeHelper::handleMergeRequest($request, new SlimResponse(), $db, $entity);
        $decoded = json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : [], 'threw' => null];
    } catch (Throwable $e) {
        return ['status' => 0, 'body' => [], 'threw' => get_class($e)];
    }
};
/** @return array{status:int, body:array<string,mixed>} */
$bulkDelete = static function (array $ids) use ($db, $factory): array {
    $request = $factory->createServerRequest('POST', '/api/autori/bulk-delete')->withParsedBody(['ids' => $ids]);
    $response = (new AutoriApiController())->bulkDelete($request, new SlimResponse(), $db);
    $decoded = json_decode((string) $response->getBody(), true);
    return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
};

// ── A3.1 authors: missing primary ────────────────────────────────────────────
$t->section('A3.1 authors: a merge onto a primary that no longer exists');
$dup = $mkAuthor('Dup');
$book = $mkBook('Credited');
$credit($book, $dup);
$result = $authors->mergeAuthors([$dup, $ghostAuthor], $ghostAuthor);
$t->check($result === null, 'the merge reports failure', var_export($result, true));
$t->check($authorExists($dup), 'the duplicate author is still there');
$t->check($credits($book, $dup) === 1, 'the book keeps its author');
$viaHelper = $mergeRequest('autori', ['ids' => [$dup, $ghostAuthor], 'primary_id' => $ghostAuthor]);
$t->check(($viaHelper['body']['success'] ?? null) === false && $credits($book, $dup) === 1, 'same through the web endpoint');

// ── A3.2 publishers: missing primary ─────────────────────────────────────────
$t->section('A3.2 publishers: a merge onto a primary that no longer exists');
$mainPub = $mkPublisher('Main');
$dupPub = $mkPublisher('CoPublisher');
$pubBook = $mkBook('Copublished', false, $mainPub);
$db->query("INSERT INTO libri_editori (libro_id, editore_id, ordine) VALUES ({$pubBook}, {$mainPub}, 0), ({$pubBook}, {$dupPub}, 1)");
$result = $publishers->mergePublishers([$dupPub, $ghostPublisher], $ghostPublisher);
$t->check($result === null, 'the merge reports failure', var_export($result, true));
$t->check($publisherExists($dupPub), 'the duplicate publisher is still there');
$t->check((int) $t->scalar("SELECT COUNT(*) FROM libri_editori WHERE libro_id = {$pubBook} AND editore_id = {$dupPub}") === 1, 'the book keeps its co-publisher');

// ── A3.3 MergeHelper input ───────────────────────────────────────────────────
$t->section('A3.3 MergeHelper: what counts as a selection');
$solo = $mkAuthor('Solo');
$r = $mergeRequest('autori', ['ids' => [$solo, 0]]);
$t->check($r['status'] === 400, 'one real id plus 0 is "select at least two"', 'HTTP ' . $r['status']);
$r = $mergeRequest('autori', ['ids' => [$solo, -7, 'x']]);
$t->check($r['status'] === 400, 'negative and non-numeric ids do not count either', 'HTTP ' . $r['status']);
$r = $mergeRequest('autori', ['ids' => 'not-a-list']);
$t->check($r['threw'] === null && $r['status'] === 400, 'ids that are not a list are a 400, not an exception', $r['threw'] ?? ('HTTP ' . $r['status']));
$m1 = $mkAuthor('NameA');
$m2 = $mkAuthor('NameB');
$r = $mergeRequest('autori', ['ids' => [$m1, $m2], 'primary_id' => $m1, 'new_name' => ['array']]);
$t->check($r['threw'] === null && $r['status'] !== 500, 'a new_name that is not a string is not a 500', $r['threw'] ?? ('HTTP ' . $r['status']));

// ── A3.5 MergeHelper: a primary_id that is not a usable id ───────────────────
// A primary_id like [13] used to become null: the "is it in the list" check
// was skipped and the repository picked the lowest id as survivor, deleting
// the others for good. Anything given that is not a positive integer in the
// selection is a 400 before any write. Absent, null and '' (an untouched form
// field) all mean "no choice": the survivor is picked automatically.
$t->section('A3.5 MergeHelper: an unusable primary_id is refused before any write');
foreach (['autori' => [$mkAuthor, $authorExists], 'editori' => [$mkPublisher, $publisherExists]] as $entity => [$make, $exists]) {
    // Each case gets its own pair: a case that wrongly merges must not make
    // the following ones fail for a reason of its own.
    $cases = [
        'an array [id]' => static fn (int $high): mixed => [$high],
        'a nested array' => static fn (int $high): mixed => ['id' => $high],
        'text' => static fn (int $high): mixed => 'abc',
        'digits then text' => static fn (int $high): mixed => $high . 'abc',
        'a boolean' => static fn (int $high): mixed => true,
        'a fraction' => static fn (int $high): mixed => $high + 0.5,
        'zero' => static fn (int $high): mixed => 0,
        'a negative id' => static fn (int $high): mixed => -$high,
        'an id outside the selection' => static fn (int $high): mixed => $high + 1000000,
    ];
    foreach ($cases as $label => $primaryFor) {
        foreach (['form' => false, 'JSON' => true] as $shape => $asJson) {
            $low = $make('PrimLow');
            $high = $make('PrimHigh');
            $payload = ['ids' => [$low, $high], 'primary_id' => $primaryFor($high)];
            if ($asJson) {
                $request = $factory->createServerRequest('POST', "/api/{$entity}/merge")
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody((new Slim\Psr7\Factory\StreamFactory())->createStream((string) json_encode($payload)));
                $response = MergeHelper::handleMergeRequest($request, new SlimResponse(), $db, $entity);
                $r = ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)];
            } else {
                $r = $mergeRequest($entity, $payload);
            }
            $t->check($r['status'] === 400 && $exists($low) && $exists($high), "{$entity}, {$shape}: primary_id as {$label} is a 400 and both are kept", json_encode($r));
        }
    }
    foreach (['absent' => [], 'null' => ['primary_id' => null], 'empty string' => ['primary_id' => '']] as $label => $extra) {
        $a = $make('AutoA');
        $b = $make('AutoB');
        $r = $mergeRequest($entity, ['ids' => [$a, $b]] + $extra);
        $t->check($r['status'] === 200 && ($r['body']['success'] ?? null) === true && $exists($a) !== $exists($b), "{$entity}: primary_id {$label} merges with an automatic survivor", json_encode($r));
    }
    $low = $make('StrLow');
    $high = $make('StrHigh');
    $r = $mergeRequest($entity, ['ids' => [$low, $high], 'primary_id' => (string) $high]);
    $t->check($r['status'] === 200 && ($r['body']['primary_id'] ?? null) === $high && $exists($high) && !$exists($low), "{$entity}: a numeric string in the selection is honoured", json_encode($r));
}

// ── A3.4 regression: a regular merge ─────────────────────────────────────────
$t->section('A3.4 a regular merge still moves the books');
$keep = $mkAuthor('Keep');
$gone = $mkAuthor('Gone');
$b1 = $mkBook('OnlyGone');
$b2 = $mkBook('Both');
$credit($b1, $gone);
$credit($b2, $gone);
$credit($b2, $keep);
$result = $authors->mergeAuthors([$gone, $keep], $keep);
$t->check($result === $keep, 'the merge returns the primary');
$t->check(!$authorExists($gone) && $authorExists($keep), 'the duplicate is gone, the primary stays');
$t->check($credits($b1, $keep) === 1 && $credits($b2, $keep) === 1, 'both books are credited to the primary');
$keepPub = $mkPublisher('KeepPub');
$gonePub = $mkPublisher('GonePub');
$pb = $mkBook('PubMoved', false, $gonePub);
$db->query("INSERT INTO libri_editori (libro_id, editore_id, ordine) VALUES ({$pb}, {$gonePub}, 0)");
$result = $publishers->mergePublishers([$gonePub, $keepPub], $keepPub);
$t->check($result === $keepPub && !$publisherExists($gonePub), 'publishers: the merge succeeds');
$t->check((int) $t->scalar("SELECT editore_id FROM libri WHERE id = {$pb}") === $keepPub, 'publishers: the book points at the primary');
$t->check((int) $t->scalar("SELECT COUNT(*) FROM libri_editori WHERE libro_id = {$pb} AND editore_id = {$keepPub}") === 1, 'publishers: so does its junction row');
// A duplicate that vanished in the meantime does not stop the others.
$k2 = $mkAuthor('Keep2');
$g2 = $mkAuthor('Gone2');
$result = $authors->mergeAuthors([$k2, $g2, $ghostAuthor], $k2);
$t->check($result === $k2 && !$authorExists($g2), 'a missing duplicate among existing ones does not block the merge');

// ── A4 bulk delete ───────────────────────────────────────────────────────────
$t->section('A4 bulk delete refuses authors of live books');
$linked = $mkAuthor('Linked');
$free = $mkAuthor('Free');
$liveBook = $mkBook('Live');
$credit($liveBook, $linked);
$r = $bulkDelete([$linked, $free]);
$t->check($r['status'] === 400 && ($r['body']['success'] ?? null) === false, 'the request is refused', 'HTTP ' . $r['status']);
$t->check($authorExists($linked) && $credits($liveBook, $linked) === 1, 'the credited author and the credit survive');
$t->check($authorExists($free), 'nothing of the selection is deleted');
$r = $bulkDelete([$free]);
$t->check($r['status'] === 200 && !$authorExists($free), 'an author without books is deleted');
$archivedOnly = $mkAuthor('ArchivedOnly');
$archivedBook = $mkBook('Archived', true);
$credit($archivedBook, $archivedOnly);
$r = $bulkDelete([$archivedOnly]);
$t->check($r['status'] === 200 && !$authorExists($archivedOnly), 'an author credited only on an archived book is deleted, like the single delete');

// ── B3 photos ────────────────────────────────────────────────────────────────
$t->section('B3 author photos on disk');
$p = $mkPhoto('single');
$a = $mkAuthor('PhotoSingle', $p);
$authors->delete($a);
$t->check(!$onDisk($p), 'delete: the photo file is removed');

$p = $mkPhoto('bulk');
$a = $mkAuthor('PhotoBulk', $p);
$bulkDelete([$a]);
$t->check(!$authorExists($a) && !$onDisk($p), 'bulk delete: the photo file is removed');

$p = $mkPhoto('shared');
$a = $mkAuthor('PhotoSharedA', $p);
$other = $mkAuthor('PhotoSharedB', $p);
$authors->delete($a);
$t->check($onDisk($p), 'delete: a file another author still uses is kept');

$p = $mkPhoto('inherit');
$primary = $mkAuthor('NoPhotoPrimary');
$duplicate = $mkAuthor('PhotoDuplicate', $p);
$authors->mergeAuthors([$primary, $duplicate], $primary);
$t->check($authorPhoto($primary) === $p, 'merge: a primary without a photo inherits the duplicate\'s', $authorPhoto($primary));
$t->check($onDisk($p), 'merge: the inherited file stays on disk');

$pPrimary = $mkPhoto('primary');
$pDuplicate = $mkPhoto('duplicate');
$primary = $mkAuthor('PhotoPrimary', $pPrimary);
$duplicate = $mkAuthor('PhotoDuplicate2', $pDuplicate);
$authors->mergeAuthors([$primary, $duplicate], $primary);
$t->check($authorPhoto($primary) === $pPrimary && $onDisk($pPrimary), 'merge: a primary with a photo keeps it');
$t->check(!$onDisk($pDuplicate), 'merge: the duplicate\'s unreferenced file is removed');

$external = 'https://example.org/portrait.jpg';
$a = $mkAuthor('PhotoExternal', $external);
$threw = null;
try { $authors->delete($a); } catch (Throwable $e) { $threw = $e->getMessage(); }
$t->check($threw === null && !$authorExists($a), 'delete: an external photo URL is simply ignored', (string) $threw);

$t->finish();
