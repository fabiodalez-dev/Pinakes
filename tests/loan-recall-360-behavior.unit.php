<?php
declare(strict_types=1);

/**
 * Behavioural database contract for issue #360 — overdue-loan recalls (solleciti).
 *
 * The DB-free companion (tests/loan-recall-360.unit.php) asserts the source
 * *shape*; this test drives the REAL NotificationService against seeded
 * libri/utenti/prestiti rows and asserts the observable state, covering the
 * parts most likely to break silently:
 *   - the automatic scheduler is gated by loans.recall_auto_enabled;
 *   - sendManualRecall()'s validation guards (not found / not overdue / no
 *     email / not active) return the right verdict and never touch the counter;
 *   - the atomic claim is reverted when the send fails, so a failed recall never
 *     leaves recall_count bumped (the #252/M3 invariant, the risky path);
 *   - sendLoanReceiptEmail()'s guards;
 *   - the automatic-recall SELECT picks exactly the loans the interval/cap/
 *     already-recalled-today math says it should.
 *
 * SMTP is forced unreachable (smtp driver → a closed port) so every send fails
 * deterministically and the revert path is exercised on every environment,
 * with or without a real mail server. All settings and seeded rows are
 * restored on exit.
 *
 * Run: php tests/loan-recall-360-behavior.unit.php
 */

use App\Support\ConfigStore;
use App\Support\NotificationService;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$env = [];
foreach (preg_split('/\r?\n/', (string) @file_get_contents($root . '/.env')) as $line) {
    if (!str_contains($line, '=') || str_starts_with(trim($line), '#')) {
        continue;
    }
    [$key, $value] = explode('=', $line, 2);
    $env[trim($key)] = trim(trim($value), "\"'");
}
$socket = getenv('E2E_DB_SOCKET') ?: ($env['DB_SOCKET'] ?? '');
try {
    $db = $socket !== '' && file_exists($socket)
        ? new mysqli(null, getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? ''), getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ($env['DB_PASSWORD'] ?? '')), getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? ''), 0, $socket)
        : new mysqli(getenv('E2E_DB_HOST') ?: ($env['DB_HOST'] ?? '127.0.0.1'), getenv('E2E_DB_USER') ?: ($env['DB_USER'] ?? ''), getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ($env['DB_PASSWORD'] ?? '')), getenv('E2E_DB_NAME') ?: ($env['DB_NAME'] ?? ''), (int) (getenv('E2E_DB_PORT') ?: ($env['DB_PORT'] ?? 3306)));
    $db->set_charset('utf8mb4');
    // Production writers bind the application-local date on every
    // connection (container/cron/scripts bootstrap); the circulation
    // triggers otherwise fall back to the database's UTC CURRENT_DATE(),
    // which disagrees with app.timezone between 22:00 and 24:00 UTC.
    \App\Support\DateHelper::synchronizeDatabaseSession($db);
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL: database unreachable — mandatory for this test: {$e->getMessage()}\n");
    exit(1);
}
// ConfigStore normally opens its own connection from config/settings.php (absent
// in the CI unit job). Inject the test connection so set()/get() are deterministic
// against this database on every runner — same reflection seam archives-plugin uses.
$sharedConn = new ReflectionProperty(ConfigStore::class, 'sharedConnection');
$sharedConn->setValue(null, $db);

// The recall columns are self-healed at runtime by the app; ensure them here so
// a pre-migration dev DB can still seed and read them directly.
foreach ([
    "SHOW COLUMNS FROM prestiti LIKE 'recall_count'" => "ALTER TABLE prestiti ADD COLUMN recall_count INT NOT NULL DEFAULT 0",
    "SHOW COLUMNS FROM prestiti LIKE 'last_recall_at'" => "ALTER TABLE prestiti ADD COLUMN last_recall_at DATETIME NULL DEFAULT NULL",
    "SHOW COLUMNS FROM prestiti LIKE 'overdue_notification_sent'" => "ALTER TABLE prestiti ADD COLUMN overdue_notification_sent BOOLEAN DEFAULT 0",
] as $check => $alter) {
    if ($db->query($check)->num_rows === 0) {
        $db->query($alter);
    }
}

$run = substr(hash('sha256', uniqid((string) getmypid(), true)), 0, 10);
$titlePrefix = 'ZZRECALL360_' . $run;
$emailDomain = '@recall360.test.local';

