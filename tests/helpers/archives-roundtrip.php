<?php
declare(strict_types=1);

/**
 * Shared harness for the archives-import-*.unit.php and archives-export-*.unit.php
 * suites: a real connection, the real plugin, and the two admin actions
 * (/admin/archives/export.xml and /admin/archives/import) called the way the
 * routes call them.
 *
 * Every fixture row carries a random tag in its reference code or name and is
 * deleted on shutdown. No transaction is left open around the import: the
 * import opens its own.
 */

$archivesRoot = dirname(__DIR__, 2);
require_once $archivesRoot . '/vendor/autoload.php';
require_once $archivesRoot . '/app/helpers.php';
require_once $archivesRoot . '/storage/plugins/archives/ArchivesPlugin.php';

use App\Plugins\Archives\ArchivesPlugin;
use App\Support\HookManager;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

final class ArchivesRoundtrip
{
    public const NS = 'http://www.loc.gov/MARC21/slim';

    public mysqli $db;
    public ArchivesPlugin $plugin;
    public string $tag;
    private int $passed = 0;
    private int $failed = 0;

    public function __construct()
    {
        $root = dirname(__DIR__, 2);
        $env = [];
        foreach (preg_split('/\r?\n/', (string) @file_get_contents($root . '/.env')) ?: [] as $line) {
            if (str_contains($line, '=') && !str_starts_with(trim($line), '#')) {
                [$key, $value] = explode('=', $line, 2);
                $env[trim($key)] = trim(trim($value), "\"'");
            }
        }
        $get = static fn(string $k, string $default = ''): string => getenv('E2E_' . $k) ?: ($env[$k] ?? $default);
        $pass = getenv('E2E_DB_PASS') ?: ($env['DB_PASS'] ?? ($env['DB_PASSWORD'] ?? ''));
        $socket = $get('DB_SOCKET');
        try {
            $this->db = $socket !== '' && file_exists($socket)
                ? new mysqli(null, $get('DB_USER'), $pass, $get('DB_NAME'), 0, $socket)
                : new mysqli($get('DB_HOST', '127.0.0.1'), $get('DB_USER'), $pass, $get('DB_NAME'), (int) $get('DB_PORT', '3306'));
            $this->db->set_charset('utf8mb4');
        } catch (Throwable $e) {
            fwrite(STDERR, "FAIL: database unreachable — mandatory for this test: {$e->getMessage()}\n");
            exit(1);
        }
        $_SESSION ??= [];
        $_SESSION['user'] = ['id' => 1, 'tipo_utente' => 'admin', 'nome' => 'Test', 'cognome' => 'Admin', 'email' => 'test@example.test'];
        $this->plugin = new ArchivesPlugin($this->db, new HookManager($this->db));
        $schema = $this->plugin->ensureSchema();
        if (($schema['failed'] ?? []) !== []) {
            fwrite(STDERR, "FAIL: ensureSchema() reports a failed step\n");
            exit(1);
        }
        $this->tag = 'ZZRT' . bin2hex(random_bytes(4));
        register_shutdown_function(fn() => $this->cleanup());
    }

    public function cleanup(): void
    {
        $this->db->query("UPDATE archival_units SET parent_id = NULL WHERE reference_code LIKE '{$this->tag}%'");
        $this->db->query("DELETE FROM archival_units WHERE reference_code LIKE '{$this->tag}%'");
        $this->db->query("DELETE FROM authority_records WHERE authorised_form LIKE '%{$this->tag}%'");
    }

    public function call(string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod($this->plugin, $method))->invoke($this->plugin, ...$args);
    }

    /** @param array<string, string|int|null> $values */
    public function insert(string $table, array $values): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES ('
            . implode(', ', array_fill(0, count($values), '?')) . ')'
        );
        $params = array_values($values);
        $stmt->execute($params);
        $id = (int) $stmt->insert_id;
        $stmt->close();
        return $id;
    }

    /** @param array<string, string|int|null> $values */
    public function unit(string $suffix, array $values = []): int
    {
        return $this->insert('archival_units', $values + [
            'reference_code' => $this->tag . $suffix, 'level' => 'fonds', 'constructed_title' => 'Fondo ' . $this->tag . $suffix,
        ]);
    }

    /** @return array<string, mixed>|null */
    public function row(string $suffix): ?array
    {
        return $this->db->query("SELECT * FROM archival_units WHERE reference_code = '{$this->tag}{$suffix}'")->fetch_assoc();
    }

    /** @return array<string, mixed>|null */
    public function authority(string $name): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM authority_records WHERE authorised_form = ? ORDER BY id LIMIT 1');
        $stmt->execute([$name]);
        return $stmt->get_result()->fetch_assoc();
    }

    /** @return list<string> "role|type|name" of the names linked to a unit */
    public function links(string $suffix): array
    {
        $out = [];
        $res = $this->db->query(
            "SELECT l.role, a.type, a.authorised_form FROM archival_unit_authority l
               JOIN archival_units u ON u.id = l.archival_unit_id
               JOIN authority_records a ON a.id = l.authority_id
              WHERE u.reference_code = '{$this->tag}{$suffix}' ORDER BY l.role, a.authorised_form"
        );
        foreach ($res as $r) {
            $out[] = implode('|', $r);
        }
        return $out;
    }

    /**
     * GET /admin/archives/export.xml for the given units.
     *
     * @param list<int> $ids
     */
    public function export(array $ids, string $format = ''): string
    {
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/admin/archives/export.xml')
            ->withQueryParams(['ids' => implode(',', $ids), 'format' => $format]);
        return (string) $this->plugin->exportCollectionAction($request, new \Slim\Psr7\Response())->getBody();
    }

    /** POST /admin/archives/import; returns the visible text of the page. */
    public function import(string $xml, bool $strict = false, bool $dryRun = false): string
    {
        $stream = (new \Slim\Psr7\Factory\StreamFactory())->createStream($xml);
        $file = new \Slim\Psr7\UploadedFile($stream, 'import.xml', 'application/xml', strlen($xml), UPLOAD_ERR_OK);
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/archives/import')
            ->withUploadedFiles(['marcxml' => $file])
            ->withParsedBody(['strict_xsd' => $strict ? '1' : '', 'dry_run' => $dryRun ? '1' : '']);
        $html = (string) $this->plugin->importSubmitAction($request, new \Slim\Psr7\Response())->getBody();
        return html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
    }

    /** Wrap records in a MARC Slim collection. */
    public static function collection(string $records): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><collection xmlns="' . self::NS . '">' . $records . '</collection>';
    }

    public function check(bool $cond, string $label): void
    {
        $cond ? ++$this->passed : ++$this->failed;
        echo ($cond ? '  OK   ' : '  FAIL ') . $label . "\n";
    }

    public function same(mixed $expected, mixed $actual, string $label): void
    {
        $this->check($expected === $actual, $label . ($expected === $actual ? '' : ' — expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)));
    }

    public function finish(): never
    {
        echo "\nPassed: {$this->passed}, Failed: {$this->failed}\n";
        exit($this->failed === 0 ? 0 : 1);
    }
}

return new ArchivesRoundtrip();
