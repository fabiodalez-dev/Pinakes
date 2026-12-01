<?php
declare(strict_types=1);

/**
 * Regression: a staff-app create/update of a club without 'modules' must not
 * switch every club module off.
 *
 * AdminController::save() always writes settings.modules from what it is
 * posted, and Registry::clubEnabled() reads an explicit [] as "everything
 * off" (only a missing key falls back to each module's default). The web form
 * pre-checks the defaults; MobileStaffBridge::save() used to post no modules at
 * all, and mapClub() reported [] for a club with no stored list, so a client
 * that read a club and wrote it back stored [] too. The club then lost
 * discussions, voting, reading... and the 'mobile' module itself.
 *
 * DB-free: the REAL MobileStaffBridge::save()/club() and the REAL
 * AdminController::save() run; only the Repo is in memory.
 *
 * Run:  php tests/bookclub-staff-bridge-modules-default.unit.php   (exit 0 iff all pass)
 */

require __DIR__ . '/helpers/bookclub-controller-stubs.php';

$root = dirname(__DIR__);
foreach (['Delegation', 'JsonBody', 'ResponseEnvelope'] as $support) {
    require_once $root . '/storage/plugins/mobile-api/src/Support/' . $support . '.php';
}
require_once $root . '/storage/plugins/book-club/src/Modules/Registry.php';
require_once $root . '/storage/plugins/book-club/src/Modules/MobileStaffBridge.php';

use App\Plugins\BookClub\Modules\MobileStaffBridge;
use App\Plugins\BookClub\Modules\Registry;

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  OK  {$label}\n"; }
    else     { $fail++; echo "  FAIL {$label}\n"; }
};

$db = mysqli_init();
$modules = Registry::all($db);
$defaultOn = [];
$optIn = [];
foreach ($modules as $m) {
    if ($m->defaultEnabled()) {
        $defaultOn[] = $m->slug();
    } else {
        $optIn[] = $m->slug();
    }
}
$check(in_array('mobile', $defaultOn, true) && in_array('discussions', $defaultOn, true), 'fixture: mobile and discussions are on by default');
$check(in_array('buddy', $optIn, true), 'fixture: buddy is opt-in');

/** @return array<string, bool> slug => enabled for the stored club */
$enabled = static function (array $club) use ($modules): array {
    $out = [];
    foreach ($modules as $m) {
        $out[$m->slug()] = Registry::clubEnabled($club, $m);
    }
    return $out;
};
$allDefaultsOn = static function (array $club) use ($enabled, $defaultOn): bool {
    $map = $enabled($club);
    foreach ($defaultOn as $slug) {
        if (!$map[$slug]) {
            return false;
        }
    }
    return true;
};

$jsonRequest = static function (string $method, array $body): \Psr\Http\Message\ServerRequestInterface {
    $req = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest($method, '/')
        ->withHeader('Content-Type', 'application/json');
    $req->getBody()->write((string) json_encode($body));
    $req->getBody()->rewind();
    return $req;
};
$decode = static function (\Psr\Http\Message\ResponseInterface $res): array {
    $body = (string) $res->getBody();
    $data = json_decode($body, true);
    return is_array($data) ? $data : [];
};

/** @return array{0: BcFakeRepo, 1: MobileStaffBridge} */
$fresh = static function (array $clubs = []) use ($db): array {
    $repo = bcFakeRepo();
    foreach ($clubs as $club) {
        $repo->clubs[(string) $club['slug']] = $club;
    }
    bcLogin(1, 'staff', 'staff@audit.invalid');
    return [$repo, new MobileStaffBridge($db, $repo)];
};

echo "A. POST without 'modules' saves the defaults\n";
[$repo, $bridge] = $fresh();
$res = $bridge->save($jsonRequest('POST', ['name' => 'Giallo', 'privacy' => 'public']), bcResponse(), null);
$payload = $decode($res);
$check($res->getStatusCode() === 201, 'create returns 201 (got ' . $res->getStatusCode() . ')');
$saved = $repo->clubById(500);
$check($saved !== null && $allDefaultsOn($saved), 'every default-on module is enabled on the new club');
$check($saved !== null && $enabled($saved)['buddy'] === false, 'an opt-in module stays off');
$respModules = $payload['data']['modules'] ?? [];
$check(is_array($respModules) && in_array('mobile', $respModules, true), "response 'modules' contains mobile");

echo "B. PUT {name} on a club with no stored modules keeps the defaults\n";
[$repo, $bridge] = $fresh([bcClub(42, 'old-club', 'public')]);
$res = $bridge->save($jsonRequest('PUT', ['name' => 'New name']), bcResponse(), 42);
$saved = $repo->clubById(42);
$check($res->getStatusCode() === 200, 'update returns 200 (got ' . $res->getStatusCode() . ')');
$check($saved !== null && $saved['name'] === 'New name', 'name changed');
$check($saved !== null && $allDefaultsOn($saved), 'every default-on module still enabled');
$check($saved !== null && $enabled($saved)['buddy'] === false, 'opt-in module still off');

echo "C. PUT {name} on a club with a stored list keeps exactly that list\n";
[$repo, $bridge] = $fresh([bcClub(43, 'listed', 'public', ['settings' => ['modules' => ['reading']]])]);
$bridge->save($jsonRequest('PUT', ['name' => 'Renamed']), bcResponse(), 43);
$saved = $repo->clubById(43);
$check(($saved['settings']['modules'] ?? null) === ['reading'], "stored modules stay ['reading']");

echo "D. An explicit \"modules\": [] still switches everything off\n";
[$repo, $bridge] = $fresh();
$bridge->save($jsonRequest('POST', ['name' => 'Off', 'modules' => []]), bcResponse(), null);
$saved = $repo->clubById(500);
$check(($saved['settings']['modules'] ?? null) === [], 'create stores []');
[$repo, $bridge] = $fresh([bcClub(44, 'on-club', 'public')]);
$bridge->save($jsonRequest('PUT', ['name' => 'Off', 'modules' => []]), bcResponse(), 44);
$saved = $repo->clubById(44);
$check(($saved['settings']['modules'] ?? null) === [], 'update stores []');
$check($saved !== null && !in_array(true, $enabled($saved), true), 'no module enabled');

echo "E. Unknown slugs are dropped\n";
[$repo, $bridge] = $fresh([bcClub(45, 'unknown', 'public')]);
$bridge->save($jsonRequest('PUT', ['name' => 'X', 'modules' => ['reading', 'not-a-module']]), bcResponse(), 45);
$saved = $repo->clubById(45);
$check(($saved['settings']['modules'] ?? null) === ['reading'], "stores ['reading']");

echo "F. Read-then-write round trip keeps the defaults\n";
[$repo, $bridge] = $fresh([bcClub(46, 'round-trip', 'public')]);
$read = $decode($bridge->club(bcRequest('GET'), bcResponse(), 46));
$readModules = $read['data']['modules'] ?? null;
$check(is_array($readModules) && in_array('mobile', $readModules, true), "GET reports the modules in effect (mobile included)");
$bridge->save($jsonRequest('PUT', ['name' => 'Round trip', 'modules' => $readModules]), bcResponse(), 46);
$saved = $repo->clubById(46);
$check($saved !== null && $allDefaultsOn($saved), 'every default-on module still enabled after the write-back');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
