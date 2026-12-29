<?php
declare(strict_types=1);

/**
 * The loan figures of /admin/statistics count only loans that were handed over,
 * over the last twelve calendar months with the empty ones included; a parent
 * work made from a series does not turn "Special" or "12bis" into a number.
 *
 * Run: php tests/loan-statistics-parent-numbers.unit.php
 */

use App\Support\DateHelper;
use App\Support\LoanStatistics;
use App\Support\StatisticsSections;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

$t = require __DIR__ . '/helpers/flows-review-d3.php';
require_once $t->root . '/storage/plugins/mobile-api/MobileApiPlugin.php';
require_once $t->root . '/app/helpers.php';
$db = $t->db;
$prefix = 'ZZ_STAT_' . $t->run;
$t->onCleanup(static function () use ($db, $prefix): void {
    $ids = array_map(static fn (array $r): int => (int) $r[0], $db->query("SELECT id FROM libri WHERE titolo LIKE '{$prefix}%'")->fetch_all(MYSQLI_NUM));
    if ($ids !== []) {
        $in = implode(',', $ids);
        $db->query("DELETE FROM log_modifiche WHERE tabella = 'libri' AND record_id IN ({$in})");
        $db->query("DELETE FROM volumi WHERE opera_id IN ({$in}) OR volume_id IN ({$in})");
        $db->query("DELETE FROM libri WHERE id IN ({$in})");
    }
    $db->query("DELETE FROM collane WHERE nome LIKE '{$prefix}%'");
});
$book = static function (string $label, string $series = '', ?string $number = null) use ($db, $prefix): int {
    $stmt = $db->prepare('INSERT INTO libri SET titolo = ?, collana = NULLIF(?, \'\'), numero_serie = ?, copie_totali = 1, copie_disponibili = 1');
    $title = "{$prefix} {$label}";
    $stmt->bind_param('sss', $title, $series, $number);
    $stmt->execute();
    return (int) $db->insert_id;
};

$t->section('loan figures');
$first = (new DateTimeImmutable(DateHelper::today()))->modify('first day of this month');
$id = $book('Never lent');
$reader = 0;
$loan = static function (string $state, string $date) use ($db, $id, &$reader): void {
    $active = (int) in_array($state, ['pendente', 'prenotato', 'da_ritirare', 'in_corso', 'in_ritardo'], true);
    $db->query("INSERT INTO prestiti (libro_id, utente_id, data_prestito, data_scadenza, stato, attivo) VALUES ({$id}, {$reader}, '{$date}', '{$date}', '{$state}', {$active})");
};
$totals = static fn (): array => array_map('intval', array_column(LoanStatistics::loansByMonth($db), 'totale_prestiti', 'mese'));

// Everything below is rolled back: the figures are read on these loans alone.
$db->begin_transaction();
$db->query('DELETE FROM prestiti');
$db->query("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, tipo_utente, stato, email_verificata) VALUES ('ST{$t->run}', 'Stat', 'Reader', 'stat-{$t->run}@example.invalid', 'x', 'standard', 'attivo', 1)");
$reader = (int) $db->insert_id;
foreach (['annullato', 'scaduto', 'pendente', 'prenotato', 'da_ritirare'] as $state) {
    $loan($state, DateHelper::today());
}
$t->check(LoanStatistics::topBooks($db) === [], 'a book that was only asked for is not among the most borrowed', json_encode(LoanStatistics::topBooks($db)));
$t->check(LoanStatistics::topReaders($db) === [], 'nor is its reader among the most active');
$t->check((int) LoanStatistics::overview($db)['utenti_con_prestiti'] === 0, 'nor a user with loans');
$t->check(array_sum($totals()) === 0, 'nor a loan of the month', json_encode($totals()));
foreach (['restituito', 'perso', 'danneggiato', 'in_ritardo'] as $state) {
    $loan($state, DateHelper::today());
}
$t->check((int) (LoanStatistics::topBooks($db)[0]['prestiti_totali'] ?? 0) === 4 && (int) (LoanStatistics::topReaders($db)[0]['prestiti_totali'] ?? 0) === 4
    && (int) LoanStatistics::overview($db)['utenti_con_prestiti'] === 1, 'loans that were handed over count, also when lost or damaged');

