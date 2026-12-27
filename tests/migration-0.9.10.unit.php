<?php
declare(strict_types=1);

/**
 * migrate_0.9.10.sql: libri.isbn_set, the ISBN of a multi-volume set (#427).
 *
 * Runs the REAL migration file, split the way the Updater splits it, on a
 * sandbox database whose `libri` is the schema.sql table without the new
 * column and key. Asserts that the result equals a fresh install, that stored
 * books survive, that two volumes can share the code while isbn13 stays
 * unique, and that a second run (or one after a half-applied one) is a no-op.
 *
 * The sandbox (E2E_MIG_DB, default "<DB_NAME>_migtest_isbnset") is created if
 * missing; only its `libri` table is dropped, never the database.
 * Run: php tests/migration-0.9.10.unit.php
 */

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$root = dirname(__DIR__);

$current = (string) $db->query('SELECT DATABASE()')->fetch_row()[0];
$sandbox = getenv('E2E_MIG_DB') ?: $current . '_migtest_isbnset';
if (preg_match('/^[A-Za-z0-9_]+$/', $sandbox) !== 1 || $sandbox === $current) {
    fwrite(STDERR, "invalid sandbox name\n");
    exit(1);
}

$file = $root . '/installer/database/migrations/migrate_0.9.10.sql';
$migration = (string) file_get_contents($file);
$schema = (string) file_get_contents($root . '/installer/database/schema.sql');
if ($migration === '' || preg_match('/CREATE TABLE `libri` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $m) !== 1) {
    fwrite(STDERR, "migration or libri definition not found\n");
    exit(1);
}
$freshLibri = $m[0];
$oldLibri = (string) preg_replace('/^\s*(`isbn_set`|KEY `idx_libri_isbn_set`) [^\n]*\n/m', '', $freshLibri);

$db->query("CREATE DATABASE IF NOT EXISTS `{$sandbox}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($sandbox);
$t->onCleanup(static function () use ($db, $sandbox, $current): void {
    $db->select_db($sandbox);
    $db->query('DROP TEMPORARY TABLE IF EXISTS `languages`');
    $db->query('DROP TABLE IF EXISTS `publisher_profiles`');
    $db->query('DROP TABLE IF EXISTS `media_details`');
    $db->query('DROP TABLE IF EXISTS `curated_paths`');
    $db->query('DROP TABLE IF EXISTS `series_reviews`');
    $db->query('DROP TABLE IF EXISTS `reader_items`');
    $db->query('DROP TABLE IF EXISTS `enrichment_progress`');
    $db->query('DROP TABLE IF EXISTS `reader_journal`');
    $db->query('DROP TABLE IF EXISTS `libri`');
    $db->select_db($current);
});
// libri references tables the sandbox does not need.
$db->query('SET FOREIGN_KEY_CHECKS = 0');

$install = static function (string $libri) use ($db): void {
    $db->query('DROP TABLE IF EXISTS `libri`');
    $db->query($libri);
};
$migrate = static function () use ($db, $migration): void {
    $sql = implode("\n", array_filter(explode("\n", $migration), static fn (string $l): bool => !str_starts_with(trim($l), '--')));
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') {
            $result = $db->query($statement);
            if ($result instanceof mysqli_result) {
                $result->free();
            }
        }
    }
};
$definition = static fn (): string => (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $db->query('SHOW CREATE TABLE `libri`')->fetch_row()[1]);
$sorted = static function (string $ddl): array {
    $lines = array_map(static fn (string $l): string => rtrim(trim($l), ','), explode("\n", $ddl));
    sort($lines);
    return $lines;
};

$t->section('fresh install');
$install($freshLibri);
$expected = $definition();
$t->check(str_contains($expected, '`isbn_set` varchar(20)') && str_contains($expected, 'KEY `idx_libri_isbn_set`'), 'schema.sql has the column and its key');
$t->check(!str_contains($expected, 'UNIQUE KEY `idx_libri_isbn_set`'), 'the key is not unique');

$t->section('upgrade');
// A temporary copy shadows any local languages table for this connection.
$db->query("CREATE TEMPORARY TABLE `languages` LIKE `{$current}`.`languages`");
$install($oldLibri);
$t->check(!str_contains($definition(), 'isbn_set'), 'the old table has neither');
$db->query("INSERT INTO libri (titolo, isbn13) VALUES ('Old book', '9788804562627')");
$oldId = (int) $db->insert_id;
$migrate();
$t->check($sorted($definition()) === $sorted($expected), 'the migrated table equals a fresh one', implode(' | ', array_diff($sorted($expected), $sorted($definition()))));
$columns = array_column($db->query('SHOW COLUMNS FROM libri')->fetch_all(MYSQLI_ASSOC), 'Field');
$t->check($columns[array_search('isbn_set', $columns, true) - 1] === 'ean', 'the column comes after ean');
// CI-SOFT-DELETE-EXEMPT: sandbox table, rows made by this test.
$row = $db->query("SELECT titolo, isbn13, isbn_set FROM libri WHERE id = {$oldId} AND deleted_at IS NULL")->fetch_assoc();
$t->check($row === ['titolo' => 'Old book', 'isbn13' => '9788804562627', 'isbn_set' => null], 'a stored book is unchanged and has no set ISBN', json_encode($row));

