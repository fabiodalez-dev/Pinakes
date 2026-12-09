<?php
declare(strict_types=1);

/**
 * z39-server REICAT author authority panel: what is typed is saved, and
 * "Applica" on an SBN candidate never wipes what it does not carry.
 *
 * Save path (form "Salva"): the panel's inputs are persisted by the plugin's
 * author.save.after hook, driven here through the real
 * AuthorRepository::update() and the production hook dispatch.
 *   A. the hook is registered by onActivate()
 *   B. the four typed values are stored exactly
 *   C. emptied fields become NULL
 *   D. writers that do not post the panel (mobile/API/merge) change nothing
 *   E. a partial post changes only what it carries
 *   F. an over-length CCN keeps the stored value, the rest is saved
 *   G. authority_source is not relabelled by a manual save
 *   H. the core save itself still works
 *   I. plugin.json version is bumped so active installs re-register hooks;
 *      the view posts the marker
 *
 * Apply path (POST /admin/authors/{id}/apply-authority):
 *   J. a date-less candidate keeps ccn, role and dates
 *   K. a candidate with dates replaces only the dates
 *   L. an explicit empty value still clears
 *   M. a full payload stores all four
 *   N. 400 for an empty form / over-length value, 404 for an unknown author;
 *      a non-string value (field[]=x) is a 400 that changes nothing, never a
 *      silent clear
 *   O. the panel JS sends qualifier_dates only when the candidate has them
 *
 * Disposable database (tests/helpers/hardening-sandbox-db.php; SKIP without one).
 * Run: php tests/z39-reicat-authority-persistence.unit.php   (exit 0 iff all pass)
 */

use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require_once __DIR__ . '/helpers/hardening-sandbox-db.php';
require_once $root . '/storage/plugins/z39-server/Z39ServerPlugin.php';

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) { $pass++; echo "  OK   {$label}\n"; }
    else     { $fail++; echo "  FAIL {$label}\n"; }
};

$pluginDir = $root . '/storage/plugins/z39-server';

echo "Static contract\n";
$manifest = json_decode((string) file_get_contents($pluginDir . '/plugin.json'), true);
$check(is_array($manifest) && version_compare((string) ($manifest['version'] ?? '0'), '1.4.1', '>'),
    'I plugin.json version > 1.4.1 (active installs re-run onActivate and register the new hook)');
$view = (string) file_get_contents($pluginDir . '/views/reicat/author-fields.php');
$check(str_contains($view, 'name="reicat_authority_present" value="1"'), 'I the panel posts the reicat_authority_present marker');
$check(!str_contains($view, "fd.set('qualifier_dates', c.qualifier_dates || '')"),
    'O the apply request no longer sends an empty qualifier_dates unconditionally');
$check((bool) preg_match("/if \\(c\\.qualifier_dates\\) \\{ fd\\.set\\('qualifier_dates', c\\.qualifier_dates\\); \\}/", $view),
    'O qualifier_dates is sent only inside the candidate-has-dates branch');
$check(!preg_match("/fd\\.set\\('(ccn|qualifier_role)'/", $view), 'O ccn and qualifier_role are never sent by "Applica"');

