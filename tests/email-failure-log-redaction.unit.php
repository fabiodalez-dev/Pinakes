<?php
declare(strict_types=1);

/**
 * A failed send does not write the recipient's address to the PHP error log.
 *
 * EmailService logged "Failed to send email to <address>: <message>" for every
 * failure, and PHPMailer's message repeats the address ("The following
 * recipients failed: ..."). The error log is read by whoever runs the host,
 * and on shared hosting it is often a file under the web root: every reader,
 * every applicant and every administrator ended up in it.
 *
 *   a. The line names the domain and a short tag derived from the address,
 *      never the address itself, in the prefix or in the message.
 *   b. The tag is stable for one address and differs between two addresses
 *      (two spellings included), so two failures can still be told apart.
 *
 * Real EmailService against a disposable database whose SMTP settings point
 * at a closed local port.
 *
 * Run: php tests/email-failure-log-redaction.unit.php
 */

require __DIR__ . '/helpers/flows-d1-bootstrap.php';

use App\Support\EmailService;

$errorLog = tempnam(sys_get_temp_dir(), 'maillog');
ini_set('error_log', (string) $errorLog);

$sandbox = flowsSandbox('maillog', ['system_settings', 'email_templates', 'languages']);
$db = $sandbox['db'];

try {
    flowsSection('a. the failure line carries no address');
    $address = 'Reader.Private-' . bin2hex(random_bytes(3)) . '@example.test';
    $sent = (new EmailService($db))->sendEmail($address, 'Subject', '<p>Body</p>');
    $log = (string) file_get_contents((string) $errorLog);
    flowsCheck($sent === false, 'a.1 the send fails against the closed port');
    flowsCheck(str_contains($log, 'Failed to send email to '), 'a.2 the failure is still logged', $log);
    flowsCheck(stripos($log, $address) === false, 'a.3 the address is nowhere in the log', $log);
    flowsCheck(stripos($log, strstr($address, '@', true)) === false, 'a.4 not even its local part', $log);
    flowsCheck(str_contains($log, EmailService::logTag($address)), 'a.5 the line names the address by its tag', $log);
    flowsCheck(str_contains(EmailService::logTag($address), 'example.test'), 'a.6 the tag keeps the domain', EmailService::logTag($address));

    flowsSection('b. the tag tells failures apart');
    flowsCheck(EmailService::logTag($address) === EmailService::logTag(' ' . $address), 'b.1 same address: same tag');
    flowsCheck(EmailService::logTag($address) !== EmailService::logTag(strtoupper($address)), 'b.3 another spelling of the local part: another tag');
    flowsCheck(str_ends_with(EmailService::logTag('A@Example.TEST'), '@example.test>'), 'b.4 the domain is written in lower case');
    flowsCheck(EmailService::logTag($address) !== EmailService::logTag('someone.else@example.test'), 'b.2 another address: another tag');
} finally {
    ($sandbox['drop'])();
    @unlink((string) $errorLog);
}

flowsFinish();
