<?php
declare(strict_types=1);

/**
 * Archives: the edit form and the import do not move units at the same time,
 * and what somebody changes while an import runs is looked at again.
 *
 * Run: php tests/archives-tree-lock.unit.php
 */

/** @var ArchivesRoundtrip $t */
$t = require __DIR__ . '/helpers/archives-roundtrip.php';

$a = $t->unit('-A');
$b = $t->unit('-B');
$edit = static function (?int $parent) use ($t, $b): \Psr\Http\Message\ResponseInterface {
    $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', "/admin/archives/{$b}/edit")
        ->withParsedBody(['reference_code' => "{$t->tag}-B", 'institution_code' => 'PINAKES', 'level' => 'fonds', 'constructed_title' => 'B', 'specific_material' => 'text', 'parent_id' => (string) $parent]);
    return $t->plugin->updateAction($request, new \Slim\Psr7\Response(), $b);
};
$other = new ArchivesRoundtrip();
$lock = $other->call('acquireTreeLock');
$t->check(is_string($lock), 'somebody else is moving units');
$page = $edit($a);
$t->same(200, $page->getStatusCode(), 'the form comes back');
$t->check(str_contains(html_entity_decode((string) $page->getBody(), ENT_QUOTES), 'gerarchia è in corso di modifica'), 'and says why');
$t->same(null, $t->row('-B')['parent_id'], 'nothing is moved');
$t->same(303, $edit(null)->getStatusCode(), 'a unit without a parent does not wait');
$other->call('releaseTreeLock', $lock);
$t->same(303, $edit($a)->getStatusCode(), 'then it is saved');
$t->same($a, (int) $t->row('-B')['parent_id'], 'under its parent');
$t->check(is_string($again = $other->call('acquireTreeLock')), 'and the form has given the lock back');
$other->call('releaseTreeLock', (string) $again);

$t->db->query("UPDATE archival_units SET parent_id = NULL, deleted_at = NOW() WHERE id = {$b}");
$warnings = $t->call('linkImportedParents', [[$b, "{$t->tag}-B", ['PINAKES', "{$t->tag}-A"]]]);
$t->same(1, count($warnings), 'a unit deleted while the import runs is reported');

$name = "Rossi {$t->tag}";
$id = $t->insert('authority_records', ['type' => 'person', 'authorised_form' => "Bianchi {$t->tag}"]);
$file = ['type' => 'person', 'authorised_form' => $name, 'history' => 'Di Rossi'];
$t->same(false, $t->call('completeImportedAuthority', $id, $file), 'an authority renamed in the meantime is not completed');
$t->same(null, $t->authority("Bianchi {$t->tag}")['history'], 'and keeps its empty field');
$t->finish();