// ── Snapshot the loans.* settings we mutate, so cleanup restores them ────────
// Read the rows directly, NOT via ConfigStore::get(): ConfigStore has no 'loans'
// category mapping, so get() returns the default (null here) even when a row
// exists — the snapshot would miss a real value and cleanup would delete a live
// setting. Mirror the email-row snapshot below.
$loansDbKeys = ['recall_auto_enabled', 'recall_interval_days', 'recall_max_count'];
$origLoans = [];
$loansRes = $db->query("SELECT setting_key, setting_value FROM system_settings WHERE category='loans' AND setting_key IN ('recall_auto_enabled','recall_interval_days','recall_max_count')");
while ($row = $loansRes->fetch_assoc()) {
    $origLoans[$row['setting_key']] = $row['setting_value'];
}

// Snapshot the real email rows we overwrite to force SMTP unreachable, so the
// dev machine's mail config is restored exactly (deleted where no row existed).
$mailDbKeys = ['driver_mode', 'smtp_host', 'smtp_port'];
$origMail = [];
$mailRes = $db->query("SELECT setting_key, setting_value FROM system_settings WHERE category='email' AND setting_key IN ('driver_mode','smtp_host','smtp_port')");
while ($row = $mailRes->fetch_assoc()) {
    $origMail[$row['setting_key']] = $row['setting_value'];
}

$setConfig = static function (array $pairs): void {
    foreach ($pairs as $path => $value) {
        ConfigStore::set($path, (string) $value);
    }
    ConfigStore::clearCache();
};

$cardPrefix = 'ZZR360-' . $run . '-';
$cleanup = static function () use ($db, $titlePrefix, $cardPrefix, $origLoans, $loansDbKeys, $origMail, $mailDbKeys): void {
    $titleLike = $titlePrefix . '%';
    $cardLike = $cardPrefix . '%';
    foreach ([
        'DELETE p FROM prestiti p JOIN libri l ON l.id = p.libro_id WHERE l.titolo LIKE ?',
        'DELETE FROM libri WHERE titolo LIKE ?',
    ] as $sql) {
        $stmt = $db->prepare($sql);
        $stmt->bind_param('s', $titleLike);
        $stmt->execute();
        $stmt->close();
    }
    // Delete users by card prefix, not email — the no-email fixture user has an
    // empty email that an email LIKE would miss, orphaning the row.
    $stmt = $db->prepare('DELETE FROM utenti WHERE codice_tessera LIKE ?');
    $stmt->bind_param('s', $cardLike);
    $stmt->execute();
    $stmt->close();
    // Restore the real email rows exactly: update the ones that existed, delete
    // the ones this test created.
    foreach ($mailDbKeys as $k) {
        if (array_key_exists($k, $origMail)) {
            $stmt = $db->prepare("UPDATE system_settings SET setting_value = ? WHERE category='email' AND setting_key = ?");
            $stmt->bind_param('ss', $origMail[$k], $k);
            $stmt->execute();
            $stmt->close();
        } else {
            $stmt = $db->prepare("DELETE FROM system_settings WHERE category='email' AND setting_key = ?");
            $stmt->bind_param('s', $k);
            $stmt->execute();
            $stmt->close();
        }
    }
    // Restore the loans.* rows exactly: update the ones that existed, delete the
    // ones this test created (same raw approach as the email rows above).
    foreach ($loansDbKeys as $k) {
        if (array_key_exists($k, $origLoans)) {
            $stmt = $db->prepare("UPDATE system_settings SET setting_value = ? WHERE category='loans' AND setting_key = ?");
            $stmt->bind_param('ss', $origLoans[$k], $k);
            $stmt->execute();
            $stmt->close();
        } else {
            $stmt = $db->prepare("DELETE FROM system_settings WHERE category='loans' AND setting_key = ?");
            $stmt->bind_param('s', $k);
            $stmt->execute();
            $stmt->close();
        }
    }
    ConfigStore::clearCache();
};

$cleanup();

// Force every SMTP handshake to fail so the send path bails and the recall claim
// is reverted — deterministically, on any runner. isSmtpReachable() reads
// mail.driver + mail.smtp.host/port (loadDatabaseSettings maps these from the
// email/driver_mode + email/smtp_host + email/smtp_port rows); pointing the host
// at a closed loopback port makes the probe fail. Set AFTER the initial cleanup
// so cleanup's config-restore doesn't wipe it before the tests run.
$setConfig([
    'mail.driver' => 'smtp',
    'mail.smtp.host' => '127.0.0.1',
    'mail.smtp.port' => '59999',
    'loans.recall_interval_days' => '7',
    'loans.recall_max_count' => '3',
    'loans.recall_auto_enabled' => '0',
]);

