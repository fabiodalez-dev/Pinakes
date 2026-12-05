<?php
declare(strict_types=1);

/**
 * D3-A1 — the publisher form lost seven of its nine fields on every save.
 *
 * crea_editore.php / modifica_editore.php post nine fields, but
 * EditorsController::store()/update() handed only `nome` and `sito_web` to
 * PublisherRepository, whose UPDATE rewrites all nine columns: saving a
 * publisher blanked its email, phone, address, contact person and tax code.
 * store() also had no try/catch, so a duplicate tax code (UNIQUE) was a 500.
 *
 * Against the real controller, repository, views and database:
 *   A. create stores the nine fields;
 *   B. update stores the nine fields and keeps them on a later save;
 *   C. an invalid email is refused: nothing is written, the stored value
 *      survives, and the form comes back with what the operator typed;
 *   D. a value longer than its column is refused, never silently truncated;
 *   E. a duplicate tax code on create is an error message, not an exception,
 *      and the create form keeps the typed values.
 *
 * Run: php tests/flows-d3-publisher-form-fields.unit.php
 */

use App\Controllers\EditorsController;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

$t = require __DIR__ . '/helpers/flows-review-d3.php';
$db = $t->db;
$prefix = 'ZZ_D3PUB_' . $t->run;
$t->onCleanup(static function () use ($db, $prefix): void {
    $db->query("DELETE FROM editori WHERE nome LIKE '" . $db->real_escape_string($prefix) . "%'");
});

// The controller opens the session itself when it has to flash a message.
ini_set('session.use_cookies', '0');
ini_set('session.save_path', sys_get_temp_dir());
session_start();
$_SESSION = ['user' => ['id' => 1, 'tipo_utente' => 'admin', 'stato' => 'attivo']];
$controller = new EditorsController();
$factory = new ServerRequestFactory();
$cf = static fn (string $tag): string => strtoupper(substr($tag . $t->run . '0000000000000000', 0, 16));

$row = static function (string $name) use ($db): ?array {
    $stmt = $db->prepare('SELECT * FROM editori WHERE nome = ? ORDER BY id DESC LIMIT 1');
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
};
$post = static function (string $method, array $body, ?int $id = null) use ($controller, $factory, $db) {
    unset($_SESSION['error_message'], $_SESSION['success_message']);
    $request = $factory->createServerRequest('POST', '/admin/publishers/x')->withParsedBody($body);
    return $id === null
        ? $controller->store($request, new SlimResponse(), $db)
        : $controller->update($request, new SlimResponse(), $db, $id);
};
$full = static fn (string $name, string $tax): array => [
    'nome' => $name,
    'sito_web' => 'https://publisher.example',
    'email' => 'info@publisher.example',
    'telefono' => '+39 02 1234567',
    'indirizzo' => 'Via Roma 1, Milano',
    'referente_nome' => 'Ada Referente',
    'referente_telefono' => '+39 333 1112223',
    'referente_email' => 'ada@publisher.example',
    'codice_fiscale' => $tax,
];
$sameFields = static function (?array $stored, array $expected): string {
    if ($stored === null) {
        return 'row missing';
    }
    $diff = [];
    foreach ($expected as $k => $v) {
        if ((string) ($stored[$k] ?? '') !== $v) {
            $diff[] = $k . '=' . var_export($stored[$k] ?? null, true);
        }
    }
    return implode(', ', $diff);
};

// ── A. create ────────────────────────────────────────────────────────────────
$t->section('A. create stores the nine fields');
$nameA = $prefix . ' Alfa';
$dataA = $full($nameA, $cf('A'));
$response = $post('store', $dataA);
$diff = $sameFields($row($nameA), $dataA);
$t->check($diff === '', 'all nine fields are stored on create', $diff);
$t->check($response->getStatusCode() === 302, 'create redirects');

// ── B. update ────────────────────────────────────────────────────────────────
$t->section('B. update stores the nine fields');
$nameB = $prefix . ' Beta';
$db->query("INSERT INTO editori (nome) VALUES ('" . $db->real_escape_string($nameB) . "')");
$idB = (int) $db->insert_id;
$dataB = $full($nameB, $cf('B'));
$post('update', $dataB, $idB);
$diff = $sameFields($row($nameB), $dataB);
$t->check($diff === '', 'all nine fields are stored on update', $diff);
$dataB2 = $dataB;
$dataB2['telefono'] = '+39 06 7654321';
$post('update', $dataB2, $idB);
$diff = $sameFields($row($nameB), $dataB2);
$t->check($diff === '', 'a second save keeps the other eight fields', $diff);

