<?php
declare(strict_types=1);

/**
 * The "staff alerted once per overdue period" record lives on the loan, not
 * in the in-app notice.
 *
 * While a reader's overdue e-mail keeps failing, the loan is picked up again
 * on every run so the reader's notice is retried. The staff alert must not
 * repeat with it. The only record of that alert used to be the bell notice
 * (admin_notifications): staff can delete it from /admin/notifications, and
 * its INSERT can fail. Either way the next run e-mailed every admin again.
 * Now a failed reader notice leaves prestiti.overdue_notification_sent at 2
 * ("staff alerted, reader still to notify"), which only a renewal or a new
 * due date resets.
 *
 * The revert after a failed reader e-mail is bound to the due date the run
 * claimed (K): a loan renewed while the e-mail was going out may already
 * carry another run's claim for the new period, which the revert must not
 * overwrite.
 *
 * Runs the real NotificationService on a disposable database built from
 * installer/database/schema.sql, with an EmailService that fails for chosen
 * addresses.
 *
 * Run: php tests/loan-overdue-staff-alert-durable.unit.php
 */

use App\Models\SettingsRepository;
use App\Support\ConfigStore;
use App\Support\DateHelper;
use App\Support\LibraryCalendar;
use App\Support\NotificationService;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
require __DIR__ . '/helpers/hardening-sandbox-db.php';

try {
    $sandbox = hardeningSandboxDb('ovd');
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: sandbox database could not be created: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
if ($sandbox === null) {
    fwrite(STDERR, "FAIL: no database configured (E2E_DB_* or .env) — this suite is mandatory\n");
    exit(1);
}
$db = $sandbox['db'];
DateHelper::synchronizeDatabaseSession($db);

$reachable = new ReflectionProperty(\App\Support\Mailer::class, 'smtpReachable');
$reachable->setValue(null, true);

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$pass, &$fail): void {
    echo ($ok ? '  OK  ' : '  FAIL ') . $label . ($ok || $detail === '' ? '' : "  [{$detail}]") . PHP_EOL;
    $ok ? $pass++ : $fail++;
};