set_exception_handler(static function (Throwable $e) use ($cleanup, $db): void {
    try { $cleanup(); } catch (Throwable) {}
    fwrite(STDERR, "FAIL: {$e->getMessage()}\n");
    $db->close();
    exit(1);
});
// $setConfig overwrote the real email.* rows to force SMTP unreachable. A fatal
// error or an early exit() bypasses set_exception_handler, which would leave the
// dev machine's mail pointed at the closed port. Restore on shutdown too;
// cleanup() is idempotent, so running it twice on the normal path is harmless.
register_shutdown_function(static function () use ($cleanup): void {
    try { $cleanup(); } catch (Throwable) {}
});

$pass = 0;
$check = static function (bool $ok, string $label) use (&$pass): void {
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $pass++;
    echo "  OK  {$label}\n";
};

// ── Fixture helpers ─────────────────────────────────────────────────────────
$bookSeq = 0;
$makeBook = static function () use ($db, $titlePrefix, &$bookSeq): int {
    $bookSeq++;
    $title = $titlePrefix . '_' . $bookSeq;
    $stmt = $db->prepare("INSERT INTO libri (titolo, stato, copie_totali, copie_disponibili) VALUES (?, 'prestato', 1, 0)");
    $stmt->bind_param('s', $title);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();
    return $id;
};

$userSeq = 0;
$makeUser = static function (bool $withEmail) use ($db, $run, $emailDomain, &$userSeq): int {
    $userSeq++;
    $card = 'ZZR360-' . $run . '-' . $userSeq;
    $email = $withEmail ? ('patron' . $userSeq . $emailDomain) : '';
    $stmt = $db->prepare("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, tipo_utente, stato) VALUES (?, 'Recall', 'Patron', ?, '', 'standard', 'attivo')");
    $stmt->bind_param('ss', $card, $email);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();
    return $id;
};

/**
 * @param int         $daysOverdue positive = due N days ago; negative = due in the future
 * @param string      $stato       prestiti.stato
 * @param int         $recallCount seeded recall_count
 * @param string|null $lastRecall  seeded last_recall_at (DATETIME) or null
 */
$makeLoan = static function (
    int $daysOverdue,
    bool $withEmail = true,
    string $stato = 'in_corso',
    int $attivo = 1,
    int $overdueSent = 1,
    int $recallCount = 0,
    ?string $lastRecall = null,
    ?int $userId = null
) use ($db, $makeBook, $makeUser): int {
    $bookId = $makeBook();
    $userId ??= $makeUser($withEmail);
    // Fixture dates from the application clock (DateHelper), not PHP's
    // default timezone: the scheduler compares against DateHelper::today(),
    // and a tz mismatch of one calendar day would flip the one-day-margin
    // boundary cases in the eligibility matrix (mA 8vs7, mC 13vs14, mD 15vs14).
    $base = new DateTimeImmutable(\App\Support\DateHelper::today());
    $due = $base->modify("-{$daysOverdue} days")->format('Y-m-d');
    $lent = $base->modify('-40 days')->format('Y-m-d');
    $stmt = $db->prepare(
        "INSERT INTO prestiti (libro_id, utente_id, data_prestito, data_scadenza, stato, origine, attivo, overdue_notification_sent, recall_count, last_recall_at)
         VALUES (?, ?, ?, ?, ?, 'diretto', ?, ?, ?, ?)"
    );
    $stmt->bind_param('issssiiss', $bookId, $userId, $lent, $due, $stato, $attivo, $overdueSent, $recallCount, $lastRecall);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();
    return $id;
};

$recallCountOf = static function (int $loanId) use ($db): array {
    $stmt = $db->prepare('SELECT recall_count, last_recall_at FROM prestiti WHERE id = ?');
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return ['count' => (int) $row['recall_count'], 'last' => $row['last_recall_at']];
};

echo "Loan recall (#360) behavioural contract:\n";

$service = new NotificationService($db);

