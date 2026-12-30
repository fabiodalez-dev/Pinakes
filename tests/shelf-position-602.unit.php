<?php
declare(strict_types=1);

/**
 * Two books on one position of a shelf (#602), through the real store() and
 * update() of the book form, which the mobile staff API calls too:
 *   - a number typed by hand and taken is refused, naming the book that has it,
 *     and nothing is saved (no new genre either);
 *   - a number the form filled in and taken meanwhile becomes the next free one,
 *     and the message says so;
 *   - books that already share a number can still be edited where they are;
 *   - a save waits for the one in progress on the same level and counts after it.
 *
 * Run: php tests/shelf-position-602.unit.php
 */

use App\Controllers\LibriController;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

$x = require __DIR__ . '/helpers/shared-isbn-427.php';
$t = $x->t;
$db = $t->db;
$_SESSION = [];

/** @return array{0:int, 1:array<string,mixed>, 2:string} status, JSON body, success message */
$send = static function (\mysqli $db, array $post, ?int $id = null): array {
    $_SESSION = [];
    $request = (new ServerRequestFactory())
        ->createServerRequest('POST', $id === null ? '/admin/books/create' : '/admin/books/update/' . $id)
        ->withParsedBody($post + ['copie_totali' => '1', 'tipo_media' => 'libro']);
    $controller = new LibriController();
    $response = $id === null ? $controller->store($request, new SlimResponse(), $db) : $controller->update($request, new SlimResponse(), $db, $id);
    return [$response->getStatusCode(), json_decode((string) $response->getBody(), true) ?: [], (string) ($_SESSION['success_message'] ?? '')];
};

// The other operator of section 4: one save in a process of its own.
if (($argv[1] ?? '') === 'save') {
    [$status] = $send($db, json_decode((string) $argv[2], true, 8, JSON_THROW_ON_ERROR));
    echo $status;
    exit(0);
}

$code = 'P' . strtoupper(substr($t->run, 0, 6));
$db->query("INSERT INTO scaffali (codice, nome, lettera, ordine) VALUES ('{$code}', 'Position test', 'P', 0)");
$shelf = (int) $db->insert_id;
$levels = [];
foreach ([1, 2] as $number) {
    $db->query("INSERT INTO mensole (scaffale_id, numero_livello, ordine) VALUES ({$shelf}, {$number}, {$number})");
    $levels[$number] = (int) $db->insert_id;
}
$t->onCleanup(static function () use ($db, $shelf): void {
    $db->query("DELETE FROM mensole WHERE scaffale_id = {$shelf}");
    $db->query("DELETE FROM scaffali WHERE id = {$shelf}");
});
$at = static fn (int $level, string $position, string $auto = ''): array => ['scaffale_id' => (string) $shelf, 'mensola_id' => (string) $levels[$level],
    'posizione_progressiva' => $position] + ($auto === '' ? [] : ['posizione_auto' => $auto]);
$find = static fn (string $label): array => $db->query("SELECT * FROM libri WHERE deleted_at IS NULL AND titolo = '" . $db->real_escape_string($x->title($label)) . "'")->fetch_assoc() ?? [];

$t->section('1. A number typed by hand');
[$status] = $send($db, ['titolo' => $x->title('first')] + $at(1, '1'));
$first = $find('first');
$t->check($status === 302 && (int) ($first['posizione_progressiva'] ?? 0) === 1 && $first['collocazione'] === "{$code}-1-01", 'a free number is saved as typed', json_encode([$status, $first['collocazione'] ?? null]));
[$status, $body] = $send($db, ['titolo' => $x->title('refused'), 'genere_search' => $x->title('genre')] + $at(1, '1'));
$message = (string) ($body['message'] ?? '');
$t->check($status === 400 && ($body['error'] ?? '') === 'validation', 'a taken number is refused', (string) $status);
$t->check(str_contains($message, $x->title('first')) && str_contains($message, 'ID ' . (int) $first['id']), 'the answer names the book that has it', $message);
$genre = $db->query("SELECT COUNT(*) FROM generi WHERE nome = '" . $db->real_escape_string($x->title('genre')) . "'")->fetch_row()[0];
$t->check($find('refused') === [] && (int) $genre === 0, 'the refused save leaves neither a book nor a new genre');
[$status] = $send($db, ['titolo' => $x->title('other level')] + $at(2, '1'));
$t->check($status === 302 && (int) $find('other level')['posizione_progressiva'] === 1, 'the same number is free on another level');