$db->query('DELETE FROM prestiti');
$secondBook = $book('Also lent');
$db->query("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, tipo_utente, stato, email_verificata) VALUES ('SB{$t->run}', 'Second', 'Reader', 'second-{$t->run}@example.invalid', 'x', 'standard', 'attivo', 1)");
$secondReader = (int) $db->insert_id;
$db->query("INSERT INTO prestiti (libro_id, utente_id, data_prestito, data_scadenza, stato, attivo) VALUES ({$secondBook}, {$secondReader}, CURDATE(), CURDATE(), 'restituito', 0)");
$loan('restituito', DateHelper::today());
$t->check(array_map('intval', array_column(LoanStatistics::topBooks($db), 'id')) === [$id, $secondBook], 'tied books in stable ID order');
$t->check(array_map('intval', array_column(LoanStatistics::topReaders($db), 'id')) === [$reader, $secondReader], 'tied readers in stable ID order');
$db->query('DELETE FROM prestiti');
$loan('restituito', $first->modify('-11 months')->format('Y-m-d'));
$loan('restituito', $first->modify('-11 months')->modify('-1 day')->format('Y-m-d'));
$loan('restituito', $first->format('Y-m-d'));
$loan('in_corso', $first->modify('+1 month')->format('Y-m-d'));
$months = [];
for ($i = 11; $i >= 0; $i--) {
    $months[$first->modify("-{$i} months")->format('Y-m')] = in_array($i, [0, 11], true) ? 1 : 0;
}
$t->check($totals() === $months, 'twelve calendar months, the first one whole and the empty ones with zero', json_encode($totals()));
// The day the figures were asked for decides both the months listed and the loans counted.
$past = $first->modify('-36 months');
$loan('restituito', $past->modify('-11 months')->format('Y-m-d'));
$loan('restituito', $past->modify('-1 day')->format('Y-m-d'));
$loan('restituito', $past->modify('+1 month')->format('Y-m-d'));
$then = array_map('intval', array_column(LoanStatistics::loansByMonth($db, $past->format('Y-m-d')), 'totale_prestiti', 'mese'));
$t->check(count($then) === 12 && array_sum($then) === 2 && ($then[$past->modify('-11 months')->format('Y-m')] ?? 0) === 1 && ($then[$past->modify('-1 month')->format('Y-m')] ?? 0) === 1, 'the months listed and the loans counted share one period', json_encode($then));
$media = array_sum(array_column(StatisticsSections::loansByMediaType($db), 'totale'));
$t->check($media === 2, 'the loans per material cover the same months, at both ends', (string) $media);
$overrides = new ReflectionProperty(\App\Support\Features::class, 'overrides');
$overrides->setValue(null, ['circulation_rules' => true]);
if ((int) $t->scalar('SELECT COUNT(*) FROM tipologie_lettore WHERE attiva = 1 AND predefinita = 1') === 0) {
    $db->query("INSERT INTO tipologie_lettore (codice, nome, predefinita, ordinamento) VALUES ('st{$t->run}', 'Standard', 1, 0)");
}
$patrons = StatisticsSections::loansByPatronType($db);
$t->check($patrons !== null && array_sum(array_column($patrons['rows'], 'value')) === 2, 'and so do those per patron type', json_encode($patrons));

(new ReflectionProperty(\App\Support\Features::class, 'overrides'))->setValue(null, ['fines' => true]);
$db->query('DELETE FROM movimenti_lettore');
foreach ([[LoanStatistics::yearStart(), '1.00'], [$first->modify('-11 months')->modify('-1 day')->format('Y-m-d'), '20.00'], [DateHelper::today(), '4.00']] as [$day, $amount]) {
    $db->query("INSERT INTO movimenti_lettore (utente_id, tipo, importo, created_at) VALUES ({$reader}, 'multa_ritardo', {$amount}, '{$day} 12:00:00')");
}
$fines = StatisticsSections::fines($db);
$report = array_sum(array_column(\App\Services\PatronLedger::forDb($db)->periodTotals(...LoanStatistics::finesPeriod([])), 'addebitato'));
$t->check($report === 500 && ($fines['rows'][0]['value'] ?? null) === \App\Services\FineParameters::format(500), 'the fines section covers the months of the fines report, with the same total', json_encode([$report, $fines]));
(new ReflectionProperty(\App\Support\Features::class, 'overrides'))->setValue(null, []);
$db->rollback();

$t->section('parent work from a series');
$series = "{$prefix} Series";
$ids = [];
foreach (['One' => '1', 'Two' => '02', 'Twelve' => '12', 'Bis' => '12bis', 'Zeros' => '0000000014', 'Special' => 'Special', 'Huge' => '99999999', 'None' => null] as $label => $number) {
    $ids[$label] = $book($label, $series, $number === null ? null : (string) $number);
}
$request = (new ServerRequestFactory())->createServerRequest('POST', '/admin/series/parent')
    ->withParsedBody(['collana' => $series, 'parent_title' => "{$prefix} Parent"]);
