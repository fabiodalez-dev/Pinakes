<?php
declare(strict_types=1);

/**
 * GET /api/dewey/path: the chain of a classification number longer than four
 * decimals. Numbers built from the tables run past that (823.91409) and the
 * validator accepts twelve, but the endpoint stopped at four and answered with
 * the bare number, so the book page showed no hierarchy for them.
 *
 * Run: php tests/dewey-path-deep-codes.unit.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, mixed $got = null) use (&$passed, &$failed): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . ($ok ? '' : '  [got ' . var_export($got, true) . ']') . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

$controller = new \App\Controllers\DeweyApiController();
$path = static function (string $code) use ($controller): array {
    $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/api/dewey/path')->withQueryParams(['code' => $code]);
    $body = json_decode((string) $controller->getPath($request, new \Slim\Psr7\Response())->getBody(), true);
    return array_column(is_array($body) ? $body : [], 'code');
};
$check($path('823.91409') === ['800', '820', '823', '823.9', '823.91', '823.914', '823.9140', '823.91409'], '823.91409 gives its whole chain', $path('823.91409'));
$check($path('823.9') === ['800', '820', '823', '823.9'], '823.9 as before', $path('823.9'));
$check($path('135') === ['100', '130', '135'], '135 as before', $path('135'));
$check($path('nonsense') === ['nonsense'], 'something else is given back alone', $path('nonsense'));
$check($path("823\n") === ["823\n"], 'a number with a line break is not a number', $path("823\n"));

echo PHP_EOL . "{$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
