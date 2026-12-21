<?php
declare(strict_types=1);

/**
 * A remote logo in the loan and payment receipts is never handed to TCPDF as a
 * URL. TCPDF 6 fetches a URL itself and follows its redirects to any host
 * (PKSA-2q83-1815-s24b, fixed only in TCPDF 7): the header now fetches the
 * image through SsrfGuard and gives TCPDF the bytes.
 *
 * The PDF is drawn on a TCPDF subclass that records what Image() is given.
 *
 * Run: php tests/loan-pdf-remote-logo.unit.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/helpers.php';

use App\Support\LoanPdfGenerator;

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL {$label}\n");
        exit(1);
    }
    $checks++;
    echo "OK {$label}\n";
};

final class ImageRecordingPdf extends TCPDF
{
    /** @var list<string> */
    public array $drawnImages = [];

    public function Image($file, $x = null, $y = null, $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false, $border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = array())
    {
        $this->drawnImages[] = (string) $file;
        return parent::Image($file, $x, $y, $w, $h, $type, $link, $align, $resize, $dpi, $palign, $ismask, $imgmask, $border, $fitbox, $hidden, $fitonpage, $alt, $altimgs);
    }
}

final class HeaderOnlyGenerator extends LoanPdfGenerator
{
    public function __construct()
    {
        // No database: only the header is drawn.
    }

    public function header(TCPDF $pdf, ?string $logo): void
    {
        $this->renderHeader($pdf, 'Biblioteca', $logo, 'Ricevuta');
    }

    public static function canStore(string $dir): bool
    {
        return self::tcpdfCanStoreImage($dir);
    }
}

$newPdf = static function (): ImageRecordingPdf {
    $pdf = new ImageRecordingPdf('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->AddPage();
    return $pdf;
};
$generator = new HeaderOnlyGenerator();

// A logo URL on a private address: SsrfGuard refuses it before connecting, so
// the header is drawn without a logo. The old code handed this URL to TCPDF,
// which would have requested it (and followed any redirect).
foreach (['http://127.0.0.1:9/logo.png', 'https://10.0.0.1/logo.png', 'http://[::1]/logo.png'] as $url) {
    $pdf = $newPdf();
    $generator->header($pdf, $url);
    $check($pdf->drawnImages === [], "{$url}: TCPDF is never given the URL");
    $check(abs($pdf->GetY() - 15.0) > 0.001, "{$url}: the header is still drawn");
}

// A remote logo left out is logged, with the host only: the path or query of
// a logo URL may carry a token, and it never reaches the log.
$appLog = dirname(__DIR__) . '/storage/logs/app.log';
$logSize = is_file($appLog) ? (int) filesize($appLog) : 0;
$generator->header($newPdf(), 'http://127.0.0.1:9/secret-path/logo.png?token=s3cr3t');
clearstatcache();
$logged = is_file($appLog) ? (string) file_get_contents($appLog, false, null, $logSize) : '';
$entry = null;
foreach (preg_split('/\R/', $logged) ?: [] as $line) {
    $decoded = json_decode($line, true);
    if (is_array($decoded) && str_contains((string) ($decoded['message'] ?? ''), 'Receipt logo left out')) {
        $entry = $decoded;
    }
}
$check(is_array($entry) && ($entry['context']['host'] ?? null) === '127.0.0.1',
    'the log entry for the logo left out names its host in the context');
$check(!str_contains($logged, 's3cr3t') && !str_contains($logged, 'secret-path'),
    'the log line carries neither the path nor the query of the logo URL');

// TCPDF writes '@' image bytes to its cache folder, and Error() destroys the
// document when it cannot: the logo is handed over only if that folder is writable.
$readOnly = sys_get_temp_dir() . '/pk-logo-ro-' . bin2hex(random_bytes(4));
mkdir($readOnly, 0555);
$check(HeaderOnlyGenerator::canStore(sys_get_temp_dir()), 'a writable TCPDF cache folder accepts the logo bytes');
$check(!HeaderOnlyGenerator::canStore($readOnly) || (function_exists('posix_geteuid') && posix_geteuid() === 0), 'a read-only TCPDF cache folder leaves the logo out');
$check(!HeaderOnlyGenerator::canStore($readOnly . '/missing'), 'a missing TCPDF cache folder leaves the logo out');
rmdir($readOnly);
$check(preg_match('/self::tcpdfCanStoreImage\(.*?\$imageSource = \'@\'/s', (string) file_get_contents(dirname(__DIR__) . '/app/Support/LoanPdfGenerator.php')) === 1,
    'the header checks the TCPDF cache folder before handing over the logo bytes');

// A local logo still goes to TCPDF as a file path.
$base = tempnam(sys_get_temp_dir(), 'logo');
$png = $base . '.png';
$img = imagecreatetruecolor(200, 80);
imagepng($img, $png);
$pdf = $newPdf();
$generator->header($pdf, $png);
$check($pdf->drawnImages === [$png], 'a local logo is drawn from its path');
@unlink($png);
@unlink($base);

// Whatever reaches Image(), it is never a remote URL.
$check(!preg_match('/\$pdf->Image\(\$logoPath/', (string) file_get_contents(dirname(__DIR__) . '/app/Support/LoanPdfGenerator.php')),
    'the header never passes the configured logo path to Image() unchecked');

echo "SUCCESS {$checks} checks\n";
