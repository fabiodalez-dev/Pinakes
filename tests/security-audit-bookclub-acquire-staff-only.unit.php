<?php
declare(strict_types=1);

/**
 * Security regression (audit 2026-11,
 * storage/plugins/book-club/src/PublicController.php:acquireBook:club-manager-writes-catalogue).
 *
 * acquireBook() was gated by canManage(), which passes for any active club
 * owner/moderator whatever their tipo_utente. Repo::acquireExternalBook()
 * then creates a catalogued libri row, authors, a publisher and a
 * 'disponibile' copy from text a club member typed: a patron who led a
 * reading group could add books and physical copies to the library catalogue.
 * Acquisition is now library staff only (admin/staff), and the
 * "Acquisisci in catalogo" button is rendered only for them.
 *
 * DB-free: the REAL PublicController::acquireBook() runs against an in-memory
 * Repo, and the REAL views/public/show.php is rendered with the variables the
 * controller passes.
 *
 * Run:  php tests/security-audit-bookclub-acquire-staff-only.unit.php   (exit 0 iff all pass)
 */

require __DIR__ . '/helpers/bookclub-controller-stubs.php';

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  OK  {$label}\n"; }
    else     { $fail++; echo "  FAIL {$label}\n"; }
};

/**
 * @param array<string, mixed>|null $membership role_slug + status of user 10, or null
 * @param array<string, mixed> $book
 * @return array{0: int, 1: list<list<mixed>>}
 */
$run = static function (int $userId, string $tipo, ?array $membership, array $book = []): array {
    $repo = bcFakeRepo();
    $repo->clubs['audit-club'] = bcClub(400, 'audit-club', 'public');
    $repo->books[1] = array_merge(['id' => 1, 'club_id' => 400, 'is_external' => 1, 'state' => 'proposed'], $book);
    if ($membership !== null) {
        $repo->members['400:' . $userId] = array_merge(['id' => 7, 'club_id' => 400, 'user_id' => $userId], $membership);
    }
    bcLogin($userId, $tipo);
    $ctrl = bcController(BcTestPublicController::class, $repo);
    $res = $ctrl->acquireBook(bcRequest('POST'), bcResponse(), 'audit-club', 1);
    return [$res->getStatusCode(), $repo->writes];
};
$acquired = static fn (array $writes): int => count(array_filter($writes, static fn (array $w): bool => $w[0] === 'acquireExternalBook'));

echo "A. Patron club managers cannot write to the catalogue\n";
foreach (['owner', 'moderator'] as $role) {
    [$code, $writes] = $run(10, 'standard', ['role_slug' => $role, 'status' => 'active']);
    $check($code === 404 && $acquired($writes) === 0, "standard user, active {$role}: 404, no catalogue write");
}

echo "B. Plain member and non-member\n";
[$code, $writes] = $run(10, 'standard', ['role_slug' => 'member', 'status' => 'active']);
$check($code === 404 && $acquired($writes) === 0, 'plain member: 404, no write');
[$code, $writes] = $run(10, 'standard', null);
$check($code === 404 && $acquired($writes) === 0, 'non-member: 404, no write');

echo "C. Library staff acquire without any club membership\n";
foreach (['staff', 'admin'] as $tipo) {
    [$code, $writes] = $run(1, $tipo, null);
    $check($code === 302 && $acquired($writes) === 1, "{$tipo}: 302, exactly one acquisition");
}

echo "D. Staff checks that still apply\n";
[$code, $writes] = $run(1, 'staff', null, ['club_id' => 401]);
$check($code === 404 && $acquired($writes) === 0, 'book of another club: 404, no write');
$_SESSION = [];
[$code, $writes] = $run(1, 'staff', null, ['is_external' => 0]);
$flash = $_SESSION['bookclub_flash'] ?? null;
$check($code === 302 && $acquired($writes) === 0 && is_array($flash) && $flash['type'] === 'error', 'non-external book: 302 with an error flash, no write');

echo "E. The view renders the acquire button for staff only\n";
$render = static function (bool $canAcquire): string {
    $club = bcClub(400, 'audit-club', 'public', ['description' => '', 'color' => '#4f46e5']);
    $vars = [
        'club' => $club,
        'states' => [['key' => 'proposed', 'label' => 'Proposto', 'color' => '#000000', 'flags' => []]],
        'membership' => ['status' => 'active', 'role_slug' => 'moderator'],
        'isMember' => true,
        'canManage' => true,
        'canAcquire' => $canAcquire,
        'loggedIn' => true,
        'modulePanelsMain' => [],
        'modulePanelsSidebar' => [],
        'pollEligible' => [],
        'books' => [['id' => 1, 'club_id' => 400, 'is_external' => 1, 'state' => 'proposed', 'titolo' => 'External', 'libro_id' => null]],
        'polls' => [],
        'meetings' => [],
        'contentVisible' => true,
        'members' => [],
        'memberCount' => 1,
        'nextMeeting' => null,
        'roles' => [],
        'flash' => null,
    ];
    $html = (static function (array $__vars): string {
        extract($__vars);
        ob_start();
        try {
            include dirname(__DIR__) . '/storage/plugins/book-club/views/public/show.php';
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    })($vars);
    return $html;
};
try {
    $without = $render(false);
    $with = $render(true);
    $hasAcquire = static fn (string $html): bool => preg_match('#<form[^>]+action="[^"]*/books/1/acquire"#', $html) === 1;
    $hasState = static fn (string $html): bool => preg_match('#<form[^>]+action="[^"]*/books/1/state"#', $html) === 1;
    $hasRemove = static fn (string $html): bool => preg_match('#<form[^>]+action="[^"]*/books/1/remove"#', $html) === 1;
    $check(!$hasAcquire($without), 'canAcquire=false: no acquire form');
    $check($hasAcquire($with), 'canAcquire=true: acquire form present');
    $check($hasState($without) && $hasRemove($without), 'manager without canAcquire keeps the state and remove forms');
    $check($hasState($with) && $hasRemove($with), 'staff keep the state and remove forms');
} catch (\Throwable $e) {
    $check(false, 'view render failed: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