$fatal = null;
try {
    ConfigStore::usingConnection($db, static function () use ($db, $check): void {
        $today = DateHelper::today();
        $day = static fn (int $offset): string => LibraryCalendar::shift($today, $offset);

        $seq = 0;
        $makeUser = static function (string $role = 'standard', bool $withEmail = true) use ($db, &$seq): array {
            $seq++;
            $email = $withEmail ? "{$role}{$seq}@ovd.example.invalid" : '';
            $id = hardeningSeedUser($db, $email !== '' ? $email : "noaddr{$seq}@ovd.example.invalid", 'x', $role);
            if (!$withEmail) {
                $db->query("UPDATE utenti SET email = '' WHERE id = {$id}");
            }
            return [$id, $email];
        };
        $makeLoan = static function (int $userId, string $due) use ($db, $day, &$seq): int {
            $seq++;
            $title = 'OVD book ' . $seq;
            $stmt = $db->prepare("INSERT INTO libri (titolo, stato, copie_totali, copie_disponibili) VALUES (?, 'prestato', 1, 0)");
            $stmt->bind_param('s', $title);
            $stmt->execute();
            $bookId = (int) $db->insert_id;
            $stmt->close();
            $start = $day(-40);
            $stmt = $db->prepare("INSERT INTO prestiti (libro_id, utente_id, data_prestito, data_scadenza, stato, origine, attivo, overdue_notification_sent) VALUES (?, ?, ?, ?, 'in_corso', 'diretto', 1, 0)");
            $stmt->bind_param('iiss', $bookId, $userId, $start, $due);
            $stmt->execute();
            $id = (int) $db->insert_id;
            $stmt->close();
            return $id;
        };
        $flag = static fn (int $id): int => (int) $db->query("SELECT overdue_notification_sent FROM prestiti WHERE id = {$id}")->fetch_row()[0];
        $notices = static fn (int $loanId): int => (int) $db->query("SELECT COUNT(*) FROM admin_notifications WHERE type = 'overdue_loan' AND related_id = {$loanId}")->fetch_row()[0];

        [, $adminEmail] = $makeUser('admin');

        $mailbox = new class extends \App\Support\EmailService {
            /** @var list<array{to: string, template: string, variables: array<string, mixed>}> */
            public array $sent = [];
            /** @var list<array{to: string, template: string}> */
            public array $refused = [];
            /** @var array<string, true> */
            public array $failing = [];
            public function __construct()
            {
            }
            public function sendTemplate(string $to, string $templateName, array $variables = [], ?string $locale = null, array $attachments = []): bool
            {
                if (isset($this->failing[$to])) {
                    $this->refused[] = ['to' => $to, 'template' => $templateName];
                    return false;
                }
                $this->sent[] = ['to' => $to, 'template' => $templateName, 'variables' => $variables];
                return true;
            }
        };
        $service = new NotificationService($db);
        (new ReflectionProperty($service, 'emailService'))->setValue($service, $mailbox);
        $delivered = static function (string $to, string $template, int $loanId) use ($mailbox, $db): int {
            $title = (string) $db->query("SELECT l.titolo FROM prestiti p JOIN libri l ON l.id = p.libro_id WHERE p.id = {$loanId}")->fetch_row()[0];
            return count(array_filter($mailbox->sent, static fn (array $m): bool =>
                $m['to'] === $to && $m['template'] === $template && ($m['variables']['libro_titolo'] ?? null) === $title));
        };
        $attempts = static fn (string $to): int => count(array_filter($mailbox->refused, static fn (array $m): bool => $m['to'] === $to));
        $staffMails = static fn (int $loanId): int => $delivered($adminEmail, 'loan_overdue_admin', $loanId);

        // ── A. Staff delete the bell notice ──────────────────────────────
        echo "A. The notice is deleted from the bell\n";
        [, $readerA] = $makeUser();
        $mailbox->failing[$readerA] = true;
        $loanA = $makeLoan((int) $db->query("SELECT id FROM utenti WHERE email = '{$readerA}'")->fetch_row()[0], $day(-5));
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanA) === 1 && $notices($loanA) === 1, 'A1 first run: staff e-mailed once and get the notice');
        $check($flag($loanA) !== 1, 'A2 the reader notice stays to be retried');
        $noticeId = (int) $db->query("SELECT id FROM admin_notifications WHERE type = 'overdue_loan' AND related_id = {$loanA}")->fetch_row()[0];
        $service->deleteNotification($noticeId);
        $before = $attempts($readerA);
        $service->sendOverdueLoanNotifications();
        $mid = $attempts($readerA);
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanA) === 1 && $notices($loanA) === 0,
            'A3 two more runs after the delete: no second staff e-mail, no notice recreated',
            'staff=' . $staffMails($loanA) . ' notices=' . $notices($loanA));
        $check($mid > $before && $attempts($readerA) > $mid, 'A4 the reader was attempted again on each run');

        // ── B. The notice cannot be written at all ────────────────────────
        echo "B. The in-app notice cannot be written\n";
        [$readerBId, $readerB] = $makeUser();
        $mailbox->failing[$readerB] = true;
        $loanB = $makeLoan($readerBId, $day(-5));
        $db->query('RENAME TABLE admin_notifications TO admin_notifications_off');
        try {
            $service->sendOverdueLoanNotifications();
            $service->sendOverdueLoanNotifications();
            $service->sendOverdueLoanNotifications();
        } finally {
            $db->query('RENAME TABLE admin_notifications_off TO admin_notifications');
        }
        $check($staffMails($loanB) === 1, 'B1 three runs with no notice table: staff e-mailed exactly once', 'staff=' . $staffMails($loanB));

        // ── C. The reader becomes reachable ───────────────────────────────
        echo "C. The reader is finally reached\n";
        unset($mailbox->failing[$readerA]);
        $service->sendOverdueLoanNotifications();
        $check($delivered($readerA, 'loan_overdue_notification', $loanA) === 1 && $flag($loanA) === 1 && $staffMails($loanA) === 1,
            'C1 the reader is notified once, the notice is settled, staff are not alerted again');
        $service->sendOverdueLoanNotifications();
        $check($delivered($readerA, 'loan_overdue_notification', $loanA) === 1 && $staffMails($loanA) === 1, 'C2 a further run sends nothing');

        // ── D. A new overdue period (what a renewal does) ─────────────────
        echo "D. A new overdue period of the same loan\n";
        $db->query("UPDATE admin_notifications SET created_at = '{$day(-30)} 10:00:00' WHERE type = 'overdue_loan' AND related_id = {$loanA}");
        $db->query("UPDATE prestiti SET data_scadenza = '{$day(-2)}', overdue_notification_sent = 0 WHERE id = {$loanA}");
        $mailbox->failing[$readerA] = true;
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanA) === 2, 'D1 staff are alerted for the new period');
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanA) === 2, 'D2 and once only for it');

        // ── E. A loan alerted by the previous version (flag 0 + notice) ──
        echo "E. Upgrade: a loan alerted before this change\n";
        [$readerEId, $readerE] = $makeUser();
        $mailbox->failing[$readerE] = true;
        $loanE = $makeLoan($readerEId, $day(-5));
        $service->createNotification('overdue_loan', 'Prestito in ritardo', 'seeded', '/admin/loans', $loanE);
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanE) === 0 && $notices($loanE) === 1, 'E1 the existing notice counts: no staff e-mail, no second notice');
        $db->query("DELETE FROM admin_notifications WHERE type = 'overdue_loan' AND related_id = {$loanE}");
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanE) === 0, 'E2 after the notice is deleted, the loan itself still says staff were alerted');

        // ── F. Unchanged happy paths ──────────────────────────────────────
        echo "F. Readers who can be reached, readers with no address\n";
        [$readerFId, $readerF] = $makeUser();
        $loanF = $makeLoan($readerFId, $day(-4));
        $service->sendOverdueLoanNotifications();
        $check($delivered($readerF, 'loan_overdue_notification', $loanF) === 1 && $staffMails($loanF) === 1 && $flag($loanF) === 1,
            'F1 reachable reader: notified, staff alerted once, settled');
        [$noAddrId] = $makeUser('standard', false);
        $loanG = $makeLoan($noAddrId, $day(-4));
        $service->sendOverdueLoanNotifications();
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanG) === 1 && $flag($loanG) === 1, 'F2 reader without an address: staff alerted once, settled');

        // ── G. Recalls follow only settled loans ──────────────────────────
        echo "G. Recalls\n";
        $settings = new SettingsRepository($db);
        $settings->set('loans', 'recall_auto_enabled', '1');
        $settings->set('loans', 'recall_interval_days', '1');
        $settings->set('loans', 'recall_max_count', '3');
        $check($flag($loanB) === 2, 'G1 the loan whose reader is unreachable is in the "staff alerted" state', 'flag=' . $flag($loanB));
        unset($mailbox->failing[$readerB]);
        $service->sendLoanRecalls();
        $check($delivered($readerB, 'loan_recall_notification', $loanB) === 0, 'G2 it gets no recall: the reader never had the first notice');
        $service->sendLoanRecalls();
        $check($delivered($readerF, 'loan_recall_notification', $loanF) >= 1, 'G3 control: a settled overdue loan does get a recall');

        // ── H. Another worker settles the flag between read and claim ─────
        // The revert after a failed reader e-mail runs outside the calendar
        // lock, so it can land between this run's read of the flag and its
        // claim. The claim must then fail rather than take a loan whose staff
        // alert it believes is still to send.
        echo "H. The flag changes between the read and the claim\n";
        [$readerHId, $readerH] = $makeUser();
        $mailbox->failing[$readerH] = true;
        $loanH = $makeLoan($readerHId, $day(-5));
        // Only loan H is a candidate for the racing run, so the first loan
        // write it prepares is H's claim.
        $parked = [];
        $res = $db->query("SELECT id, overdue_notification_sent FROM prestiti WHERE id <> {$loanH} AND (overdue_notification_sent IS NULL OR overdue_notification_sent IN (0, 2))");
        while ($row = $res->fetch_row()) {
            $parked[(int) $row[0]] = $row[1] === null ? null : (int) $row[1];
        }
        $db->query("UPDATE prestiti SET overdue_notification_sent = 1 WHERE id IN (" . implode(',', array_merge([0], array_keys($parked))) . ")");
        $s = hardeningDbSettings();
        $useSocket = $s['socket'] !== '' && file_exists($s['socket']);
        $racingDb = new class (
            $useSocket ? 'localhost' : ($s['host'] !== '' ? $s['host'] : '127.0.0.1'),
            $s['user'],
            $s['pass'],
            (string) $db->query('SELECT DATABASE()')->fetch_row()[0],
            $useSocket ? 0 : $s['port'],
            $useSocket ? $s['socket'] : null
        ) extends mysqli {
            public ?Closure $beforeLoanWrite = null;
            public bool $fired = false;
            public string $loanWritePattern = '/^\s*UPDATE\s+prestiti\b/i';
            public function prepare(string $query): mysqli_stmt|false
            {
                if ($this->beforeLoanWrite !== null && preg_match($this->loanWritePattern, $query) === 1) {
                    $hook = $this->beforeLoanWrite;
                    $this->beforeLoanWrite = null;
                    $this->fired = true;
                    $hook();
                }
                return parent::prepare($query);
            }
        };
        try {
            $racingDb->set_charset('utf8mb4');
            DateHelper::synchronizeDatabaseSession($racingDb);
            $racing = new NotificationService($racingDb);
            (new ReflectionProperty($racing, 'emailService'))->setValue($racing, $mailbox);
            $racingDb->beforeLoanWrite = static function () use ($db, $loanH): void {
                // What the other worker's revert leaves when staff were alerted.
                $db->query("UPDATE prestiti SET overdue_notification_sent = 2, stato = 'in_ritardo' WHERE id = {$loanH}");
            };
            $racing->sendOverdueLoanNotifications();
            $check($racingDb->fired, 'H0 the other worker wrote between the read and the claim');
            $check($staffMails($loanH) === 0 && $flag($loanH) === 2 && $notices($loanH) === 0,
                'H1 the run does not alert staff for a loan already settled as alerted',
                'staff=' . $staffMails($loanH) . ' flag=' . $flag($loanH) . ' notices=' . $notices($loanH));
            $before = $attempts($readerH);
            $service->sendOverdueLoanNotifications();
            $check($staffMails($loanH) === 0 && $attempts($readerH) > $before && $flag($loanH) === 2,
                'H2 the next run retries the reader and still reads staff as alerted',
                'staff=' . $staffMails($loanH) . ' flag=' . $flag($loanH));

            // ── K. The loan moves to a new period while the e-mail goes out ──
            // The revert after a failed reader e-mail runs after the send,
            // outside the calendar lock. A renewal in that window resets the
            // flag and another run can already have claimed the new due date
            // (flag 1 again). The revert of the old period must leave that
            // claim alone: "= 1" alone does not say whose claim it is.
            echo "K. A revert does not land on another run's claim of a new period\n";
            [$readerKId, $readerK] = $makeUser();
            $mailbox->failing[$readerK] = true;
            $loanK = $makeLoan($readerKId, $day(-5));
            // Loan H (flag 2) would be a second candidate: park it too.
            $parked[$loanH] = 2;
            $db->query("UPDATE prestiti SET overdue_notification_sent = 1 WHERE id = {$loanH}");
            $racingDb->loanWritePattern = '/^\s*UPDATE\s+prestiti\s+SET\s+overdue_notification_sent\s*=\s*\?/i';
            $racingDb->fired = false;
            $newDue = $day(-2);
            $racingDb->beforeLoanWrite = static function () use ($db, $loanK, $newDue): void {
                // Renewal to a new (already past) due date, then another
                // worker's claim of that period.
                $db->query("UPDATE prestiti SET data_scadenza = '{$newDue}', overdue_notification_sent = 1, stato = 'in_ritardo' WHERE id = {$loanK}");
            };
            $racing->sendOverdueLoanNotifications();
            $check($racingDb->fired, 'K0 the period changed between the send and the revert');
            $check($flag($loanK) === 1,
                'K1 the revert of the old period leaves the other run\'s claim of the new period alone',
                'flag=' . $flag($loanK));
            $rowK = $db->query("SELECT data_scadenza, stato FROM prestiti WHERE id = {$loanK}")->fetch_assoc();
            $check(is_array($rowK) && (string) $rowK['data_scadenza'] === $newDue && $rowK['stato'] === 'in_ritardo',
                'K2 the new due date and the overdue state stay as the other run left them',
                is_array($rowK) ? 'due=' . $rowK['data_scadenza'] . ' stato=' . $rowK['stato'] : 'no row');
        } finally {
            $racingDb->close();
            foreach ($parked as $id => $value) {
                $db->query("UPDATE prestiti SET overdue_notification_sent = " . ($value === null ? 'NULL' : $value) . " WHERE id = {$id}");
            }
        }

        // ── I. Neither channel reaches staff ──────────────────────────────
        echo "I. Neither the e-mail nor the notice reaches staff\n";
        [$readerIId, $readerI] = $makeUser();
        $mailbox->failing[$readerI] = true;
        $loanI = $makeLoan($readerIId, $day(-5));
        $mailbox->failing[$adminEmail] = true;
        $db->query('RENAME TABLE admin_notifications TO admin_notifications_off');
        try {
            $service->sendOverdueLoanNotifications();
        } finally {
            $db->query('RENAME TABLE admin_notifications_off TO admin_notifications');
            unset($mailbox->failing[$adminEmail]);
        }
        $check($flag($loanI) === 0 && $staffMails($loanI) === 0,
            'I1 a staff alert that went out on no channel is not recorded as sent',
            'flag=' . $flag($loanI) . ' staff=' . $staffMails($loanI));
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanI) === 1 && $notices($loanI) === 1 && $flag($loanI) === 2,
            'I2 once the services are back, staff are alerted',
            'staff=' . $staffMails($loanI) . ' notices=' . $notices($loanI) . ' flag=' . $flag($loanI));
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanI) === 1 && $notices($loanI) === 1, 'I3 and only once');

        // One channel is enough: the bell notice alone counts as the alert.
        [$readerJId, $readerJ] = $makeUser();
        $mailbox->failing[$readerJ] = true;
        $loanJ = $makeLoan($readerJId, $day(-5));
        $mailbox->failing[$adminEmail] = true;
        try {
            $service->sendOverdueLoanNotifications();
        } finally {
            unset($mailbox->failing[$adminEmail]);
        }
        $check($notices($loanJ) === 1 && $flag($loanJ) === 2, 'I4 e-mail to staff failed, notice written: recorded as alerted');
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanJ) === 0 && $notices($loanJ) === 1, 'I5 no repeat by e-mail once the mail service is back');
        $mailbox->failing[$adminEmail] = true;
        $failedSend = $service->notifyAdminsOverdue($loanJ);
        unset($mailbox->failing[$adminEmail]);
        $check($failedSend === false, 'I6 notifyAdminsOverdue() reports an e-mail no admin received');
        $check($service->notifyAdminsOverdue($loanJ) === true, 'I7 and a delivered one');

        // ── L. The reader is reached, staff are not ──────────────────────
        // The reader's notice settled the loan (flag 1) whatever became of
        // the staff alert: with both staff channels down the loan left every
        // later run and staff never heard of it. Now it waits in state 3
        // ("reader notified, staff to alert"): later runs retry the staff
        // alert only, and recalls follow it as they follow a settled loan.
        echo "L. Staff could not be alerted, the reader was\n";
        [$readerLId, $readerL] = $makeUser();
        $loanL = $makeLoan($readerLId, $day(-5));
        // Reader without an address: the one of section F (the e-mail column is unique).
        $loanM = $makeLoan($noAddrId, $day(-5));
        $mailbox->failing[$adminEmail] = true;
        $db->query('RENAME TABLE admin_notifications TO admin_notifications_off');
        try {
            $service->sendOverdueLoanNotifications();
        } finally {
            $db->query('RENAME TABLE admin_notifications_off TO admin_notifications');
            unset($mailbox->failing[$adminEmail]);
        }
        $check($delivered($readerL, 'loan_overdue_notification', $loanL) === 1 && $staffMails($loanL) === 0 && $notices($loanL) === 0,
            'L1 first run: the reader is notified, neither staff channel went out');
        $check($flag($loanL) === 3 && $flag($loanM) === 3, 'L2 both loans wait for the staff alert (state 3)', 'L=' . $flag($loanL) . ' M=' . $flag($loanM));
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanL) === 1 && $notices($loanL) === 1 && $staffMails($loanM) === 1,
            'L3 next run: staff are alerted for both', 'L=' . $staffMails($loanL) . ' M=' . $staffMails($loanM));
        $check($delivered($readerL, 'loan_overdue_notification', $loanL) === 1, 'L4 … and the reader is not notified a second time');
        $check($flag($loanL) === 1 && $flag($loanM) === 1, 'L5 both loans are settled');
        $service->sendOverdueLoanNotifications();
        $check($staffMails($loanL) === 1 && $staffMails($loanM) === 1, 'L6 a further run sends nothing');
        $db->query("UPDATE prestiti SET overdue_notification_sent = 3 WHERE id = {$loanL}");
        $service->sendLoanRecalls();
        $check($delivered($readerL, 'loan_recall_notification', $loanL) === 1, 'L7 a loan waiting for the staff alert still gets its recall: the reader had the first notice');
    });
} catch (Throwable $e) {
    $fatal = $e;
} finally {
    ($sandbox['drop'])();
}

if ($fatal !== null) {
    fwrite(STDERR, 'FAIL: ' . get_class($fatal) . ': ' . $fatal->getMessage() . ' @ ' . basename($fatal->getFile()) . ':' . $fatal->getLine() . "\n");
    exit(1);
}
echo "\nloan-overdue-staff-alert-durable: {$pass} PASS, {$fail} FAIL\n";
exit($fail === 0 ? 0 : 1);