$updatedAtOf = static function (int $loanId) use ($db): string {
    $stmt = $db->prepare('SELECT updated_at FROM prestiti WHERE id = ?');
    $stmt->bind_param('i', $loanId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (string) $row['updated_at'];
};

// ── G. Automatic scheduler is gated off by default ──────────────────────────
$gatedLoan = $makeLoan(daysOverdue: 20);            // plainly eligible on the math
$db->query("UPDATE prestiti SET updated_at = NOW() - INTERVAL 1 HOUR WHERE id = " . (int) $gatedLoan);
$gatedStamp = $updatedAtOf($gatedLoan);
$setConfig(['loans.recall_auto_enabled' => '0']);
$check($service->sendLoanRecalls() === 0, 'G1 sendLoanRecalls() is a no-op while loans.recall_auto_enabled=0');
$check($recallCountOf($gatedLoan)['count'] === 0, 'G2 gated run leaves recall_count untouched');
$check($updatedAtOf($gatedLoan) === $gatedStamp, 'G2b gated run never touches the eligible loan (updated_at unchanged)');

// ── G3. Enabled scheduler actually processes eligible loans. Regression guard
// for the ConfigStore 'loans' category being unmapped: the enable flag was
// read via ConfigStore::get('loans.recall_auto_enabled'), which always returned
// the '0' default no matter what the admin saved, so the scheduler was a
// permanent no-op. A successful send can't be asserted without a mail server,
// but with SMTP forced unreachable the eligible loan is still claimed-then-
// reverted, and each of those UPDATEs advances prestiti.updated_at — an
// observable the gated-off path (G2b) never produces. Before the fix this
// assertion fails (the gate reads '0' and returns before any UPDATE).
$enabledLoan = $makeLoan(daysOverdue: 20);
$db->query("UPDATE prestiti SET updated_at = NOW() - INTERVAL 1 HOUR WHERE id = " . (int) $enabledLoan);
$enabledStampBefore = $updatedAtOf($enabledLoan);
$setConfig(['loans.recall_auto_enabled' => '1']);
$service->sendLoanRecalls();
$check($updatedAtOf($enabledLoan) > $enabledStampBefore, 'G3 enabled scheduler claims eligible loans (updated_at advanced) — the config gate is honoured, not inert');
$check($recallCountOf($enabledLoan)['count'] === 0, 'G3b failed send during the enabled run still reverts the claim');
$setConfig(['loans.recall_auto_enabled' => '0']);

// ── V. sendManualRecall() validation guards ─────────────────────────────────
$missing = $service->sendManualRecall(2000000000);
$check($missing['success'] === false, 'V1 unknown loan id → failure');

$notOverdue = $makeLoan(daysOverdue: -3);            // due in the future
$r = $service->sendManualRecall($notOverdue);
$check($r['success'] === false && $recallCountOf($notOverdue)['count'] === 0, 'V2 not-overdue loan → refused, counter untouched');

// One shared no-email patron: utenti.email is NOT NULL + UNIQUE with a PAD SPACE
// collation, so two empty-string users would collide. Reuse the same row.
$noEmailUser = $makeUser(false);
$noEmail = $makeLoan(daysOverdue: 10, userId: $noEmailUser);
$r = $service->sendManualRecall($noEmail);
$check($r['success'] === false && $recallCountOf($noEmail)['count'] === 0, 'V3 loan whose patron has no email → refused, counter untouched');

$returned = $makeLoan(daysOverdue: 10, stato: 'restituito', attivo: 0);
$r = $service->sendManualRecall($returned);
$check($r['success'] === false && $recallCountOf($returned)['count'] === 0, 'V4 inactive/returned loan → refused, counter untouched');

// Per-loan daily cooldown: a loan already recalled today is refused, so a
// staff session (or a repeated bulk submit) can't re-email the same patron.
$cooled = $makeLoan(daysOverdue: 12, recallCount: 1, lastRecall: \App\Support\DateHelper::now());
$r = $service->sendManualRecall($cooled);
$check($r['success'] === false && $recallCountOf($cooled)['count'] === 1, 'V5 loan already recalled today → refused by daily cooldown, counter untouched');

// A catalog soft-delete must not erase an outstanding physical obligation.
// The recall still reaches the claim/send path; SMTP is deliberately down, so
// updated_at proves the claim+revert occurred while the final state stays clean.
$archivedBookLoan = $makeLoan(daysOverdue: 12);
$db->query("UPDATE libri SET deleted_at = '" . $db->real_escape_string(\App\Support\DateHelper::now()) . "' WHERE id = (SELECT libro_id FROM prestiti WHERE id = " . (int) $archivedBookLoan . ")");
$db->query("UPDATE prestiti SET updated_at = NOW() - INTERVAL 1 HOUR WHERE id = " . (int) $archivedBookLoan);
$archivedStamp = $updatedAtOf($archivedBookLoan);
$archivedBefore = $recallCountOf($archivedBookLoan);
$r = $service->sendManualRecall($archivedBookLoan, 1, 0);
$archivedAfter = $recallCountOf($archivedBookLoan);
$check($r['success'] === false
    && $updatedAtOf($archivedBookLoan) > $archivedStamp
    && $archivedAfter === $archivedBefore,
    'V6 soft-deleted book: active overdue loan is recalled and a failed send reverts the claim');

// ── R. Atomic claim is reverted when the send fails ─────────────────────────
// SMTP is forced unreachable above, so the send MUST fail and the claim MUST be
// reverted. Assert both explicitly (not conditionally): if the send ever
// succeeded here the forcing broke and this test's premise no longer holds, so
// R1a should fail loudly rather than silently skip the revert check.
$eligible = $makeLoan(daysOverdue: 12, recallCount: 1);
$before = $recallCountOf($eligible);
$r = $service->sendManualRecall($eligible);
$after = $recallCountOf($eligible);
$check($r['success'] === false, 'R1a forced-unreachable send fails, so the revert path is exercised');
$check($after['count'] === $before['count'] && $after['last'] === $before['last'],
    'R1b failed recall reverts the claim — recall_count and last_recall_at unchanged');

// ── C. A claim that finds nothing to update says why ───────────────────────
// The recall read the loan, then the claim's UPDATE matched no row: a recall
// that went out today in between is "already sent"; a loan renewed since is
// "changed" (reload), never reported as already sent.
$claimRecall = new ReflectionMethod($service, 'claimAndSendRecall');
$outcomeOf = static fn (): string => (string) (new ReflectionProperty($service, 'lastRecallOutcome'))->getValue($service);
$rowOf = static function (int $loanId) use ($db): array {
    $r = $db->query("SELECT p.id, p.data_scadenza, p.recall_count, p.last_recall_at, l.titolo AS libro_titolo, CONCAT(u.nome, ' ', u.cognome) AS utente_nome, u.email AS utente_email, 12 AS giorni_ritardo FROM prestiti p JOIN libri l ON l.id = p.libro_id JOIN utenti u ON u.id = p.utente_id WHERE p.id = " . $loanId);
    return $r->fetch_assoc();
};
$late = static fn (): int => 12;
$renewed = $makeLoan(daysOverdue: 12);
$staleRow = $rowOf($renewed);
$db->query("UPDATE prestiti SET data_scadenza = DATE_ADD(data_scadenza, INTERVAL 30 DAY) WHERE id = " . (int) $renewed);
$sent = $claimRecall->invoke($service, $staleRow, 1, 0, $late);
$check($sent === false && $outcomeOf() === 'changed' && $recallCountOf($renewed)['count'] === 0, 'C1 loan renewed after it was read → "changed", not "already sent", counter untouched');
$raced = $makeLoan(daysOverdue: 12);
$staleRow = $rowOf($raced);
$db->query("UPDATE prestiti SET recall_count = 1, last_recall_at = '" . $db->real_escape_string(\App\Support\DateHelper::now()) . "' WHERE id = " . (int) $raced);
$sent = $claimRecall->invoke($service, $staleRow, 1, 0, $late);
$check($sent === false && $outcomeOf() === 'claimed' && $recallCountOf($raced)['count'] === 1, 'C2 another recall went out today after the read → "claimed" (another recall in flight), counter untouched');

$noLongerDue = $makeLoan(daysOverdue: 12);
$sent = $claimRecall->invoke($service, $rowOf($noLongerDue), 1, 0, static fn (): int|false => false);
$check($sent === false && $outcomeOf() === 'not_due' && $recallCountOf($noLongerDue)['count'] === 0, 'C3 loan no longer late by the calendar at claim time → "not_due", no UPDATE, counter untouched');

// ── D. The late e-mails quote the usable return day ─────────────────────────
// A past due day closed afterwards is never moved: the row keeps it, while the
// overdue notice, the recall and the staff alert name the first open day after
// it, the day their late-day count starts from. The stored date stays the claim
// guard, so the claims below go through and the row does not change.
$featureRow = $db->query("SELECT setting_value FROM system_settings WHERE category='features' AND setting_key='closures_calendar'")->fetch_row();
$weekdaysRow = $db->query("SELECT setting_value FROM system_settings WHERE category='loans' AND setting_key='closed_weekdays'")->fetch_row();
$db->query("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('features','closures_calendar','1') ON DUPLICATE KEY UPDATE setting_value='1'");
$db->query("INSERT INTO system_settings (category, setting_key, setting_value) VALUES ('loans','closed_weekdays','') ON DUPLICATE KEY UPDATE setting_value=''");
$closedLoan = $makeLoan(daysOverdue: 20, overdueSent: 0);
$closedUser = (int) $db->query('SELECT utente_id FROM prestiti WHERE id = ' . (int) $closedLoan)->fetch_row()[0];
$closedEmail = (string) $db->query("SELECT email FROM utenti WHERE id = {$closedUser}")->fetch_row()[0];
$storedDue = (string) $db->query('SELECT data_scadenza FROM prestiti WHERE id = ' . (int) $closedLoan)->fetch_row()[0];
$usableDue = (new DateTimeImmutable($storedDue))->modify('+2 days')->format('Y-m-d');
$closureTag = $titlePrefix . '_closure';
$closureEnd = (new DateTimeImmutable($storedDue))->modify('+1 day')->format('Y-m-d');
$adminCard = $cardPrefix . 'A';
$adminEmail = 'admin' . $run . $emailDomain;
$db->query("INSERT INTO calendario_chiusure (data_inizio, data_fine, descrizione) VALUES ('{$storedDue}', '{$closureEnd}', '{$closureTag}')");
$db->query("INSERT INTO utenti (codice_tessera, nome, cognome, email, password, tipo_utente, stato) VALUES ('{$adminCard}', 'Recall', 'Admin', '{$adminEmail}', '', 'admin', 'attivo')");
\App\Support\LibraryCalendar::reset();
$mailbox = new class extends \App\Support\EmailService {
    /** @var list<array{to: string, template: string, variables: array<string, mixed>}> */
    public array $sent = [];
    public function __construct()
    {
    }
    public function sendTemplate(string $to, string $templateName, array $variables = [], ?string $locale = null, array $attachments = []): bool
    {
        $this->sent[] = ['to' => $to, 'template' => $templateName, 'variables' => $variables];
        return true;
    }
};
$mailService = new NotificationService($db);
(new ReflectionProperty($mailService, 'emailService'))->setValue($mailService, $mailbox);
$reachable = new ReflectionProperty(\App\Support\Mailer::class, 'smtpReachable');
$reachableBefore = $reachable->getValue();
$reachable->setValue(null, true);
$mailTo = static function (string $to, string $template) use ($mailbox): ?array {
    foreach ($mailbox->sent as $mail) {
        if ($mail['to'] === $to && $mail['template'] === $template) {
            return $mail['variables'];
        }
    }
    return null;
};
$dayFor = static fn (string $to, string $ymd): string => $mailService->formatEmailDate($ymd, false, $mailService->resolveRecipientLocale($to));
// The sweep walks every overdue loan in the database, not only this file's fixtures.
$sweptBefore = $db->query("SELECT id, stato, overdue_notification_sent FROM prestiti WHERE attivo = 1 AND stato IN ('in_corso','in_ritardo')")->fetch_all(MYSQLI_NUM);
try {
    $mailService->sendOverdueLoanNotifications();
    $overdueMail = $mailTo($closedEmail, 'loan_overdue_notification');
    $check(($overdueMail['data_scadenza'] ?? null) === $dayFor($closedEmail, $usableDue), 'D1 the overdue e-mail names the first open day after the closed due day');
    $check((int) ($overdueMail['giorni_ritardo'] ?? 0) === \App\Support\LibraryCalendar::forDb($db)->openDaysBetween($usableDue, \App\Support\DateHelper::today()), 'D2 and counts the open days from that day');
    $adminMail = $mailTo($adminEmail, 'loan_overdue_admin');
    $check(($adminMail['data_scadenza'] ?? null) === $dayFor($adminEmail, $usableDue), 'D3 the staff alert names the same day');
    $claimedRow = $db->query('SELECT overdue_notification_sent, data_scadenza FROM prestiti WHERE id = ' . (int) $closedLoan)->fetch_row();
    $check((int) $claimedRow[0] === 1 && (string) $claimedRow[1] === $storedDue, 'D4 the claim matched the stored date, which stays as it was');

    $db->query('UPDATE prestiti SET last_recall_at = NULL, recall_count = 0 WHERE id = ' . (int) $closedLoan);
    $recalled = $mailService->sendManualRecall($closedLoan, 1, 0);
    $recallMail = $mailTo($closedEmail, 'loan_recall_notification');
    $check($recalled['success'] === true && ($recallMail['data_scadenza'] ?? null) === $dayFor($closedEmail, $usableDue), 'D5 the recall names the first open day after the closed due day');
    $claimedRow = $db->query('SELECT recall_count, data_scadenza FROM prestiti WHERE id = ' . (int) $closedLoan)->fetch_row();
    $check((int) $claimedRow[0] === 1 && (string) $claimedRow[1] === $storedDue, 'D6 the recall claim matched the stored date, which stays as it was');

    // The e-mail for a reservation whose book became available quotes the usable end day.
    $reservationBook = $makeBook();
    $reservationStart = (new DateTimeImmutable($storedDue))->modify('-10 days')->format('Y-m-d');
    $db->query("INSERT INTO prenotazioni (libro_id, utente_id, data_inizio_richiesta, data_fine_richiesta, stato, notifica_inviata) VALUES ({$reservationBook}, {$closedUser}, '{$reservationStart}', '{$storedDue}', 'attiva', 0)");
    $reservationId = (int) $db->insert_id;
    $reservationManager = new class ($db, $mailService) extends \App\Controllers\ReservationManager {
        public function __construct(mysqli $db, private \App\Support\NotificationService $fake)
        {
            parent::__construct($db);
        }
        protected function notificationService(): \App\Support\NotificationService
        {
            return $this->fake;
        }
    };
    (new ReflectionMethod(\App\Controllers\ReservationManager::class, 'sendReservationNotification'))->invoke($reservationManager, [
        'id' => $reservationId, 'libro_id' => $reservationBook, 'email' => $closedEmail, 'nome' => 'Recall', 'cognome' => 'Reader',
        'data_inizio_richiesta' => $reservationStart, 'data_fine_richiesta' => $storedDue,
    ]);
    $awaitingMail = $mailTo($closedEmail, 'reservation_awaiting_approval');
    $db->query("DELETE FROM prenotazioni WHERE id = {$reservationId}");
    $check(($awaitingMail['data_fine'] ?? null) === $dayFor($closedEmail, $usableDue), 'D5b the reservation e-mail names the first open day after a closed end day');

    // No closure on the day: the same e-mail quotes the stored date.
    $plainLoan = $makeLoan(daysOverdue: 20 + 5);
    $plainEmail = (string) $db->query('SELECT u.email FROM prestiti p JOIN utenti u ON u.id = p.utente_id WHERE p.id = ' . (int) $plainLoan)->fetch_row()[0];
    $plainDue = (string) $db->query('SELECT data_scadenza FROM prestiti WHERE id = ' . (int) $plainLoan)->fetch_row()[0];
    $mailService->sendManualRecall($plainLoan, 1, 0);
    $check(($mailTo($plainEmail, 'loan_recall_notification')['data_scadenza'] ?? null) === $dayFor($plainEmail, $plainDue), 'D7 a due day that stayed open is quoted as stored');
} finally {
    $reachable->setValue(null, $reachableBefore);
    $restoreSwept = $db->prepare('UPDATE prestiti SET stato = ?, overdue_notification_sent = ? WHERE id = ? AND id NOT IN (?, ?)');
    foreach ($sweptBefore as [$sweptId, $sweptState, $sweptSent]) {
        $restoreSwept->bind_param('siiii', $sweptState, $sweptSent, $sweptId, $closedLoan, $closedLoan);
        $restoreSwept->execute();
    }
    $restoreSwept->close();
    $db->query("DELETE FROM calendario_chiusure WHERE descrizione = '{$closureTag}'");
    $db->query("DELETE FROM email_delivery_outbox WHERE recipient_email LIKE '%{$emailDomain}'");
    if ($featureRow === null) {
        $db->query("DELETE FROM system_settings WHERE category='features' AND setting_key='closures_calendar'");
    } else {
        $db->query("UPDATE system_settings SET setting_value='" . $db->real_escape_string((string) $featureRow[0]) . "' WHERE category='features' AND setting_key='closures_calendar'");
    }
    if ($weekdaysRow === null) {
        $db->query("DELETE FROM system_settings WHERE category='loans' AND setting_key='closed_weekdays'");
    } else {
        $db->query("UPDATE system_settings SET setting_value='" . $db->real_escape_string((string) $weekdaysRow[0]) . "' WHERE category='loans' AND setting_key='closed_weekdays'");
    }
    \App\Support\LibraryCalendar::reset();
}

// ── E. sendLoanReceiptEmail() guards ────────────────────────────────────────
$e = $service->sendLoanReceiptEmail(2000000001);
$check($e['success'] === false, 'E1 receipt email for an unknown loan → failure');
$receiptNoEmail = $makeLoan(daysOverdue: -1, overdueSent: 0, userId: $noEmailUser);
$e = $service->sendLoanReceiptEmail($receiptNoEmail);
$check($e['success'] === false, 'E2 receipt email for a patron with no address → failure');

// ── S. Automatic-recall SELECT picks exactly the scheduled loans ────────────
// The scheduler's eligibility math (interval=7, cap=3) mirrored against a seeded
// matrix. Kept in lock-step with sendLoanRecalls() by the source guard below.
$mA = $makeLoan(daysOverdue: 8,  recallCount: 0);                                   // 8 >= 7*1 → due
$mB = $makeLoan(daysOverdue: 5,  recallCount: 0);                                   // 5 <  7*1 → too soon
$mC = $makeLoan(daysOverdue: 13, recallCount: 1);                                   // 13 < 7*2 → too soon
$mD = $makeLoan(daysOverdue: 15, recallCount: 1, lastRecall: (new DateTimeImmutable(\App\Support\DateHelper::now()))->modify('-1 day')->format('Y-m-d H:i:s')); // 15 >= 14 → due
$mE = $makeLoan(daysOverdue: 30, recallCount: 3);                                   // cap reached
$mF = $makeLoan(daysOverdue: 10, overdueSent: 0);                                   // overdue notice never sent
$mG = $makeLoan(daysOverdue: 10, stato: 'restituito', attivo: 0);                  // not active
$mH = $makeLoan(daysOverdue: 15, recallCount: 1, lastRecall: \App\Support\DateHelper::now()); // already recalled today
$mI = $makeLoan(daysOverdue: 8, recallCount: 0);                                    // due, book soft-deleted
$db->query("UPDATE libri SET deleted_at = '" . $db->real_escape_string(\App\Support\DateHelper::now()) . "' WHERE id = (SELECT libro_id FROM prestiti WHERE id = " . (int) $mI . ")");

$today = \App\Support\DateHelper::today();
$interval = 7; $max = 3;
// Scope the check to this matrix's own loan ids so unrelated seeded loans (V2/V3…)
// don't leak into the result set.
$matrix = [$mA, $mB, $mC, $mD, $mE, $mF, $mG, $mH, $mI];
$placeholders = implode(',', array_fill(0, count($matrix), '?'));
$stmt = $db->prepare("
    SELECT p.id
    FROM prestiti p
    JOIN libri l ON p.libro_id = l.id
    JOIN utenti u ON p.utente_id = u.id
    WHERE p.stato IN ('in_corso', 'in_ritardo')
      AND p.attivo = 1
      AND u.email IS NOT NULL
      AND TRIM(u.email) <> ''
      AND p.data_scadenza < ?
      AND p.overdue_notification_sent IN (1, 3)
      AND p.recall_count < ?
      AND DATEDIFF(?, p.data_scadenza) >= ? * (p.recall_count + 1)
      AND (p.last_recall_at IS NULL OR DATE(p.last_recall_at) < ?)
      AND p.id IN ($placeholders)
");
$types = 'sisis' . str_repeat('i', count($matrix));
$stmt->bind_param($types, $today, $max, $today, $interval, $today, ...$matrix);
$stmt->execute();
$res = $stmt->get_result();
$selected = [];
while ($row = $res->fetch_assoc()) {
    $selected[] = (int) $row['id'];
}
$stmt->close();
sort($selected);
$expected = [$mA, $mD, $mI];
sort($expected);
$check($selected === $expected, 'S1 scheduler SELECT returns exactly the interval/cap/last-recall-eligible loans');

// Drift guard: the mirrored query above must stay faithful to the real one.
$src = (string) file_get_contents($root . '/app/Support/NotificationService.php');
$check(str_contains($src, 'DATEDIFF(?, p.data_scadenza) >= ? * (p.recall_count + 1)')
    && str_contains($src, 'p.recall_count < ?')
    && str_contains($src, 'p.overdue_notification_sent IN (1, 3)'),
    'S2 sendLoanRecalls() still uses the eligibility predicate this test mirrors');

$cleanup();
echo "\n{$pass} passed\n";
$db->close();
exit(0);
