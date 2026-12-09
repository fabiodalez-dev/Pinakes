<?php
declare(strict_types=1);

/**
 * Issue #555: an administrator may let operators record circulation on their own
 * account. SelfDealingGuard still refuses it by default; the "Prestiti sul proprio
 * account" capability (loans.self) lifts the refusal for whoever holds it.
 *
 *  A. capability and guard logic on stubbed identities (no database):
 *     loans.self only counts together with loans.manage, Staff does not get it
 *     from its blanket built-in rights, an administrator stays exempt;
 *  B. against a sandbox built from installer/database/schema.sql
 *     (<DB_NAME>_selfcirc_<random>, dropped at the end):
 *     - Permissions::hydrate() gives Staff loans.self only while the
 *       loans/staff_self_circulation setting is '1';
 *     - a custom role keeps loans.self from its stored permissions;
 *     - /admin/roles refuses loans.self without loans.manage and saves the Staff
 *       option in the same batch as the roles;
 *     - the real loan desk (PrestitiController::store) refuses a Staff operator's
 *       own loan with the option off and records it with the option on.
 *
 * Run:  php tests/self-circulation-555.unit.php
 * DB:   E2E_DB_* or the worktree .env. Section B SKIPs cleanly without a
 *       reachable database (CI_STRICT_TESTS=1 turns the skip into a failure).
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use App\Support\Permissions;
use App\Support\SelfDealingGuard;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    echo ($ok ? '  OK  ' : '  FAIL ') . $label . "\n";
    $ok ? $pass++ : $fail++;
};
$finish = static function () use (&$pass, &$fail): never {
    echo "\n" . ($fail === 0 ? "ALL {$pass} PASS\n" : "{$pass} PASS, {$fail} FAIL\n");
    exit($fail === 0 ? 0 : 1);
};

// ── A. Capability and guard logic ──────────────────────────────────────────
echo "A. loans.self and SelfDealingGuard\n";
$check(in_array('loans.self', Permissions::ALL, true) && isset(Permissions::labels()['loans.self']), 'loans.self is a known capability with a label');
$check(Permissions::normalize(['loans.self']) === [], 'loans.self without loans.manage is dropped (it would grant nothing)');
$check(Permissions::normalize(['loans.self', 'loans.manage']) === ['loans.manage', 'loans.self'], 'loans.self with loans.manage is kept');

$staff = ['id' => 41, 'tipo_utente' => 'staff', 'stato' => 'attivo', 'permissions' => []];
$staffSelf = ['permissions' => ['loans.self']] + $staff;
$desk = ['id' => 42, 'tipo_utente' => 'standard', 'stato' => 'attivo', 'permissions' => ['backend.access', 'loans.manage']];
$deskSelf = ['permissions' => ['backend.access', 'loans.manage', 'loans.self']] + $desk;
$forged = ['permissions' => ['backend.access', 'loans.self']] + $desk;
$admin = ['id' => 43, 'tipo_utente' => 'admin', 'stato' => 'attivo'];

$check(!Permissions::can('loans.self', $staff), 'Staff does not get loans.self from its built-in rights');
$check(Permissions::can('loans.self', $staffSelf), 'Staff with loans.self granted holds it');
$check(Permissions::can('loans.self', $admin), 'an administrator holds loans.self');
$check(!Permissions::can('loans.self', $forged), 'loans.self without loans.manage is not honoured');
$check(!Permissions::can('loans.self', ['stato' => 'sospeso'] + $staffSelf), 'a suspended account holds nothing');
$check(Permissions::can('loans.manage', $staff) && Permissions::can('settings.manage', $staff), 'Staff keeps every other built-in right');

$check(SelfDealingGuard::blocks(41, $staff), 'default: Staff on its own account is still refused');
$check(SelfDealingGuard::blocks(42, $desk), 'default: a custom loan-desk role on its own account is still refused');
$check(!SelfDealingGuard::blocks(41, $staffSelf), 'Staff with loans.self may act on its own account');
$check(!SelfDealingGuard::blocks(42, $deskSelf), 'a custom role with loans.self may act on its own account');
$check(SelfDealingGuard::blocks(42, $forged), 'a forged loans.self without loans.manage is still refused');
$check(!SelfDealingGuard::blocks(43, $admin), 'an administrator stays exempt');

// ── Database sandbox ───────────────────────────────────────────────────────
$skip = static function (string $why) use ($finish): never {
    if (getenv('CI_STRICT_TESTS') === '1') {
        fwrite(STDERR, "FAIL: {$why} (CI_STRICT_TESTS=1 forbids skipping)\n");
        exit(1);
    }
    echo "SKIP (B): {$why}\n";
    $finish();
};

$env = [];
foreach (preg_split('/\r?\n/', (string) @file_get_contents($root . '/.env')) ?: [] as $line) {
    if (!str_contains($line, '=') || str_starts_with(trim($line), '#')) {
        continue;
    }
    [$k, $v] = explode('=', $line, 2);
    $env[trim($k)] = trim(trim($v), "\"'");
}
$dbName = getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? '');
$dbUser = getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? '');
$dbPass = getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ($env['DB_PASSWORD'] ?? ''));
$socket = getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? '');
$dbHost = getenv('E2E_DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1');
$dbPort = (int) (getenv('E2E_DB_PORT') ?: ($env['DB_PORT'] ?? 3306));
if ($dbName === '' || $dbUser === '') {
    $skip('no database configured');
}
// A name of its own for every run: the sandbox is created here or the test
// does not start, so it never drops a database it did not create.
$sandbox = $dbName . '_selfcirc_' . bin2hex(random_bytes(4));
if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $sandbox) !== 1) {
    $skip('unusable sandbox name');
}
$useSocket = $socket !== '' && file_exists($socket);
$connect = static function (string $database) use ($useSocket, $socket, $dbUser, $dbPass, $dbHost, $dbPort): mysqli {
    $db = $useSocket
        ? new mysqli(null, $dbUser, $dbPass, $database, 0, $socket)
        : new mysqli($dbHost, $dbUser, $dbPass, $database, $dbPort);
    $db->set_charset('utf8mb4');
    return $db;
};
try {
    $server = $connect('');
    $server->query("CREATE DATABASE `{$sandbox}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (\Throwable $e) {
    $skip('database not reachable or no grant on ' . $sandbox . ' (' . $e->getMessage() . ')');
}
register_shutdown_function(static function () use ($server, $sandbox): void {
    try {
        $server->query("DROP DATABASE IF EXISTS `{$sandbox}`");
    } catch (\Throwable) {
    }
});

$command = $useSocket
    ? sprintf('mysql --socket=%s -u %s %s', escapeshellarg($socket), escapeshellarg($dbUser), escapeshellarg($sandbox))
    : sprintf('mysql -h %s -P %d --protocol=TCP -u %s %s', escapeshellarg($dbHost), $dbPort, escapeshellarg($dbUser), escapeshellarg($sandbox));
$command .= ' < ' . escapeshellarg($root . '/installer/database/schema.sql') . ' 2>&1';
$previousPwd = getenv('MYSQL_PWD');
putenv('MYSQL_PWD=' . $dbPass);
try {
    exec($command, $out, $rc);
} finally {
    $previousPwd === false ? putenv('MYSQL_PWD') : putenv('MYSQL_PWD=' . $previousPwd);
}
if ($rc !== 0) {
    $skip('could not load schema.sql into the sandbox (mysql client missing?)');
}

$db = $connect($sandbox);
\App\Support\DateHelper::synchronizeDatabaseSession($db);

$newUser = static function (string $tag, string $type, ?int $roleId = null) use ($db): int {
    $email = "zz-selfcirc-{$tag}@test.local";
    $card = 'ZSC' . strtoupper($tag);
    $stmt = $db->prepare("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, ruolo_id, email_verificata, privacy_accettata) VALUES (?, 'Zz', ?, ?, 'x', 'attivo', ?, ?, 1, 1)");
    $stmt->bind_param('ssssi', $card, $tag, $email, $type, $roleId);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
};
$addRole = static function (string $name, array $permissions) use ($db): int {
    $json = json_encode($permissions, JSON_THROW_ON_ERROR);
    $stmt = $db->prepare('INSERT INTO ruoli (nome, permessi) VALUES (?, ?)');
    $stmt->bind_param('ss', $name, $json);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
};
$userRow = static fn (int $id): array => $db->query("SELECT id, tipo_utente, stato, ruolo_id, accesso_digitale FROM utenti WHERE id = {$id}")->fetch_assoc() ?: [];
$setting = static fn (): ?string => ($db->query("SELECT setting_value FROM system_settings WHERE category = 'loans' AND setting_key = 'staff_self_circulation'")->fetch_row() ?: [null])[0];
$setStaffOption = static function (?string $value) use ($db): void {
    $db->query("DELETE FROM system_settings WHERE category = 'loans' AND setting_key = 'staff_self_circulation'");
    if ($value !== null) {
        $stmt = $db->prepare("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('loans', 'staff_self_circulation', ?)");
        $stmt->bind_param('s', $value);
        $stmt->execute();
        $stmt->close();
    }
    \App\Support\ConfigStore::clearCache();
};
$post = static function (string $path, array $body) {
    return (new ServerRequestFactory())->createServerRequest('POST', $path)
        ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
        ->withParsedBody($body);
};

try {
    $staffId = $newUser('staff', 'staff');
    $adminId = $newUser('admin', 'admin');
    $selfRole = $addRole('ZZ desk self', ['backend.access', 'loans.manage', 'loans.self']);
    $plainRole = $addRole('ZZ desk', ['backend.access', 'loans.manage']);
    $deskSelfId = $newUser('deskself', 'standard', $selfRole);
    $deskId = $newUser('desk', 'standard', $plainRole);

    echo "\nB1. Permissions::hydrate()\n";
    $setStaffOption(null);
    $hydrated = Permissions::hydrate($userRow($staffId), $db);
    $check(SelfDealingGuard::blocks($staffId, $hydrated), 'option never saved: Staff on its own account is refused');
    $setStaffOption('1');
    $hydrated = Permissions::hydrate($userRow($staffId), $db);
    $check(in_array('loans.self', $hydrated['permissions'], true) && !SelfDealingGuard::blocks($staffId, $hydrated), "option '1': Staff holds loans.self and may act on its own account");
    $setStaffOption('0');
    $hydrated = Permissions::hydrate($userRow($staffId), $db);
    $check(!in_array('loans.self', $hydrated['permissions'], true) && SelfDealingGuard::blocks($staffId, $hydrated), "option '0': Staff is refused again");
    $db->query('RENAME TABLE system_settings TO system_settings_off');
    try {
        $hydrated = Permissions::hydrate($userRow($staffId), $db);
    } finally {
        $db->query('RENAME TABLE system_settings_off TO system_settings');
    }
    $check(Permissions::can('catalog.manage', $hydrated) && SelfDealingGuard::blocks($staffId, $hydrated), 'an unreadable option costs Staff only loans.self, never its other rights');
    $check(!SelfDealingGuard::blocks($deskSelfId, Permissions::hydrate($userRow($deskSelfId), $db)), 'a custom role stored with loans.self may act on its own account');
    $check(SelfDealingGuard::blocks($deskId, Permissions::hydrate($userRow($deskId), $db)), 'a custom role without loans.self is refused');
    $viewer = Permissions::viewer($deskSelfId, $db);
    $check(is_array($viewer) && in_array('loans.self', Permissions::describe($viewer)['permissions'], true), 'the Mobile API identity (viewer + describe) carries loans.self');

    echo "\nB2. /admin/roles\n";
    $repo = new \App\Models\CustomRoleRepository($db);
    $refused = false;
    try {
        $repo->save([(string) $plainRole => ['nome' => 'ZZ desk', 'permissions' => ['backend.access', 'loans.self']]], [], true);
    } catch (\InvalidArgumentException $e) {
        $refused = $e->getMessage() !== '';
    }
    $stored = json_decode((string) ($db->query("SELECT permessi FROM ruoli WHERE id = {$plainRole}")->fetch_row()[0] ?? ''), true);
    $check($refused, 'loans.self without loans.manage is refused with a message');
    $check($stored === ['backend.access', 'loans.manage'] && $setting() === '0', 'the refused batch changed neither the role nor the Staff option');

    $repo->save([], [], true);
    $check($setting() === '1', 'the Staff option is saved with the roles');
    $repo->save([], [], false);
    $check($setting() === '0', 'unticking the Staff option saves 0');
    $repo->save([], []);
    $check($setting() === '0', 'a save without the option leaves it as it was');

    $_SESSION = ['user' => ['id' => $adminId, 'tipo_utente' => 'admin', 'stato' => 'attivo']];
    \App\Support\SessionRoleRevalidator::reset();
    $controller = new \App\Controllers\RolesController();
    $r = $controller->save($post('/admin/roles', ['staff_self_circulation' => ['0', '1']]), new SlimResponse(), $db);
    $check($r->getStatusCode() === 302 && $setting() === '1', 'the admin form (hidden 0 + checkbox 1) turns the Staff option on');
    $r = $controller->save($post('/admin/roles', ['staff_self_circulation' => '0']), new SlimResponse(), $db);
    $check($setting() === '0', 'the admin form with the checkbox unticked turns it off');
    $_SESSION = ['user' => ['id' => $staffId, 'tipo_utente' => 'staff', 'stato' => 'attivo']];
    \App\Support\SessionRoleRevalidator::reset();
    $r = $controller->save($post('/admin/roles', ['staff_self_circulation' => '1']), new SlimResponse(), $db);
    $check($r->getStatusCode() === 403 && $setting() === '0', 'Staff cannot turn the option on for itself');

    echo "\nB3. the loan desk (PrestitiController::store)\n";
    $newBook = static function () use ($db): int {
        $title = 'ZZ_SELFCIRC_' . bin2hex(random_bytes(3));
        $db->query("INSERT INTO libri (titolo, copie_totali, copie_disponibili, stato) VALUES ('{$title}', 1, 1, 'disponibile')");
        $bookId = (int) $db->insert_id;
        $db->query("INSERT INTO copie (libro_id, numero_inventario, stato) VALUES ({$bookId}, 'ZSC-{$title}', 'disponibile')");
        return $bookId;
    };
    $today = \App\Support\DateHelper::today();
    $due = (new DateTimeImmutable($today))->modify('+14 days')->format('Y-m-d');
    $lend = static function (int $bookId) use ($db, $post, $staffId, $today, $due): string {
        // What the session middleware leaves in place: the revalidated identity.
        $_SESSION = ['user' => Permissions::hydrate(['id' => $staffId, 'tipo_utente' => 'staff', 'stato' => 'attivo', 'ruolo_id' => null], $db)];
        \App\Support\SessionRoleRevalidator::reset();
        $request = $post('/admin/loans/create', [
            'utente_id' => (string) $staffId,
            'libro_id' => (string) $bookId,
            'data_prestito' => $today,
            'data_scadenza' => $due,
            'loan_submission_token' => \App\Support\OneTimeFormToken::issue('loan.create'),
        ]);
        $r = (new \App\Controllers\PrestitiController())->store($request, new SlimResponse(), $db);
        return $r->getHeaderLine('Location');
    };
    $count = static fn (int $bookId): int => (int) $db->query("SELECT COUNT(*) FROM prestiti WHERE libro_id = {$bookId} AND utente_id = {$staffId}")->fetch_row()[0];

    $setStaffOption('0');
    $bookOff = $newBook();
    $location = $lend($bookOff);
    $check(str_contains($location, 'error=' . SelfDealingGuard::ERROR) && $count($bookOff) === 0, 'option off: the desk refuses a loan to the Staff operator itself');
    $setStaffOption('1');
    $bookOn = $newBook();
    $location = $lend($bookOn);
    $check(!str_contains($location, SelfDealingGuard::ERROR) && $count($bookOn) === 1, 'option on: the desk records the Staff operator\'s own loan (' . $location . ')');
} catch (\Throwable $e) {
    $check(false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
}

$_SESSION = [];
$finish();