unset($_SESSION['success_message'], $_SESSION['error_message']);
(new \App\Controllers\CollaneController())->createParentWork($request, (new ResponseFactory())->createResponse(), $db);
$volumes = array_map('intval', array_column($db->query('SELECT volume_id, numero_volume FROM volumi WHERE volume_id IN (' . implode(',', $ids) . ')')->fetch_all(MYSQLI_ASSOC), 'numero_volume', 'volume_id'));
$t->check(count($volumes) === 8, 'every book is a volume', json_encode([$volumes, $_SESSION['error_message'] ?? null]));
$t->check(($volumes[$ids['One']] ?? 0) === 1 && ($volumes[$ids['Two']] ?? 0) === 2 && ($volumes[$ids['Twelve']] ?? 0) === 12, 'whole numbers stay', json_encode($volumes));
$t->check(($volumes[$ids['Zeros']] ?? 0) === 14, 'also behind many zeros', json_encode($volumes));
$t->check(count(array_unique($volumes)) === 8 && min($volumes ?: [0]) >= 1, 'the others get a free number, no two alike', json_encode($volumes));
$message = (string) ($_SESSION['success_message'] ?? '');
$t->check(str_contains($message, '12bis') && str_contains($message, 'Special') && str_contains($message, '99999999'), 'and the message names them', $message);

// A book that is already a volume of another work is not linked again: its number is free here.
$series = "{$prefix} Shared";
$other = $book('Other work');
$taken = $book('Taken', $series, '1');
$left = $book('Left', $series, 'Special');
$db->query("INSERT INTO volumi (opera_id, volume_id, numero_volume) VALUES ({$other}, {$taken}, 1)");
(new \App\Controllers\CollaneController())->createParentWork($request->withParsedBody(['collana' => $series, 'parent_title' => "{$prefix} Shared Parent"]), (new ResponseFactory())->createResponse(), $db);
$t->check((int) $t->scalar("SELECT numero_volume FROM volumi WHERE volume_id = {$left}") === 1, 'a book of another work takes no number', (string) $t->scalar("SELECT numero_volume FROM volumi WHERE volume_id = {$left}"));
$t->check((int) $t->scalar("SELECT opera_id FROM volumi WHERE volume_id = {$taken}") === $other, 'and stays where it was');

// Every book is a volume of another work: there is nothing to make a work of.
$series = "{$prefix} All Taken";
$gone = $book('All taken', $series, '1');
$db->query("INSERT INTO volumi (opera_id, volume_id, numero_volume) VALUES ({$other}, {$gone}, 2)");
unset($_SESSION['success_message'], $_SESSION['error_message']);
$answer = (new \App\Controllers\CollaneController())->createParentWork($request->withParsedBody(['collana' => $series, 'parent_title' => "{$prefix} Empty Parent"]), (new ResponseFactory())->createResponse(), $db);
$t->check((int) $t->scalar("SELECT COUNT(*) FROM libri WHERE titolo = '{$prefix} Empty Parent'") === 0, 'no work without volumes is created');
$t->check(!isset($_SESSION['success_message']) && str_contains((string) ($_SESSION['error_message'] ?? ''), $series) && str_ends_with($answer->getHeaderLine('Location'), '/admin/series'), 'and the message says why', json_encode([$_SESSION['success_message'] ?? null, $_SESSION['error_message'] ?? null]));

$create = static function (string $series, string $title) use ($request, $db, $t, $prefix): array {
    unset($_SESSION['success_message'], $_SESSION['error_message']);
    (new \App\Controllers\CollaneController())->createParentWork($request->withParsedBody(['collana' => $series, 'parent_title' => "{$prefix} {$title}"]), (new ResponseFactory())->createResponse(), $db);
    $work = (int) $t->scalar("SELECT id FROM libri WHERE titolo = '{$prefix} {$title}' AND deleted_at IS NULL");
    return [$work, array_map('intval', array_column($db->query("SELECT volume_id FROM volumi WHERE opera_id = {$work} ORDER BY volume_id")->fetch_all(MYSQLI_ASSOC), 'volume_id'))];
};
// The same series again: the first work is one of its books by now, but not a volume.
$series = "{$prefix} Twice";
$pair = [$book('Twice 1', $series, '1'), $book('Twice 2', $series, '2')];
[$firstWork, $firstVolumes] = $create($series, 'Twice Work');
$t->check($firstWork > 0 && $firstVolumes === $pair, 'the first work takes the books', json_encode([$firstWork, $firstVolumes]));
[$again, $againVolumes] = $create($series, 'Twice Work Again');
$t->check($again === 0 && isset($_SESSION['error_message']), 'a second one does not take the first as its volume', json_encode([$again, $againVolumes]));
$later = $book('Twice 3', $series, '3');
$t->check($create($series, 'Twice Work Later')[1] === [$later], 'and takes only a book added since', json_encode($_SESSION['error_message'] ?? null));