try {
    $sandbox = hardeningSandboxDb('z39auth');
    $sandboxError = null;
} catch (\Throwable $e) {
    $sandbox = null;
    $sandboxError = $e->getMessage();
}
if ($sandboxError !== null) {
    $check(false, 'the disposable database could be built: ' . $sandboxError);
} elseif ($sandbox === null) {
    echo "SKIP: no database configured (E2E_DB_* or .env)\n";
    echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail === 0 ? 0 : 1);
} else {
    $db = $sandbox['db'];
    $previousHooks = \App\Support\Hooks::getInstance();
    $previousPost = $_POST;
    try {
        $db->query("SET SESSION sql_mode = CONCAT(@@sql_mode, ',STRICT_TRANS_TABLES')");
        $db->query("INSERT INTO plugins (name, display_name, version, is_active, path, main_file) VALUES ('z39-server', 'Z39 Server', '1.4.2', 1, 'z39-server', 'wrapper.php')");
        $plugin = new Z39ServerPlugin($db, new \App\Support\HookManager($db));
        $plugin->onActivate();

        echo "A. registration\n";
        $r = $db->query("SELECT COUNT(*) FROM plugin_hooks WHERE hook_name = 'author.save.after' AND callback_method = 'persistReicatAuthorFields' AND is_active = 1");
        $check((int) $r->fetch_row()[0] === 1, 'A onActivate registers author.save.after -> persistReicatAuthorFields');

        \App\Support\Hooks::init(new \App\Support\HookManager($db));
        $repo = new \App\Models\AuthorRepository($db);

        $db->query("INSERT INTO autori (nome) VALUES ('Italo Calvino')");
        $authorId = (int) $db->insert_id;

        $row = static function () use ($db, $authorId): array {
            $res = $db->query("SELECT nome, ccn, sbn_authorized_form, qualifier_dates, qualifier_role, authority_source FROM autori WHERE id = {$authorId}");
            return $res->fetch_assoc();
        };
        $seed = static function (array $values) use ($db, $authorId): void {
            $stmt = $db->prepare('UPDATE autori SET ccn = ?, sbn_authorized_form = ?, qualifier_dates = ?, qualifier_role = ?, authority_source = ? WHERE id = ?');
            $stmt->bind_param('sssssi', $values['ccn'], $values['sbn_authorized_form'], $values['qualifier_dates'], $values['qualifier_role'], $values['authority_source'], $authorId);
            $stmt->execute();
            $stmt->close();
        };
        $save = static function (array $post, string $nome = 'Italo Calvino') use ($repo, $authorId): bool {
            $_POST = $post;
            return $repo->update($authorId, ['nome' => $nome]);
        };
        $ccnValue = 'IT\\ICCU\\CFIV\\000123';
        $full = [
            'reicat_authority_present' => '1',
            'sbn_authorized_form' => 'Calvino, Italo',
            'ccn' => $ccnValue,
            'qualifier_dates' => '1923-1985',
            'qualifier_role' => 'santo',
        ];

        echo "B. typed values are stored\n";
        $save($full);
        $a = $row();
        $check($a['ccn'] === $ccnValue && $a['qualifier_role'] === 'santo' && $a['sbn_authorized_form'] === 'Calvino, Italo' && $a['qualifier_dates'] === '1923-1985',
            'B all four stored exactly, backslashes intact (' . json_encode($a) . ')');

        echo "C. clearing\n";
        $save(['reicat_authority_present' => '1', 'sbn_authorized_form' => '', 'ccn' => '  ', 'qualifier_dates' => '', 'qualifier_role' => '']);
        $a = $row();
        $check($a['ccn'] === null && $a['sbn_authorized_form'] === null && $a['qualifier_dates'] === null && $a['qualifier_role'] === null,
            'C emptied fields are NULL');

        echo "D. other writers do not erase\n";
        $stored = ['ccn' => $ccnValue, 'sbn_authorized_form' => 'Calvino, Italo', 'qualifier_dates' => '1923-1985', 'qualifier_role' => 'santo', 'authority_source' => 'sbn'];
        $seed($stored);
        $save([]);
        $a = $row();
        $check($a['ccn'] === $ccnValue && $a['qualifier_role'] === 'santo' && $a['qualifier_dates'] === '1923-1985' && $a['sbn_authorized_form'] === 'Calvino, Italo',
            'D a save without the panel (mobile/API/merge) keeps the values');
        $save(['ccn' => 'OTHER']);
        $check($row()['ccn'] === $ccnValue, 'D ccn posted without the panel marker is ignored');

        echo "E. partial post\n";
        $save(['reicat_authority_present' => '1', 'ccn' => 'IT\\ICCU\\X\\1']);
        $a = $row();
        $check($a['ccn'] === 'IT\\ICCU\\X\\1' && $a['qualifier_role'] === 'santo' && $a['qualifier_dates'] === '1923-1985' && $a['sbn_authorized_form'] === 'Calvino, Italo',
            'E only ccn changes');

        echo "F. over-length\n";
        $ok = $save(['reicat_authority_present' => '1', 'ccn' => str_repeat('C', 33), 'qualifier_role' => 'papa']);
        $a = $row();
        $check($ok === true && $a['ccn'] === 'IT\\ICCU\\X\\1' && $a['qualifier_role'] === 'papa',
            'F 33-char ccn keeps the stored ccn, role still saved, update() true');

        echo "G. authority_source\n";
        $check($row()['authority_source'] === 'sbn', 'G authority_source still sbn after manual saves');

        echo "H. core save\n";
        $save($full, 'Italo Calvino Mameli');
        $check(str_contains((string) $row()['nome'], 'Mameli'), 'H the core nome is updated in the same save');

        // ── apply-authority ───────────────────────────────────────────────
        $apply = static function (array $body, int $id) use ($plugin): array {
            $req = (new ServerRequestFactory())->createServerRequest('POST', "/admin/authors/{$id}/apply-authority")->withParsedBody($body);
            $res = $plugin->applyAuthorityAction($req, (new ResponseFactory())->createResponse(), $id);
            return [$res->getStatusCode(), json_decode((string) $res->getBody(), true)];
        };
        $ravv = 'IT\\ICCU\\RAVV\\034152';
        $seedApply = static fn () => $seed(['ccn' => $ravv, 'sbn_authorized_form' => 'Francesco', 'qualifier_dates' => '1181-1226', 'qualifier_role' => 'santo', 'authority_source' => 'manual']);

        echo "J. date-less candidate\n";
        $seedApply();
        [$st, $js] = $apply(['authorized_form' => "Francesco d'Assisi"], $authorId);
        $a = $row();
        $check($st === 200 && ($js['success'] ?? false) === true, 'J success');
        $check($a['sbn_authorized_form'] === "Francesco d'Assisi" && $a['ccn'] === $ravv && $a['qualifier_role'] === 'santo' && $a['qualifier_dates'] === '1181-1226' && $a['authority_source'] === 'sbn',
            'J form applied, ccn/role/dates kept, source sbn (' . json_encode($a) . ')');

        echo "K. candidate with dates\n";
        $apply(['authorized_form' => 'Calvino, Italo', 'qualifier_dates' => '1923-1985'], $authorId);
        $a = $row();
        $check($a['qualifier_dates'] === '1923-1985' && $a['ccn'] === $ravv && $a['qualifier_role'] === 'santo', 'K dates replaced, ccn/role kept');

        echo "L. explicit clear\n";
        $apply(['authorized_form' => 'Calvino, Italo', 'qualifier_dates' => ''], $authorId);
        $a = $row();
        $check($a['qualifier_dates'] === null && $a['ccn'] === $ravv && $a['qualifier_role'] === 'santo', 'L empty dates clears only dates');

        echo "M. full payload\n";
        $apply(['authorized_form' => 'A, B', 'qualifier_dates' => '1900-', 'qualifier_role' => 'papa', 'ccn' => 'IT\\ICCU\\Z\\9'], $authorId);
        $a = $row();
        $check($a['sbn_authorized_form'] === 'A, B' && $a['qualifier_dates'] === '1900-' && $a['qualifier_role'] === 'papa' && $a['ccn'] === 'IT\\ICCU\\Z\\9', 'M all four stored');

        echo "N. errors\n";
        $before = $row();
        [$st] = $apply(['authorized_form' => '  ', 'ccn' => 'X'], $authorId);
        $check($st === 400 && $row() === $before, 'N empty authorized_form: 400, nothing changed');
        [$st] = $apply(['authorized_form' => 'Ok', 'ccn' => str_repeat('C', 33)], $authorId);
        $check($st === 400 && $row() === $before, 'N 33-char ccn: 400, nothing changed');
        [$st] = $apply(['authorized_form' => 'Ok'], $authorId + 999);
        $check($st === 404, 'N unknown author: 404');
        foreach (['ccn' => ['x'], 'qualifier_dates' => ['x'], 'qualifier_role' => ['a' => 'b']] as $column => $value) {
            [$st, $js] = $apply(['authorized_form' => 'Ok', $column => $value], $authorId);
            $check($st === 400 && ($js['success'] ?? null) === false && $row() === $before,
                "N {$column}[]: 400, stored values unchanged (" . json_encode($row()) . ')');
        }
        [$st, $js] = $apply(['authorized_form' => ['x']], $authorId);
        $check($st === 400 && ($js['success'] ?? null) === false && $row() === $before, 'N authorized_form[]: 400, nothing changed');
        [$st] = $apply(['authorized_form' => 'Ok', 'ccn' => ''], $authorId);
        $check($st === 200 && $row()['ccn'] === null, 'N an explicitly empty ccn still clears it');
    } catch (\Throwable $e) {
        $check(false, 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        $_POST = $previousPost;
        if ($previousHooks !== null) {
            \App\Support\Hooks::init($previousHooks);
        }
        ($sandbox['drop'])();
    }
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