$t->section('2. A number the form filled in');
[$status, , $success] = $send($db, ['titolo' => $x->title('auto')] + $at(1, '1', '1'));
$auto = $find('auto');
$t->check($status === 302 && (int) ($auto['posizione_progressiva'] ?? 0) === 2 && $auto['collocazione'] === "{$code}-1-02", 'taken meanwhile: the next free one', json_encode($auto['collocazione'] ?? null));
$t->check(str_contains($success, '1') && str_contains($success, '2'), 'the message says which number the book got', $success);
[$status, , $success] = $send($db, ['titolo' => $x->title('blank')] + $at(1, ''));
$t->check($status === 302 && (int) $find('blank')['posizione_progressiva'] === 3 && !preg_match('/\d/', $success), 'an empty field gets the next one, without a notice', $success);

$t->section('3. Editing');
$twin = $x->book('twin', ['scaffale_id' => $shelf, 'mensola_id' => $levels[1], 'posizione_progressiva' => 1, 'collocazione' => "{$code}-1-01"]);
[$status] = $send($db, ['titolo' => $x->title('twin edited')] + $at(1, '1'), $twin);
$row = $x->row($twin);
$t->check($status === 302 && $row['titolo'] === $x->title('twin edited') && (int) $row['posizione_progressiva'] === 1, 'a book that already shared its number is edited where it is', (string) $status);
[$status, $body] = $send($db, ['titolo' => $x->title('twin moved')] + $at(1, '2'), $twin);
$row = $x->row($twin);
$t->check($status === 400 && str_contains((string) ($body['message'] ?? ''), $x->title('auto')) && $row['titolo'] === $x->title('twin edited'), 'moving it by hand onto a taken number is refused and changes nothing', (string) $status);
[$status] = $send($db, ['titolo' => $x->title('twin edited')] + $at(2, '1', '1'), $twin);
$row = $x->row($twin);
$t->check($status === 302 && (int) $row['mensola_id'] === $levels[2] && (int) $row['posizione_progressiva'] === 2, 'moved to a level whose suggested number was taken: the next free one');

$t->section('4. Two saves at once');
$lock = 'pinakes-shelf:' . md5($db->query('SELECT DATABASE()')->fetch_row()[0] . "\0" . $shelf . "\0" . $levels[1]);
$db->query("SELECT GET_LOCK('{$lock}', 5)")->fetch_row();
$pipes = [];
$child = proc_open([PHP_BINARY, __FILE__, 'save', json_encode(['titolo' => $x->title('second operator')] + $at(1, ''))], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
$waiting = false;
for ($i = 0; $i < 300 && !$waiting && proc_get_status($child)['running']; $i++) {
    usleep(100000);
    $waiting = $db->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE STATE = 'User lock' AND ID <> CONNECTION_ID()")->fetch_row()[0] > 0;
}
$t->check($waiting && $find('second operator') === [], 'the second save waits for the first one on that level');
$x->book('first operator', ['scaffale_id' => $shelf, 'mensola_id' => $levels[1], 'posizione_progressiva' => 4]);
$db->query("SELECT RELEASE_LOCK('{$lock}')")->fetch_row();
$output = stream_get_contents($pipes[1]);
proc_close($child);
$t->check($output === '302' && (int) ($find('second operator')['posizione_progressiva'] ?? 0) === 5, 'then it counts the book just saved', (string) $output);
$t->check((int) $db->query("SELECT IS_FREE_LOCK('{$lock}')")->fetch_row()[0] === 1, 'no save leaves the level locked');

$t->finish();
