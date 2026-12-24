<?php
declare(strict_types=1);

/**
 * LibraryThing import: the same file twice. A book without ISBN and EAN, in a file whose
 * Book Id is empty or another program's, had nothing to be found by and was inserted
 * again at every import. Title and first author find it, as in the CSV import, unless
 * the identifiers say it is another edition.
 *
 * Through the real chunk importer. Run: php tests/librarything-reimport-title-author.unit.php
 */

use App\Controllers\LibraryThingImportController;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response as SlimResponse;

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_LTTA_' . $t->run;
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
$exportMine();
$author = "{$prefix} Rossi";
$title = static fn (string $label): string => "{$prefix} {$label}";
$one = static fn (string $label): array => $db->query("SELECT * FROM libri WHERE deleted_at IS NULL AND titolo = '" . $db->real_escape_string($title($label)) . "' ORDER BY id")->fetch_all(MYSQLI_ASSOC);

$t->section('the same file twice');
$file = [
    $row(['Title' => $title('Coded A'), 'ISBNs' => $isbn13(1), 'Primary Author' => $author]),
    $row(['Title' => $title('Coded B'), 'ISBNs' => $isbn13(2), 'Primary Author' => $author]),
    $row(['Title' => $title('Bare'), 'Primary Author' => "{$author} Mario"]),
    $row(['Title' => $title('Foreign id'), 'Primary Author' => $author, 'Book Id' => '987654321']),
];
$first = $import($file);
$t->check($first['imported'] === 4 && $countMine() === 4, 'the first import creates four books', json_encode($first));
$second = $import($file);
$t->check($countMine() === 4, 'the second creates none', $countMine() . ' books');
$t->check($second['imported'] === 0 && $second['updated'] === 4, 'every row updates its own book', json_encode($second));
[$strangerId] = $mkBook('Stranger');
$import([$row(['Title' => $title('Bare'), 'Primary Author' => "{$author} Mario", 'Book Id' => (string) $strangerId, 'Page Count' => '77'])]);
$t->check(count($one('Bare')) === 1 && (int) $one('Bare')[0]['numero_pagine'] === 77 && $book($strangerId)['numero_pagine'] === null, 'a Book Id that belongs to an unrelated book changes nothing of that');

$t->section('two editions in one file, one without an ISBN');
foreach (['first' => [0, 1], 'last' => [1, 0]] as $where => $order) {
    $rows = [
        $row(['Title' => $title("Pair {$where}"), 'ISBNs' => $isbn13($where === 'first' ? 5 : 6), 'Primary Author' => $author, 'Page Count' => '100']),
        $row(['Title' => $title("Pair {$where}"), 'Primary Author' => $author, 'Page Count' => '200']),
    ];
    $rows = [$rows[$order[0]], $rows[$order[1]]];
    foreach (['imported', 'updated'] as $expected) {
        $got = $import($rows);
        $pages = array_map(static fn (array $b): array => [$b['isbn13'] !== null, (int) $b['numero_pagine']], $one("Pair {$where}"));
        sort($pages);
        $t->check($got[$expected] === 2 && $pages === [[false, 200], [true, 100]], "with the ISBN {$where}: two books, each with its own data ({$expected})", json_encode([$got, $pages]));
    }
}

$t->section('the author as the catalogue writes it');
$db->query("INSERT INTO autori (nome) VALUES ('" . $db->real_escape_string("{$prefix}Anna Bianchi") . "')");
$annaId = (int) $db->insert_id;
$db->query("INSERT INTO libri SET titolo = '" . $db->real_escape_string($title('Inverted')) . "', copie_totali = 1, copie_disponibili = 1");
$db->query("INSERT INTO libri_autori (libro_id, autore_id, ruolo) VALUES (" . (int) $db->insert_id . ", {$annaId}, 'principale')");
$import([$row(['Title' => $title('Inverted'), 'Primary Author' => "Bianchi, {$prefix}Anna"])]);
$t->check(count($one('Inverted')) === 1, '"Surname, Name" is the same author as "Name Surname"', (string) count($one('Inverted')));

