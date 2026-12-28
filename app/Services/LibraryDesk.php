<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\SettingsRepository;
use App\Support\BackupManager;
use App\Support\BookVisibility;
use App\Support\DateHelper;
use App\Support\IsbnFormatter;
use App\Support\SharedIsbn;
use mysqli;

/** Read-only staff queues. Links hand off to the existing circulation and editing workflows. */
final class LibraryDesk
{
    public const PAGE = 30;

    public function __construct(private mysqli $db)
    {
    }

    public static function queues(): array
    {
        return [
            'pending' => __('Da approvare'),
            'pickup' => __('Da ritirare'),
            'today' => __('In scadenza oggi'),
            'overdue' => __('Prestiti scaduti'),
            'returned' => __('Restituiti oggi'),
            'shelves' => __('Copie per collocazione'),
            'location' => __('Copie senza collocazione'),
            'label' => __('Copie senza etichetta'),
            'cover' => __('Senza copertina'),
            'summary' => __('Senza descrizione'),
            'audit' => __('Verifica ISBN e copertine'),
            'duplicates' => __('Possibili duplicati'),
            'authors' => __('Autori omonimi'),
        ];
    }

    /** Fetch one extra row for pagination. All filters and sort expressions come from fixed lists. */
    public function rows(string $queue, int $page = 1, string $code = '', int $branch = 0, array $placement = []): array
    {
        $limit = self::PAGE + 1;
        $offset = max(0, min(1000000, $page - 1)) * self::PAGE;
        $window = " LIMIT $limit OFFSET $offset";
        $branchFilter = $branch > 0 ? " AND c.sede_id = $branch" : '';
        $visibility = BookVisibility::catalogue($this->db, 'l');
        if ($queue === 'search') {
            if ($code === '' || mb_strlen($code) > 80) {
                return [];
            }
            // An ISBN as people type it: hyphens, or the other of its two forms.
            $isbn = IsbnFormatter::typedIsbn($code);
            $forms = array_values(array_unique(array_merge([$code], $isbn === null ? [] : array_values(IsbnFormatter::getAllVariants($isbn)))));
            $marks = implode(',', array_fill(0, count($forms), '?'));
            $set = SharedIsbn::available($this->db) ? " OR l.isbn_set IN ($marks)" : '';
            $stmt = $this->db->prepare("SELECT id, CONCAT_WS(' ', nome, cognome) AS title, stato AS detail, 'users/details' AS target, 0 AS copy_id
                FROM utenti WHERE codice_tessera = ?
                UNION ALL
                SELECT l.id, l.titolo, CONCAT_WS(' · ', c.numero_inventario, s.nome, c.stato, l.collocazione), 'books', c.id
                FROM libri l LEFT JOIN copie c ON c.libro_id = l.id LEFT JOIN sedi s ON s.id = c.sede_id
                WHERE l.deleted_at IS NULL AND $visibility AND (c.numero_inventario = ? OR l.numero_inventario = ? OR l.isbn10 IN ($marks) OR l.isbn13 IN ($marks) OR l.ean IN ($marks) $set)
                ORDER BY target DESC, id, copy_id $window");
            $stmt->execute(array_merge([$code, $code, $code], $forms, $forms, $forms, $set === '' ? [] : $forms));
            return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        }
        if ($queue === 'authors') {
            return $this->db->query("SELECT a.id, a.nome AS title, CONCAT_WS(' · ', a.data_nascita, a.data_morte, a.viaf_id) AS detail, 'authors' AS target
                FROM autori a JOIN (SELECT nome FROM autori WHERE nome <> '' GROUP BY nome HAVING COUNT(*) > 1) d ON d.nome = a.nome
                ORDER BY a.nome, a.id $window")->fetch_all(MYSQLI_ASSOC);
        }
        $today = DateHelper::today();
        $loan = match ($queue) {
            'pending' => "p.stato = 'pendente'",
            'pickup' => "(p.stato = 'da_ritirare' OR (p.stato = 'prenotato' AND p.data_prestito <= '$today'))",
            'today', 'overdue' => "p.attivo = 1 AND p.stato IN ('in_corso','in_ritardo') AND p.data_scadenza " . ($queue === 'today' ? '=' : '<') . " '$today'",
            'returned' => "p.stato = 'restituito' AND DATE(p.data_restituzione) = '$today'",
            default => '',
        };
        if ($loan !== '') {
            return $this->db->query("SELECT p.id, l.titolo AS title, CONCAT_WS(' · ', c.numero_inventario, s.nome, u.nome, u.cognome,
                    COALESCE(p.data_restituzione, p.pickup_deadline, p.data_scadenza)) AS detail, 'loans/details' AS target
                FROM prestiti p JOIN libri l ON l.id = p.libro_id AND l.deleted_at IS NULL
                JOIN utenti u ON u.id = p.utente_id LEFT JOIN copie c ON c.id = p.copia_id LEFT JOIN sedi s ON s.id = c.sede_id
                WHERE $loan $branchFilter ORDER BY p.data_scadenza, p.id $window")->fetch_all(MYSQLI_ASSOC);
        }
        if ($queue === 'shelves') {
            $stmt = $this->db->prepare("SELECT l.id, l.titolo AS title, 'books' AS target, c.id AS copy_id, c.stato, c.numero_inventario,
                    s.nome AS branch, sc.nome AS shelf, sc.lettera, m.numero_livello AS level_no, l.collocazione
                FROM copie c JOIN libri l ON l.id = c.libro_id AND l.deleted_at IS NULL
                LEFT JOIN sedi s ON s.id = c.sede_id
                LEFT JOIN mensole m ON m.id = l.mensola_id
                LEFT JOIN scaffali sc ON sc.id = COALESCE(l.scaffale_id, m.scaffale_id)
                WHERE $visibility $branchFilter
                  AND (? = 0 OR sc.id = ?) AND (? = 0 OR m.id = ?)
                  AND (? = '' OR l.collocazione LIKE CONCAT(?, '%') ESCAPE '!')
                ORDER BY s.nome, sc.ordine, sc.lettera, m.numero_livello, l.collocazione, l.titolo, c.id $window");
            $shelf = (int) ($placement['shelf'] ?? 0);
            $level = (int) ($placement['level'] ?? 0);
            $prefix = strtr($placement['prefix'] ?? '', ['!' => '!!', '%' => '!%', '_' => '!_']);
            $stmt->execute([$shelf, $shelf, $level, $level, $prefix, $prefix]);
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            foreach ($rows as $i => $item) {
                $rows[$i]['detail'] = implode(' · ', array_filter([
                    $item['branch'], $item['shelf'] ?: $item['lettera'],
                    $item['level_no'] !== null ? __('Mensola') . ' ' . $item['level_no'] : '',
                    $item['collocazione'], $item['numero_inventario'] ?: __('Senza etichetta'),
                    $item['stato'] === 'prestato' ? __('In prestito') : ucfirst(str_replace('_', ' ', (string) $item['stato'])),
                ], static fn ($value) => $value !== null && $value !== ''));
            }
            return $rows;
        }
        if ($queue === 'location' || $queue === 'label') {
            $filter = $queue === 'location'
                ? "l.scaffale_id IS NULL AND l.mensola_id IS NULL AND l.posizione_id IS NULL AND COALESCE(TRIM(l.collocazione),'') = ''"
                : "COALESCE(TRIM(c.numero_inventario),'') = ''";
            return $this->db->query("SELECT l.id, l.titolo AS title, CONCAT_WS(' · ', c.numero_inventario, s.nome, c.stato) AS detail, 'books' AS target
                FROM copie c JOIN libri l ON c.libro_id = l.id AND l.deleted_at IS NULL LEFT JOIN sedi s ON s.id = c.sede_id
                WHERE $visibility AND $filter $branchFilter ORDER BY s.nome, l.titolo, c.id $window")->fetch_all(MYSQLI_ASSOC);
        }
        if ($queue === 'audit') {
            // Validate one page of records, never the entire filesystem on a GET.
            $rows = $this->db->query("SELECT l.id, l.titolo AS title, 'books' AS target, l.isbn10, l.isbn13, l.copertina_url
                FROM libri l WHERE l.deleted_at IS NULL AND $visibility
                ORDER BY l.id $window")->fetch_all(MYSQLI_ASSOC);
            foreach ($rows as $i => $item) {
                $issues = [];
                foreach (['isbn10', 'isbn13'] as $key) {
                    $value = trim((string) $item[$key]);
                    if ($value !== '' && !($key === 'isbn10' ? \App\Support\IsbnFormatter::isValidIsbn10($value)
                        : \App\Support\IsbnFormatter::isValidIsbn13($value))) {
                        $issues[] = __('ISBN non valido') . ' ' . $value;
                    }
                }
                $url = trim((string) $item['copertina_url']);
                if ($url === '' || str_contains($url, 'placeholder.jpg')) {
                    $issues[] = __('Senza copertina');
                } elseif (preg_match('#^(?:https?:)?//#i', $url)) {
                    $issues[] = __('Copertina esterna non verificata');
                } elseif (!\App\Support\LocalCover::available($url, true)) {
                    $issues[] = __('File della copertina non leggibile');
                }
                $rows[$i]['detail'] = $issues ? implode(' · ', $issues) : __('Nessuna anomalia rilevata');
                $rows[$i]['flagged'] = $issues !== [];
            }
            return $rows;
        }
        $alsoVisible = BookVisibility::catalogue($this->db, 'other');
        $condition = match ($queue) {
            'cover' => "COALESCE(TRIM(l.copertina_url), '') = ''",
            'summary' => "COALESCE(TRIM(l.descrizione), '') = ''",
            // A shared set code alone says nothing about a duplicate.
            'duplicates' => "l.catalog_author_sort <> '' AND EXISTS (SELECT 1 FROM libri other WHERE other.deleted_at IS NULL AND $alsoVisible
                AND other.titolo = l.titolo AND other.catalog_author_sort = l.catalog_author_sort AND other.anno_pubblicazione = l.anno_pubblicazione
                AND other.id <> l.id AND other.numero_serie <=> l.numero_serie)",
            default => '0 = 1',
        };
        // Compare related data on the bounded result page, without joining
        // all copies, authors and loan records into a Cartesian product.
        $extra = $queue === 'duplicates' ? ",
            l.file_url, l.audio_url, l.digital_attachments,
            (SELECT COUNT(*) FROM copie c WHERE c.libro_id=l.id) AS copies,
            (SELECT COUNT(*) FROM prestiti p WHERE p.libro_id=l.id) AS loans,
            (SELECT COUNT(*) FROM prenotazioni r WHERE r.libro_id=l.id) AS reservations,
            (SELECT GROUP_CONCAT(DISTINCT a.autore_id ORDER BY a.autore_id) FROM libri_autori a WHERE a.libro_id=l.id) AS authors" : '';
        $rows = $this->db->query("SELECT l.id, l.titolo AS title, CONCAT_WS(' · ', l.catalog_author_display, l.anno_pubblicazione, l.isbn13, l.numero_serie) AS detail, 'books' AS target $extra
            FROM libri l WHERE l.deleted_at IS NULL AND $visibility AND $condition ORDER BY l.titolo, l.catalog_author_sort, l.anno_pubblicazione, l.numero_serie, l.id $window")->fetch_all(MYSQLI_ASSOC);
        if ($queue === 'duplicates') {
            foreach ($rows as $i => $row) {
                $rows[$i]['impact'] = [
                    __('Copie') => (int) $row['copies'],
                    __('Prestiti') => (int) $row['loans'],
                    __('Prenotazioni') => (int) $row['reservations'],
                    __('Allegati digitali') => count(\App\Support\DigitalAttachments::fromBook($row)),
                    __('ID autori') => $row['authors'] ?: '—',
                ];
                unset($rows[$i]['file_url'], $rows[$i]['audio_url'], $rows[$i]['digital_attachments']);
            }
        }
        return $rows;
    }

    public function diagnostics(): array
    {
        $root = dirname(__DIR__, 2);
        $repo = new SettingsRepository($this->db);
        $backups = (new BackupManager($this->db, $root))->listBackups();
        $last = (int) $repo->get('maintenance', 'last_run', '0');
        $space = function_exists('disk_free_space') ? @disk_free_space($root) : false;
        $version = (string) (json_decode((string) file_get_contents($root . '/version.json'), true)['version'] ?? '');
        $incompatible = [];
        foreach ($this->db->query("SELECT name, requires_php, requires_app FROM plugins WHERE is_active = 1") as $plugin) {
            if (($plugin['requires_php'] && version_compare(PHP_VERSION, $plugin['requires_php'], '<'))
                || ($plugin['requires_app'] && version_compare($version, $plugin['requires_app'], '<'))) {
                $incompatible[] = $plugin['name'];
            }
        }
        $mail = $repo->get('email', 'driver_mode', $repo->get('email', 'type', ''));
        $stamp = static fn (int $time): string => $time > 0 ? date('Y-m-d H:i', $time) : __('Nessun dato');
        $log = $root . '/storage/logs/bulk-enrich.log';
        return [
            [__('Manutenzione'), $stamp($last), '/admin/settings?tab=advanced'],
            [__('Backup'), $stamp((int) ($backups[0]['created_at'] ?? 0)), '/admin/updates'],
            [__('Spazio disponibile'), $space === false ? __('Nessun dato') : number_format($space / 1073741824, 2) . ' GiB', '/admin/updates'],
            [__('Ultima attività del cron di arricchimento'), $stamp(is_file($log) ? (int) filemtime($log) : 0), '/admin/books/bulk-enrich'],
            [__('Email'), $mail === 'smtp' ? 'SMTP' : __('Verifica configurazione'), '/admin/settings?tab=email'],
            [__('Versione'), "Pinakes $version · PHP " . PHP_VERSION, '/admin/updates'],
            [__('Plugin incompatibili'), $incompatible ? implode(', ', $incompatible) : '0', '/admin/plugins'],
        ];
    }
}