// Deleting a work leaves its rows in volumi: its books are free all the same.
$series = "{$prefix} Deleted";
$pair = [$book('Deleted 1', $series, '1'), $book('Deleted 2', $series, '2')];
[$deletedWork] = $create($series, 'Deleted Work');
(new \App\Models\BookRepository($db))->delete($deletedWork);
[$newWork, $newVolumes] = $create($series, 'Deleted Work Again');
$t->check($newWork > 0 && $newVolumes === $pair, 'the books of a deleted work go to the new one', json_encode([$newWork, $newVolumes, $_SESSION['error_message'] ?? null]));

// A series of works, each with volumes outside of it, can still become one work.
$series = "{$prefix} Works";
$nested = $book('Nested work', $series, '1');
$inner = $book('Inner volume');
$db->query("INSERT INTO volumi (opera_id, volume_id, numero_volume) VALUES ({$nested}, {$inner}, 1)");
$t->check($create($series, 'Work of Works')[1] === [$nested], 'a work whose volumes are not in the series is taken as before', json_encode($_SESSION['error_message'] ?? null));

$full = array_map(static fn (int $n): array => ['numero_serie' => (string) $n], range(1, 65535));
$t->check(\App\Controllers\CollaneController::volumeNumbers($full)[65534] === 65535, 'the last number a volume can have is used');
$stopped = false;
try {
    \App\Controllers\CollaneController::volumeNumbers([...$full, ['numero_serie' => 'Special']]);
} catch (\DomainException) {
    $stopped = true;
}
$t->check($stopped, 'and there is no number after it: refused, not cut down to one already taken');

$t->section('the same through the Mobile API');
/** Runs $afterCommit once, right after a commit; from then on it can refuse every statement. */
final class AfterCommitDb extends mysqli
{
    public ?Closure $afterCommit = null;
    public bool $refuse = false;

    public function commit(int $flags = 0, ?string $name = null): bool
    {
        $done = parent::commit($flags, $name);
        $hook = $this->afterCommit;
        $this->afterCommit = null;
        $hook !== null && $hook($this);
        return $done;
    }

    public function prepare(string $query): mysqli_stmt|false
    {
        return $this->refuse ? throw new mysqli_sql_exception('link lost after the commit') : parent::prepare($query);
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        return $this->refuse ? throw new mysqli_sql_exception('link lost after the commit') : parent::query($query, $result_mode);
    }
}
$viaApi = static function (string $label, Closure $afterCommit) use ($t, $db, $prefix, $book): array {
    $name = "{$prefix} {$label}";
    $db->query("INSERT INTO collane (nome) VALUES ('{$name}')");
    $seriesId = (int) $db->insert_id;
    $first = $book("{$label} 1", $name, '1');
    $special = $book("{$label} S", $name, 'Special');
    /** @var AfterCommitDb $link */
    $link = ($t->connect)(AfterCommitDb::class);
    $link->set_charset('utf8mb4');
    \App\Support\DateHelper::synchronizeDatabaseSession($link);
    $link->afterCommit = static fn (AfterCommitDb $c) => $afterCommit($c, $special);
    $body = (new \Slim\Psr7\Factory\StreamFactory())->createStream((string) json_encode(['title' => "{$name} Parent"]));
    $request = (new ServerRequestFactory())->createServerRequest('POST', '/staff/series')->withHeader('Content-Type', 'application/json')->withBody($body);
    $response = (new \App\Plugins\MobileApi\Controllers\StaffSeriesController($link))->parentWork($request, (new ResponseFactory())->createResponse(), $seriesId);
    $link->close();
    $parent = (int) $t->scalar("SELECT id FROM libri WHERE titolo = '{$name} Parent'");
    $data = json_decode((string) $response->getBody(), true)['data'] ?? null;
    $expected = ['book_id' => $parent, 'title' => "{$name} Parent", 'renumbered' => [['book_id' => $special, 'series_number' => 'Special', 'volume_number' => 2]]];
    return [$parent > 0 && $response->getStatusCode() === 201 && $data === $expected, json_encode([$response->getStatusCode(), $data, $expected])];
};
[$ok, $detail] = $viaApi('Edited', static function (AfterCommitDb $c, int $special) use ($db): void {
    $db->query("UPDATE libri SET numero_serie = '7' WHERE id = {$special}");
    $db->query("UPDATE libri_collane SET numero_serie = '7' WHERE libro_id = {$special}");
});
$t->check($ok, 'a number changed right after the creation is still reported as it was', $detail);
[$ok, $detail] = $viaApi('Lost', static function (AfterCommitDb $c): void {
    $c->refuse = true;
});
$t->check($ok, 'a work already saved is answered with its id, whatever fails afterwards', $detail);

$t->finish();
