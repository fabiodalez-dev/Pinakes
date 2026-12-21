<?php
declare(strict_types=1);

/**
 * Patron ledger behaviour (plan §7) against the slot database.
 *
 *  A. late return through LoanRepository::close(): one multa_ritardo row with
 *     key late:<id>; a repeated charge (retry) writes nothing more;
 *  B. undo of the return → storno, a later return charges again (late:<id>:2);
 *  C. payment / waiver / manual charge validation (amount, reason, balance);
 *  D. debt block: checkUser() and the SQL fragment agree, before and after the
 *     threshold; the balance subquery uses the utente_id index (EXPLAIN);
 *  E. zero config: with no fine settings a late return writes no row and the
 *     fragment admits the user.
 *
 * Run: php tests/patron-ledger.unit.php (exit code is the verdict)
 * Data markers: titles ZZ_LEDGER_<run>_%, emails zz-ledger-<tag>-<run>@test.local
 * (cleanup removes this run's rows; another run's only when older than a day).
 */

use App\Models\LoanRepository;
use App\Services\FineParameters;
use App\Services\PatronLedger;
use App\Support\DateHelper;
use App\Support\LoanEligibility;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
// The module under test is on, whatever features.* says in the database
// this runs against (Settings → Modules / Loans).
\App\Support\Features::override('fines', true);
foreach (['automatic_fines', 'debt_block', 'loss_penalties'] as $control) { \App\Support\Features::override($control, true); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label) use (&$passed, &$failed): void {
    echo ($ok ? '  OK  ' : '  FAIL ') . $label . PHP_EOL;
    $ok ? $passed++ : $failed++;
};

$env = [];
foreach (preg_split('/\r?\n/', (string) @file_get_contents($root . '/.env')) as $line) {
    if (!str_contains($line, '=') || str_starts_with(trim($line), '#')) {
        continue;
    }
    [$key, $value] = explode('=', $line, 2);
    $env[trim($key)] = trim(trim($value), "\"'");
}
// Socket when one is configured and present (local dev), TCP otherwise (CI).
$socket = getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? '');
try {
    $user = getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? '');
    $pass = getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ($env['DB_PASSWORD'] ?? ''));
    $name = getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? '');
    $db = $socket !== '' && file_exists($socket)
        ? new mysqli(null, $user, $pass, $name, 0, $socket)
        : new mysqli(getenv('E2E_DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1'), $user, $pass, $name, (int) (getenv('E2E_DB_PORT') ?: ($env['DB_PORT'] ?? 3306)));
    $db->set_charset('utf8mb4');
    DateHelper::synchronizeDatabaseSession($db);
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL: database unreachable — the behavioural checks are mandatory: {$e->getMessage()}\n");
    exit(1);
}

