<?php
declare(strict_types=1);

/**
 * Emeroteca: a spoglio truncated by PHP's max_input_vars must never be
 * mistaken for the full list.
 *
 * The issue form posts six art_* variables per article row, after the issue
 * fields. Past max_input_vars PHP silently drops the trailing variables, so
 * the controller used to receive a shorter spoglio, delete every stored
 * article and re-insert only the survivors while reporting success.
 *
 * IssueAdminController::parsePostedArticles() tells the cases apart through
 * the art_end sentinel (the form's last named control) and the single
 * art_json variable the form's script posts. No database needed.
 *
 * Run:  php tests/emeroteca-spoglio-truncation.unit.php
 */

require __DIR__ . '/../vendor/autoload.php';

$pluginDir = __DIR__ . '/../storage/plugins/emeroteca';
require_once $pluginDir . '/EmerotecaPlugin.php';
require_once $pluginDir . '/src/Controllers/IssueAdminController.php';

use App\Plugins\Emeroteca\Controllers\IssueAdminController;

$TESTNO = 0;
$FAILED = 0;
function check(bool $cond, string $desc): void
{
    global $TESTNO, $FAILED;
    $TESTNO++;
    if (!$cond) {
        $FAILED++;
        printf("[%02d] FAIL: %s\n", $TESTNO, $desc);
        return;
    }
    printf("[%02d] PASS: %s\n", $TESTNO, $desc);
}

/** Parallel arrays exactly as the form posts them, for $n rows. */
function spoglioArrays(int $n): array
{
    $b = ['art_titolo' => [], 'art_keywords' => [], 'art_autori' => [], 'art_pag_da' => [], 'art_pag_a' => [], 'art_tipo' => []];
    for ($i = 1; $i <= $n; $i++) {
        $b['art_titolo'][] = 'Articolo ' . $i;
        $b['art_keywords'][] = '';
        $b['art_autori'][] = 'Autore ' . $i;
        $b['art_pag_da'][] = (string) $i;
        $b['art_pag_a'][] = (string) ($i + 1);
        $b['art_tipo'][] = 'articolo';
    }
    return $b;
}

/**
 * Rebuild the body the way PHP builds it under max_input_vars: variables are
 * counted in POST order (issue fields, then row by row the six art_* inputs,
 * then art_end) and everything past $limit is dropped.
 */
function truncateLikePhp(array $issueFields, int $rows, int $limit): array
{
    $seq = [];
    foreach ($issueFields as $k => $v) {
        $seq[] = [$k, $v, false];
    }
    $arrays = spoglioArrays($rows);
    for ($i = 0; $i < $rows; $i++) {
        // DOM order inside a row: titolo, keywords, autori, pag_da, pag_a, tipo.
        foreach (['art_titolo', 'art_keywords', 'art_autori', 'art_pag_da', 'art_pag_a', 'art_tipo'] as $k) {
            $seq[] = [$k, $arrays[$k][$i], true];
        }
    }
    $seq[] = ['art_end', '1', false];
    $body = [];
    foreach (array_slice($seq, 0, $limit) as [$k, $v, $isArray]) {
        if ($isArray) {
            $body[$k][] = $v;
        } else {
            $body[$k] = $v;
        }
    }
    return $body;
}

$issueFields = ['csrf_token' => 'x', 'numero' => '12', 'note' => 'n'];

// (a) No spoglio at all: the caller did not send one, keep what is stored.
$r = IssueAdminController::parsePostedArticles(['numero' => '12', 'note' => 'x']);
check($r['status'] === 'absent' && $r['rows'] === [], 'no art_* key and no sentinel -> absent (stored spoglio kept)');

// (b) 170 complete rows + sentinel.
$r = IssueAdminController::parsePostedArticles($issueFields + spoglioArrays(170) + ['art_end' => '1']);
check($r['status'] === 'ok' && count($r['rows']) === 170, '170 complete rows + art_end -> ok with 170 rows');
check(
    ($r['rows'][0]['titolo'] ?? '') === 'Articolo 1' && ($r['rows'][169]['titolo'] ?? '') === 'Articolo 170',
    'rows keep their posted order'
);
check(($r['rows'][4]['pagina_inizio'] ?? null) === 5 && ($r['rows'][4]['pagina_fine'] ?? null) === 6, 'pages parsed as integers');

// (c) The same body cut at max_input_vars = 1000 (3 + 170*6 + 1 = 1024 vars).
$cut = truncateLikePhp($issueFields, 170, 1000);
check(!array_key_exists('art_end', $cut), 'fixture: the cut body lost the sentinel');
check(count($cut['art_titolo']) === 167 && count($cut['art_tipo']) === 166, 'fixture: the cut body ends inside row 167');
$r = IssueAdminController::parsePostedArticles($cut);
check($r['status'] === 'truncated' && $r['rows'] === [], 'body truncated by max_input_vars -> truncated, no rows');

// Cut exactly on a row boundary: arrays aligned, only the sentinel is missing.
$cut = truncateLikePhp($issueFields, 170, 3 + 160 * 6);
check(count($cut['art_titolo']) === 160 && count($cut['art_tipo']) === 160, 'fixture: cut on a row boundary keeps aligned arrays');
$r = IssueAdminController::parsePostedArticles($cut);
check($r['status'] === 'truncated', 'cut on a row boundary is still detected through the missing sentinel');

