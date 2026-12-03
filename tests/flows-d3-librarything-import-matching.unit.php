<?php
declare(strict_types=1);

/**
 * D3-A6 and D1-A2 — LibraryThing import matching, and who may (un)install it.
 *
 * A6. The import matched a row to a catalogue book by the file's "Book Id"
 *     BEFORE looking at ISBN/EAN. That id is Pinakes' own libri.id only when
 *     the file is a Pinakes export; in a real LibraryThing export it is
 *     LibraryThing's number, and one that happens to equal a local id made the
 *     import overwrite an unrelated book. The update then set to NULL the
 *     ISBN/EAN of every OTHER live book carrying the row's identifiers.
 *
 *     Now: ISBN-13, then ISBN-10, then EAN; the Book Id only when the title
 *     is the same too (the round trip of a Pinakes export). A row whose
 *     identifier belongs to another book is refused, nobody's identifier is
 *     cleared.
 *
 * D1-A2. /admin/plugins/librarything (page, install, uninstall) adds and DROPS
 *     the 29 LibraryThing columns of `libri`; a staff account could reach it.
 *
 * Through the real export (exportToLibraryThing) and the real chunk importer
 * (processChunk) against the slot database:
 *   1. a foreign Book Id equal to a local id does not touch the local book;
 *   2. ISBN wins over a Book Id that points elsewhere;
 *   3. a row carrying another book's identifier is refused, nothing is cleared;
 *   4. round trip: re-importing a Pinakes export updates, never duplicates —
 *      books without ISBN included;
 *   5. staff gets 403 on the plugin page, install and uninstall; columns stay.
 *
 * Run: php tests/flows-d3-librarything-import-matching.unit.php
 */