$t->section('what the column is for');
$db->query("INSERT INTO libri (titolo, isbn_set) VALUES ('Vol. 1', '9780306406157'), ('Vol. 2', '9780306406157')");
$count = (int) $db->query("SELECT COUNT(*) FROM libri WHERE isbn_set = '9780306406157' AND deleted_at IS NULL")->fetch_row()[0];
$t->check($count === 2, 'two volumes share the ISBN of the set');
try {
    $db->query("INSERT INTO libri (titolo, isbn13) VALUES ('Copy', '9788804562627')");
    $unique = false;
} catch (mysqli_sql_exception $e) {
    $unique = $e->getCode() === 1062;
}
$t->check($unique, 'isbn13 is still unique');

$t->section('optional language');
$language = static fn (): array => $db->query("SELECT is_default, is_active, translation_file FROM languages WHERE code='ru_RU'")->fetch_assoc();
$ru = $language();
$t->check(!(int) $ru['is_active'] && !(int) $ru['is_default'] && $ru['translation_file'] === 'locale/ru_RU.json',
    'upgrade offers Russian without enabling it');
$db->query("UPDATE languages SET is_active=1, translation_file='locale/custom.json' WHERE code='ru_RU'");
$custom = $language();

$t->section('publisher profiles');
App\Support\PublisherProfile::save($db, 1, 'First', 'sample');
App\Support\PublisherProfile::save($db, 1, 'Revised', null);
$t->check(App\Support\PublisherProfile::read($db, 1) === ['public_description' => 'Revised', 'logo_png' => 'sample'], 'editing text preserves the logo');
App\Support\PublisherProfile::save($db, 1, 'Revised', '');
$t->check(App\Support\PublisherProfile::read($db, 1)['logo_png'] === '', 'explicit removal clears the logo');

$t->section('media details');
foreach (App\Support\MediaDetails::profiles() as $profile => $name) {
    $values = [];
    foreach (App\Support\MediaDetails::definitions() as $key => [$types]) {
        if (str_contains($types, $profile)) {
            $values[$key] = 'Test ' . $key;
        }
    }
    App\Support\MediaDetails::save($db, $oldId, ['details_profile' => $profile, 'details_fields' => $values]);
    $saved = App\Support\MediaDetails::read($db, $oldId);
    $public = App\Support\MediaDetails::read($db, $oldId, true)['values'];
    $t->check($saved['profile'] === $profile && !array_diff_assoc($values, $saved['values']), "edit profile $profile");
    unset($values['seriale']);
    $t->check($public === $values, "public fields for $profile, without serial numbers");
}
$cell = json_encode($saved, JSON_THROW_ON_ERROR);
App\Support\MediaDetails::importCell($db, $oldId, '');
$t->check(App\Support\MediaDetails::read($db, $oldId) === $saved, 'missing CSV column preserves manual values');
App\Support\MediaDetails::save($db, $oldId, ['details_profile' => 'L', 'details_fields' => ['indice' => 'changed']]);
App\Support\MediaDetails::importCell($db, $oldId, $cell);
$t->check(App\Support\MediaDetails::read($db, $oldId) === $saved, 'staff CSV restores profile and fields from every material');
try {
    App\Support\MediaDetails::importCell($db, $oldId, '{"profile":"L","values":{"unknown":"x"}}');
    $t->check(false, 'unknown keys rejected');
} catch (InvalidArgumentException $e) {
    $t->check(App\Support\MediaDetails::read($db, $oldId) === $saved, 'unknown keys rejected without writes');
}
$multiline = str_repeat("é\r\n", 1999) . 'ab';
App\Support\MediaDetails::save($db, $oldId, ['details_profile' => 'L', 'details_fields' => ['indice' => $multiline]]);
$t->check(App\Support\MediaDetails::read($db, $oldId)['values']['indice'] === str_replace("\r", '', $multiline), 'full-length multiline index is preserved');
try {
    App\Support\MediaDetails::save($db, $oldId, ['details_profile' => 'L', 'details_fields' => ['indice' => $multiline . 'c']]);
    $t->check(false, 'oversize field rejected');
} catch (InvalidArgumentException $e) {
    $t->check(mb_strlen(App\Support\MediaDetails::read($db, $oldId)['values']['indice']) === 4000, 'oversize field does not replace existing text');
}