$t->section('another edition');
$import([$row(['Title' => $title('Coded A'), 'ISBNs' => $isbn13(3), 'Primary Author' => $author])]);
$t->check(array_column($one('Coded A'), 'isbn13') === [$isbn13(1), $isbn13(3)], 'a row with another ISBN is a new book, and the first keeps its own', json_encode(array_column($one('Coded A'), 'isbn13')));
$import([$row(['Title' => $title('Bare'), 'ISBNs' => $isbn13(4), 'Primary Author' => "{$author} Mario"])]);
$t->check(array_column($one('Bare'), 'isbn13') === [$isbn13(4)], 'a book without an ISBN takes the one of the file', json_encode(array_column($one('Bare'), 'isbn13')));
$import([$row(['Title' => $title('Bare'), 'Primary Author' => "{$author} Mario", 'Page Count' => '321'])]);
$t->check(array_column($one('Bare'), 'isbn13') === [$isbn13(4), null] && (int) $one('Bare')[0]['numero_pagine'] !== 321, 'a row without an ISBN never writes on a book that has one', json_encode($one('Bare')));
$mixed = [
    $row(['Title' => $title('Known'), 'Primary Author' => $author, 'Page Count' => '200']),
    $row(['Title' => $title('Known'), 'ISBNs' => $isbn13(7), 'Primary Author' => $author, 'Page Count' => '100']),
];
$import([$row(['Title' => $title('Known'), 'ISBNs' => $isbn13(7), 'Primary Author' => $author, 'Page Count' => '50'])]);
foreach (['once', 'started again'] as $when) {
    $import($mixed);
    $t->check(array_map(static fn (array $b): array => [$b['isbn13'], (int) $b['numero_pagine']], $one('Known')) === [[$isbn13(7), 100], [null, 200]], "each row keeps to its own book, {$when}", json_encode($one('Known')));
}
$db->query("INSERT INTO libri SET titolo = '" . $db->real_escape_string($title('Coded B')) . "', copie_totali = 1, copie_disponibili = 1");
$plainId = (int) $db->insert_id;
$db->query("INSERT INTO libri_autori (libro_id, autore_id, ruolo) SELECT {$plainId}, autore_id, 'principale' FROM libri_autori WHERE libro_id = " . (int) $one('Coded B')[0]['id']);
$import([$row(['Title' => $title('Coded B'), 'Primary Author' => $author, 'Page Count' => '55'])]);
$t->check((int) $book($plainId)['numero_pagine'] === 55 && count($one('Coded B')) === 2, 'between two editions, a row without an ISBN goes to the one without');

$t->section('what stays a new book');
[$translated, $translatedTitle] = $mkBook('Translated', ['numero_pagine' => '10']);
foreach (['Alice' => 'principale', 'Bob' => 'traduttore'] as $name => $role) {
    $db->query("INSERT INTO autori (nome) VALUES ('" . $db->real_escape_string("{$prefix} {$name}") . "')");
    $db->query("INSERT INTO libri_autori (libro_id, autore_id, ruolo) VALUES ({$translated}, {$db->insert_id}, '{$role}')");
}
$got = $import([$row(['Title' => $translatedTitle, 'Primary Author' => "{$prefix} Bob", 'Page Count' => '20'])]);
$t->check($got['imported'] === 1 && (int) $book($translated)['numero_pagine'] === 10, 'the same title by the translator of the other', json_encode($got));
$got = $import([$row(['Title' => $title('Coded A'), 'Primary Author' => $author, 'Page Count' => '999'])]);
$t->check($got['imported'] === 1 && count($one('Coded A')) === 3, 'a row without an ISBN when two editions have one: nothing says which', json_encode($got));
$import([$row(['Title' => $title('No author')])]);
$import([$row(['Title' => $title('No author')])]);
$t->check(count($one('No author')) === 2, 'a title without an author', (string) count($one('No author')));
$import([$row(['Title' => $title('Foreign id'), 'Primary Author' => "{$prefix} Verdi"])]);
$t->check(count($one('Foreign id')) === 2, 'the same title by another author', (string) count($one('Foreign id')));
$db->query("UPDATE libri SET deleted_at = NOW() WHERE deleted_at IS NULL AND titolo = '" . $db->real_escape_string($title('Inverted')) . "'");
$import([$row(['Title' => $title('Inverted'), 'Primary Author' => "Bianchi, {$prefix}Anna"])]);
$t->check(count($one('Inverted')) === 1, 'the title of a deleted book', (string) count($one('Inverted')));

$t->finish();