// (d) Sentinel present but arrays misaligned.
$body = spoglioArrays(10) + ['art_end' => '1'];
array_pop($body['art_tipo']);
check(IssueAdminController::parsePostedArticles($body)['status'] === 'truncated', 'art_tipo shorter than art_titolo -> truncated');
$body = spoglioArrays(10) + ['art_end' => '1'];
unset($body['art_keywords']);
check(IssueAdminController::parsePostedArticles($body)['status'] === 'truncated', 'a whole art_* array missing -> truncated');

// (e) Sentinel with zero rows: the operator removed every article.
$r = IssueAdminController::parsePostedArticles(['numero' => '12', 'art_end' => '1']);
check($r['status'] === 'ok' && $r['rows'] === [], 'art_end with no rows -> ok, empty spoglio');
$r = IssueAdminController::parsePostedArticles(['numero' => '12', 'art_end' => '1', 'art_json' => '[]']);
check($r['status'] === 'ok' && $r['rows'] === [], 'art_end with art_json [] -> ok, empty spoglio');

// (f) JSON path, with the normalisation of the parallel-array path.
$items = [];
for ($i = 1; $i <= 170; $i++) {
    $items[] = ['titolo' => 'J ' . $i, 'keywords' => 'k', 'autori' => 'A', 'pag_da' => (string) $i, 'pag_a' => '', 'tipo' => 'recensione'];
}
$items[3] = ['titolo' => '<b>Bold</b>', 'keywords' => '', 'autori' => '', 'pag_da' => '99999', 'pag_a' => 'x', 'tipo' => 'inventato'];
$items[] = ['titolo' => '   ', 'keywords' => '', 'autori' => '', 'pag_da' => '', 'pag_a' => '', 'tipo' => 'articolo'];
$r = IssueAdminController::parsePostedArticles(['art_json' => json_encode($items), 'art_end' => '1']);
check($r['status'] === 'ok' && count($r['rows']) === 170, 'art_json with 170 rows (+1 blank) -> ok with 170 rows');
$odd = $r['rows'][3] ?? [];
check(($odd['titolo'] ?? '') === 'Bold', 'JSON titles are stripped of tags');
check(($odd['tipo'] ?? '') === 'articolo', 'unknown tipo falls back to articolo');
check(($odd['pagina_inizio'] ?? null) === 32767 && array_key_exists('pagina_fine', $odd) && $odd['pagina_fine'] === null, 'pages clamped to 32767, non-numeric -> null');
check(($r['rows'][0]['tipo'] ?? '') === 'recensione' && ($r['rows'][0]['keywords'] ?? '') === 'k', 'known tipo and keywords kept');
$r = IssueAdminController::parsePostedArticles(['art_json' => '[{"titolo":"T","autori":{"a":1},"keywords":["k"]}]', 'art_end' => '1']);
check(
    $r['status'] === 'ok' && count($r['rows']) === 1 && $r['rows'][0]['autori'] === '' && $r['rows'][0]['keywords'] === '',
    'non-scalar field values (object, list) collapse to empty strings'
);
$r = IssueAdminController::parsePostedArticles(['art_json' => '[{"titolo":"T"}]', 'art_end' => '1']);
check(
    $r['status'] === 'ok' && count($r['rows']) === 1 && $r['rows'][0]['tipo'] === 'articolo'
        && $r['rows'][0]['pagina_inizio'] === null && $r['rows'][0]['pagina_fine'] === null,
    'a row with only titolo -> ok, tipo articolo, null pages'
);

// (g) Broken JSON.
foreach (['{not json', '{"a":1}', '"text"', '[1,2]', '[["no-titolo"]]', '[[[["too-deep"]]]]', '{}', '[{}]', '[[]]', '{"0":{"titolo":"x"}}'] as $bad) {
    $r = IssueAdminController::parsePostedArticles(['art_json' => $bad, 'art_end' => '1']);
    check($r['status'] === 'truncated' && $r['rows'] === [], 'art_json ' . $bad . ' -> truncated');
}
check(
    IssueAdminController::parsePostedArticles(['art_json' => ['x'], 'art_end' => '1'])['status'] === 'truncated',
    'art_json posted as an array -> truncated'
);

// (h) JSON without the sentinel.
$r = IssueAdminController::parsePostedArticles(['art_json' => json_encode($items)]);
check($r['status'] === 'truncated', 'art_json present but art_end missing -> truncated');

// View contract: art_end is the LAST named control of the issue form.
$view = (string) file_get_contents($pluginDir . '/src/Views/issue.php');
$formStart = strpos($view, '<form id="emt-issue-form"');
$formEnd = $formStart === false ? false : strpos($view, '</form>', $formStart);
check($formStart !== false && $formEnd !== false, 'view: the issue form is found');
if ($formStart !== false && $formEnd !== false) {
    $form = substr($view, $formStart, $formEnd - $formStart);
    $sentinel = strrpos($form, 'name="art_end"');
    $lastName = strrpos($form, 'name="');
    check($sentinel !== false && $sentinel === $lastName, 'view: name="art_end" is the last name= inside the issue form');
    check(str_contains($view, "addEventListener('formdata'"), 'view: the spoglio is serialised on the formdata event');
}

if ($FAILED > 0) {
    printf("\n%d of %d checks FAILED\n", $FAILED, $TESTNO);
    exit(1);
}
printf("\nALL %d PASS\n", $TESTNO);