$t->section('reader lists, saved searches and quotations');
$items = new App\Services\ReaderItems($db, 1);
$stranger = new App\Services\ReaderItems($db, 2);
$list = ['kind' => 'list', 'book' => $oldId, 'label' => 'List'];
$t->check($items->submit($list) && $items->submit($list) && count($items->entries()) === 1, 'adding the same title twice creates a single entry');
$itemId = $items->entries()[0]['id'];
$t->check(!$stranger->entries() && !$stranger->submit(['remove' => $itemId]), 'only the owner can see and remove an item');
$t->check($items->submit(['remove' => $itemId]) && !$items->entries(), 'owner removes an item');
$search = ['kind' => 'search', 'label' => 'Search'];
$t->check(!$items->submit($search + ['value' => 'redirect=https://example.com']), 'a redirect is not a saved search');
$t->check($items->submit($search + ['value' => 'q=Eco&redirect=other']) && $items->entries()[0]['value_text'] === 'q=Eco', 'only public filters survive');
$t->check($items->submit(['kind' => 'quote', 'value' => $multiline] + $list) && !$stranger->entries(), 'private multiline quotation');
$t->section('curated reading lists');
$db->query("CREATE TEMPORARY TABLE editori LIKE `{$current}`.`editori`");
$paths = new App\Services\CuratedPaths($db);
$draft = ['title' => 'Travel', 'entries' => ['book:' . $oldId, 'book:' . $oldId]];
$path = $paths->save($draft);
$t->check($path && !$paths->read($path) && !$paths->listing(), 'draft invisible to visitors, including by direct link');
$publish = ['id' => $path, 'revision' => 1, 'action' => 'publish'] + $draft;
$t->check($paths->save($publish) === $path && count($paths->read($path)['entries']) === 1, 'explicit publication deduplicates entries');
$t->check($paths->save($publish) === null, 'stale edit does not overwrite a newer revision');
$t->check($paths->save(['entries' => ['book:0']] + $draft) === null, 'unknown record rejected');
$t->check($paths->save(['id' => $path, 'revision' => 2] + $draft) === $path && !$paths->read($path), 'withdrawn list is private again');
$t->section('reader journal');
$reader = new App\Services\ReaderJournal($db, 1);
$other = new App\Services\ReaderJournal($db, 2);
$entry = ['book' => $oldId, 'session' => 1, 'state' => 'reading', 'unit' => 'pages', 'progress' => '33', 'note' => 'private'];
$t->check($reader->save($entry), 'page 33 without a total');
$t->check($reader->save(['note' => $multiline] + $entry) && $reader->entries()[0]['note'] === str_replace("\r", '', $multiline), 'full-length multiline note');
$t->check(!$other->entries(), 'notes never cross readers');
$t->check(!$reader->save(['unit' => 'percent', 'progress' => '101'] + $entry), 'percentage limited to 100');
$db->query("UPDATE libri SET numero_pagine = 170 WHERE id = {$oldId} AND deleted_at IS NULL");
$record = $reader->entries()[0];
$t->check((int) $record['progress'] === 33 && $reader::total('pages', $record) === 170, 'total added later');
$t->check($reader->save(['state' => 'finished'] + $entry), 'finish the first reading');
$db->query("UPDATE libri SET numero_pagine = 30 WHERE id = {$oldId} AND deleted_at IS NULL");
$t->check(!$reader->save($entry), 'normal saves respect a corrected page count');
$t->check($reader->save(['action' => 'restart'] + $entry) && $reader->entries()[0]['progress'] === null, 'restart discards the obsolete position');
$t->check(!$reader->save(['action' => 'restart'] + $entry), 'stale repeat does not duplicate sessions');
$t->section('run again');
$before = $definition();
$migrate();
$count = (int) $db->query("SELECT COUNT(*) FROM libri WHERE isbn_set = '9780306406157' AND deleted_at IS NULL")->fetch_row()[0];
$t->check($definition() === $before && $count === 2, 'a second run changes nothing');
$db->query('ALTER TABLE libri DROP KEY idx_libri_isbn_set');
$migrate();
$t->check($sorted($definition()) === $sorted($expected), 'a run that stopped after the column gets the key');

$t->check(count($reader->entries()) === 2, 'reading history survives the second migration');
$t->check($language() === $custom, 'upgrading preserves existing Russian settings');
$t->finish();