use App\Controllers\LibraryThingImportController;
use App\Support\LibraryThingInstaller;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response as SlimResponse;

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_D3LT_' . $t->run;
$like = $db->real_escape_string($prefix) . '%';
$staging = LibraryThingImportController::stagingDirectory();
/** @var list<string> $files */
$files = [];
$t->onCleanup(static function () use ($db, $like, &$files): void {
    $ids = array_map(static fn (array $r): int => (int) $r[0], $db->query("SELECT id FROM libri WHERE titolo LIKE '{$like}'")->fetch_all(MYSQLI_NUM));
    if ($ids !== []) {
        $in = implode(',', $ids);
        $db->query("DELETE FROM copie WHERE libro_id IN ({$in})");
        $db->query("DELETE FROM log_modifiche WHERE tabella = 'libri' AND record_id IN ({$in})");
        $db->query("DELETE FROM libri WHERE id IN ({$in})");
    }
    $db->query("DELETE FROM autori WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM editori WHERE nome LIKE '{$like}'");
    $db->query("DELETE FROM import_logs WHERE file_name LIKE '{$like}'");
    foreach ($files as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
});
// The operator in the session is a real account of this run: the import
// history references utenti.id, and a fixed id (1) need not exist in the
// database the suite runs on (CI starts from an empty schema).
$operatorEmail = strtolower($t->run) . '-lt-operator@example.invalid';
$stmt = $db->prepare("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, email_verificata) VALUES (?, 'LT', 'Operator', ?, 'x', 'attivo', 'admin', 1)");
$operatorCard = 'LT-' . strtoupper(substr($t->run, 0, 12));
$stmt->bind_param('ss', $operatorCard, $operatorEmail);
$stmt->execute();
$operatorId = (int) $db->insert_id;
$stmt->close();
$t->onCleanup(static function () use ($db, $operatorId): void {
    $db->query("DELETE FROM import_logs WHERE user_id = {$operatorId}");
    $db->query("DELETE FROM utenti WHERE id = {$operatorId}");
});
$_SESSION = ['user' => ['id' => $operatorId, 'tipo_utente' => 'admin', 'stato' => 'attivo']];
$factory = new ServerRequestFactory();
$controller = new LibraryThingImportController();

// Identifiers nobody else has: 979-prefixed numbers built from the run id.
$digits = str_pad((string) (hexdec(substr($t->run, 0, 7)) % 100000000), 8, '0', STR_PAD_LEFT);
$isbn13 = static fn (int $n): string => '9799' . $digits . $n;
$isbn10 = static fn (int $n): string => '9' . $digits . $n;

$seq = 0;
$mkBook = static function (string $label, array $cols = []) use ($db, $prefix, &$seq): array {
    $title = "{$prefix} {$label} " . (++$seq);
    $set = '';
    foreach ($cols as $col => $value) {
        $set .= ", `{$col}` = '" . $db->real_escape_string((string) $value) . "'";
    }
    $db->query("INSERT INTO libri SET titolo = '" . $db->real_escape_string($title) . "', copie_totali = 1, copie_disponibili = 1, created_at = NOW(), updated_at = NOW(){$set}");
    return [(int) $db->insert_id, $title];
};
$book = static function (int $id) use ($db): array {
    return $db->query("SELECT * FROM libri WHERE id = {$id} AND deleted_at IS NULL")->fetch_assoc() ?? [];
};
$countByTitle = static fn (string $title): int => (int) $t->scalar("SELECT COUNT(*) FROM libri WHERE deleted_at IS NULL AND titolo = '" . $db->real_escape_string($title) . "'");
$countMine = static fn (): int => (int) $t->scalar("SELECT COUNT(*) FROM libri WHERE deleted_at IS NULL AND titolo LIKE '{$like}'");

$headerLine = null;
/** The real export, reduced to its header and this run's rows. */
$exportMine = static function () use ($controller, $factory, $db, $prefix, &$headerLine): array {
    $response = $controller->exportToLibraryThing($factory->createServerRequest('GET', '/admin/books/export/librarything'), new SlimResponse(), $db);
    $lines = preg_split('/\r?\n/', preg_replace('/^\xEF\xBB\xBF/', '', (string) $response->getBody()));
    $headerLine = $lines[0];
    return array_values(array_filter(array_slice($lines, 1), static fn (string $l): bool => str_contains($l, $prefix)));
};
/** A row in the export's own column layout. */
$row = static function (array $fields) use (&$headerLine): string {
    $cells = [];
    foreach (explode("\t", (string) $headerLine) as $column) {
        $cells[] = (string) ($fields[trim($column, '"')] ?? '');
    }
    return implode("\t", $cells);
};
/** @return array{imported:int, updated:int, errors:list<array<string,mixed>>, authors_created:int, publishers_created:int, history:?array<string,int>} */
$import = static function (array $rows) use ($controller, $factory, $db, $staging, $prefix, &$headerLine, &$files, $t): array {
    $t->ensureDir($staging);
    $name = strtolower($prefix) . '_' . bin2hex(random_bytes(4)) . '.tsv';
    $path = $staging . '/' . $name;
    file_put_contents($path, $headerLine . "\n" . implode("\n", $rows) . "\n");
    $files[] = $path;
    // What prepareImport() leaves in the session for the chunk requests.
    $_SESSION['librarything_import'] = [
        'import_id' => 'run-' . $name,
        'file_path' => $path,
        'file_sha256' => hash_file('sha256', $path),
        'original_filename' => $prefix . ' ' . $name,
        'total_rows' => count($rows),
        'enable_scraping' => false,
        'imported' => 0, 'updated' => 0, 'authors_created' => 0, 'publishers_created' => 0, 'scraped' => 0,
        'errors' => [], 'current_row' => 0,
    ];
    // Chunk after chunk, like the page does (the controller caps the size).
    for ($start = 0, $guard = 0; $start < count($rows) && $guard < 100; $guard++) {
        $body = (new StreamFactory())->createStream((string) json_encode(['import_id' => 'run-' . $name, 'start' => $start, 'size' => 50]));
        $response = $controller->processChunk($factory->createServerRequest('POST', '/admin/books/import/librarything/chunk')->withBody($body), new SlimResponse(), $db);
        if ($response->getStatusCode() !== 200) {
            $t->check(false, 'the chunk request is accepted', 'HTTP ' . $response->getStatusCode() . ' ' . (string) $response->getBody());
            break;
        }
        $next = (int) ($_SESSION['librarything_import']['current_row'] ?? 0);
        if ($next <= $start) {
            break;
        }
        $start = $next;
    }
    $state = $_SESSION['librarything_import'] ?? [];
    $history = $db->query("SELECT authors_created, publishers_created FROM import_logs WHERE file_name = '" . $db->real_escape_string($prefix . ' ' . $name) . "' ORDER BY id DESC LIMIT 1")->fetch_assoc();
    return [
        'imported' => (int) ($state['imported'] ?? -1),
        'updated' => (int) ($state['updated'] ?? -1),
        'errors' => array_values((array) ($state['errors'] ?? [])),
        'authors_created' => (int) ($state['authors_created'] ?? -1),
        'publishers_created' => (int) ($state['publishers_created'] ?? -1),
        'history' => is_array($history) ? array_map('intval', $history) : null,
    ];
};

$exportMine(); // learn the header layout
$author = "{$prefix} Author";

// ── 1. Book Id collision ─────────────────────────────────────────────────────
$t->section('1. a LibraryThing Book Id equal to a local id');
[$localId, $localTitle] = $mkBook('Local', ['isbn13' => $isbn13(1)]);
$foreignTitle = "{$prefix} Foreign work";
$result = $import([$row(['Book Id' => $localId, 'Title' => $foreignTitle, 'Primary Author' => $author, 'ISBNs' => '[' . $isbn13(2) . ']'])]);
$local = $book($localId);
$t->check(($local['titolo'] ?? '') === $localTitle, 'the local book keeps its title', (string) ($local['titolo'] ?? ''));
$t->check(($local['isbn13'] ?? '') === $isbn13(1), 'and its ISBN', (string) ($local['isbn13'] ?? 'NULL'));
$t->check($countByTitle($foreignTitle) === 1 && $result['imported'] === 1, 'the foreign row becomes a new book', json_encode($result));

// ── 2. ISBN before Book Id ───────────────────────────────────────────────────
$t->section('2. ISBN wins over a Book Id pointing elsewhere');
[$otherId, $otherTitle] = $mkBook('OtherId');
[$isbnBookId] = $mkBook('HasIsbn', ['isbn13' => $isbn13(3)]);
$newTitle = "{$prefix} Retitled by import";
$result = $import([$row(['Book Id' => $otherId, 'Title' => $newTitle, 'Primary Author' => $author, 'ISBNs' => '[' . $isbn13(3) . ']'])]);
$t->check(($book($isbnBookId)['titolo'] ?? '') === $newTitle && $result['updated'] === 1, 'the book with that ISBN is the one updated', json_encode($result));
$t->check(($book($otherId)['titolo'] ?? '') === $otherTitle, 'the book that merely shares the id is untouched');

// ── 3. somebody else's identifier ────────────────────────────────────────────
$t->section('3. a row that carries another book\'s identifier');
[$aId, $aTitle] = $mkBook('OwnerOfIsbn13', ['isbn13' => $isbn13(4)]);
[$bId] = $mkBook('OwnerOfIsbn10', ['isbn10' => $isbn10(5)]);
[$cId] = $mkBook('OwnerOfEan', ['ean' => $isbn13(6)]);
$result = $import([$row(['Book Id' => '', 'Title' => "{$prefix} Mixed identifiers", 'Primary Author' => $author, 'ISBNs' => '[' . $isbn13(4) . ', ' . $isbn10(5) . ']', 'Barcode' => $isbn13(6)])]);
$t->check(($book($bId)['isbn10'] ?? null) === $isbn10(5), 'the other book keeps its ISBN-10', var_export($book($bId)['isbn10'] ?? null, true));
$t->check(($book($cId)['ean'] ?? null) === $isbn13(6), 'the other book keeps its EAN', var_export($book($cId)['ean'] ?? null, true));
$t->check(($book($aId)['titolo'] ?? '') === $aTitle && ($book($aId)['isbn10'] ?? null) === null, 'the matched book is not half-updated');
$t->check(count($result['errors']) === 1 && $result['updated'] === 0 && $result['imported'] === 0, 'the row is reported as refused', json_encode($result));

// ── 4. round trip ────────────────────────────────────────────────────────────
$t->section('4. re-importing a Pinakes export');
$before = $countMine();
$rows = $exportMine();
$t->check(count($rows) === $before && $before >= 7, 'the export carries every book of this run', count($rows) . ' rows for ' . $before . ' books');
$result = $import($rows);
$t->check($countMine() === $before, 'no book is duplicated', $countMine() . ' after, ' . $before . ' before');
$t->check($result['updated'] === $before && $result['imported'] === 0 && $result['errors'] === [], 'every row updates its own book', json_encode($result));
$t->check(($book($otherId)['titolo'] ?? '') === $otherTitle && ($book($localId)['isbn13'] ?? '') === $isbn13(1), 'books with and without ISBN are still themselves');
// An edited export: a book WITHOUT identifiers gets one through the file.
$edited = [];
foreach ($rows as $line) {
    $cells = explode("\t", $line);
    $columns = array_map(static fn (string $c): string => trim($c, '"'), explode("\t", (string) $headerLine));
    if ((int) trim($cells[array_search('Book Id', $columns, true)], '"') === $otherId) {
        $cells[array_search('ISBNs', $columns, true)] = '[' . $isbn13(7) . ']';
        $edited[] = implode("\t", $cells);
    }
}
$result = $import($edited);
$t->check(($book($otherId)['isbn13'] ?? null) === $isbn13(7) && $result['updated'] === 1 && $countMine() === $before, 'an identifier added in the file lands on the same book (matched by id + title)', json_encode($result));

// ── 4b. Book Id of a book without identifiers, title changed in the file ─────
// The operator exports, fixes a typo in the title of a book that has no
// ISBN/EAN, re-imports. The Book Id is the only key, the title no longer
// confirms it: updating could overwrite an unrelated book, inserting would
// silently duplicate this one. The row is refused and reported instead.
$t->section('4b. same Book Id, different title, no identifiers');
[$bareId, $bareTitle] = $mkBook('NoIdentifiers');
$before = $countMine();
$result = $import([$row(['Book Id' => $bareId, 'Title' => "{$prefix} Typo fixed in the sheet", 'Primary Author' => $author])]);
$t->check($countMine() === $before, 'no second copy of the book is created', $countMine() . ' after, ' . $before . ' before');
$t->check($result['imported'] === 0 && $result['updated'] === 0, 'nothing is counted as created or updated', json_encode($result));
$refusal = (string) ($result['errors'][0]['message'] ?? '');
$t->check(count($result['errors']) === 1 && str_contains($refusal, (string) $bareId), 'the row is listed among the errors, naming the Book Id', json_encode($result['errors']));
$t->check(($book($bareId)['titolo'] ?? '') === $bareTitle, 'the catalogue book keeps its title');
// Same id, same title (case and spacing aside): still the round trip, updated.
$result = $import([$row(['Book Id' => $bareId, 'Title' => '  ' . mb_strtoupper($bareTitle) . ' ', 'Primary Author' => $author, 'Publication' => 'Edited publisher info'])]);
$t->check($result['updated'] === 1 && $result['imported'] === 0 && $result['errors'] === [] && $countMine() === $before, 'same Book Id and same title still updates the book', json_encode($result));

// ── 4d. same Book Id and title, another edition ──────────────────────────────
// A local book with an ISBN-13, and a row with the same Book Id and title but
// a different ISBN-13 that the catalogue does not have: another edition. The
// Book Id + title fallback must not pick the local book (it would replace its
// ISBN and metadata); the row is a new book.
$t->section('4d. same Book Id and title, a different ISBN');
[$editionId, $editionTitle] = $mkBook('Edition', ['isbn13' => $isbn13(5)]);
$before = $countMine();
$result = $import([$row(['Book Id' => $editionId, 'Title' => $editionTitle, 'Primary Author' => $author, 'ISBNs' => '[' . $isbn13(9) . ']'])]);
$t->check(($book($editionId)['isbn13'] ?? '') === $isbn13(5), 'the local edition keeps its ISBN', (string) ($book($editionId)['isbn13'] ?? 'NULL'));
$t->check($result['updated'] === 0 && $result['imported'] === 1 && $countMine() === $before + 1, 'the other edition is a new book', json_encode($result));
// Control: same Book Id and title with the same ISBN, or none, is the round trip.
$result = $import([$row(['Book Id' => $editionId, 'Title' => $editionTitle, 'Primary Author' => $author, 'ISBNs' => '[' . $isbn13(5) . ']'])]);
$t->check($result['updated'] === 1 && $result['imported'] === 0, 'the same ISBN still updates it', json_encode($result));

// ── 4e. the same comparison across ISBN-10 and ISBN-13 ───────────────────────
// The local book has only an ISBN-13, the row only an ISBN-10. They are
// compared in one form: an ISBN-10 of another edition does not let the
// fallback take the local book; the ISBN-10 of the same book does.
$t->section('4e. ISBN-10 on the row, ISBN-13 on the book');
/** A valid 978 ISBN-13 and its ISBN-10, from nine digits of this run. */
$pair = static function (string $nine): array {
    $sum10 = 0;
    for ($i = 0; $i < 9; $i++) {
        $sum10 += (int) $nine[$i] * (10 - $i);
    }
    $c10 = (11 - $sum10 % 11) % 11;
    $isbn10 = $nine . ($c10 === 10 ? 'X' : (string) $c10);
    $base = '978' . $nine;
    $sum13 = 0;
    for ($i = 0; $i < 12; $i++) {
        $sum13 += (int) $base[$i] * ($i % 2 === 0 ? 1 : 3);
    }
    return [$base . (string) ((10 - $sum13 % 10) % 10), $isbn10];
};
[$local13] = $pair('9' . substr($digits, 0, 8));
[, $other10] = $pair('8' . substr($digits, 0, 8));
[, $same10] = $pair('9' . substr($digits, 0, 8));
[$crossId, $crossTitle] = $mkBook('CrossFormat', ['isbn13' => $local13]);
$before = $countMine();
$result = $import([$row(['Book Id' => $crossId, 'Title' => $crossTitle, 'Primary Author' => $author, 'ISBNs' => '[' . $other10 . ']'])]);
$t->check(($book($crossId)['isbn13'] ?? '') === $local13, 'an ISBN-10 of another edition leaves the local book alone', (string) ($book($crossId)['isbn13'] ?? 'NULL'));
$t->check($result['updated'] === 0 && $result['imported'] === 1 && $countMine() === $before + 1, '… and is imported as a new book', json_encode($result));
$result = $import([$row(['Book Id' => $crossId, 'Title' => $crossTitle, 'Primary Author' => $author, 'ISBNs' => '[' . $same10 . ']'])]);
$t->check($result['updated'] === 1 && $result['imported'] === 0, 'the ISBN-10 of the same book still updates it', json_encode($result));

// ── 4f. a barcode that is not an ISBN is not reduced to its digits ────────────
// The ean column is free text (an inventory barcode such as "INV-A1"). Keeping
// only its digits made "INV-A1" and "INV-B1" the same identity "1", so two
// editions with different ISBN-13 looked like one and the Book Id + title
// fallback could overwrite the local book.
$t->section('4f. non-ISBN barcodes stay distinct');
$conflict = (new ReflectionClass(\App\Controllers\LibraryThingImportController::class))->getMethod('conflictingIdentifiers');
[$dune13] = $pair('9' . substr($digits, 0, 8));
[$other13, $other10b] = $pair('7' . substr($digits, 0, 8));
$t->check($conflict->invoke(null, ['isbn13' => $dune13, 'ean' => 'INV-A1'], ['isbn13' => $other13, 'ean' => 'INV-B1']) === true, 'two different inventory barcodes do not make two editions one', 'INV-A1 vs INV-B1');
$t->check($conflict->invoke(null, ['isbn13' => $dune13, 'ean' => 'INV-A1'], ['isbn13' => $other13, 'ean' => 'inv-a1 ']) === false, 'the same barcode, case and spacing aside, is still shared');
$t->check($conflict->invoke(null, ['isbn13' => $other13], ['isbn10' => $other10b]) === false, 'an ISBN-10 and its ISBN-13 are still the same book');
$t->check($conflict->invoke(null, ['isbn13' => $other13], ['ean' => substr($other13, 0, 3) . '-' . substr($other13, 3)]) === false, 'a hyphenated EAN-13 equals the same ISBN-13');

// ── 4c. a refused row creates nothing and counts nothing ─────────────────────
// The row names a publisher (and an author) the catalogue does not have yet,
// then upsertBook() refuses it (same Book Id, another title). The publisher
// INSERT is rolled back with the row: the report and the import history must
// not announce a publisher (or an author) that does not exist.
$t->section('4c. a refused row with a new publisher');
$newPublisher = "{$prefix} Brand new publisher";
$newAuthor = "{$prefix} Brand new author";
$result = $import([$row(['Book Id' => $bareId, 'Title' => "{$prefix} Another title again", 'Primary Author' => $newAuthor, 'Publication' => $newPublisher])]);
$publisherRows = (int) $t->scalar("SELECT COUNT(*) FROM editori WHERE nome = '" . $db->real_escape_string($newPublisher) . "'");
$t->check(count($result['errors']) === 1 && $result['imported'] === 0 && $result['updated'] === 0, 'the row is refused', json_encode($result));
$t->check($publisherRows === 0, 'the publisher is not in the catalogue', $publisherRows . ' rows');
$t->check($result['publishers_created'] === 0 && $result['authors_created'] === 0, 'the report announces no new publisher and no new author', json_encode($result));
$t->check(($result['history']['publishers_created'] ?? -1) === 0 && ($result['history']['authors_created'] ?? -1) === 0, 'neither does the import history', json_encode($result['history']));
// The same publisher on an accepted row: created once, counted once.
$result = $import([$row(['Book Id' => '', 'Title' => "{$prefix} Accepted with new publisher", 'Primary Author' => $newAuthor, 'Publication' => $newPublisher])]);
$publisherRows = (int) $t->scalar("SELECT COUNT(*) FROM editori WHERE nome = '" . $db->real_escape_string($newPublisher) . "'");
$t->check($result['imported'] === 1 && $publisherRows === 1 && $result['publishers_created'] === 1 && $result['authors_created'] === 1, 'an accepted row still counts the publisher and the author it created', json_encode($result) . " / {$publisherRows} rows");
$t->check(($result['history']['publishers_created'] ?? -1) === 1, 'and the history records it', json_encode($result['history']));

// ── 5. plugin administration is for administrators ───────────────────────────
$t->section('5. /admin/plugins/librarything as staff');
$installedBefore = LibraryThingInstaller::isInstalled($db);
$_SESSION['user'] = ['id' => 2, 'tipo_utente' => 'staff', 'stato' => 'attivo'];
$page = $controller->showAdminPage($factory->createServerRequest('GET', '/admin/plugins/librarything'), new SlimResponse(), $db);
$t->check($page->getStatusCode() === 403, 'the page answers 403', 'HTTP ' . $page->getStatusCode());
if ($page->getStatusCode() === 403) {
    // Only once the guard is known to be there: unguarded, these two would
    // really add or DROP the LibraryThing columns of the shared database.
    $r = $controller->install($factory->createServerRequest('POST', '/admin/plugins/librarything/install'), new SlimResponse(), $db);
    $t->check($r->getStatusCode() === 403, 'install answers 403', 'HTTP ' . $r->getStatusCode());
    $r = $controller->uninstall($factory->createServerRequest('POST', '/admin/plugins/librarything/uninstall'), new SlimResponse(), $db);
    $t->check($r->getStatusCode() === 403, 'uninstall answers 403', 'HTTP ' . $r->getStatusCode());
} else {
    $t->check(false, 'install / uninstall answer 403', 'not attempted: the page itself is open to staff');
}
$t->check(LibraryThingInstaller::isInstalled($db) === $installedBefore, 'the LibraryThing columns are as they were');
unset($_SESSION['user']);
$r = $controller->showAdminPage($factory->createServerRequest('GET', '/admin/plugins/librarything'), new SlimResponse(), $db);
$t->check($r->getStatusCode() === 403, 'no session at all: 403 too', 'HTTP ' . $r->getStatusCode());
$_SESSION['user'] = ['id' => $operatorId, 'tipo_utente' => 'admin', 'stato' => 'attivo'];
$r = $controller->showAdminPage($factory->createServerRequest('GET', '/admin/plugins/librarything'), new SlimResponse(), $db);
$t->check($r->getStatusCode() === 200, 'an administrator still gets the page', 'HTTP ' . $r->getStatusCode());

$t->finish();
