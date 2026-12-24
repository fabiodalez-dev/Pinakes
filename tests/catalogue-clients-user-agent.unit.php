<?php
declare(strict_types=1);
/**
 * The catalogues Pinakes asks can write to whoever sends the requests only if
 * the address in the User-Agent is the one of this project.
 */
$root = dirname(__DIR__);
$files = array_merge(
    glob($root . '/storage/plugins/*/*.php') ?: [],
    glob($root . '/storage/plugins/*/classes/*.php') ?: []
);
$bad = [];
$seen = 0;
foreach ($files as $file) {
    foreach (file($file) ?: [] as $n => $line) {
        // "Name/1.0 (+https://…": what a program calls itself, not a link in a page.
        if (preg_match('~[A-Za-z ]+/\d[\d.]* \(?\+(https?://[^\s\'")]+)~', $line, $m) !== 1) { continue; }
        $seen++;
        if ($m[1] !== 'https://github.com/fabiodalez-dev/Pinakes') {
            $bad[] = substr($file, strlen($root) + 1) . ':' . ($n + 1) . ' ' . $m[1];
        }
    }
}
foreach (['SbnClient', 'SoggettarioClient'] as $class) {
    $source = (string) file_get_contents("$root/storage/plugins/z39-server/classes/$class.php");
    if (preg_match_all('/CURLOPT_USERAGENT\s*=>\s*(.+?),\s*$/m', $source, $m) < 1) { $bad[] = "$class sends no User-Agent"; }
    foreach ($m[1] as $sent) {
        if ($sent !== 'self::USER_AGENT') { $bad[] = "$class sends $sent"; }
    }
}
echo $bad === [] ? "OK $seen addresses\n" : "FAIL\n  " . implode("\n  ", $bad) . "\n";
exit($bad === [] && $seen >= 4 ? 0 : 1);