$run = bin2hex(random_bytes(4));
$settingKeys = ['daily_fine', 'fine_grace_days', 'fine_max_per_loan', 'debt_block_threshold', 'legacy_penalties_backfilled'];
$savedSettings = [];
foreach ($settingKeys as $k) {
    $r = $db->query("SELECT setting_value FROM system_settings WHERE category = 'loans' AND setting_key = '{$k}'")->fetch_row();
    $savedSettings[$k] = $r === null ? null : (string) $r[0];
}
$setSetting = static function (string $key, ?string $value) use ($db): void {
    if ($value === null) {
        $db->query("DELETE FROM system_settings WHERE category = 'loans' AND setting_key = '" . $db->real_escape_string($key) . "'");
        return;
    }
    $stmt = $db->prepare("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('loans', ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    $stmt->bind_param('ss', $key, $value);
    $stmt->execute();
    $stmt->close();
};
// Run-scoped: only the rows of this $run, so a concurrent run on the same
// database keeps its own. Leftovers of a crashed run (older than a day) go
// in a separate pass before the checks.
$purge = static function (string $userCond, string $bookCond) use ($db): void {
    $db->query("DELETE m FROM movimenti_lettore m JOIN utenti u ON u.id = m.utente_id WHERE {$userCond}");
    $db->query("DELETE p FROM prestiti p JOIN utenti u ON u.id = p.utente_id WHERE {$userCond}");
    $db->query("DELETE p FROM prestiti p JOIN libri l ON l.id = p.libro_id WHERE {$bookCond}");
    $db->query("DELETE c FROM copie c JOIN libri l ON l.id = c.libro_id WHERE {$bookCond}");
    $db->query("DELETE l FROM libri l WHERE {$bookCond}");
    $db->query("DELETE u FROM utenti u WHERE {$userCond}");
};
$cleanup = static function () use ($purge, $run): void {
    $purge("u.email LIKE 'zz-ledger-%-{$run}@test.local'", "l.titolo LIKE 'ZZ\\_LEDGER\\_{$run}\\_%'");
};
$cleanupStale = static function () use ($purge): void {
    $purge("u.email LIKE 'zz-ledger-%@test.local' AND u.created_at < NOW() - INTERVAL 1 DAY", "l.titolo LIKE 'ZZ\\_LEDGER\\_%' AND l.created_at < NOW() - INTERVAL 1 DAY");
};

$today = DateHelper::today();
$daysAgo = static fn (int $n): string => (new DateTimeImmutable($today))->modify("-{$n} days")->format('Y-m-d');

$newUser = static function (string $tag) use ($db, $run): int {
    $email = "zz-ledger-{$tag}-{$run}@test.local";
    $card = 'ZL' . substr($run, 0, 6) . $tag;
    $stmt = $db->prepare("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, email_verificata, privacy_accettata) VALUES (?, 'Zz', 'Ledger', ?, 'x', 'attivo', 'standard', 1, 1)");
    $stmt->bind_param('ss', $card, $email);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
};
$newLoan = static function (int $userId, string $start, string $due) use ($db, $run): int {
    $title = 'ZZ_LEDGER_' . $run . '_' . bin2hex(random_bytes(2));
    $db->query("INSERT INTO libri (titolo, copie_totali, copie_disponibili, stato) VALUES ('" . $db->real_escape_string($title) . "', 1, 0, 'prestato')");
    $bookId = (int) $db->insert_id;
    $db->query("INSERT INTO copie (libro_id, numero_inventario, stato) VALUES ({$bookId}, 'ZZL-" . $db->real_escape_string($run) . "-{$bookId}', 'prestato')");
    $copyId = (int) $db->insert_id;
    $stmt = $db->prepare("INSERT INTO prestiti (libro_id, copia_id, utente_id, data_prestito, data_scadenza, stato, origine, attivo) VALUES (?, ?, ?, ?, ?, 'in_ritardo', 'diretto', 1)");
    $stmt->bind_param('iiiss', $bookId, $copyId, $userId, $start, $due);
    $stmt->execute();
    $id = (int) $stmt->insert_id;
    $stmt->close();
    return $id;
};
$count = static fn (string $where): int => (int) $db->query("SELECT COUNT(*) FROM movimenti_lettore WHERE {$where}")->fetch_row()[0];
$sqlEligible = static function (int $userId) use ($db, $today): bool {
    $stmt = $db->prepare('SELECT COUNT(*) FROM utenti u WHERE u.id = ? AND ' . LoanEligibility::eligibleUserWhere('u', $db));
    $stmt->bind_param('is', $userId, $today);
    $stmt->execute();
    $n = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $n === 1;
};

// A concurrent run's fresh rows (another marker): the cleanups must leave them.
$otherRun = bin2hex(random_bytes(4));
$db->query("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, stato, tipo_utente, email_verificata, privacy_accettata) VALUES ('ZLO" . substr($otherRun, 0, 6) . "', 'Zz', 'Ledger', 'zz-ledger-other-{$otherRun}@test.local', 'x', 'attivo', 'standard', 1, 1)");
$sentinelUser = (int) $db->insert_id;
$db->query("INSERT INTO libri (titolo, copie_totali, copie_disponibili) VALUES ('ZZ_LEDGER_{$otherRun}_sentinel', 0, 0)");
$sentinelBook = (int) $db->insert_id;

try {
    $cleanupStale();
    $cleanup();
    $setSetting('daily_fine', '0.50');
    $setSetting('fine_grace_days', '2');
    $setSetting('fine_max_per_loan', null);
    $setSetting('debt_block_threshold', null);

    $ledger = new PatronLedger($db);

    echo "A. Late return → one late fine, idempotent\n";
    $u1 = $newUser('a');
    $loan1 = $newLoan($u1, $daysAgo(20), $daysAgo(5));
    $preview = $ledger->previewLateFine($loan1);
    $check($preview['days'] === 5 && $preview['cents'] === 250, 'preview before return: 5 days, 2.50');
    $check((new LoanRepository($db))->close($loan1) === true, 'loan closed through LoanRepository::close()');
    $check($count("prestito_id = {$loan1} AND tipo = 'multa_ritardo' AND chiave_idempotenza = 'late:{$loan1}' AND importo = 2.50") === 1, 'one multa_ritardo of 2.50 with key late:<id>');
    $check($ledger->chargeLateReturn($loan1) === 0, 'a repeated charge (retry of the same return) writes nothing');
    $check($count("prestito_id = {$loan1}") === 1, 'still exactly one row for the loan');
    $check((new LoanRepository($db))->close($loan1) === false && $count("prestito_id = {$loan1}") === 1, 'a second close() of the closed loan is refused and charges nothing');
    $check($ledger->balanceCents($u1) === 250, 'balance 2.50');
    $check($ledger->lateFineDays($loan1) === 5, 'days late stored with the fine (5)');

    echo "B. Undo → storno, re-return → new charge\n";
    $check($ledger->reverseLateFine($loan1, 'Restituzione annullata', null) === 250, 'reverseLateFine reverses 2.50');
    $check($count("prestito_id = {$loan1} AND tipo = 'storno' AND importo = -2.50 AND chiave_idempotenza = 'storno:late:{$loan1}:1'") === 1, 'storno row with its own key');
    $check($ledger->balanceCents($u1) === 0 && $ledger->lateFineNetCents($loan1) === 0, 'balance and net late fine back to 0');
    $check($ledger->reverseLateFine($loan1, 'again', null) === 0, 'nothing left to reverse: no second storno');
    $check($ledger->chargeLateReturn($loan1) === 250 && $count("chiave_idempotenza = 'late:{$loan1}:2'") === 1, 'the next return charges again under late:<id>:2');
    $check($ledger->chargeLateReturn($loan1) === 0, '...and that one is idempotent too');

    echo "C. Payment, waiver, manual charge\n";
    $threw = static function (callable $fn): string {
        try {
            $fn();
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
        return '';
    };
    $check($threw(fn () => $ledger->recordPayment($u1, 300, 'contanti', null, null)) === 'amount_exceeds_balance', 'payment above the balance refused');
    $check($threw(fn () => $ledger->recordPayment($u1, 100, 'bitcoin', null, null)) === 'invalid_method', 'unknown payment method refused');
    $check($threw(fn () => $ledger->waive($u1, 100, '   ', null)) === 'reason_required', 'waiver without a reason refused');
    $check($threw(fn () => $ledger->manualCharge($u1, 0, 'x', null)) === 'invalid_amount', 'zero manual charge refused');
    $check($threw(fn () => $ledger->manualCharge($u1, 100, '', null)) === 'description_required', 'manual charge without description refused');
    $payId = $ledger->recordPayment($u1, 100, 'pos', 'acconto', null);
    $check($payId > 0 && $ledger->balanceCents($u1) === 150, 'payment of 1.00 → balance 1.50');
    $check($ledger->balanceAfterCents($u1, $payId) === 150, 'balance after the payment (receipt) 1.50');
    $ledger->waive($u1, 150, 'Prima volta', null);
    $check($ledger->balanceCents($u1) === 0, 'waiver of the rest → balance 0');
    $ledger->manualCharge($u1, 700, 'Tessera sostitutiva', null);
    $check($ledger->balanceCents($u1) === 700 && $count("utente_id = {$u1} AND tipo = 'addebito_manuale' AND importo = 7.00") === 1, 'manual charge 7.00');

    echo "C1. One desk form, one movement: a replayed request_key\n";
    $key = 'form:' . bin2hex(random_bytes(16));
    $first = $ledger->recordPayment($u1, 100, 'contanti', 'doppio invio', null, $key);
    $check($first > 0 && $ledger->recordPayment($u1, 100, 'contanti', 'doppio invio', null, $key) === $first && $ledger->balanceCents($u1) === 600, 'the same payment sent twice under one key is recorded once and answered with the same movement');
    $check($threw(fn () => $ledger->recordPayment($u1, 200, 'contanti', 'doppio invio', null, $key)) === 'duplicate_request', 'the same key with another amount is refused as duplicate_request');
    $check($threw(fn () => $ledger->recordPayment($u1, 100, 'pos', 'doppio invio', null, $key)) === 'duplicate_request', '...and with another payment method');
    $check($threw(fn () => $ledger->waive($u1, 100, 'doppio invio', null, null, $key)) === 'duplicate_request', '...and as a waiver instead of a payment');
    $check($threw(fn () => $ledger->manualCharge($u1, 100, 'doppio invio', null, $key)) === 'duplicate_request', '...and as a manual charge');
    $check($ledger->balanceCents($u1) === 600 && $count("utente_id = {$u1} AND chiave_idempotenza = '" . $db->real_escape_string($key) . "'") === 1, 'none of them wrote a row');
    $chargeKey = 'form:' . bin2hex(random_bytes(16));
    $chargeId = $ledger->manualCharge($u1, 100, 'Tessera', null, $chargeKey);
    $check($ledger->manualCharge($u1, 100, 'Tessera', null, $chargeKey) === $chargeId, 'a manual charge replayed as sent is answered with its movement');
    $check($threw(fn () => $ledger->manualCharge($u1, 100, 'Tessera nuova', null, $chargeKey)) === 'duplicate_request', 'a manual charge replayed with another description is refused');
    $check($ledger->balanceCents($u1) === 700, 'balance back to 7.00 (section D counts on it)');

    echo "C2. Inside the caller's transaction, and the desk waiver\n";
    $u4 = $newUser('tx');
    $db->begin_transaction();
    $ledger->manualCharge($u4, 400, 'Dentro la transazione', null);
    $ledger->waive($u4, 400, 'Condono in transazione', null);
    $db->rollback();
    $check($count("utente_id = {$u4}") === 0, 'a charge and a waiver written inside begin_transaction() roll back with the caller');
    $loan4 = $newLoan($u4, $daysAgo(20), $daysAgo(5));
    $check((new LoanRepository($db))->close($loan4) === true && $ledger->lateFineNetCents($loan4) === 250, 'late return: 2.50 standing on the loan');
    $ledger->waive($u4, 250, 'Condono al rientro', null, $loan4);
    $check($ledger->lateFineNetCents($loan4) === 0 && $ledger->balanceCents($u4) === 0, 'a waiver for the loan leaves no fine on it (return email, loan page)');
    $check($ledger->reverseLateFine($loan4, 'Restituzione annullata', null) === 250 && $ledger->balanceCents($u4) === 0, 'undoing a waived return reverses the fine and its waiver: the patron is not credited');
    $check($count("prestito_id = {$loan4} AND tipo = 'storno' AND importo = 2.50 AND chiave_idempotenza = 'storno:waiver:{$loan4}:1'") === 1, 'the waiver is reversed by its own storno row');
    $check($ledger->lateFineNetCents($loan4) === 0, 'nothing standing on the loan after the undo');
    $check($ledger->chargeLateReturn($loan4) === 250 && $ledger->lateFineNetCents($loan4) === 250 && $ledger->balanceCents($u4) === 250, 'the next return of the loan charges its fine again');

    echo "C3. Undoing a return keeps the trace of an earlier extension\n";
    $u5 = $newUser('ext');
    $loan5 = $newLoan($u5, $daysAgo(30), $daysAgo(10));
    $extWaived = $ledger->waiveAccruedOnExtension($loan5, 'Proroga concordata', null);
    $check($extWaived > 0 && $ledger->balanceCents($u5) === 0, 'the extension writes its fine and waives it');
    $db->query("UPDATE prestiti SET data_scadenza = '" . $daysAgo(5) . "' WHERE id = {$loan5}");
    $check((new LoanRepository($db))->close($loan5) === true, 'the extended loan comes back late');
    $returnFine = $ledger->lateFineNetCents($loan5);
    $returnRow = (int) round(100 * (float) $db->query("SELECT importo FROM movimenti_lettore WHERE chiave_idempotenza = 'late:{$loan5}'")->fetch_row()[0]);
    $check($returnFine === 250 && $returnRow === 250, "the return charges the 5 days after the new due date, the extension pair nets to zero (got {$returnFine})");
    $check($ledger->reverseLateFine($loan5, 'Restituzione annullata', null) === $returnFine, 'undoing the return reverses the return fine only');
    $check($count("prestito_id = {$loan5} AND tipo = 'storno' AND chiave_idempotenza LIKE 'storno:waiver:%'") === 0, "the extension's waiver is not reversed (no storno:waiver row)");
    $check($ledger->balanceCents($u5) === 0 && $ledger->lateFineNetCents($loan5) === 0, 'balance and net fine back to 0');

    echo "D. Debt block: PHP and SQL agree\n";
    $check(LoanEligibility::checkUser($db, $u1) === null && $sqlEligible($u1), 'no threshold: eligible in PHP and SQL');
    $setSetting('debt_block_threshold', '5,00');
    $check(LoanEligibility::checkUser($db, $u1) === 'debt_block', 'threshold 5, balance 7: checkUser → debt_block');
    $check(!$sqlEligible($u1), 'threshold 5, balance 7: eligibleUserWhere excludes the user');
    $setSetting('debt_block_threshold', '7.00');
    $check(LoanEligibility::checkUser($db, $u1) === null && $sqlEligible($u1), 'balance equal to the threshold is not over it: eligible');
    $setSetting('debt_block_threshold', '5');
    $ledger->recordPayment($u1, 200, 'contanti', null, null);
    $check(LoanEligibility::checkUser($db, $u1) === null && $sqlEligible($u1), 'after paying down to 5.00: eligible again');
    $check(str_contains(LoanEligibility::errorMessage('debt_block'), 'soglia') || LoanEligibility::errorMessage('debt_block') !== '', 'debt_block has its own message');

    echo "D2. Legacy penalties not converted yet, and a failed schema probe\n";
    // A prestiti.sanzione the upgrade's backfill did not reach (deferred or
    // failed): no penalty:<loan> row, the marker unset.
    $u5 = $newUser('lg');
    $legacyLoan = $newLoan($u5, $daysAgo(40), $daysAgo(30));
    $db->query("UPDATE prestiti SET sanzione = 8.00, stato = 'perso', attivo = 0 WHERE id = {$legacyLoan}");
    $setSetting('debt_block_threshold', '5');
    $setSetting('legacy_penalties_backfilled', null);
    $check($ledger->balanceCents($u5) === 0 && $ledger->debtBalanceCents($u5) === 800, 'backfill pending: the debt balance counts the unconverted 8.00, the ledger balance does not');
    $check(LoanEligibility::checkUser($db, $u5) === 'debt_block' && !$sqlEligible($u5), 'backfill pending, unconverted 8.00 over the threshold 5: blocked in PHP and SQL');
    // Loss penalties off: the library does not mirror those amounts, the
    // backfill never completes, and the visible balance leaves them out.
    \App\Support\Features::override('loss_penalties', false);
    $check($ledger->debtBalanceCents($u5) === 0 && LoanEligibility::checkUser($db, $u5) === null && $sqlEligible($u5), 'loss penalties off, marker unset: the unconverted 8.00 blocks nobody in PHP or SQL');
    \App\Support\Features::override('loss_penalties', true);
    $setSetting('legacy_penalties_backfilled', '1');
    $check(LoanEligibility::checkUser($db, $u5) === null && $sqlEligible($u5), 'marker set: the debt block reads the ledger alone, as before');
    $setSetting('legacy_penalties_backfilled', null);
    $db->query("INSERT INTO movimenti_lettore (utente_id, prestito_id, tipo, importo, descrizione, chiave_idempotenza) VALUES ({$u5}, {$legacyLoan}, 'addebito_perdita', 8.00, 'zz legacy', 'penalty:{$legacyLoan}')");
    $check($ledger->balanceCents($u5) === 800 && $ledger->debtBalanceCents($u5) === 800, 'a converted penalty is counted once, never twice');
    $db->query("DELETE FROM movimenti_lettore WHERE utente_id = {$u5}");
    $setSetting('debt_block_threshold', null);

    // A probe that errors is not "table absent": the debt block refuses
    // instead of switching itself off; display paths still answer.
    $dead = $socket !== '' && file_exists($socket)
        ? new mysqli(null, $user, $pass, $name, 0, $socket)
        : new mysqli(getenv('E2E_DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1'), $user, $pass, $name, (int) (getenv('E2E_DB_PORT') ?: ($env['DB_PORT'] ?? 3306)));
    $dead->close();
    $throwsAny = static function (callable $fn): bool {
        try {
            $fn();
        } catch (Throwable) {
            return true;
        }
        return false;
    };
    $check(PatronLedger::schemaReady($dead) === false, 'failed probe: schemaReady() answers false for the display paths');
    $check($throwsAny(fn () => (new \App\Services\CirculationPolicy($dead))->debtBlockError($u1)), 'failed probe: debtBlockError() throws instead of admitting the patron');
    $check($throwsAny(fn () => LoanEligibility::debtBlockSql('u', $dead)), 'failed probe: debtBlockSql() throws instead of returning 1 = 1');

    // EXPLAIN output differs (MySQL 9 tree format, MariaDB/MySQL 8 table):
    // look for the index name anywhere in the plan.
    $plan = static function (string $sql) use ($db): string {
        $rows = $db->query('EXPLAIN ' . $sql)->fetch_all(MYSQLI_ASSOC);
        return implode(' ', array_map(static fn (array $r): string => implode(' ', array_map('strval', $r)), $rows));
    };
    $check(str_contains($plan("SELECT COALESCE(SUM(ml.importo), 0) FROM movimenti_lettore ml WHERE ml.utente_id = {$u1}"), 'idx_movimenti_utente'), 'balance subquery uses idx_movimenti_utente (EXPLAIN)');
    $check(
        // A non-constant user row: with u.id = <const> the optimizer folds the
        // whole predicate before execution and the plan shows no subquery.
        str_contains($plan("SELECT u.id FROM utenti u WHERE u.email LIKE 'zz-ledger%' AND " . str_replace('?', "'{$today}'", LoanEligibility::eligibleUserWhere('u', $db))), 'idx_movimenti_utente'),
        'inside eligibleUserWhere the ledger is read through idx_movimenti_utente (EXPLAIN)'
    );
    $check(substr_count(LoanEligibility::eligibleUserWhere('u', $db), '?') === 1, 'the fragment still needs exactly ONE placeholder');

    echo "E. Zero config\n";
    foreach ($settingKeys as $k) {
        $setSetting($k, null);
    }
    $u2 = $newUser('e');
    $loan2 = $newLoan($u2, $daysAgo(40), $daysAgo(30));
    $check((new LoanRepository($db))->close($loan2) === true && $count("utente_id = {$u2}") === 0, 'fines off: a 30-day late return writes no ledger row');
    $check(LoanEligibility::checkUser($db, $u2) === null && $sqlEligible($u2), 'fines off: user eligible in PHP and SQL');
    $check($ledger->accruedFines($u1) === [] && $ledger->previewLateFine($loan2)['enabled'] === false, 'fines off: nothing accrues, preview says disabled');

    echo "F. Debt threshold per patron type: PHP and SQL agree on every layer\n";
    $defaultType = (int) $db->query('SELECT id FROM tipologie_lettore WHERE predefinita = 1 ORDER BY ordinamento, nome, id LIMIT 1')->fetch_row()[0];
    $savedDefaultThreshold = $db->query("SELECT soglia_blocco_debito FROM tipologie_lettore WHERE id = {$defaultType}")->fetch_row()[0];
    $db->query("INSERT INTO tipologie_lettore (codice, nome, ordinamento) VALUES ('zz-ledger-{$run}', 'ZZ Ledger {$run}', 999)");
    $ownType = (int) $db->insert_id;
    $setType = static function (int $typeId, ?string $threshold) use ($db): void {
        $stmt = $db->prepare('UPDATE tipologie_lettore SET soglia_blocco_debito = ? WHERE id = ?');
        $stmt->bind_param('si', $threshold, $typeId);
        $stmt->execute();
        $stmt->close();
    };
    try {
        $u3 = $newUser('f');
        $ledger->manualCharge($u3, 700, 'Debito di prova', null);
        $cases = 0;
        foreach ([null, '5.00'] as $global) {
            foreach ([null, '3.00', '0.00', '8.00'] as $defaultThreshold) {
                foreach (['none', null, '6.00', '0.00'] as $own) {
                    $setSetting('debt_block_threshold', $global);
                    $setType($defaultType, $defaultThreshold);
                    $setType($ownType, $own === 'none' ? null : $own);
                    $db->query('UPDATE utenti SET tipologia_id = ' . ($own === 'none' ? 'NULL' : $ownType) . " WHERE id = {$u3}");
                    // Expected: first non-NULL of own type (when assigned), default type, global; > 0 and balance 7 over it.
                    $layers = $own === 'none' ? [$defaultThreshold, $global] : [$own, $global];
                    $threshold = null;
                    foreach ($layers as $layer) {
                        if ($layer !== null) {
                            $threshold = (float) $layer;
                            break;
                        }
                    }
                    $expectBlocked = $threshold !== null && $threshold > 0 && 7.0 > $threshold;
                    $tag = json_encode([$global, $defaultThreshold, $own]);
                    $php = LoanEligibility::checkUser($db, $u3) === 'debt_block';
                    $sql = !$sqlEligible($u3);
                    if ($php !== $expectBlocked || $sql !== $expectBlocked) {
                        $check(false, "debt threshold layers {$tag}: expected " . ($expectBlocked ? 'blocked' : 'eligible') . ', PHP ' . ($php ? 'blocked' : 'eligible') . ', SQL ' . ($sql ? 'blocked' : 'eligible'));
                    }
                    $cases++;
                }
            }
        }
        $check($cases === 32, 'PHP checkUser and SQL eligibleUserWhere agree with the layer rule on 32 combinations (global × default type × own type)');
        $setSetting('debt_block_threshold', '10');
        $setType($defaultType, null);
        $setType($ownType, '5');
        $db->query("UPDATE utenti SET tipologia_id = {$ownType} WHERE id = {$u3}");
        $check(LoanEligibility::checkUser($db, $u3) === 'debt_block' && FineParameters::forUser($db, $u3)->debtBlockThresholdCents === 500, 'the own type threshold (5) beats the global one (10)');
        $db->query("UPDATE utenti SET tipologia_id = NULL WHERE id = {$u3}");
        $check(LoanEligibility::checkUser($db, $u3) === null && FineParameters::forUser($db, $u3)->debtBlockThresholdCents === 1000, 'without a type the patron inherits the global threshold (10, balance 7: eligible)');
    } finally {
        $db->query("UPDATE utenti SET tipologia_id = NULL WHERE email LIKE 'zz-ledger-%-{$run}@test.local'");
        $db->query("DELETE FROM tipologie_lettore WHERE id = {$ownType}");
        $setType($defaultType, $savedDefaultThreshold === null ? null : (string) $savedDefaultThreshold);
    }

    // G. The ledger routes on the account a custom desk role targets: reader
    //    accounts only (never Staff or an administrator), and without
    //    users.manage the redirect lands on the loans page, not on a 403.
    $deskReader = $newUser('dsk');
    $deskStaff = $newUser('stf');
    $db->query("UPDATE utenti SET tipo_utente = 'staff' WHERE id = {$deskStaff}");
    // The operator id is recorded on the movement: any existing account will do.
    $_SESSION = ['user' => ['id' => $deskStaff, 'tipo_utente' => 'standard', 'stato' => 'attivo', 'permissions' => ['backend.access', 'loans.manage']]];
    // Each call stands for one rendered form: a fresh request_key unless the body sets its own.
    $ledgerPost = static fn (array $body): \Psr\Http\Message\ServerRequestInterface => (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/users/0/ledger/charge')->withParsedBody($body + ['request_key' => bin2hex(random_bytes(16))]);
    $ledgerController = new \App\Controllers\PatronLedgerController();
    $resp = $ledgerController->charge($ledgerPost(['importo' => '1,00', 'descrizione' => 'zz desk']), new \Slim\Psr7\Response(), $db, $deskStaff);
    $check($resp->getStatusCode() === 403 && $count("utente_id = {$deskStaff}") === 0, 'a loans.manage custom role cannot charge a Staff account');
    $resp = $ledgerController->receipt($ledgerPost([]), new \Slim\Psr7\Response(), $db, $deskStaff, 1);
    $check($resp->getStatusCode() === 403, '...nor download its receipts');
    $resp = $ledgerController->charge($ledgerPost(['importo' => '1,00', 'descrizione' => 'zz desk']), new \Slim\Psr7\Response(), $db, $deskReader);
    $check($resp->getStatusCode() === 302 && str_ends_with($resp->getHeaderLine('Location'), '/admin/loans') && ($_SESSION['success_message'] ?? '') === __('Addebito registrato.') && $count("utente_id = {$deskReader}") === 1, 'on a reader account it charges and, without users.manage, lands on the loans page with the outcome');
    unset($_SESSION['success_message']);
    unset($_SESSION['success_message']);
    $before = $count("utente_id = {$deskReader}");
    foreach (['payment' => ['importo' => '1,00', 'metodo_pagamento' => 'contanti'], 'charge' => ['importo' => '1,00', 'descrizione' => 'zz desk'], 'waive' => ['importo' => '1,00', 'motivazione' => 'zz desk']] as $action => $body) {
        foreach (['absent' => null, 'malformed' => 'not-a-key'] as $what => $key) {
            $resp = $ledgerController->{$action}($ledgerPost($body + ['request_key' => $key]), new \Slim\Psr7\Response(), $db, $deskReader);
            $check($resp->getStatusCode() === 302 && ($_SESSION['error_message'] ?? '') === \App\Controllers\PatronLedgerController::errorMessage('missing_request_key') && $count("utente_id = {$deskReader}") === $before, "a {$action} POST with the request_key {$what} is refused and writes nothing");
            unset($_SESSION['error_message']);
        }
    }
    $resp = $ledgerController->receipt($ledgerPost([]), new \Slim\Psr7\Response(), $db, $deskReader, 999999999);
    $check($resp->getStatusCode() === 404, 'a receipt for a payment that is not there is a 404');
    $_SESSION['user']['permissions'][] = 'users.manage';
    $resp = $ledgerController->charge($ledgerPost(['importo' => '2,00', 'descrizione' => 'zz desk 2']), new \Slim\Psr7\Response(), $db, $deskReader);
    $check(str_contains($resp->getHeaderLine('Location'), '/admin/users/details/' . $deskReader), 'with users.manage it goes back to the reader record');
    $_SESSION = [];

    // H. Mobile API: GET /me/movements pages through the ledger (cursor,
    //    has_more), and a debt block says so in meta.reason.
    $mobileSrc = $root . '/storage/plugins/mobile-api/src';
    foreach (['Support/ResponseEnvelope.php', 'Support/CursorCodec.php', 'Support/StaffPaging.php', 'Support/AppAuthMiddleware.php', 'Support/CirculationOutcome.php', 'Support/Input.php', 'Support/JsonBody.php', 'Controllers/ActionsController.php'] as $file) {
        require_once $mobileSrc . '/' . $file;
    }
    // The 0.9.0 staff areas share the movement payload with /me/movements;
    // the plugin loads them at boot, the same way.
    require_once $mobileSrc . '/Staff090/AreaRegistry.php';
    foreach (\App\Plugins\MobileApi\Staff090\AreaRegistry::files() as $staff090File) {
        require_once $staff090File;
    }
    $pagedReader = $newUser('pg');
    for ($i = 1; $i <= 5; $i++) {
        (new PatronLedger($db))->manualCharge($pagedReader, 100 * $i, "zz page {$i}", null);
    }
    $actions = new \App\Plugins\MobileApi\Controllers\ActionsController($db);
    $mobileGet = static function (array $query) use ($pagedReader): \Psr\Http\Message\ServerRequestInterface {
        return (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/api/v1/me/movements')
            ->withQueryParams($query)
            ->withAttribute(\App\Plugins\MobileApi\Support\AppAuthMiddleware::ATTR_USER, ['id' => $pagedReader]);
    };
    $decode = static function (\Psr\Http\Message\ResponseInterface $r): array {
        $r->getBody()->rewind();
        return (array) json_decode((string) $r->getBody()->getContents(), true);
    };
    $page1 = $decode($actions->myMovements($mobileGet(['limit' => '2']), new \Slim\Psr7\Response()));
    $check(count($page1['data']['items'] ?? []) === 2 && ($page1['meta']['has_more'] ?? null) === true && is_string($page1['meta']['next_cursor'] ?? null), '/me/movements: a page of 2 out of 5 says has_more with a next_cursor');
    $page3 = $decode($actions->myMovements($mobileGet(['limit' => '2', 'cursor' => \App\Plugins\MobileApi\Support\CursorCodec::encode(['o' => 4])]), new \Slim\Psr7\Response()));
    $check(count($page3['data']['items'] ?? []) === 1 && ($page3['meta']['has_more'] ?? null) === false && array_key_exists('next_cursor', $page3['meta'] ?? []) && $page3['meta']['next_cursor'] === null, '...the last page has the oldest movement and no more');
    $all = $decode($actions->myMovements($mobileGet([]), new \Slim\Psr7\Response()));
    $check(count($all['data']['items'] ?? []) === 5 && ($all['meta']['count'] ?? 0) === 5 && ($all['meta']['has_more'] ?? null) === false, '...without parameters every movement comes back as before (up to 200)');
    // A movement recorded between two requests: the next page neither repeats
    // an id nor skips one (the cursor pins the ledger of the first page).
    $p1 = $decode($actions->myMovements($mobileGet(['limit' => '2']), new \Slim\Psr7\Response()));
    (new PatronLedger($db))->manualCharge($pagedReader, 600, 'zz page 6', null);
    $p2 = $decode($actions->myMovements($mobileGet(['limit' => '2', 'cursor' => (string) ($p1['meta']['next_cursor'] ?? '')]), new \Slim\Psr7\Response()));
    $p3 = $decode($actions->myMovements($mobileGet(['limit' => '2', 'cursor' => (string) ($p2['meta']['next_cursor'] ?? '')]), new \Slim\Psr7\Response()));
    $seen = array_merge(array_column($p1['data']['items'] ?? [], 'id'), array_column($p2['data']['items'] ?? [], 'id'), array_column($p3['data']['items'] ?? [], 'id'));
    $check(count($seen) === 5 && count(array_unique($seen)) === 5 && ($p3['meta']['has_more'] ?? null) === false, '/me/movements: a movement written while paging repeats no id and skips none of the first listing');
    $fresh = $decode($actions->myMovements($mobileGet(['limit' => '2']), new \Slim\Psr7\Response()));
    $check(($fresh['data']['items'][0]['amount_cents'] ?? 0) === 600, '...and a new listing starts from the new movement');
    // The reader record pages the same way: page 2 pinned to the first load.
    $pinned = (new PatronLedger($db))->latestMovementId($pagedReader);
    (new PatronLedger($db))->manualCharge($pagedReader, 700, 'zz page 7', null);
    $check((new PatronLedger($db))->movementCount($pagedReader, $pinned) === 6 && array_column((new PatronLedger($db))->movements($pagedReader, 2, 2, $pinned), 'descrizione') === ['zz page 4', 'zz page 3'], 'reader record: the pinned listing keeps its count and offsets when a movement is added');
    require_once $mobileSrc . '/Controllers/OpenApiController.php';
    $metaSchema = (new ReflectionMethod(\App\Plugins\MobileApi\Controllers\OpenApiController::class, 'metaObjectSchema'))->invoke(new \App\Plugins\MobileApi\Controllers\OpenApiController());
    $check(($metaSchema['properties']['has_more']['type'] ?? '') === 'boolean' && isset($metaSchema['properties']['next_cursor']), 'OpenAPI MetaObject declares the has_more that /me/movements returns');
    $mapError = new ReflectionMethod($actions, 'mapActionError');
    $blocked = $decode($mapError->invoke($actions, new \Slim\Psr7\Response(), 'debt_block'));
    $check(($blocked['error']['code'] ?? $blocked['code'] ?? '') === 'not_eligible' && ($blocked['meta']['reason'] ?? '') === 'debt_block', 'a debt block answers not_eligible with meta.reason = debt_block');

    // I. The rules matrix posted by a form rendered before the fine columns
    //    existed (no grace/fine/fine_max fields) keeps the stored values; a
    //    field sent empty clears it.
    $savedRules = $db->query('SELECT * FROM regole_prestito')->fetch_all(MYSQLI_ASSOC);
    try {
        $media = array_key_first(\App\Controllers\CirculationSettingsController::mediaTypes());
        $db->query('DELETE FROM regole_prestito');
        $stmt = $db->prepare("INSERT INTO regole_prestito (tipologia_id, tipo_media, durata_prestito_giorni, giorni_tolleranza, multa_giornaliera, multa_massima_prestito) VALUES (0, ?, 14, 3, 0.75, 9.00)");
        $stmt->bind_param('s', $media);
        $stmt->execute();
        $stmt->close();
        $_SESSION = ['user' => ['id' => 1, 'tipo_utente' => 'admin', 'stato' => 'attivo']];
        $saveRules = static function (array $cell) use ($db, $media): void {
            $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/settings/circulation/rules')
                ->withParsedBody(['rules' => [0 => [$media => $cell]]]);
            (new \App\Controllers\CirculationSettingsController())->saveRules($request, new \Slim\Psr7\Response(), $db);
        };
        $rule = static fn (): ?array => $db->query("SELECT durata_prestito_giorni, giorni_tolleranza, multa_giornaliera, multa_massima_prestito FROM regole_prestito WHERE tipologia_id = 0 AND tipo_media = '" . $db->real_escape_string((string) $media) . "'")->fetch_assoc();
        $saveRules(['loanable' => '', 'max' => '', 'duration' => '21', 'renewals' => '', 'renewal_days' => '']);
        $r = $rule();
        $check($r !== null && (int) $r['durata_prestito_giorni'] === 21 && (int) $r['giorni_tolleranza'] === 3 && $r['multa_giornaliera'] === '0.75' && $r['multa_massima_prestito'] === '9.00', 'rules matrix: an older form without the fine fields keeps grace, fine and cap as stored');
        $saveRules(['loanable' => '', 'max' => '', 'duration' => '21', 'renewals' => '', 'renewal_days' => '', 'grace' => '', 'fine' => '', 'fine_max' => '']);
        $r = $rule();
        $check($r !== null && $r['giorni_tolleranza'] === null && $r['multa_giornaliera'] === null && $r['multa_massima_prestito'] === null, '...fields sent empty clear them');
        $saveRules(['loanable' => '', 'max' => '', 'duration' => '', 'renewals' => '', 'renewal_days' => '', 'grace' => '', 'fine' => '', 'fine_max' => '']);
        $check($rule() === null, '...and an all-empty cell still removes its rule');
    } finally {
        $_SESSION = [];
        $db->query('DELETE FROM regole_prestito');
        foreach ($savedRules as $row) {
            $cols = array_keys($row);
            $stmt = $db->prepare('INSERT INTO regole_prestito (`' . implode('`, `', $cols) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
            $values = array_values($row);
            $stmt->bind_param(str_repeat('s', count($cols)), ...$values);
            $stmt->execute();
            $stmt->close();
        }
    }

    // J. A patron type edit form rendered before the fine columns existed
    //    (no grace/fine/cap/threshold fields) keeps the stored values; a field
    //    sent empty clears it (inherit).
    $db->query("INSERT INTO tipologie_lettore (codice, nome, ordinamento, giorni_tolleranza, multa_giornaliera, multa_massima_prestito, soglia_blocco_debito) VALUES ('zz-ledger-t-{$run}', 'ZZ Ledger T {$run}', 999, 4, 0.60, 12.00, 8.00)");
    $editType = (int) $db->insert_id;
    try {
        $_SESSION = ['user' => ['id' => 1, 'tipo_utente' => 'admin', 'stato' => 'attivo']];
        $saveType = static function (array $body) use ($db, $editType): void {
            $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/settings/circulation/types/' . $editType)
                ->withParsedBody($body + ['nome' => 'ZZ Ledger T', 'codice' => '', 'prenotazioni_abilitate' => '1', 'attiva' => '1']);
            (new \App\Controllers\CirculationSettingsController())->updateType($request, new \Slim\Psr7\Response(), $db, $editType);
        };
        $typeRow = static fn (): array => (array) $db->query("SELECT max_prestiti, giorni_tolleranza, multa_giornaliera, multa_massima_prestito, soglia_blocco_debito FROM tipologie_lettore WHERE id = {$editType}")->fetch_assoc();
        $saveType(['max_prestiti' => '3']);
        $t = $typeRow();
        $check((int) $t['max_prestiti'] === 3 && (int) $t['giorni_tolleranza'] === 4 && $t['multa_giornaliera'] === '0.60' && $t['multa_massima_prestito'] === '12.00' && $t['soglia_blocco_debito'] === '8.00', 'patron type: an older edit form without the fine fields keeps grace, fine, cap and debt threshold as stored');
        $saveType(['max_prestiti' => '3', 'giorni_tolleranza' => '', 'multa_giornaliera' => '', 'multa_massima_prestito' => '', 'soglia_blocco_debito' => '']);
        $t = $typeRow();
        $check($t['giorni_tolleranza'] === null && $t['multa_giornaliera'] === null && $t['multa_massima_prestito'] === null && $t['soglia_blocco_debito'] === null, '...fields sent empty clear them');
    } finally {
        $_SESSION = [];
        $db->query("DELETE FROM tipologie_lettore WHERE id = {$editType}");
    }
} finally {
    foreach ($savedSettings as $k => $v) {
        $setSetting($k, $v);
    }
    $cleanup();
}

$check((int) $db->query("SELECT COUNT(*) FROM utenti WHERE id = {$sentinelUser}")->fetch_row()[0] === 1
    && (int) $db->query("SELECT COUNT(*) FROM libri WHERE id = {$sentinelBook}")->fetch_row()[0] === 1, 'cleanup removed only this run\'s rows: a concurrent run\'s reader and book are still there');
$db->query("DELETE FROM utenti WHERE id = {$sentinelUser}");
$db->query("DELETE FROM libri WHERE id = {$sentinelBook}");

echo PHP_EOL . "Result: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
