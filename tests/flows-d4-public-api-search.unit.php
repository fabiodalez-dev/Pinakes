<?php
declare(strict_types=1);

/**
 * Public API — /api/public/books/search: bounded work, unchanged answer.
 *
 * The endpoint ran, for EVERY book of the page, one query for the authors,
 * one for the loan, `SHOW TABLES LIKE 'recensioni'` plus one for the reviews,
 * and one for the reservations: about five statements per book, up to 251 for
 * one request, on a route with no rate limit at all (an invalid key was not
 * throttled either).
 *
 *   A. Shape. The JSON is the documented one (docs/api.MD), key by key and in
 *      the same order: the internal acquisition fields (prezzo,
 *      data_acquisizione, tipo_acquisizione, numero_inventario) and the
 *      authors' life dates are part of the contract and stay. Values are
 *      checked against the fixture: authors in credit order, only the latest
 *      active loan, only approved reviews, the active reservations counted.
 *   B. Work. The number of statements does not depend on how many books match.
 *   C. Limit. The route is rate limited per client, wrong keys included.
 *   D. A soft-deleted book is never returned.
 *
 * Drives the real application (web.php, ApiKeyMiddleware included) in process.
 *
 * Run: php tests/flows-d4-public-api-search.unit.php
 */

require __DIR__ . '/helpers/flows-d4-harness.php';

use App\Models\ApiKeyRepository;
use App\Support\RateLimiter;

$db = D4::db();
$run = bin2hex(random_bytes(4));
$prefix = "zzd4api{$run}";
$apiRow = D4::settingRow($db, 'api', 'enabled');
$ids = ['libri' => [], 'autori' => [], 'editori' => [], 'generi' => [], 'utenti' => [], 'api_keys' => []];
$limiterKeys = [];

$BOOK_KEYS = ['id', 'titolo', 'sottotitolo', 'isbn10', 'isbn13', 'ean', 'issn', 'data_acquisizione', 'data_pubblicazione',
    'tipo_acquisizione', 'copertina_url', 'descrizione', 'parole_chiave', 'formato', 'tipo_media', 'peso', 'dimensioni',
    'prezzo', 'numero_pagine', 'traduttore', 'illustratore', 'curatore', 'collana', 'numero_serie', 'copie_totali',
    'copie_disponibili', 'numero_inventario', 'classificazione_dewey', 'file_url', 'audio_url', 'collocazione', 'stato',
    'created_at', 'updated_at', 'editore', 'genere', 'autori', 'prestito', 'recensioni', 'prenotazioni_attive'];
$AUTHOR_KEYS = ['id', 'nome', 'display_name', 'pseudonimo', 'ruolo', 'biografia', 'data_nascita', 'data_morte', 'nazionalita'];
$LOAN_KEYS = ['id', 'data_prestito', 'data_scadenza', 'data_restituzione', 'stato', 'attivo'];
$REVIEW_KEYS = ['id', 'stelle', 'voto', 'titolo', 'descrizione', 'testo', 'created_at', 'utente'];

$search = static function (array $query, string $key, string $ip = '198.51.100.200') use ($db, &$limiterKeys): array {
    $limiterKeys[RateLimiter::clientKey($ip) . ':public_api_search'] = true;
    $limiterKeys[RateLimiter::clientKey($ip) . ':/api/public/books/search'] = true;
    $before = $db->statements;
    $response = D4::request($db, 'GET', '/api/public/books/search', $query, null, ['X-API-Key' => $key], ['REMOTE_ADDR' => $ip]);
    return [
        'status' => $response->getStatusCode(),
        'json' => json_decode((string) $response->getBody(), true),
        'statements' => $db->statements - $before,
    ];
};

