<?php
declare(strict_types=1);

/**
 * OpenURL: a local book is found whatever form of its ISBN the request
 * carries, and whichever column holds it.
 *
 * findBookByIsbn() used to match a 13-digit request against libri.isbn13 only
 * and a 10-digit one against libri.isbn10 only, and never read libri.ean. A
 * book catalogued with its ISBN-10 and asked for by its ISBN-13 (what Zotero
 * and WorldCat send), or one whose code lives only in `ean`, sent the reader
 * to Google Books instead of the library's own record.
 *
 * Drives the REAL resolverAction() against a disposable database and asserts
 * where the reader is redirected.
 *
 * Run: php tests/openurl-isbn-forms.unit.php   (exit 0 iff all pass)
 */

use App\Plugins\OpenUrlResolver\OpenUrlResolverPlugin;
use App\Support\HookManager;
use App\Support\IsbnFormatter;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/hardening-sandbox-db.php';
require_once $root . '/storage/plugins/openurl-resolver/OpenUrlResolverPlugin.php';

if (!function_exists('__')) {
    function __(string $text, mixed ...$args): string
    {
        return $args ? vsprintf($text, $args) : $text;
    }
}

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  OK  {$label}\n"; }
    else     { $fail++; echo "  FAIL {$label}\n"; }
};

/** A valid ISBN-10 built from 9 digits. */
$isbn10 = static function (string $nine): string {
    $sum = 0;
    for ($i = 0; $i < 9; $i++) {
        $sum += (10 - $i) * (int) $nine[$i];
    }
    $c = (11 - $sum % 11) % 11;
    return $nine . ($c === 10 ? 'X' : (string) $c);
};

$sb = hardeningSandboxDb('openurl');
if ($sb === null) {
    echo "SKIP: no database configured\n";
    exit(0);
}
$db = $sb['db'];

try {
    // The desiderata visibility column, added up front: BookVisibility memoizes
    // its presence per connection on the first lookup.
    $db->query('ALTER TABLE libri ADD COLUMN is_desiderata TINYINT(1) NOT NULL DEFAULT 0');

    $seed = static function (string $title, array $cols) use ($db): int {
        $cols = array_merge(['titolo' => $title, 'copie_totali' => 1], $cols);
        $names = implode(', ', array_map(static fn (string $c): string => "`{$c}`", array_keys($cols)));
        $marks = implode(', ', array_fill(0, count($cols), '?'));
        $stmt = $db->prepare("INSERT INTO libri ({$names}) VALUES ({$marks})");
        $vals = array_map(static fn ($v) => $v === null ? null : (string) $v, array_values($cols));
        $stmt->bind_param(str_repeat('s', count($vals)), ...$vals);
        $stmt->execute();
        $id = (int) $db->insert_id;
        $stmt->close();
        return $id;
    };

    $a10 = '8804668237';
    $a13 = (string) IsbnFormatter::isbn10ToIsbn13($a10);
    $b10 = '0306406152';
    $b13 = '9780306406157';
    $c10 = $isbn10('881234567');
    $c13 = (string) IsbnFormatter::isbn10ToIsbn13($c10);
    $d10 = $isbn10('885555555');
    $e10 = $isbn10('887777777');
    $e13 = (string) IsbnFormatter::isbn10ToIsbn13($e10);
    $w10 = $isbn10('889999999');
    $w13 = (string) IsbnFormatter::isbn10ToIsbn13($w10);
    $check(IsbnFormatter::isValid($a10) && IsbnFormatter::isValid($a13) && IsbnFormatter::isValid($c13), '00 fixture ISBNs are valid');

    $idA = $seed('OpenURL forms A', ['isbn10' => $a10]);
    $idB = $seed('OpenURL forms B', ['isbn13' => $b13]);
    $idC = $seed('OpenURL forms C', ['ean' => $c13]);
    $idD = $seed('OpenURL forms D', ['isbn10' => $d10, 'deleted_at' => date('Y-m-d H:i:s')]);
    $idE1 = $seed('OpenURL forms E1', ['isbn10' => $e10]);
    $idE2 = $seed('OpenURL forms E2', ['isbn13' => $e13]);

    $resolve = static function (array $params) use ($db): string {
        $plugin = new OpenUrlResolverPlugin($db, new HookManager($db));
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/openurl')->withQueryParams($params);
        return $plugin->resolverAction($request, new SlimResponse())->getHeaderLine('Location');
    };
    $isLocal = static fn (string $loc, int $id): bool => (bool) preg_match('~/' . $id . '$~', $loc)
        && !str_contains($loc, 'google') && !str_contains($loc, 'worldcat');
    $isExternal = static fn (string $loc): bool => str_contains($loc, 'google') || str_contains($loc, 'worldcat');

    $loc = $resolve(['rft_isbn' => $a13]);
    $check($isLocal($loc, $idA), '01 ISBN-13 request finds the book catalogued by ISBN-10 (' . $loc . ')');
    $check($isLocal($resolve(['rft_isbn' => $a10]), $idA), '02 ISBN-10 request still finds it');
    $check($isLocal($resolve(['isbn' => $b10]), $idB), '03 ISBN-10 request finds the book catalogued by ISBN-13');
    $check($isLocal($resolve(['rft_isbn' => $c13]), $idC), '04 ISBN-13 request finds the ean-only book');
    $check($isLocal($resolve(['rft_isbn' => $c10]), $idC), '04b its ISBN-10 form finds it too');
    $hyph = substr($a13, 0, 3) . '-' . substr($a13, 3, 2) . '-' . substr($a13, 5, 5) . '-' . substr($a13, 10, 2) . '-' . substr($a13, 12);
    $check($isLocal($resolve(['rft_isbn' => $hyph]), $idA), '05 hyphenated input ' . $hyph . ' finds it');
    $check($isLocal($resolve(['id' => 'isbn:' . $a13]), $idA), '05b legacy id=isbn: finds it');
    $d13 = (string) IsbnFormatter::isbn10ToIsbn13($d10);
    $check($isExternal($resolve(['rft_isbn' => $d10])) && $isExternal($resolve(['rft_isbn' => $d13])), '06 a soft-deleted book is never returned');
    $e13loc = $resolve(['rft_isbn' => $e13]);
    $check($isLocal($e13loc, $idE2), '07 two records for one edition: the 13-digit request gets the isbn13 record');
    $check($isLocal($resolve(['rft_isbn' => $e10]), $idE1), '07b the 10-digit request gets the isbn10 record');
    $check($resolve(['rft_isbn' => $e13]) === $e13loc, '07c the pick is stable across calls');
    $check($isExternal($resolve(['rft_isbn' => $w13])), '08 an ISBN not in the catalogue goes to the external resolver');
    $bad = substr($a13, 0, 12) . (string) (((int) substr($a13, 12)) + 1) % 10;
    $check($isExternal($resolve(['rft_isbn' => $bad])), '08b a wrong check digit goes to the external resolver');

    // Desiderata: a requested title is not a holding.
    $wanted10 = $isbn10('886666666');
    $wanted13 = (string) IsbnFormatter::isbn10ToIsbn13($wanted10);
    $seed('OpenURL forms wanted', ['isbn10' => $wanted10, 'is_desiderata' => 1]);
    $check($isExternal($resolve(['rft_isbn' => $wanted13])), '09 a requested (desiderata) title is not resolved in either form');
    $check($isLocal($resolve(['rft_isbn' => $a13]), $idA), '09b catalogued books still resolve with the column present');
} catch (\Throwable $e) {
    $check(false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    ($sb['drop'])();
}

echo "\n{$pass} PASS, {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