// ── C. invalid email ─────────────────────────────────────────────────────────
$t->section('C. an invalid email is refused, not blanked');
$bad = $dataB2;
$bad['email'] = 'not-an-email';
$bad['indirizzo'] = 'Typed address that must come back';
$response = $post('update', $bad, $idB);
$stored = $row($nameB);
$t->check(($stored['email'] ?? '') === 'info@publisher.example', 'the stored email survives', (string) ($stored['email'] ?? 'NULL'));
$t->check(($stored['indirizzo'] ?? '') === 'Via Roma 1, Milano', 'nothing else is written either');
$t->check(is_string($_SESSION['error_message'] ?? null) && $_SESSION['error_message'] !== '', 'the operator is told');
$t->check(str_contains($response->getHeaderLine('Location'), '/admin/publishers/edit/' . $idB), 'the redirect goes back to the form', $response->getHeaderLine('Location'));
$html = (string) $controller->editForm($factory->createServerRequest('GET', '/admin/publishers/edit/' . $idB), new SlimResponse(), $db, $idB)->getBody();
$t->check(str_contains($html, 'value="not-an-email"'), 'the form shows the email as typed');
$t->check(str_contains($html, 'Typed address that must come back'), 'the form shows the other typed values');
$html = (string) $controller->editForm($factory->createServerRequest('GET', '/admin/publishers/edit/' . $idB), new SlimResponse(), $db, $idB)->getBody();
$t->check(!str_contains($html, 'not-an-email') && str_contains($html, 'info@publisher.example'), 'the typed values are shown once: a reload shows the stored record');

$bad = $dataB2;
$bad['referente_email'] = 'also wrong';
$post('update', $bad, $idB);
$t->check((string) ($row($nameB)['referente_email'] ?? '') === 'ada@publisher.example', 'same for the contact email');
unset($_SESSION['publisher_form_old']);

// ── D. too long ──────────────────────────────────────────────────────────────
$t->section('D. a value longer than its column is refused, not truncated');
foreach ([
    'telefono' => ['+39 02 1234567 interno 4455667788', '+39 06 7654321'],
    'referente_nome' => [str_repeat('n', 101), 'Ada Referente'],
    'codice_fiscale' => ['ABCDEFGHIJKLMNOPQRSTU', $dataB2['codice_fiscale']],
] as $field => [$tooLong, $kept]) {
    $bad = $dataB2;
    $bad[$field] = $tooLong;
    $post('update', $bad, $idB);
    $stored = $row($nameB);
    $t->check((string) ($stored[$field] ?? '') === $kept, "{$field}: the stored value is untouched", (string) ($stored[$field] ?? 'NULL'));
    $t->check(is_string($_SESSION['error_message'] ?? null), "{$field}: the operator is told");
    unset($_SESSION['publisher_form_old']);
}
$nameD = $prefix . ' Delta';
$bad = $full($nameD, $cf('D'));
$bad['telefono'] = str_repeat('9', 40);
$post('store', $bad);
$t->check($row($nameD) === null, 'create with a too long phone creates nothing');
unset($_SESSION['publisher_form_old']);

// ── E. duplicate tax code ────────────────────────────────────────────────────
$t->section('E. a duplicate tax code on create is an error message');
$nameE = $prefix . ' Epsilon';
$dup = $full($nameE, $dataA['codice_fiscale']);
$threw = null;
try {
    $response = $post('store', $dup);
} catch (Throwable $e) {
    $threw = get_class($e);
}
$t->check($threw === null, 'no exception reaches the caller', (string) $threw);
$t->check($row($nameE) === null, 'no second publisher is created');
$t->check(is_string($_SESSION['error_message'] ?? null) && $_SESSION['error_message'] !== '', 'the operator is told');
$t->check($threw === null && str_contains($response->getHeaderLine('Location'), '/admin/publishers/create'), 'the redirect goes back to the create form');
$html = (string) $controller->createForm($factory->createServerRequest('GET', '/admin/publishers/create'), new SlimResponse())->getBody();
$t->check(str_contains($html, htmlspecialchars($nameE, ENT_QUOTES, 'UTF-8')) && str_contains($html, 'ada@publisher.example'), 'the create form keeps the typed values');

$t->finish();