try {
    D4::setSetting($db, 'api', 'enabled', '1');
    $key = (new ApiKeyRepository($db))->create($prefix . ' key');
    $ids['api_keys'][] = $key['id'];

    // ── Fixture ─────────────────────────────────────────────────────────────
    $db->query("INSERT INTO editori (nome, indirizzo, sito_web) VALUES ('{$prefix} Editore', 'Via Roma 1', 'https://publisher.example')");
    $publisherId = (int) $db->insert_id;
    $ids['editori'][] = $publisherId;
    $db->query("INSERT INTO generi (nome) VALUES ('{$prefix} Genere')");
    $parentGenre = (int) $db->insert_id;
    $ids['generi'][] = $parentGenre;
    $db->query("INSERT INTO generi (nome, parent_id) VALUES ('{$prefix} Sotto', {$parentGenre})");
    $genreId = (int) $db->insert_id;
    array_unshift($ids['generi'], $genreId);

    $mkAuthor = static function (string $name, ?string $pseudonym, ?string $born, ?string $died) use ($db, &$ids): int {
        $stmt = $db->prepare('INSERT INTO autori (nome, pseudonimo, biografia, data_nascita, data_morte, `nazionalità`) VALUES (?, ?, ?, ?, ?, ?)');
        $bio = 'Bio di ' . $name;
        $nat = 'Italiana';
        $stmt->bind_param('ssssss', $name, $pseudonym, $bio, $born, $died, $nat);
        $stmt->execute();
        $stmt->close();
        $ids['autori'][] = (int) $db->insert_id;
        return (int) $db->insert_id;
    };
    $shared = $mkAuthor("{$prefix} Condiviso", null, '1901-02-03', '1980-04-05');
    $second = $mkAuthor("{$prefix} Secondo", "{$prefix} Pseudonimo", '1950-06-07', null);
    $translator = $mkAuthor("{$prefix} Traduttrice", null, null, null);

    $mkUser = static function (string $tag) use ($db, $prefix, $run, &$ids): int {
        $email = "{$prefix}-{$tag}@example.invalid";
        $card = strtoupper(substr("D4{$run}{$tag}", 0, 20));
        $stmt = $db->prepare("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, email_verificata) VALUES (?, ?, ?, ?, 'x', 'attivo', 'standard', 1)");
        $nome = 'Lettore' . $tag;
        $cognome = $prefix;
        $stmt->bind_param('ssss', $card, $nome, $cognome, $email);
        $stmt->execute();
        $stmt->close();
        $ids['utenti'][] = (int) $db->insert_id;
        return (int) $db->insert_id;
    };
    $u1 = $mkUser('a');
    $u2 = $mkUser('b');
    $u3 = $mkUser('c');

    $mkBook = static function (int $n, array $extra = []) use ($db, $prefix, &$ids): int {
        $title = sprintf('%s Libro %02d', $prefix, $n);
        $stmt = $db->prepare("INSERT INTO libri (titolo, stato, copie_totali, copie_disponibili) VALUES (?, 'disponibile', 2, 2)");
        $stmt->bind_param('s', $title);
        $stmt->execute();
        $stmt->close();
        $id = (int) $db->insert_id;
        $ids['libri'][] = $id;
        foreach ($extra as $column => $value) {
            $stmt = $db->prepare("UPDATE libri SET `{$column}` = ? WHERE id = ?");
            $stmt->bind_param('si', $value, $id);
            $stmt->execute();
            $stmt->close();
        }
        return $id;
    };
    $link = static function (int $book, int $author, string $role, int $order) use ($db): void {
        $stmt = $db->prepare('INSERT INTO libri_autori (libro_id, autore_id, ruolo, ordine_credito) VALUES (?, ?, ?, ?)');
        $stmt->bind_param('iisi', $book, $author, $role, $order);
        $stmt->execute();
        $stmt->close();
    };

    // The rich book: every related collection populated.
    $rich = $mkBook(1, [
        'sottotitolo' => 'Un sottotitolo', 'isbn13' => '979' . substr(str_pad((string) hexdec($run), 10, '0', STR_PAD_LEFT), -10),
        'data_acquisizione' => '2024-10-15', 'tipo_acquisizione' => 'Acquisto', 'prezzo' => '25.99',
        'numero_inventario' => "{$prefix}-INV", 'numero_pagine' => '320', 'peso' => '0.45',
        'collocazione' => 'A.2.15', 'classificazione_dewey' => '851', 'descrizione' => '<p>Descrizione</p>',
        'editore_id' => (string) $publisherId, 'genere_id' => (string) $genreId,
    ]);
    $link($rich, $translator, 'traduttore', 0);
    $link($rich, $second, 'co-autore', 1);
    $link($rich, $shared, 'principale', 0);
    $db->query("INSERT INTO prestiti (libro_id, utente_id, data_prestito, data_scadenza, stato, attivo) VALUES ({$rich}, {$u1}, '2026-01-10', '2026-01-24', 'in_corso', 1)");
    $db->query("INSERT INTO prestiti (libro_id, utente_id, data_prestito, data_scadenza, stato, attivo) VALUES ({$rich}, {$u2}, '2026-03-01', '2026-03-15', 'in_corso', 1)");
    $latestLoan = (int) $db->insert_id;
    $db->query("INSERT INTO prestiti (libro_id, utente_id, data_prestito, data_scadenza, data_restituzione, stato, attivo) VALUES ({$rich}, {$u3}, '2026-05-01', '2026-05-15', '2026-05-10', 'restituito', 0)");
    $db->query("INSERT INTO recensioni (libro_id, utente_id, stelle, titolo, descrizione, stato, created_at) VALUES ({$rich}, {$u1}, 5, 'Ottimo', 'Da leggere', 'approvata', '2026-02-01 10:00:00')");
    $oldReview = (int) $db->insert_id;
    $db->query("INSERT INTO recensioni (libro_id, utente_id, stelle, titolo, descrizione, stato, created_at) VALUES ({$rich}, {$u2}, 3, 'Discreto', 'Così così', 'approvata', '2026-04-01 10:00:00')");
    $newReview = (int) $db->insert_id;
    $db->query("INSERT INTO recensioni (libro_id, utente_id, stelle, titolo, descrizione, stato) VALUES ({$rich}, {$u3}, 1, 'Nascosta', 'In attesa', 'pendente')");
    $db->query("INSERT INTO prenotazioni (libro_id, utente_id, stato) VALUES ({$rich}, {$u2}, 'attiva')");
    $db->query("INSERT INTO prenotazioni (libro_id, utente_id, stato) VALUES ({$rich}, {$u3}, 'attiva')");
    $db->query("INSERT INTO prenotazioni (libro_id, utente_id, stato) VALUES ({$rich}, {$u1}, 'annullata')");

    // The bare book: nothing related but the shared author.
    $bare = $mkBook(2);
    $link($bare, $shared, 'principale', 0);
    // A soft-deleted one by the same author.
    $deleted = $mkBook(3);
    $link($deleted, $shared, 'principale', 0);
    $db->query("UPDATE libri SET deleted_at = NOW() WHERE id = {$deleted}");

    // ── A. Shape ────────────────────────────────────────────────────────────
    D4::section('A. The answer is the documented one, key by key');
    $r = $search(['author' => "{$prefix} Condiviso"], $key['api_key']);
    $json = $r['json'];
    D4::check($r['status'] === 200 && is_array($json), 'the search answers 200 JSON', 'status ' . $r['status']);
    D4::check(is_array($json) && array_keys($json) === ['results', 'count', 'api_key_name'], 'envelope keys: results, count, api_key_name', json_encode(array_keys((array) $json)));
    D4::check(($json['count'] ?? null) === 2 && ($json['api_key_name'] ?? null) === $prefix . ' key', 'count and key name', json_encode([$json['count'] ?? null, $json['api_key_name'] ?? null]));
    $byId = [];
    foreach ($json['results'] ?? [] as $row) {
        $byId[$row['id']] = $row;
    }
    $richRow = $byId[$rich] ?? [];
    $bareRow = $byId[$bare] ?? [];
    D4::check(array_keys($richRow) === $BOOK_KEYS, 'a book carries exactly the documented keys, in order', json_encode(array_diff($BOOK_KEYS, array_keys($richRow))) . json_encode(array_diff(array_keys($richRow), $BOOK_KEYS)));
    D4::check(array_keys($bareRow) === $BOOK_KEYS, 'a book with nothing related carries the same keys');

    $stored = $db->query("SELECT created_at, updated_at, isbn13 FROM libri WHERE id = {$rich}")->fetch_assoc();
    $expectedScalars = [
        'id' => $rich, 'titolo' => "{$prefix} Libro 01", 'sottotitolo' => 'Un sottotitolo', 'isbn10' => null,
        'isbn13' => $stored['isbn13'], 'ean' => null, 'data_acquisizione' => '2024-10-15',
        'tipo_acquisizione' => 'Acquisto', 'descrizione' => '<p>Descrizione</p>', 'tipo_media' => 'libro',
        'peso' => 0.45, 'prezzo' => 25.99, 'numero_pagine' => 320, 'copie_totali' => 2, 'copie_disponibili' => 2,
        'numero_inventario' => "{$prefix}-INV", 'classificazione_dewey' => '851', 'file_url' => null, 'audio_url' => null,
        'collocazione' => 'A.2.15', 'stato' => 'disponibile', 'created_at' => $stored['created_at'], 'updated_at' => $stored['updated_at'],
    ];
    foreach ($expectedScalars as $field => $value) {
        D4::check(array_key_exists($field, $richRow) && $richRow[$field] === $value, "book.{$field}", json_encode($richRow[$field] ?? '(missing)') . ' != ' . json_encode($value));
    }
    D4::check(($richRow['editore'] ?? null) === ['id' => $publisherId, 'nome' => "{$prefix} Editore", 'indirizzo' => 'Via Roma 1', 'sito_web' => 'https://publisher.example'], 'book.editore', json_encode($richRow['editore'] ?? null));
    D4::check(($richRow['genere'] ?? null) === ['id' => $genreId, 'nome' => "{$prefix} Sotto", 'parent_id' => $parentGenre, 'parent_nome' => "{$prefix} Genere"], 'book.genere', json_encode($richRow['genere'] ?? null));

    $authors = $richRow['autori'] ?? [];
    D4::check(array_column($authors, 'id') === [$shared, $second, $translator], 'authors in role then credit order', json_encode(array_column($authors, 'id')));
    D4::check(isset($authors[0]) && array_keys($authors[0]) === $AUTHOR_KEYS, 'an author carries exactly the documented keys, in order', json_encode(array_keys($authors[0] ?? [])));
    D4::check(($authors[0] ?? null) === [
        'id' => $shared, 'nome' => "{$prefix} Condiviso", 'display_name' => "{$prefix} Condiviso", 'pseudonimo' => null,
        'ruolo' => 'principale', 'biografia' => "Bio di {$prefix} Condiviso", 'data_nascita' => '1901-02-03',
        'data_morte' => '1980-04-05', 'nazionalita' => 'Italiana',
    ], 'the first author, value by value (life dates included)', json_encode($authors[0] ?? null));
    D4::check(($authors[1]['pseudonimo'] ?? null) === "{$prefix} Pseudonimo" && ($authors[1]['ruolo'] ?? null) === 'co-autore'
        && ($authors[1]['data_nascita'] ?? null) === '1950-06-07' && array_key_exists('data_morte', $authors[1] ?? []) && $authors[1]['data_morte'] === null
        && ($authors[1]['display_name'] ?? '') === \App\Support\AuthorName::display(['nome' => "{$prefix} Secondo", 'pseudonimo' => "{$prefix} Pseudonimo"]),
        'the second author: pseudonym, role, display name', json_encode($authors[1] ?? null));

    D4::check(($richRow['prestito'] ?? null) === ['id' => $latestLoan, 'data_prestito' => '2026-03-01', 'data_scadenza' => '2026-03-15', 'data_restituzione' => null, 'stato' => 'in_corso', 'attivo' => true],
        'book.prestito is the latest active loan, with the documented keys', json_encode($richRow['prestito'] ?? null));
    D4::check(isset($richRow['prestito']) && array_keys($richRow['prestito']) === $LOAN_KEYS, 'the loan identifies no borrower');

    $reviews = $richRow['recensioni'] ?? [];
    D4::check(array_column($reviews, 'id') === [$newReview, $oldReview], 'only approved reviews, newest first', json_encode(array_column($reviews, 'id')));
    D4::check(($reviews[0] ?? null) === [
        'id' => $newReview, 'stelle' => 3, 'voto' => 3, 'titolo' => 'Discreto', 'descrizione' => 'Così così', 'testo' => 'Così così',
        'created_at' => '2026-04-01 10:00:00', 'utente' => ['nome' => 'Lettoreb', 'cognome' => $prefix],
    ], 'a review, value by value', json_encode($reviews[0] ?? null));
    D4::check(isset($reviews[0]) && array_keys($reviews[0]) === $REVIEW_KEYS, 'a review carries exactly the documented keys');
    D4::check(($richRow['prenotazioni_attive'] ?? null) === 2, 'book.prenotazioni_attive counts the active ones', json_encode($richRow['prenotazioni_attive'] ?? null));

    D4::check(($bareRow['autori'][0]['id'] ?? null) === $shared && count($bareRow['autori'] ?? []) === 1, 'the bare book has its one author');
    D4::check(array_key_exists('prestito', $bareRow) && $bareRow['prestito'] === null, 'the bare book: prestito is null');
    D4::check(($bareRow['recensioni'] ?? null) === [], 'the bare book: recensioni is an empty list');
    D4::check(($bareRow['prenotazioni_attive'] ?? null) === 0, 'the bare book: prenotazioni_attive is 0');
    D4::check(array_key_exists('editore', $bareRow) && $bareRow['editore'] === null && $bareRow['genere'] === null, 'the bare book: editore and genere are null');
    D4::check(array_key_exists('prezzo', $bareRow) && $bareRow['prezzo'] === null && $bareRow['numero_pagine'] === null, 'the bare book: nullable numbers stay null');

    $one = $search(['isbn13' => $stored['isbn13']], $key['api_key']);
    D4::check(($one['json']['count'] ?? null) === 1 && ($one['json']['results'][0] ?? null) === $richRow, 'the same book found by ISBN is the same object');
    $none = $search([], $key['api_key']);
    D4::check($none['status'] === 400 && isset($none['json']['error']), 'no parameter is still a 400');

    // ── D. Soft delete ──────────────────────────────────────────────────────
    D4::section('D. A soft-deleted book is never returned');
    D4::check(!isset($byId[$deleted]), 'the deleted book of the same author is absent');

    // ── B. Work ─────────────────────────────────────────────────────────────
    D4::section('B. The statements do not grow with the number of books');
    // Measured on a second call: the first one also pays the per-process schema probes.
    $two = $search(['author' => "{$prefix} Condiviso"], $key['api_key'])['statements'];
    for ($n = 10; $n < 30; $n++) {
        $id = $mkBook($n);
        $link($id, $shared, 'principale', 0);
        $db->query("INSERT INTO prenotazioni (libro_id, utente_id, stato) VALUES ({$id}, {$u1}, 'attiva')");
    }
    $many = $search(['author' => "{$prefix} Condiviso"], $key['api_key']);
    D4::check(($many['json']['count'] ?? null) === 22, '22 books match now', json_encode($many['json']['count'] ?? null));
    D4::check($many['statements'] === $two, "22 books cost the same statements as 2 ({$two})", "22 books: {$many['statements']}");
    D4::check($many['statements'] <= 12, 'and the whole request stays within a dozen statements', (string) $many['statements']);
    $all = array_column($many['json']['results'] ?? [], null, 'id');
    D4::check(($all[$rich] ?? null) === $richRow, 'in the larger page the rich book is unchanged, field by field');
    $lastBook = end($ids['libri']);
    D4::check(($all[$lastBook]['prenotazioni_attive'] ?? null) === 1 && ($all[$lastBook]['autori'][0]['id'] ?? null) === $shared, 'each book of the page gets its own related rows');

    // ── C. Limit ────────────────────────────────────────────────────────────
    D4::section('C. The route is rate limited per client');
    $statuses = [];
    for ($i = 0; $i < 140; $i++) {
        $statuses[] = $search(['isbn13' => '0000000000000'], $key['api_key'], '198.51.100.201')['status'];
        if (end($statuses) === 429) {
            break;
        }
    }
    D4::check($statuses[0] === 200, 'the first request is served', (string) $statuses[0]);
    D4::check(end($statuses) === 429, 'a burst from one address ends in 429', 'after ' . count($statuses) . ' requests: ' . end($statuses));
    D4::check(count($statuses) > 30, 'an ordinary integration (30 requests in a row) is not throttled', 'throttled after ' . count($statuses));
    $statuses = [];
    for ($i = 0; $i < 140; $i++) {
        $statuses[] = $search(['isbn13' => '0000000000000'], 'pk_wrong_' . $run, '198.51.100.202')['status'];
        if (end($statuses) === 429) {
            break;
        }
    }
    D4::check($statuses[0] === 401 && end($statuses) === 429, 'guessing keys is throttled as well', $statuses[0] . ' … ' . end($statuses));
    D4::check($search(['isbn13' => '0000000000000'], $key['api_key'], '198.51.100.203')['status'] === 200, 'another address is not affected');
} finally {
    foreach (array_keys($limiterKeys) as $k) {
        RateLimiter::reset($k);
    }
    foreach ($ids['libri'] as $id) {
        $db->query("DELETE FROM prenotazioni WHERE libro_id = {$id}");
        $db->query("DELETE FROM recensioni WHERE libro_id = {$id}");
        $db->query("DELETE FROM prestiti WHERE libro_id = {$id}");
        $db->query("DELETE FROM libri_autori WHERE libro_id = {$id}");
        $db->query("DELETE FROM libri WHERE id = {$id}");
    }
    foreach (['autori', 'editori', 'generi', 'utenti', 'api_keys'] as $table) {
        foreach ($ids[$table] as $id) {
            $db->query("DELETE FROM {$table} WHERE id = {$id}");
        }
    }
    D4::restoreSetting($db, 'api', 'enabled', $apiRow);
    $db->close();
}

D4::finish();
