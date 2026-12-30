<?php
declare(strict_types=1);

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;
use App\Support\Csv;
use League\Csv\Statement;

class CsvImportController
{
    use \App\Support\ImportBookIdentity;

    /**
     * Number of CSV rows to process per chunk
     * Lower values = more frequent progress updates but more HTTP overhead
     * Higher values = faster overall import but less granular progress
     * Recommended: 10-50 rows per chunk
     */
    private const CHUNK_SIZE = 10;

    /**
     * #380: per-family "Libri già presenti" checkboxes. Each family checked =
     * update exactly as before; unchecked = that family is fully preserved on
     * existing books (a true no-op). Created books always import everything.
     *
     * Six entity families plus one family per bibliographic field:
     * isbn → isbn10+isbn13; ean → ean; formato → formato+tipo_media;
     * collana → collana+numero_serie (+ series membership sync);
     * anno → anno_pubblicazione; pagine → numero_pagine;
     * dewey → classificazione_dewey.
     *
     * The media type can also be selected apart from the format: a caller
     * that passes the optional `tipo_media` family to importParsedRow()
     * decides it on its own (the MARC import, whose records carry a media
     * type but never a format or a price). The CSV upload never sends it,
     * so a CSV row keeps writing both columns through `formato`.
     *
     * @var list<string>
     */
    private const UPDATE_FIELD_FAMILIES = [
        'authors',
        'contributors',
        'publisher',
        'genre',
        'keywords',
        'description',
        'isbn',
        'ean',
        'titolo',
        'sottotitolo',
        'anno',
        'lingua',
        'edizione',
        'pagine',
        'formato',
        'prezzo',
        'collana',
        'dewey',
    ];

    /** @var bool|null Cached result of tipo_media column existence check */
    private ?bool $cachedHasTipoMedia = null;

    /** @var bool|null Cached result of descrizione_plain column existence check */
    private ?bool $cachedHasDescPlain = null;

    /**
     * Check if descrizione_plain column exists (cached per controller instance).
     * The column ships from migrate_0.4.9.9; guarding it keeps the import from
     * fataling on a pre-migration schema (mirrors LibraryThingImportController).
     */
    private function hasDescrizionePlainColumn(\mysqli $db): bool
    {
        if ($this->cachedHasDescPlain === null) {
            try {
                $checkCol = $db->query("SHOW COLUMNS FROM libri LIKE 'descrizione_plain'");
                $this->cachedHasDescPlain = $checkCol !== false && $checkCol->num_rows > 0;
                if ($checkCol instanceof \mysqli_result) {
                    $checkCol->free();
                }
            } catch (\Throwable $e) {
                $this->cachedHasDescPlain = false;
            }
        }
        return $this->cachedHasDescPlain;
    }

    /**
     * Check if tipo_media column exists (cached per controller instance).
     */
    private function hasTipoMediaColumn(\mysqli $db): bool
    {
        if ($this->cachedHasTipoMedia === null) {
            try {
                $checkCol = $db->query("SHOW COLUMNS FROM libri LIKE 'tipo_media'");
                $this->cachedHasTipoMedia = $checkCol !== false && $checkCol->num_rows > 0;
                if ($checkCol instanceof \mysqli_result) {
                    $checkCol->free();
                }
            } catch (\Throwable $e) {
                $this->cachedHasTipoMedia = false;
            }
        }
        return $this->cachedHasTipoMedia;
    }

    /**
     * Route CSV import diagnostics through SecureLogger so PII redaction +
     * retention apply (CR R7). Pre-fix this wrote raw user data into a flat
     * import.log with no rotation — bypassing the project's central pipeline.
     */
    private function log(string $message): void
    {
        // Sanitize message to prevent log injection (strip newlines/control chars)
        $message = str_replace(["\r", "\n", "\t"], ' ', $message);
        \App\Support\SecureLogger::info('[CSV] ' . $message);
    }

    /**
     * Delete a saved import temp file, but only when it really resolves inside
     * the import uploads directory. Paths here are server-generated
     * (random staging id); this realpath-containment guard makes path
     * traversal impossible and confines the unlink to the import scratch area.
     */
    private function safeUnlinkImportTmp(string $path): void
    {
        $allowed = realpath(__DIR__ . '/../../writable/uploads');
        $real = realpath($path);
        if ($allowed !== false && $real !== false && str_starts_with($real, $allowed . DIRECTORY_SEPARATOR)) {
            // $real is realpath-confined to the import uploads dir; path is server-generated.
            @unlink($real); // nosemgrep
        }
    }

    /**
     * Whether the Emeroteca (periodicals) plugin is active, so the CSV
     * import page can link to its article importer only when that route
     * actually exists — otherwise it points to Plugins instead (#article
     * link 404 fix). Queries the plugins table directly, mirroring
     * frontend/layout.php's $publicPluginIsActive() fallback (no DI
     * container available here).
     */
    private function isEmerotecaPluginActive(\mysqli $db): bool
    {
        try {
            $stmt = $db->prepare('SELECT is_active FROM plugins WHERE name = ? LIMIT 1');
            if ($stmt === false) {
                return false;
            }
            $pluginName = 'emeroteca';
            $stmt->bind_param('s', $pluginName);
            $active = false;
            if ($stmt->execute()) {
                $result = $stmt->get_result();
                $active = $result instanceof \mysqli_result && (int) ($result->fetch_assoc()['is_active'] ?? 0) === 1;
            }
            $stmt->close();
            return $active;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Mostra la pagina di import CSV
     */
    public function showImportPage(Request $request, Response $response, \mysqli $db): Response
    {
        ob_start();
        $title = "Import Libri da CSV";
        $emerotecaAvailable = $this->isEmerotecaPluginActive($db);
        // Suppliers module off: no supplier select (and assignSupplier() writes nothing).
        $fornitori = \App\Support\Features::enabled('suppliers') ? (new \App\Models\SupplierRepository($db))->options() : [];
        include __DIR__ . '/../Views/admin/csv_import.php';
        $content = ob_get_clean();

        $response->getBody()->write($content);
        return $response->withHeader('Content-Type', 'text/html');
    }

    /**
     * Genera e scarica un CSV di esempio
     */
    public function downloadExample(Request $request, Response $response): Response
    {
        $csvData = $this->generateExampleCsv();

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csvData);
        rewind($stream);

        $response = $response
            ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="esempio_import_libri.csv"')
            ->withHeader('Cache-Control', 'no-cache, no-store, must-revalidate')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('Expires', '0');

        return $response->withBody(new Stream($stream));
    }

    /**
     * Processa l'upload del CSV
     */
    public function processImport(Request $request, Response $response, \mysqli $db): Response
    {
        // JSON endpoint: keep PHP warnings/notices out of the response body
        // (they would corrupt the JSON → client "Risposta non valida").
        // Warnings still go to the PHP error log for diagnosis.
        @ini_set('display_errors', '0');

        $data = (array) $request->getParsedBody();

        // CSRF validated by CsrfMiddleware

        $uploadedFiles = $request->getUploadedFiles();

        if (!isset($uploadedFiles['csv_file'])) {
            $_SESSION['error'] = __('Nessun file caricato');
            return $response->withHeader('Location', url('/admin/books/import'))->withStatus(302);
        }

        $uploadedFile = $uploadedFiles['csv_file'];

        if ($uploadedFile->getError() !== UPLOAD_ERR_OK) {
            $_SESSION['error'] = __('Errore nel caricamento del file');
            return $response->withHeader('Location', url('/admin/books/import'))->withStatus(302);
        }

        // Validazione estensione file
        $filename = $uploadedFile->getClientFilename();
        if (!str_ends_with(strtolower($filename), '.csv')) {
            $_SESSION['error'] = __('Il file deve avere estensione .csv');
            return $response->withHeader('Location', url('/admin/books/import'))->withStatus(302);
        }

        // Validazione MIME type (check multipli)
        $allowedMimes = ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'];
        $mimeType = $uploadedFile->getClientMediaType();
        if (!in_array($mimeType, $allowedMimes, true)) {
            $_SESSION['error'] = __('Tipo MIME non valido. Solo file CSV sono accettati.');
            return $response->withHeader('Location', url('/admin/books/import'))->withStatus(302);
        }

        $tmpFile = $uploadedFile->getStream()->getMetadata('uri');
        if (!$tmpFile || !is_file($tmpFile)) {
            $_SESSION['error'] = __('Impossibile leggere il file caricato');
            return $response->withHeader('Location', url('/admin/books/import'))->withStatus(302);
        }

        // Validazione contenuto CSV: verifica che contenga separatori validi
        $handle = fopen($tmpFile, 'r');
        if ($handle === false) {
            $_SESSION['error'] = __('Impossibile leggere il file caricato');
            return $response->withHeader('Location', url('/admin/books/import'))->withStatus(302);
        }

        // Leggi prime 3 righe per validare formato
        $firstLines = [];
        for ($i = 0; $i < 3 && !feof($handle); $i++) {
            $firstLines[] = fgets($handle);
        }
        fclose($handle);

        // Verifica che almeno una riga contenga il separatore CSV (;, , o tab)
        $delimiter = $this->detectDelimiterFromSample($firstLines);
        if ($delimiter === null) {
            $_SESSION['error'] = __('File CSV non valido: usa ";", "," o TAB come separatore.');
            return $response->withHeader('Location', url('/admin/books/import'))->withStatus(302);
        }
        // Save CSV file for chunked processing (like LibraryThing)
        $uploadDir = __DIR__ . '/../../writable/uploads';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        // Random staging id, not the session id: the path is kept in the
        // session, so nothing needs to find the file by its owner, and a
        // session identifier never lands on disk.
        $savedFilePath = $uploadDir . '/csv_import_' . bin2hex(random_bytes(16)) . '.csv';
        if (!@copy($tmpFile, $savedFilePath)) {
            $_SESSION['error'] = __('Impossibile salvare il file CSV caricato');
            return $response->withHeader('Location', url('/admin/books/import'))->withStatus(302);
        }

        // Count total rows for chunked processing (header excluded).
        // league/csv skips the input BOM automatically and does not count a
        // trailing empty line, so count(reader) - 1 matches the previous
        // fgetcsv-based count exactly.
        try {
            $countReader = Csv::readerFromPath($savedFilePath, $delimiter);
            $totalRows = max(0, count($countReader) - 1);
        } catch (\Throwable $e) {
            $this->safeUnlinkImportTmp($savedFilePath);
            $_SESSION['error'] = __('Impossibile aprire il file CSV salvato');
            return $response->withHeader('Location', url('/admin/books/import'))->withStatus(302);
        }

        // #380: which field families an import may update on books that already
        // exist (matched by ID/ISBN/EAN). The checkboxes are always rendered
        // and all checked by default, so a key absent from the POST means the
        // user deliberately unchecked it (browsers omit unchecked checkboxes).
        $updateFields = [];
        foreach (self::UPDATE_FIELD_FAMILIES as $family) {
            $updateFields[$family] = isset($data['update_' . $family]);
        }

        // Store import metadata in session
        $_SESSION['csv_import_data'] = [
            'file_path' => $savedFilePath,
            'original_filename' => $filename,
            'delimiter' => $delimiter,
            'total_rows' => $totalRows,
            'enable_scraping' => !empty($data['enable_scraping']),
            'update_fields' => $updateFields,
            // The supplier chosen for the batch, validated once; written on
            // the books this import creates (CataloguingExtras::assignSupplier).
            'fornitore_id' => \App\Support\CataloguingExtras::existingSupplierId($db, $data['fornitore_id'] ?? null),
            'imported' => 0,
            'updated' => 0,
            'scraped' => 0,
            'authors_created' => 0,
            'publishers_created' => 0,
            'errors' => []
        ];

        // Return JSON response for chunked processing
        $response->getBody()->write(json_encode([
            'success' => true,
            'total_rows' => $totalRows,
            // With scraping every row does an external lookup; shrink the chunk
            // to 1 so a single /chunk request can't exceed the timeout.
            'chunk_size' => !empty($data['enable_scraping']) ? 1 : self::CHUNK_SIZE,
            'enable_scraping' => !empty($data['enable_scraping'])
        ]));

        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Process a chunk of CSV rows (10 at a time, like LibraryThing)
     */
    public function processChunk(Request $request, Response $response, \mysqli $db): Response
    {
        @set_time_limit(600);
        @ini_set('max_execution_time', '600');
        // JSON endpoint: keep PHP warnings out of the response body so they
        // can't corrupt the JSON (client "Risposta non valida"). They still
        // reach the PHP error log.
        @ini_set('display_errors', '0');

        $data = json_decode((string) $request->getBody(), true);

        if (!is_array($data) || !isset($_SESSION['csv_import_data'])) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Sessione import scaduta o dati non validi')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $importData = $_SESSION['csv_import_data'];
        $chunkStart = (int) ($data['start'] ?? 0);
        $chunkSize = (int) ($data['size'] ?? self::CHUNK_SIZE);

        // Validate and cap chunk parameters to prevent DoS
        $chunkStart = max(0, $chunkStart); // Must be >= 0
        $chunkSize = max(1, min($chunkSize, self::CHUNK_SIZE)); // Capped at CHUNK_SIZE

        $enableScraping = (bool) ($importData['enable_scraping'] ?? false);

        // #380: field families the user allowed this import to update on books
        // that already exist. A family absent from the session (pre-#380 upload
        // or tampered payload) defaults to true — the historical behavior.
        $sessionFields = is_array($importData['update_fields'] ?? null) ? $importData['update_fields'] : [];
        $updateFields = [];
        foreach (self::UPDATE_FIELD_FAMILIES as $family) {
            $updateFields[$family] = (bool) ($sessionFields[$family] ?? true);
        }

        // Scraping is slow (one external lookup per row): force a single row per
        // chunk so the request stays well under the fetch/server timeout.
        if ($enableScraping) {
            $chunkSize = 1;
        }

        try {
            $reader = Csv::readerFromPath($importData['file_path'], $importData['delimiter']);
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('Impossibile aprire il file CSV')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }

        // Read headers (first record; league skips the input BOM automatically)
        $headers = $reader->nth(0);
        if (!$headers) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'error' => __('File CSV vuoto o formato non valido')
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // Map headers
        $mappedHeaders = $this->mapColumnHeaders($headers);

        // Process chunk: window the data rows (offset 1 skips the header) using
        // an offset/limit Statement so only the chunk is materialized.
        $processed = 0;
        $lineNumber = $chunkStart + 2; // +2 for header and 1-indexed

        $chunkRecords = (new Statement())->offset(1 + $chunkStart)->limit($chunkSize)->process($reader);
        foreach ($chunkRecords as $rawData) {
            $parsedData = []; // Initialize to avoid undefined variable in catch block
            try {
                // Validate column count
                if (count($rawData) !== count($headers)) {
                    $this->log("[processChunk] Column count mismatch at row $lineNumber: expected " . count($headers) . ", got " . count($rawData));
                    $this->log("[processChunk] Headers: " . json_encode($headers));
                    $this->log("[processChunk] Row data: " . json_encode($rawData));
                    throw new \RuntimeException(sprintf(
                        __('Numero colonne non valido') . ' (attese: %d, trovate: %d)',
                        count($headers),
                        count($rawData)
                    ));
                }

                $parsedData = $this->parseCsvRow($this->mapRow($headers, $mappedHeaders, $rawData));

                $upsertResult = $this->importParsedRow($db, $parsedData, $updateFields, $importData);
                $bookId = $upsertResult['id'];
                $action = $upsertResult['action'];

                // The batch supplier was written in the row's transaction
                // (importParsedRow); a write error failed the whole row. A
                // supplier deleted during the import leaves the book
                // imported but without it: reported, not a failed row.
                if ($upsertResult['supplier_missing']) {
                    $importData['errors'][] = [
                        'line' => $lineNumber,
                        'title' => (string) ($parsedData['titolo'] ?? ''),
                        'message' => __('Fornitore non assegnato: è stato eliminato durante l\'importazione.'),
                        'type' => 'supplier',
                    ];
                }

                // Scraping (if enabled and ISBN exists)
                if ($enableScraping && !empty($parsedData['isbn13']) && !$upsertResult['shared_isbn']) {
                    try {
                        $scrapedData = $this->scrapeBookData($parsedData['isbn13']);

                        if (!empty($scrapedData)) {
                            // #380: the enrichment respects the same per-family
                            // selection as the CSV values themselves. Keep its
                            // related writes (book fields, authors, publisher
                            // junction) atomic: a retry after an interruption
                            // must never start from a half-enriched book.
                            $db->begin_transaction();
                            try {
                                $this->enrichBookWithScrapedData($db, $bookId, $parsedData, $scrapedData, $updateFields, $action);
                                $db->commit();
                            } catch (\Throwable $enrichmentError) {
                                $db->rollback();
                                throw $enrichmentError;
                            }
                            $importData['scraped']++;
                        }

                        sleep(1); // Rate limiting
                    } catch (\Throwable $scrapeError) {
                        // Log scraping error but continue with import
                        $title = $parsedData['titolo'];
                        $importData['errors'][] = [
                            'line' => $lineNumber,
                            'title' => $title,
                            'message' => 'Scraping fallito - ' . $scrapeError->getMessage(),
                            'type' => 'scraping',
                        ];

                        // Route through SecureLogger so PII (titles, errors)
                        // honour redaction + retention (CR R7).
                        $safeTitle = str_replace(["\r", "\n", "\t"], ' ', $title);
                        $safeMsg = str_replace(["\r", "\n", "\t"], ' ', $scrapeError->getMessage());
                        \App\Support\SecureLogger::warning('[CSV] scraping error', [
                            'line' => $lineNumber,
                            'title' => $safeTitle,
                            'message' => $safeMsg,
                        ]);
                    }
                }

                // Rebuild the denormalized FULLTEXT search_index. Runs post-commit
                // (autocommit) so it captures both the base import and any ISBN
                // scraping enrichment (content + authors) applied just above.
                \App\Support\SearchIndexBuilder::rebuild($db, (int) $bookId);

            } catch (\Throwable $e) {
                $db->rollback();
                $title = $parsedData['titolo'] ?? ($rawData[0] ?? '');
                $importData['errors'][] = [
                    'line' => $lineNumber,
                    'title' => $title,
                    'message' => $e->getMessage(),
                    'type' => 'validation',
                ];

                // Log to import.log (same format as LT)
                $this->log("[processChunk] ERROR Riga $lineNumber ($title): " . $e->getMessage());
                $this->log("[processChunk] ERROR Class: " . get_class($e));
                $this->log("[processChunk] ERROR Trace: " . $e->getTraceAsString());

                // Route via SecureLogger (CR R7).
                $safeTitle = str_replace(["\r", "\n", "\t"], ' ', $title);
                $safeMsg = str_replace(["\r", "\n", "\t"], ' ', $e->getMessage());
                \App\Support\SecureLogger::error('[CSV] processChunk error', [
                    'line' => $lineNumber,
                    'title' => $safeTitle,
                    'message' => $safeMsg,
                ]);
            }

            $processed++;
            $lineNumber++;
        }

        // Update session data
        $_SESSION['csv_import_data'] = $importData;

        // Check if complete
        $isComplete = ($chunkStart + $processed) >= $importData['total_rows'];

        if ($isComplete) {
            // Persist import history to database
            $persisted = false;
            try {
                $userId = isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;
                $fileName = $importData['original_filename'] ?? basename($importData['file_path'] ?? 'unknown.csv');

                $importLogger = new \App\Support\ImportLogger($db, 'csv', $fileName, $userId);

                // Calculate failed count: only non-scraping errors (using type field)
                $failedCount = 0;
                foreach ($importData['errors'] as $err) {
                    $type = is_array($err) ? ($err['type'] ?? 'validation') : 'validation';
                    // Scraping and supplier notes concern books that were imported.
                    if (!in_array($type, ['scraping', 'supplier'], true)) {
                        $failedCount++;
                    }
                }

                // Transfer stats from session to logger (efficient batch update)
                $importLogger->setStats([
                    'imported' => $importData['imported'],
                    'updated' => $importData['updated'],
                    'failed' => $failedCount,
                    'authors_created' => $importData['authors_created'],
                    'publishers_created' => $importData['publishers_created'],
                    'scraped' => $importData['scraped'],
                ]);

                // Transfer errors — consume structured arrays directly
                foreach ($importData['errors'] as $err) {
                    if (is_array($err)) {
                        $importLogger->addError(
                            $err['line'] ?? 0,
                            $err['title'] ?? 'Unknown',
                            $err['message'] ?? '',
                            $err['type'] ?? 'validation',
                            false
                        );
                    } else {
                        // Legacy string format fallback
                        $importLogger->addError(0, 'Unknown', (string)$err, 'validation', false);
                    }
                }

                // Complete and persist
                $persisted = $importLogger->complete($importData['total_rows']);
                if (!$persisted) {
                    error_log("[CsvImportController] Failed to persist import history to database");
                    // Mark as failed so the record doesn't stay stuck in 'processing'
                    $importLogger->fail('Failed to persist import history', $importData['total_rows']);
                }
            } catch (\Throwable $e) {
                // Log error but don't fail the import (already completed)
                // Catches \Error/TypeError too (strict_types=1 can throw TypeError)
                error_log("[CsvImportController] Failed to persist import history (" . get_class($e) . "): " . $e->getMessage());
                // Mark as failed so the record doesn't stay stuck in 'processing'
                if (isset($importLogger)) {
                    try {
                        $importLogger->fail($e->getMessage(), $importData['total_rows']);
                    } catch (\Throwable $inner) {
                        error_log("[CsvImportController] Also failed to mark import as failed: " . $inner->getMessage());
                    }
                }
            }

            // Cleanup file only after successful persistence
            if ($persisted) {
                $this->safeUnlinkImportTmp((string) $importData['file_path']);
            } else {
                error_log("[CsvImportController] Orphaned import file (persistence failed): " . ($importData['file_path'] ?? 'unknown'));
            }

            // Save summary + errors to session for display after redirect (same as LT import)
            $message = sprintf(__('%d libri importati, %d aggiornati'), $importData['imported'], $importData['updated']);
            if ($importData['authors_created'] > 0) {
                $message .= sprintf(__(', %d autori creati'), $importData['authors_created']);
            }
            if ($importData['publishers_created'] > 0) {
                $message .= sprintf(__(', %d editori creati'), $importData['publishers_created']);
            }
            if ($importData['scraped'] > 0) {
                $message .= sprintf(__(', %d libri arricchiti con scraping'), $importData['scraped']);
            }
            if (!empty($importData['errors'])) {
                $message .= sprintf(__(', %d errori'), count($importData['errors']));
            }
            $_SESSION['success'] = $message;

            if (!empty($importData['errors'])) {
                // Plain text: the page escapes it when it prints it. Escaping
                // here as well showed  O&#039;Brien &amp; Sons  to the operator.
                $_SESSION['import_errors'] = array_map(function ($err) {
                    if (is_array($err)) {
                        return sprintf(
                            'Riga %d (%s): %s',
                            $err['line'] ?? 0,
                            (string) ($err['title'] ?? 'CSV'),
                            (string) ($err['message'] ?? '')
                        );
                    }
                    return (string) $err;
                }, $importData['errors']);
            }

            unset($_SESSION['csv_import_data']);
        }

        // Build error_details for frontend display (limit to 50 to keep payload small)
        $maxErrorDetails = 50;
        $errorsForUi = array_slice($importData['errors'], 0, $maxErrorDetails);
        // Plain text too: the page script runs every entry through escapeHtml().
        $errorDetails = array_map(function ($err) {
            if (is_array($err)) {
                return sprintf(
                    'Riga %d (%s): %s',
                    $err['line'] ?? 0,
                    (string) ($err['title'] ?? 'CSV'),
                    (string) ($err['message'] ?? '')
                );
            }
            return (string) $err;
        }, $errorsForUi);

        $response->getBody()->write(json_encode([
            'success' => true,
            'processed' => $processed,
            'imported' => $importData['imported'],
            'updated' => $importData['updated'],
            'scraped' => $importData['scraped'],
            'authors_created' => $importData['authors_created'],
            'publishers_created' => $importData['publishers_created'],
            'errors' => count($importData['errors']),
            'error_details' => $errorDetails,
            'complete' => $isComplete
        ]));

        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Provenance of the books this importer writes: 'csv' for the CSV import,
     * 'marc' for the MARC bulk import and copy cataloguing, which reuse the
     * row pipeline below. Recorded in the activity log and on the
     * contributor links the importer owns.
     */
    private string $importSource = 'csv';

    public function setImportSource(string $source): void
    {
        $this->importSource = $source;
    }

    /**
     * The row pipeline of the CSV import, shared with the MARC bulk import and
     * copy cataloguing: one book written in one transaction — publishers,
     * genre, the book itself (insert, or update of the families selected in
     * $updateFields), co-publishers, principal authors and contributor links
     * — then the book.save.after hook. The counters in $importData (imported,
     * updated, authors_created, publishers_created, genres_created) are
     * advanced. On failure the transaction is rolled back and the exception
     * rethrown, so the caller records the row as failed and goes on.
     *
     * @param array<string, mixed> $parsedData a row as parseCsvRow() returns it
     * @param array<string, bool> $updateFields one entry per UPDATE_FIELD_FAMILIES family,
     *        plus the optional `tipo_media` family (defaults to the `formato` one)
     * @param array<string, mixed> $importData
     * @param int|null $existingBookId the book to update when $resolveExisting is false: whoever
     *        chose it holds the locks of the row (SetVolumeRow::lock())
     * @param bool $resolveExisting true: match by ID/ISBN-13/EAN/title+author as the CSV import does
     * @param (callable(array{id:int, action:string}, array<string, mixed>): void)|null $beforeCommit durable checkpoint, inside the row transaction
     * @param array<string, mixed>|null $chosenFor the row $existingBookId was chosen for, when it was of no
     *        multi-volume set: $parsedData can have codes of the book itself, which say nothing about the row
     * @throws \App\Support\SetRecordedMeanwhile when it was, and the row now belongs to one
     * @return array{id: int, action: string, supplier_missing: bool, shared_isbn: bool} supplier_missing:
     *         the batch supplier ($importData['fornitore_id']) was deleted before
     *         this created book could be linked to it; shared_isbn: the ISBN of the
     *         row is that of a set, what a source says about it is not this volume
     */
    public function importParsedRow(
        \mysqli $db,
        array $parsedData,
        array $updateFields,
        array &$importData,
        ?int $existingBookId = null,
        bool $resolveExisting = true,
        ?callable $beforeCommit = null,
        ?array $chosenFor = null
    ): array {
        foreach (self::UPDATE_FIELD_FAMILIES as $family) {
            $updateFields[$family] = (bool) ($updateFields[$family] ?? true);
        }
        foreach (['imported', 'updated', 'authors_created', 'publishers_created'] as $counter) {
            $importData[$counter] = (int) ($importData[$counter] ?? 0);
        }
        $supplierMissing = false;
        $sharedIsbn = false;
        $updateFields['isbn_set'] = (bool) ($updateFields['isbn_set'] ?? $updateFields['isbn']);
        $written = $resolveExisting ? ($importData['written_volumes'] ?? []) : [];
        [$setCode, $setLocks] = $this->beginRow($db, $parsedData, $written, !$resolveExisting);
        try {
            if ($chosenFor !== null && \App\Support\SetVolumeRow::code($db, $chosenFor) !== null) {
                throw new \App\Support\SetRecordedMeanwhile('The book was chosen before its multi-volume set was recorded.');
            }
            // Resolve the target before creating any related entity. On an
            // existing book an unchecked publisher/genre family must be a
            // true no-op: creating an unlinked editor/genre from the CSV is
            // still a catalogue mutation and leaves orphan rows behind.
            if ($resolveExisting) {
                $existingBookId = $setCode !== null
                    ? $this->findVolume($db, $parsedData, $setCode, false, $written)
                    : $this->findExistingBook($db, $parsedData);
                // Found without the id of the book, by a row that has no identifier:
                // that is no reason to erase the ones the book has.
                if ($existingBookId !== null && !self::hasIdentifier($parsedData)
                    && (int) ($parsedData['id'] ?? 0) !== $existingBookId) {
                    $updateFields['isbn'] = $updateFields['ean'] = false;
                    $updateFields['isbn_set'] = $updateFields['isbn_set'] && !empty($parsedData['isbn_set']);
                }
            }
            if ($setCode !== null) {
                [$parsedData, $moved] = \App\Support\SetVolumeRow::withSharedCode($db, $parsedData, $setCode, $existingBookId);
                // The source is asked by ISBN-13: an EAN that turned out to be the
                // code of the set says nothing against the volume's own ISBN.
                $sharedIsbn = in_array('isbn13', $moved, true);
                // The row had the code of the set where the volume has its own one:
                // that one stays.
                if (empty($parsedData['isbn13']) && empty($parsedData['isbn10']) && array_intersect($moved, ['isbn13', 'isbn10']) !== []) {
                    $updateFields['isbn'] = false;
                }
                if (in_array('ean', $moved, true)) {
                    $updateFields['ean'] = false;
                }
            }
            $isExistingBook = $existingBookId !== null;

            // A title is mandatory for new books and when the title family
            // is selected. For a row matched by ID/ISBN/EAN with Titolo
            // unchecked, however, a blank cell must be a true no-op: the
            // existing NOT NULL title is restored by updateBook().
            if (empty($parsedData['titolo']) && (!$isExistingBook || $updateFields['titolo'])) {
                throw new \Exception(__('Titolo mancante'));
            }

            // Resolve publisher(s). The exporter joins ALL publishers
            // (primary + co-publishers from libri_editori, #143) into the
            // single `editore` cell with ';'. Treating the whole cell as ONE
            // publisher name created a bogus "A;B" editore on round-trip
            // (#12): split it, first = primary, the rest = co-publishers.
            $editorId = null;
            $coPublisherIds = [];
            $publisherCellHasMultiple = false;
            if ((!$isExistingBook || $updateFields['publisher']) && !empty($parsedData['editore'])) {
                $publisherNames = array_values(array_filter(
                    array_map('trim', explode(';', (string) $parsedData['editore'])),
                    static fn (string $n): bool => $n !== ''
                ));
                $publisherCellHasMultiple = count($publisherNames) > 1;
                foreach ($publisherNames as $pIndex => $pName) {
                    $publisherResult = $this->getOrCreatePublisher($db, $pName);
                    if ($publisherResult['created']) {
                        $importData['publishers_created']++;
                    }
                    if ($pIndex === 0) {
                        $editorId = $publisherResult['id'];
                    } elseif ((int) $publisherResult['id'] !== (int) $editorId) {
                        $coPublisherIds[] = (int) $publisherResult['id'];
                    }
                }
            }

            // Resolve genre, creating it when the CSV names a genre absent
            // from the catalogue (#16). Previously getGenreId() only looked up
            // existing rows and returned NULL for anything new — so a genre
            // present in the export vanished on re-import — unlike the
            // authors/publishers auto-create paths.
            $genreId = (!$isExistingBook || $updateFields['genre'])
                ? $this->getOrCreateGenre($db, $parsedData['genere'] ?? '', $importData, $existingBookId)
                : null;

            // Upsert book
            $upsertResult = $this->upsertBook(
                $db,
                $parsedData,
                $editorId,
                $genreId,
                $updateFields,
                $existingBookId
            );
            $bookId = $upsertResult['id'];
            $action = $upsertResult['action'];
            if ($resolveExisting && $action === 'created' && trim((string) ($parsedData['collana'] ?? '')) !== '' && self::hasIdentifier($parsedData)) {
                $importData['written_volumes'][(int) $bookId] = true;
            }

            // #380: on an existing book each unchecked family is fully
            // preserved. Created books always import everything.
            $applyFamily = static function (string $family) use ($action, $updateFields): bool {
                return $action === 'created' || $updateFields[$family];
            };

            // Import the co-publishers (#12/#143) ONLY when the cell actually
            // carried more than one publisher, so a single-publisher CSV never
            // wipes co-publishers a librarian curated in the admin form.
            if ($publisherCellHasMultiple && $applyFamily('publisher')) {
                $this->syncImportedCoPublishers($db, $bookId, $editorId, $coPublisherIds);
            }

            // Remove old PRINCIPAL author links if updating — scoped to
            // ruolo='principale' so a re-import re-writes the authors the CSV
            // owns without wiping co-author/illustrator/translator/curator/
            // colorist ENTITY links (#237): every explicit contributor
            // column is synchronized below with importer provenance. A
            // blanket delete-all silently lost every contributor entity on
            // each re-import.
            // Only rewrite the principal links when the row actually carries
            // an author. An EMPTY author cell must NOT wipe the existing
            // principal authors — a blanket delete-when-updated left the book
            // permanently authorless whenever a re-imported row omitted the
            // author (#22).
            // #380: with the Autori checkbox off, an existing book's
            // principal links are fully preserved (no delete, no rewrite).
            if ($action === 'updated' && $applyFamily('authors') && !empty($parsedData['autori'])) {
                $stmt = $db->prepare("DELETE FROM libri_autori WHERE libro_id = ? AND ruolo = 'principale'");
                $stmt->bind_param('i', $bookId);
                $stmt->execute();
                $stmt->close();
            }

            // Handle authors
            if (!empty($parsedData['autori']) && $applyFamily('authors')) {
                $separator = strpos($parsedData['autori'], ';') !== false ? ';' : '|';
                $authors = array_map('trim', explode($separator, $parsedData['autori']));
                $authorOrder = 1;

                foreach ($authors as $authorName) {
                    if (empty($authorName)) continue;

                    $authorResult = $this->getOrCreateAuthor($db, $authorName);
                    $authorId = $authorResult['id'];
                    if ($authorResult['created']) {
                        $importData['authors_created']++;
                    }

                    \App\Support\ContributorSync::persistImportedPrincipal(
                        $db,
                        $bookId,
                        $authorId,
                        $authorOrder
                    );
                    $authorOrder++;
                }
            }

            // Contributor roles are entities too (#237). Replace only
            // links owned by the CSV importer and only for columns that
            // were actually present. This distinction matters for old
            // exports: an absent column must preserve existing data, while
            // an explicit empty cell clears this importer's stale links.
            $contributorValues = [];
            foreach ([
                'co-autore' => 'co_autori',
                'traduttore' => 'traduttore',
                'illustratore' => 'illustratore',
                'curatore' => 'curatore',
                'colorista' => 'colorista',
            ] as $role => $field) {
                if (($parsedData[$field . '_provided'] ?? false) === true) {
                    $contributorValues[$role] = $parsedData[$field] ?? null;
                }
            }
            // #380: with the Contributori checkbox off, an existing book's
            // contributor links are fully preserved (no sync at all).
            if ($contributorValues !== [] && $applyFamily('contributors')) {
                $importData['authors_created'] += \App\Support\ContributorSync::syncImportedLegacyValues(
                    $db,
                    $bookId,
                    $contributorValues,
                    $this->importSource
                );
            }

            // The batch supplier (CSV import, 0.9.0) goes on the books the
            // import creates, inside the row's transaction: a created book is
            // never committed without it, so no retry has to complete it.
            // An existing book keeps its own supplier.
            $batchSupplierId = (int) ($importData['fornitore_id'] ?? 0);
            if ($batchSupplierId > 0 && $action === 'created') {
                $supplierMissing = !\App\Support\CataloguingExtras::assignSupplier($db, (int) $bookId, $batchSupplierId);
            }

            if ($beforeCommit !== null) {
                $counted = $importData;
                $counted[$action === 'created' ? 'imported' : 'updated']++;
                $beforeCommit(['id' => (int) $bookId, 'action' => (string) $action], $counted);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        } finally {
            \App\Support\SetVolumeRow::unlock($db, $setLocks);
        }
        \App\Support\ContentCache::deferBooksChanged();

        if ($action === 'created') {
            $importData['imported']++;
        } else {
            $importData['updated']++;
        }

        // Plugin hook: after book save. Fired OUTSIDE the per-row
        // transaction (it just committed) because listeners such as the
        // book-club external-proposal reconciler open their own
        // transaction — nesting begin_transaction() would implicitly
        // commit. Mirrors LibriController's create/edit dispatch so an
        // imported book that matches an outstanding club proposal is
        // reconciled at import time, not only on the next maintenance run.
        // Isolated in its own try/catch: the row is already committed and
        // counted, so a throwing listener must NOT reach the per-row catch
        // below (which would rollback — a no-op here — and additionally
        // record the committed row as a failed import, double-counting it).
        try {
            \App\Support\Hooks::do('book.save.after', [$bookId, $parsedData]);
        } catch (\Throwable $hookError) {
            \App\Support\SecureLogger::warning('[' . $this->importSource . ' import] book.save.after listener failed (row already committed)', ['book_id' => $bookId, 'error' => $hookError->getMessage()]);
        }

        return ['id' => (int) $bookId, 'action' => (string) $action, 'supplier_missing' => $supplierMissing, 'shared_isbn' => $sharedIsbn];
    }

    /**
     * One record of the file under the canonical field names.
     *
     * Several source headers can legitimately map to the same canonical field
     * (e.g. LibraryThing exports both 'ISBN' and 'ISBNs' → isbn13, and 'Tags' +
     * 'Subjects' → parole_chiave, and multiple call-number columns →
     * classificazione_dewey). A plain array_combine() lets the LAST duplicate
     * silently overwrite the first — often with a messier value ('[978…, 88…]')
     * or an empty cell — destroying data on import (#13). The FIRST non-empty
     * value per canonical is kept instead.
     *
     * @param array<int, string> $headers       as they are in the file
     * @param array<int, string> $mappedHeaders from mapColumnHeaders()
     * @param array<int, string> $rawData
     * @return array<string, string>
     */
    private function mapRow(array $headers, array $mappedHeaders, array $rawData): array
    {
        $names = array_map(static fn (string $h): string => strtolower(trim($h)), $headers);
        // In the LibraryThing layout, that our exports write too, "Series" is the
        // name with the number. The columns are the ones its own import requires.
        $isLibraryThing = array_diff(['book id', 'title', 'isbns', 'primary author'], $names) === [];
        $seriesNumber = null;
        $row = [];
        foreach ($mappedHeaders as $index => $canonical) {
            $value = $rawData[$index] ?? '';
            if (array_key_exists($canonical, $row) && trim((string) $row[$canonical]) !== '') {
                continue; // already have a non-empty value for this field
            }
            if ($isLibraryThing && $names[$index] === 'series') {
                ['name' => $value, 'number' => $seriesNumber] = \App\Support\LibraryThingSeries::parse($value);
            }
            $row[$canonical] = $value;
        }
        // A column of its own for the number comes first, wherever it is.
        if ($seriesNumber !== null && trim($row['numero_serie'] ?? '') === '') {
            $row['numero_serie'] = $seriesNumber;
        }
        return $row;
    }

    /**
     * Normalise a canonical import row (the keys mapColumnHeaders() produces)
     * into the book data importParsedRow() writes: ISBN/EAN validation, the
     * language, the author list, the contributor columns.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function normalizeImportRow(array $row): array
    {
        return $this->parseCsvRow($row);
    }

    /**
     * Genera CSV di esempio con intestazioni e dati di esempio
     *
     * Nota: Per autori multipli, usa il separatore | (pipe)
     * Esempio: "Umberto Eco|Federico Fellini" per due autori
     */
    private function generateExampleCsv(): string
    {
        $headers = [
            'id',
            'isbn10',
            'isbn13',
            'ean',
            'titolo',
            'sottotitolo',
            'autori',
            'co_autori',
            'editore',
            'anno_pubblicazione',
            'lingua',
            'edizione',
            'numero_pagine',
            'genere',
            'descrizione',
            'formato',
            'prezzo',
            'copie_totali',
            'collana',
            'numero_serie',
            'traduttore',
            'illustratore',
            'curatore',
            'colorista',
            'parole_chiave',
            'classificazione_dewey'
        ];

        $examples = [
            [
                '',  // id vuoto per nuovo libro
                '8804562625',
                '9788804562627',
                '9788804562627',
                'Il nome della rosa',
                'Un romanzo storico',
                'Umberto Eco',
                '',
                'Mondadori',
                '1980',
                'Italiano',
                'Prima edizione',
                '503',
                'Narrativa',
                'Un romanzo ambientato in un monastero medievale dove avvengono misteriosi omicidi',
                'cartaceo',
                '12.50',
                '2',
                'Oscar Bestsellers',
                '1',
                '',
                '',
                '',
                '',
                'medioevo, giallo, monastero',
                '853'  // Dewey: Narrativa italiana
            ],
            [
                '',  // id vuoto per nuovo libro
                '',
                '9788806234515',
                '',
                '1984',
                '',
                'George Orwell',
                '',
                'Einaudi',
                '1949',
                'Italiano',
                '',
                '328',
                'Narrativa',
                'Un classico della letteratura distopica',
                'cartaceo',
                '11.00',
                '1',
                '',
                '',
                'Gabriele Baldini',
                '',
                '',
                '',
                'distopia, controllo, totalitarismo',
                ''  // Dewey vuoto - verrà popolato dallo scraping se abilitato
            ],
            [
                '',  // id vuoto per nuovo libro
                '',
                '',
                '',
                'La Divina Commedia',
                'Inferno, Purgatorio, Paradiso',
                'Dante Alighieri',
                '',
                'Rizzoli',
                '1321',
                'Italiano',
                'Edizione integrale',
                '768',
                'Classici',
                'Il capolavoro di Dante Alighieri',
                'cartaceo',
                '15.00',
                '3',
                'BUR Classici',
                '',
                '',
                '',
                '',
                '',
                'dante, medioevo, poesia, inferno, paradiso',
                '851.1'  // Dewey: Poesia italiana - Dante
            ]
        ];

        $output = "\xEF\xBB\xBF"; // UTF-8 BOM
        $output .= implode(';', $headers) . "\n";

        foreach ($examples as $example) {
            $output .= implode(';', array_map(function ($field) {
                // Prevent CSV injection by prefixing dangerous characters with a single quote
                // Fix: escape the dash to avoid creating a character range that includes digits
                if (preg_match('/^[=+\-@].*/', $field)) {
                    $field = "'" . $field;
                }

                // Escape fields with semicolons, quotes, newlines, or commas
                // Commas must be quoted to prevent Excel/LibreOffice from mis-detecting the delimiter
                if (strpos($field, ';') !== false || strpos($field, '"') !== false || strpos($field, "\n") !== false || strpos($field, ',') !== false) {
                    return '"' . str_replace('"', '""', $field) . '"';
                }
                return $field;
            }, $example)) . "\n";
        }

        return $output;
    }

    /**
     * Get import progress
     */
    public function getProgress(Request $request, Response $response): Response
    {
        $progress = $_SESSION['import_progress'] ?? [
            'status' => 'idle',
            'current' => 0,
            'total' => 0,
            'current_book' => ''
        ];

        $response->getBody()->write(json_encode($progress));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Detect delimiter from sample lines
     * Supports: semicolon (;), comma (,), and tab (\t)
     */
    private function detectDelimiterFromSample(array $lines): ?string
    {
        $candidates = [';' => 0, ',' => 0, "\t" => 0];

        foreach ($lines as $line) {
            if (!is_string($line)) {
                continue;
            }

            foreach ($candidates as $delimiter => $count) {
                $candidates[$delimiter] += substr_count($line, $delimiter);
            }
        }

        arsort($candidates);
        $bestDelimiter = array_key_first($candidates);

        // $candidates always has 3 elements, so $bestDelimiter is never null
        if ($candidates[$bestDelimiter] === 0) {
            return null;
        }

        return $bestDelimiter;
    }

    /**
     * Parse a single CSV row into normalized book data
     */
    /**
     * Reverse the formula-injection prefix applied by the export writer.
     */
    private function unescapeCsvFormula(string $value): string
    {
        return Csv::unescapeFormula($value);
    }

    /**
     * Convert one raw CSV row into the normalized book field array consumed by the importer.
     * Reverses export-time formula-injection escaping, merges primary/secondary/autori columns
     * into a single deduplicated author list, and rejects rows whose record_type/tipo_media marks
     * them as an article (those belong to the Emeroteca plugin, not the book catalog).
     *
     * @return array<string, mixed> normalized book fields keyed by column name
     * @throws \InvalidArgumentException if the row is an article record
     */
    private function parseCsvRow(array $row): array
    {
        // Reverse CSV formula-injection escaping applied on export. The standard
        // export prepends a single "'" to any cell starting with = + - @ (League
        // EscapeFormula) so spreadsheet clients don't evaluate it as a formula.
        // parseCsvRow only trims, so without this a round-trip would keep (and, on
        // repeated cycles, never shed) that leading apostrophe (#14).
        foreach ($row as $k => $v) {
            if (is_string($v)) {
                $row[$k] = $this->unescapeCsvFormula($v);
            }
        }

        // Combine primary_author, secondary_author, and autori fields to prevent data loss
        $authors = [];
        if (!empty($row['primary_author'])) {
            $authors[] = trim($row['primary_author']);
        }
        if (!empty($row['secondary_author'])) {
            $authors[] = trim($row['secondary_author']);
        }
        if (!empty($row['autori'])) {
            // autori might contain multiple authors separated by ; or |
            $existingAuthors = array_filter(array_map('trim', preg_split('/[;|]/', $row['autori'])));
            $authors = array_merge($authors, $existingAuthors);
        }
        // Remove duplicates and empty values
        $authors = array_filter(array_unique($authors));
        $autoriCombined = !empty($authors) ? implode(';', $authors) : null;
        // `??` only falls through on a missing or null column, so a file that
        // carries an empty record_type cell next to tipo_media=journal_article
        // used to skip this check entirely and land in the book catalogue.
        $recordType = strtolower(trim((string) ($row['record_type'] ?? '')));
        if ($recordType === '') {
            $recordType = strtolower(trim((string) ($row['tipo_media'] ?? '')));
        }
        // book_chapter too: a chapter of an anthology is catalogued as an
        // analytic record in the Emeroteca, never as a monograph (#412).
        if (in_array($recordType, ['article', 'articolo', 'journal_article', 'newspaper_article', 'book_chapter'], true)) {
            throw new \InvalidArgumentException(__('Importa gli articoli dalla sezione Emeroteca (valore rilevato: "%s"). Se il plugin è inattivo, attivalo da Plugins.', $recordType));
        }


        return [
            'id' => !empty($row['id']) ? trim($row['id']) : null,
            'external_id' => !empty($row['external_id']) ? trim($row['external_id']) : null,
            'isbn10' => !empty($row['isbn10']) ? $this->normalizeIsbn($row['isbn10']) : null,
            'isbn13' => !empty($row['isbn13']) ? $this->normalizeIsbn($row['isbn13']) : null,
            'ean' => !empty($row['ean']) ? $this->normalizeEan($row['ean']) : null,
            'isbn_set' => \App\Support\SharedIsbn::normalize($row['isbn_set'] ?? null),
            'media_details' => (string) ($row['media_details'] ?? ''),
            'isbn_set_provided' => array_key_exists('isbn_set', $row),
            'titolo' => !empty($row['titolo']) ? trim($row['titolo']) : '',
            'sottotitolo' => !empty($row['sottotitolo']) ? trim($row['sottotitolo']) : null,
            'autori' => $autoriCombined,
            'editore' => !empty($row['editore']) ? trim($row['editore']) : null,
            'anno_pubblicazione' => !empty($row['anno_pubblicazione']) ? (int)$row['anno_pubblicazione'] : null,
            'lingua' => $this->validateLanguage($row['lingua'] ?? ''),
            'edizione' => !empty($row['edizione']) ? trim($row['edizione']) : null,
            'numero_pagine' => !empty($row['numero_pagine']) ? (int)$row['numero_pagine'] : null,
            'genere' => !empty($row['genere']) ? trim($row['genere']) : null,
            'descrizione' => !empty($row['descrizione']) ? trim($row['descrizione']) : null,
            'formato' => !empty($row['formato']) ? trim($row['formato']) : null,
            'tipo_media' => array_key_exists('tipo_media', $row) && trim((string) ($row['tipo_media'] ?? '')) !== ''
                ? \App\Support\MediaLabels::normalizeTipoMedia(trim((string) $row['tipo_media']))
                : null,
            'prezzo' => $this->validatePrice($row['prezzo'] ?? ''),
            'copie_totali' => !empty($row['copie_totali']) ? (int)$row['copie_totali'] : 1,
            'collana' => !empty($row['collana']) ? trim($row['collana']) : null,
            'numero_serie' => trim((string) ($row['numero_serie'] ?? '')) !== '' ? trim($row['numero_serie']) : null,
            'co_autori' => !empty($row['co_autori']) ? trim($row['co_autori']) : null,
            'co_autori_provided' => array_key_exists('co_autori', $row),
            'traduttore' => !empty($row['traduttore']) ? trim($row['traduttore']) : null,
            'traduttore_provided' => array_key_exists('traduttore', $row),
            'illustratore' => !empty($row['illustratore']) ? trim($row['illustratore']) : null,
            'illustratore_provided' => array_key_exists('illustratore', $row),
            'curatore' => !empty($row['curatore']) ? trim($row['curatore']) : null,
            'curatore_provided' => array_key_exists('curatore', $row),
            'colorista' => !empty($row['colorista']) ? trim($row['colorista']) : null,
            'colorista_provided' => array_key_exists('colorista', $row),
            'parole_chiave' => !empty($row['parole_chiave']) ? trim($row['parole_chiave']) : null,
            'classificazione_dewey' => !empty($row['classificazione_dewey']) ? trim($row['classificazione_dewey']) : null,
            'copertina_url' => !empty($row['copertina_url']) ? trim($row['copertina_url']) : null,
            // A request: the library wants the book but owns no copy of it.
            //
            // mb_strtolower, not strtolower: the accepted list carries the
            // accented Italian affirmative, and strtolower() folds only ASCII
            // A-Z. "SÌ" would come out as "sÌ", match nothing, and import the
            // row as an owned holding — silently, since an unmatched value is
            // simply false. Same call shape as validateLanguage() below.
            //
            // The list covers every language the header map claims to read
            // (mapColumnHeaders below accepts Spanish, French, German and
            // Danish column names): a file whose header says "wunschbuch" or
            // "recherché" carries "Ja" or "Oui" in the cells, and matching the
            // header while rejecting its own values imports the whole request
            // list as owned holdings. Danish and German share "ja".
            'is_desiderata' => in_array(
                mb_strtolower(trim((string) ($row['is_desiderata'] ?? '')), 'UTF-8'),
                ['1', 'true', 'yes', 'y', 'si', 'sì', 'sí', 'oui', 'ja'],
                true
            )
        ];
    }

    /**
     * Validate and normalize price value
     *
     * @param string $price Raw price value from CSV
     * @return float|null Validated price or null
     * @throws \Exception If price is invalid
     */
    private function validatePrice(string $price): ?float
    {
        if (trim($price) === '') {
            return null;
        }

        // Normalize: strip currency symbols and whitespace, keeping only digits, dot, comma, minus
        $normalized = trim($price);
        $normalized = preg_replace('/[^0-9,.\-]/', '', $normalized);

        // Handle thousands/decimal separator ambiguity
        // Use last-occurring separator as decimal: handles both US (1,234.56) and EU (1.234,56)
        $lastComma = strrpos($normalized, ',');
        $lastDot = strrpos($normalized, '.');
        if ($lastComma !== false && $lastDot !== false) {
            if ($lastComma > $lastDot) {
                // EU format: dot is thousands, comma is decimal (1.234,56)
                $normalized = str_replace('.', '', $normalized);
                $normalized = str_replace(',', '.', $normalized);
            } else {
                // US format: comma is thousands, dot is decimal (1,234.56)
                $normalized = str_replace(',', '', $normalized);
            }
        } elseif (preg_match('/^-?[1-9]\d{0,2}(?:,\d{3})+\z/', $normalized) || preg_match('/^-?[1-9]\d{0,2}(?:\.\d{3}){2,}\z/', $normalized)) {
            // "1,234" or "1.234.567": groups of three digits are thousands, no
            // price has a third decimal. A single dot stays a decimal point,
            // which is how a program writes "12.500".
            $normalized = str_replace([',', '.'], '', $normalized);
        } else {
            // Only one separator type: replace comma with dot
            $normalized = str_replace(',', '.', $normalized);
        }

        // Validate: must be numeric after normalization
        if ($normalized === '' || !is_numeric($normalized)) {
            throw new \Exception(__('Prezzo non valido: deve essere un numero') . " ('{$price}')");
        }

        $result = (float)$normalized;
        if ($result < 0) {
            throw new \Exception(__('Prezzo non valido: non può essere negativo') . " ('{$price}')");
        }

        return $result;
    }

    /**
     * Validate and normalize language value
     *
     * @param string $language Raw language value from CSV
     * @return string Validated language
     */
    private function validateLanguage(string $language): string
    {
        // Canonical native language names
        $validLanguages = [
            'Italiano', 'English', 'Français', 'Deutsch', 'Español',
            'Português', 'Русский', '中文', '日本語', 'العربية',
            'Nederlands', 'Svenska', 'Norsk', 'Dansk', 'Suomi',
            'Polski', 'Čeština', 'Magyar', 'Română', 'Ελληνικά',
            'Türkçe', 'עברית', 'हिन्दी', '한국어', 'ไทย', 'Latina'
        ];

        // Lowercase lookup for case-insensitive matching
        $validLower = array_map('mb_strtolower', $validLanguages);
        $nativeByLower = array_combine($validLower, $validLanguages);

        // Aliases: ISO codes, Italian names, and English names → native
        $aliases = [
            // ISO 639-1 codes
            'it' => 'Italiano', 'en' => 'English', 'fr' => 'Français',
            'de' => 'Deutsch', 'es' => 'Español', 'pt' => 'Português',
            'ru' => 'Русский', 'zh' => '中文', 'ja' => '日本語',
            'ar' => 'العربية', 'nl' => 'Nederlands', 'sv' => 'Svenska',
            'no' => 'Norsk', 'da' => 'Dansk', 'fi' => 'Suomi',
            'pl' => 'Polski', 'cs' => 'Čeština', 'hu' => 'Magyar',
            'ro' => 'Română', 'el' => 'Ελληνικά', 'tr' => 'Türkçe',
            'he' => 'עברית', 'hi' => 'हिन्दी', 'ko' => '한국어',
            'th' => 'ไทย', 'la' => 'Latina',
            // Italian names
            'italiano' => 'Italiano', 'inglese' => 'English', 'francese' => 'Français',
            'tedesco' => 'Deutsch', 'spagnolo' => 'Español', 'portoghese' => 'Português',
            'russo' => 'Русский', 'cinese' => '中文', 'giapponese' => '日本語',
            'arabo' => 'العربية', 'olandese' => 'Nederlands', 'svedese' => 'Svenska',
            'norvegese' => 'Norsk', 'danese' => 'Dansk', 'finlandese' => 'Suomi',
            'polacco' => 'Polski', 'ceco' => 'Čeština', 'ungherese' => 'Magyar',
            'rumeno' => 'Română', 'greco' => 'Ελληνικά', 'turco' => 'Türkçe',
            'ebraico' => 'עברית', 'hindi' => 'हिन्दी', 'coreano' => '한국어',
            'thai' => 'ไทย', 'latino' => 'Latina',
            // English names
            'italian' => 'Italiano', 'english' => 'English', 'french' => 'Français',
            'german' => 'Deutsch', 'spanish' => 'Español', 'portuguese' => 'Português',
            'russian' => 'Русский', 'chinese' => '中文', 'japanese' => '日本語',
            'arabic' => 'العربية', 'dutch' => 'Nederlands', 'swedish' => 'Svenska',
            'norwegian' => 'Norsk', 'danish' => 'Dansk', 'finnish' => 'Suomi',
            'polish' => 'Polski', 'czech' => 'Čeština', 'hungarian' => 'Magyar',
            'romanian' => 'Română', 'greek' => 'Ελληνικά', 'turkish' => 'Türkçe',
            'hebrew' => 'עברית', 'latin' => 'Latina', 'korean' => '한국어',
        ];

        // Default to Italiano if empty
        if (empty($language)) {
            return 'Italiano';
        }

        // Split on commas to support multi-language values like "English, German"
        $parts = array_map('trim', explode(',', $language));
        $normalized = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $lower = mb_strtolower($part);

            // Map aliases to canonical native names (passthrough if unknown)
            if (isset($aliases[$lower])) {
                $normalized[] = $aliases[$lower];
            } elseif (isset($nativeByLower[$lower])) {
                $normalized[] = $nativeByLower[$lower];
            } else {
                // Accept unknown languages as-is (ucfirst for consistency)
                $normalized[] = mb_convert_case($part, MB_CASE_TITLE, 'UTF-8');
            }
        }

        // Remove duplicates and rejoin
        return implode(', ', array_unique($normalized)) ?: 'Italiano';
    }

    /**
     * Normalize ISBN by removing dashes, spaces, and non-alphanumeric characters
     * Preserves only digits and 'X' (valid in ISBN-10 check digit)
     *
     * @param string $isbn Raw ISBN value from CSV
     * @return string|null Normalized ISBN or null if empty
     */
    private function normalizeIsbn(string $isbn): ?string
    {
        if (empty($isbn)) {
            return null;
        }

        // Remove all characters except digits and X
        $normalized = preg_replace('/[^0-9X]/i', '', trim($isbn));

        // Return null if nothing left after normalization
        if (empty($normalized)) {
            return null;
        }

        $normalized = strtoupper($normalized);
        $len = strlen($normalized);

        // Validate length: ISBN-10 (10 chars) or ISBN-13/EAN (13 chars)
        if ($len !== 10 && $len !== 13) {
            return null; // Invalid length, skip silently (not a valid ISBN)
        }

        // Validate check digit using existing IsbnFormatter
        if (!\App\Support\IsbnFormatter::isValid($normalized)) {
            return null; // Invalid checksum, skip silently
        }

        return $normalized;
    }

    /**
     * Validate and normalize an EAN-13 or UPC-A barcode value
     *
     * Unlike normalizeIsbn(), this only validates format and length without
     * ISBN checksum checks, since valid EAN-13 barcodes may not be ISBNs.
     *
     * A UPC-A (GTIN-12, e.g. board games) is a GTIN-13/EAN-13 with a leading
     * zero, and the zero-padding preserves its check digit (the EAN-13 weight
     * pattern aligns once the leading zero occupies an odd position). So a
     * 12-digit UPC-A is canonicalised to its 13-digit GTIN and then flows
     * through the same EAN-13 validation, storage, dedup and search — the same
     * barcode scanned as UPC-A or EAN-13 normalises to one value. (issue #348)
     * Both CSV and TSV imports share this path (delimiter is auto-detected).
     *
     * @param string $ean Raw EAN/UPC value from CSV/TSV
     * @return string|null Normalized 13-digit GTIN or null if invalid
     */
    private function normalizeEan(string $ean): ?string
    {
        if (empty($ean)) {
            return null;
        }

        // Strip only the separators a barcode may carry: ASCII space and dash.
        // Not \s and not trim() — those also remove TAB/CR/LF, which would let a
        // field with a stray control character collapse into a "valid" barcode.
        // Any character left after this means the cell is not a bare barcode
        // (e.g. "ABC036000291452", "036000\n291452", "\t036000291452"), so
        // reject it via the ctype_digit guard rather than extracting digits.
        $normalized = str_replace([' ', '-'], '', $ean);

        if ($normalized === '' || !ctype_digit($normalized)) {
            return null;
        }

        // UPC-A (12 digits) is EAN-13 with a leading zero — canonicalise it so
        // the shared EAN-13 checksum below validates it unchanged.
        if (strlen($normalized) === 12) {
            $normalized = '0' . $normalized;
        }

        // EAN-13 must be exactly 13 digits
        if (strlen($normalized) !== 13) {
            return null;
        }

        // Validate EAN-13 checksum (mod 10, weights 1-3)
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $normalized[$i] * ($i % 2 === 0 ? 1 : 3);
        }
        $checkDigit = (10 - ($sum % 10)) % 10;
        if ($checkDigit !== (int) $normalized[12]) {
            return null;
        }

        return $normalized;
    }

    /**
     * Map column headers to canonical field names
     * Supports multiple languages and variations (case-insensitive)
     *
     * @param array $headers Original CSV headers
     * @return array Mapped headers with canonical field names
     */
    private function mapColumnHeaders(array $headers): array
    {
        // Define mapping from various column names to canonical field names
        $columnMapping = [
            // Only "id" is our own export's column. The others are how other
            // programs call THEIR number: see findExistingBook().
            'id' => ['id'],
            'external_id' => ['book id', 'book_id', 'bookid', 'codice', 'code'],
            'isbn10' => ['isbn10', 'isbn 10', 'isbn-10', 'isbn_10'],
            'isbn13' => ['isbn13', 'isbn 13', 'isbn-13', 'isbn_13', 'isbn', 'isbns'],
            // The ISBN shared by the volumes of a set (#427)
            'media_details' => ['media_details'],
            'isbn_set' => ['isbn_set', 'isbn set', 'set isbn'],
            'ean' => ['ean', 'ean13', 'ean-13', 'ean_13', 'barcode'],
            'titolo' => ['titolo', 'title', 'título', 'titre', 'titel'],
            'sottotitolo' => ['sottotitolo', 'subtitle', 'subtítulo', 'sous-titre', 'untertitel'],
            'sort_character' => ['sort character', 'sort_char', 'sortchar', 'sort key'],
            // Separate LibraryThing-specific author fields to avoid data loss
            'primary_author' => ['primary author', 'primary_author'],
            'secondary_author' => ['secondary author', 'secondary_author', 'other authors'],
            // Generic author field (removed primary/secondary to prevent overwrite)
            'autori' => ['autori', 'autore', 'author', 'authors', 'autor', 'auteur'],
            'co_autori' => ['co_autori', 'co-autori', 'coautori', 'co-autore', 'co-authors', 'coauthors', 'co-author'],
            'editore' => ['editore', 'publisher', 'editorial', 'éditeur', 'verlag'],
            'anno_pubblicazione' => ['anno_pubblicazione', 'anno', 'year', 'date', 'publication year', 'año', 'année', 'jahr'],
            'lingua' => ['lingua', 'language', 'languages', 'idioma', 'langue', 'sprache'],
            'edizione' => ['edizione', 'edition', 'edición', 'édition', 'ausgabe'],
            'numero_pagine' => ['numero_pagine', 'pagine', 'pages', 'page count', 'páginas', 'seiten'],
            'genere' => ['genere', 'genre', 'género', 'category', 'categoria'],
            'descrizione' => ['descrizione', 'description', 'descripción', 'summary', 'riassunto', 'abstract'],
            'formato' => ['formato', 'format', 'media', 'binding', 'physical description'],
            'tipo_media' => ['tipo_media', 'media_type', 'type', 'medientyp'],
            'record_type' => ['record_type', 'record type', 'record-type', 'recordtype'],
            'prezzo' => ['prezzo', 'price', 'precio', 'prix', 'preis', 'list price', 'purchase price'],
            'copie_totali' => ['copie_totali', 'copie', 'copies', 'quantity', 'quantità', 'cantidad'],
            'collana' => ['collana', 'series', 'collection', 'collections', 'colección', 'reihe'],
            'numero_serie' => ['numero_serie', 'series number', 'number in series', 'número de serie', 'numéro de série'],
            'traduttore' => ['traduttore', 'translator', 'traductor', 'traducteur', 'übersetzer'],
            'illustratore' => ['illustratore', 'illustrator', 'ilustrador', 'illustrateur', 'zeichner'],
            'curatore' => ['curatore', 'editor', 'curator', 'edited by', 'herausgeber'],
            'colorista' => ['colorista', 'colorist', 'colourist'],
            'parole_chiave' => ['parole_chiave', 'parole chiave', 'keywords', 'tags', 'palabras clave', 'mots-clés', 'schlagwörter', 'subjects'],
            'classificazione_dewey' => ['classificazione_dewey', 'dewey', 'dewey decimal', 'dewey classification', 'dewey wording', 'lc classification', 'call number', 'other call number'],
            // Written by the standard export on installations with the
            // desiderata plugin; harmless everywhere else, where the value is
            // simply ignored because the column does not exist.
            'is_desiderata' => ['is_desiderata', 'desiderata', 'wanted', 'wunschbuch', 'recherché', 'ønsket']
        ];

        $mappedHeaders = [];

        foreach ($headers as $index => $header) {
            // mb_strtolower on BOTH sides, not strtolower. Nineteen of the
            // aliases above are non-ASCII (título, año, edición, éditeur,
            // numéro de série, mots-clés, schlagwörter, übersetzer, ønsket,
            // recherché, …) and strtolower() folds only A-Z, leaving every
            // multibyte letter untouched: an all-caps header row — which is
            // what several library exports write — turns "NUMÉRO DE SÉRIE"
            // into "numÉro de sÉrie", matches nothing, and the column is
            // imported under its raw name and then dropped. That silently
            // disabled the entire Spanish, French, German and Danish header
            // vocabulary while the Italian and English ones kept working.
            $headerLower = mb_strtolower(trim($header), 'UTF-8');
            $canonicalName = $header; // Default: keep original if no mapping found

            // Try to find a mapping
            foreach ($columnMapping as $canonical => $variations) {
                foreach ($variations as $variation) {
                    if ($headerLower === mb_strtolower($variation, 'UTF-8')) {
                        $canonicalName = $canonical;
                        break 2;
                    }
                }
            }

            $mappedHeaders[$index] = $canonicalName;
        }

        return $mappedHeaders;
    }




    /**
     * Ottieni o crea editore
     */
    private function getOrCreatePublisher(\mysqli $db, string $name): array
    {
        // Same lookup as the book form: the exact spelling wins, and a name in
        // quotes reuses only that spelling (#501). The quotes are not stored.
        $existingId = (new \App\Models\PublisherRepository($db))->findByName($name);
        if ($existingId !== null) {
            return ['id' => $existingId, 'created' => false];
        }
        $name = \App\Support\ExactSearch::quotedValue($name) ?? $name;

        // Crea nuovo editore
        $stmt = $db->prepare("INSERT INTO editori (nome, created_at) VALUES (?, NOW())");
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $newId = $db->insert_id;
        $stmt->close();

        return ['id' => $newId, 'created' => true];
    }

    /**
     * Ottieni o crea autore (con normalizzazione per evitare duplicati)
     * Handles "Levi, Primo" vs "Primo Levi" as same author
     *
     * @return array{id: int, created: bool} Author ID and whether it was newly created
     */
    private function getOrCreateAuthor(\mysqli $db, string $name): array
    {
        $authRepo = new \App\Models\AuthorRepository($db);

        // External catalogue values are canonical names, never pseudonyms.
        $existingId = $authRepo->findByCanonicalName($name);
        if ($existingId) {
            return ['id' => $existingId, 'created' => false];
        }

        // create() normalizes the name and returns the new ID directly
        // This is safer than relying on $db->insert_id which could be affected
        // by other insert operations between create() and reading insert_id
        $newId = $authRepo->create([
            'nome' => $name,
            'pseudonimo' => '',
            'data_nascita' => null,
            'data_morte' => null,
            'nazionalita' => '',
            'biografia' => '',
            'sito_web' => ''
        ]);

        return ['id' => $newId, 'created' => true];
    }

    /**
     * The genre with this name. Under two parents it can exist twice, and the file
     * does not say which: the one the book already has wins, then the top-level
     * one, then the one under the oldest parent, so the choice never changes.
     */
    private function getGenreId(\mysqli $db, string $name, ?int $bookId = null): ?int
    {
        if (empty($name))
            return null;

        $stmt = $db->prepare("
            SELECT g.id
            FROM generi g
            LEFT JOIN libri l ON l.genere_id = g.id AND l.id = ? AND l.deleted_at IS NULL
            WHERE g.nome = ?
            ORDER BY l.id IS NULL, g.parent_id, g.id
            LIMIT 1
        ");
        $stmt->bind_param('is', $bookId, $name);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? (int) $row['id'] : null;
    }

    /**
     * Ottieni ID genere, creandolo come genere di primo livello se assente.
     *
     * Simmetrico ai percorsi auto-create di autori/editori: un genere presente
     * nell'export (colonna `genere`) ma non ancora in catalogo veniva prima
     * scartato con genere_id = NULL (#16). Il match resta per nome esatto.
     *
     * @param array<string,mixed> $importData
     */
    private function getOrCreateGenre(\mysqli $db, string $name, array &$importData, ?int $bookId = null): ?int
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }

        $existing = $this->getGenreId($db, $name, $bookId);
        if ($existing !== null) {
            return $existing;
        }

        // Crea un genere di primo livello (parent_id NULL). Le uniche colonne
        // NOT NULL senza default sono id (auto) e nome.
        $stmt = $db->prepare("INSERT INTO generi (nome, parent_id, created_at) VALUES (?, NULL, NOW())");
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $newId = (int) $db->insert_id;
        $stmt->close();

        $importData['genres_created'] = ($importData['genres_created'] ?? 0) + 1;

        return $newId > 0 ? $newId : null;
    }

    /**
     * Sincronizza i co-editori importati (#12/#143) nella junction libri_editori.
     *
     * Il primary (ordine 0) è gestito da syncPrimaryPublisherJunction; qui si
     * sostituiscono i co-editori (ordine > 0) con l'insieme importato. Va
     * chiamato SOLO quando la cella `editore` conteneva più di un nome, così un
     * CSV a editore singolo non cancella i co-editori curati a mano nell'admin.
     *
     * @param int[] $coPublisherIds
     */
    private function syncImportedCoPublishers(\mysqli $db, int $bookId, ?int $primaryId, array $coPublisherIds): void
    {
        if ($bookId <= 0 || !\App\Support\SchemaInfo::hasLibriEditori($db)) {
            return;
        }

        // Prepare before DELETE. Both failures must abort the caller-owned row
        // transaction: silently returning would commit the new editore_id while
        // leaving the selected co-publisher family stale.
        $insert = $db->prepare('INSERT INTO libri_editori (libro_id, editore_id, ordine) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE ordine = VALUES(ordine)');
        if ($insert === false) {
            throw new \RuntimeException('Unable to prepare imported co-publisher upsert');
        }

        $del = $db->prepare('DELETE FROM libri_editori WHERE libro_id = ? AND ordine > 0');
        if ($del === false) {
            $insert->close();
            throw new \RuntimeException('Unable to prepare imported co-publisher cleanup');
        }
        $del->bind_param('i', $bookId);
        $del->execute();
        $del->close();

        $primaryId = (int) $primaryId;
        $ordine = 1;
        $seen = [];
        foreach ($coPublisherIds as $pid) {
            $pid = (int) $pid;
            if ($pid <= 0 || $pid === $primaryId || isset($seen[$pid])) {
                continue; // salta primary e duplicati
            }
            $seen[$pid] = true;
            $insert->bind_param('iii', $bookId, $pid, $ordine);
            $insert->execute();
            $ordine++;
        }
        $insert->close();
    }

    /**
     * The catalogue book a row refers to, or null for a new one:
     * 1. the "id" column, when the title is the book's own
     * 2. ISBN-13, then ISBN-10
     * 3. EAN, then the ISBN in its other form (ISBN-10 for ISBN-13 and back)
     * 4. the "id" column with another title or none (a title corrected in our own
     *    export, a file with only the columns to update), unless the identifiers
     *    or the authors say, like the title, that it is another book
     * 5. another program's number ("Book Id", "codice"), only with the same title
     *    and no conflicting identifier
     * 6. title and first author, unless the identifiers say it is another edition;
     *    for a row without identifiers, the book that has none comes first
     *
     * A number alone never decides: a file from another program or another
     * installation has numbers that happen to equal ours, and the import would
     * overwrite unrelated books.
     *
     * @return int|null ID del libro esistente o null se non trovato
     */
    private function findExistingBook(\mysqli $db, array $data): ?int
    {
        $title = trim((string) ($data['titolo'] ?? ''));
        $byId = $this->liveBookById($db, $data['id'] ?? null);
        if ($byId !== null && self::sameTitle((string) $byId['titolo'], $title)) {
            return (int) $byId['id'];
        }

        // ISBN13
        if (!empty($data['isbn13'])) {
            $stmt = $db->prepare("SELECT id FROM libri WHERE isbn13 = ? AND deleted_at IS NULL LIMIT 1");
            $stmt->bind_param('s', $data['isbn13']);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                $stmt->close();
                return (int) $row['id'];
            }
            $stmt->close();
        }

        // ISBN10: UNIQUE like the other two, so a row that carries only this one
        // cannot be inserted while a book of the catalogue has it.
        if (!empty($data['isbn10'])) {
            $stmt = $db->prepare("SELECT id FROM libri WHERE isbn10 = ? AND deleted_at IS NULL LIMIT 1");
            $stmt->bind_param('s', $data['isbn10']);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                $stmt->close();
                return (int) $row['id'];
            }
            $stmt->close();
        }

        // EAN
        if (!empty($data['ean'])) {
            $stmt = $db->prepare("SELECT id FROM libri WHERE ean = ? AND deleted_at IS NULL LIMIT 1");
            $stmt->bind_param('s', $data['ean']);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                $stmt->close();
                return (int) $row['id'];
            }
            $stmt->close();
        }

        $byOtherForm = $this->bookIdByOtherIsbnForm($db, $data);
        if ($byOtherForm !== null) {
            return $byOtherForm;
        }

        if ($byId !== null && ($title === ''
            || (!self::conflictingIdentifiers($byId, $data) && !$this->conflictingAuthors($db, (int) $byId['id'], (string) ($data['autori'] ?? ''))))) {
            return (int) $byId['id'];
        }
        $byExternalId = $this->liveBookById($db, $data['external_id'] ?? null);
        if ($byExternalId !== null && self::sameTitle((string) $byExternalId['titolo'], $title)
            && !self::conflictingIdentifiers($byExternalId, $data)) {
            return (int) $byExternalId['id'];
        }

        // Titolo + primo autore (per libri senza ISBN): il primo della stringa separata da ";"
        return $this->bookIdByTitleAndAuthor($db, $data, trim(explode(';', (string) ($data['autori'] ?? ''))[0]), true);
    }

    /**
     * Whether the row and the book both name authors and have none in common.
     * The only evidence left when one of the two has no ISBN or EAN.
     */
    private function conflictingAuthors(\mysqli $db, int $bookId, string $rowAuthors): bool
    {
        $key = static fn (string $name): string => mb_strtolower(trim(\App\Support\AuthorNormalizer::normalize(trim($name, " \t\"")), " \t\""), 'UTF-8');
        $theirs = array_filter(array_map($key, explode(';', $rowAuthors)), static fn (string $name): bool => $name !== '');
        if ($theirs === []) {
            return false;
        }
        $stmt = $db->prepare('SELECT a.nome, a.pseudonimo FROM libri_autori la JOIN autori a ON a.id = la.autore_id WHERE la.libro_id = ?');
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $mine = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $author) {
            $mine[] = $key((string) $author['nome']);
            $mine[] = $key((string) ($author['pseudonimo'] ?? ''));
        }
        $stmt->close();
        $mine = array_filter($mine, static fn (string $name): bool => $name !== '');
        return $mine !== [] && array_intersect($mine, $theirs) === [];
    }

    /** @return array<string, mixed>|null the live book with that id, with what tells it from another one */
    private function liveBookById(\mysqli $db, mixed $id): ?array
    {
        if (empty($id) || !is_numeric($id)) {
            return null;
        }
        $bookId = (int) $id;
        $stmt = $db->prepare("SELECT id, titolo, isbn13, isbn10, ean FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return is_array($row) ? $row : null;
    }

    /**
     * Aggiorna libro esistente (NON modifica copie_totali/copie_disponibili)
     *
     * $updateFields (#380): per-family "Libri già presenti" selection. A family
     * checked (or absent — the default) updates exactly as before; a family
     * unchecked keeps the book's current values for its columns:
     * isbn → isbn10/isbn13; ean → ean; titolo/sottotitolo/anno/lingua/
     * edizione/pagine/prezzo/dewey → the matching column;
     * formato → formato + tipo_media, unless $updateFields carries its own
     * `tipo_media` entry, which then decides the media type alone (the MARC
     * import overwrites the media type and never the format);
     * collana → collana + numero_serie (+ series membership sync skipped);
     * genre → genere_id; publisher → editore_id (+ junction sync skipped);
     * description → descrizione/descrizione_plain; keywords → parole_chiave;
     * contributors → the legacy traduttore/illustratore/curatore TEXT columns.
     *
     * is_desiderata is deliberately NOT written here. An import that matches an
     * existing record must never turn a holding back into a request: the core
     * invariant is that a book with physical copies is not a desiderata, and
     * DataIntegrity would clear the flag on the very next recalculation anyway.
     * The flag is therefore set on the insert path only.
     *
     * @param array<string,bool> $updateFields
     */
    private function updateBook(\mysqli $db, int $bookId, array $data, ?int $editorId, ?int $genreId, array $updateFields = []): void
    {
        $apply = [];
        foreach (self::UPDATE_FIELD_FAMILIES as $family) {
            $apply[$family] = (bool) ($updateFields[$family] ?? true);
        }
        // The media type follows the format family unless the caller selects
        // it on its own (see UPDATE_FIELD_FAMILIES).
        $apply['tipo_media'] = (bool) ($updateFields['tipo_media'] ?? $apply['formato']);
        $anyPreserved = in_array(false, $apply, true);
        $activityBefore = \App\Support\ActivityLog::loadBookSnapshot($db, $bookId);
        $hasTipoMedia = $this->hasTipoMediaColumn($db);
        $tipoMediaSet = $hasTipoMedia ? ', tipo_media = COALESCE(?, tipo_media)' : '';
        $hasDescPlain = $this->hasDescrizionePlainColumn($db);
        $descPlainSet = $hasDescPlain ? 'descrizione_plain = ?,' : '';

        $stmt = $db->prepare("
            UPDATE libri SET
                isbn10 = ?,
                isbn13 = ?,
                ean = ?,
                titolo = ?,
                sottotitolo = ?,
                anno_pubblicazione = ?,
                lingua = ?,
                edizione = ?,
                numero_pagine = ?,
                genere_id = ?,
                descrizione = ?,
                {$descPlainSet}
                formato = ?{$tipoMediaSet},
                prezzo = ?,
                editore_id = ?,
                collana = ?,
                numero_serie = ?,
                traduttore = ?,
                illustratore = ?,
                curatore = ?,
                parole_chiave = ?,
                classificazione_dewey = ?,
                updated_at = NOW()
            WHERE id = ? AND deleted_at IS NULL
        ");

        $isbn10 = !empty($data['isbn10']) ? $data['isbn10'] : null;
        $isbn13 = !empty($data['isbn13']) ? $data['isbn13'] : null;
        $ean = !empty($data['ean']) ? $data['ean'] : null;
        $titolo = $data['titolo'];
        $sottotitolo = !empty($data['sottotitolo']) ? $data['sottotitolo'] : null;
        $anno = !empty($data['anno_pubblicazione']) ? (int) $data['anno_pubblicazione'] : null;
        $lingua = !empty($data['lingua']) ? $data['lingua'] : 'italiano';
        $edizione = !empty($data['edizione']) ? $data['edizione'] : null;
        $pagine = !empty($data['numero_pagine']) ? (int) $data['numero_pagine'] : null;

        // #15/#10: an export→import round-trip strips HTML from the description
        // (the export writes plain text). Preserve the stored rich-text version
        // when the CSV value is merely its plain projection; only overwrite when
        // the incoming plain text genuinely differs. Recompute descrizione_plain
        // alongside so the search_index never indexes a stale projection.
        $csvDescrizione = !empty($data['descrizione']) ? (string) $data['descrizione'] : null;
        $existingDesc = null;
        $oneIsbnForm = ($isbn10 === null) !== ($isbn13 === null);
        if ($csvDescrizione !== null || $anyPreserved || $oneIsbnForm) {
            // Select descrizione_plain only when the column exists, so the lookup
            // doesn't throw on a pre-migration schema (same guard as the UPDATE).
            // #380: with any family unchecked the current row is always needed —
            // the preserved columns ride along in the same lookup.
            $descCols = $hasDescPlain ? 'descrizione, descrizione_plain' : 'descrizione';
            $descCols .= ', isbn10, isbn13, ean, titolo, sottotitolo, anno_pubblicazione, lingua, edizione, numero_pagine, formato'
                . ', prezzo, collana, numero_serie, classificazione_dewey'
                . ', genere_id, editore_id, traduttore, illustratore, curatore, parole_chiave';
            $sel = $db->prepare("SELECT {$descCols} FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1");
            if ($sel !== false) {
                $sel->bind_param('i', $bookId);
                $sel->execute();
                $existingDesc = $sel->get_result()->fetch_assoc() ?: null;
                $sel->close();
            }
        }
        if ($anyPreserved && $existingDesc === null) {
            // Preservation is a data-safety promise. Never fall back to CSV
            // values if the current row cannot be read: abort this row and let
            // the surrounding transaction roll back instead.
            throw new \RuntimeException('Unable to read the existing book while preserving CSV field families');
        }
        if ($oneIsbnForm && $existingDesc !== null) {
            [$isbn10, $isbn13] = self::withStoredIsbnForm($isbn10, $isbn13, $existingDesc);
        }
        if ($csvDescrizione === null) {
            $descrizione = null;
            $descrizionePlain = null;
        } else {
            $incomingPlain = \App\Support\DescriptionText::toPlain($csvDescrizione);
            $existingPlain = $existingDesc !== null
                ? ($existingDesc['descrizione_plain'] ?? \App\Support\DescriptionText::toPlain($existingDesc['descrizione'] ?? null))
                : null;
            if ($existingDesc !== null
                && $existingPlain !== null
                && trim((string) $incomingPlain) === trim((string) $existingPlain)
            ) {
                // Pure round-trip: keep the existing (possibly rich HTML) description.
                $descrizione = $existingDesc['descrizione'];
                $descrizionePlain = $existingDesc['descrizione_plain'] ?? $incomingPlain;
            } else {
                $descrizione = $csvDescrizione;
                $descrizionePlain = $incomingPlain;
            }
        }
        $tipoMedia = $hasTipoMedia ? \App\Support\MediaLabels::normalizeTipoMedia($data['tipo_media'] ?? null) : null;
        $formato = !empty($data['formato']) ? $data['formato'] : (empty($tipoMedia) || $tipoMedia === 'libro' ? 'cartaceo' : null);
        $prezzo = $data['prezzo'] ?? null;
        $collana = !empty($data['collana']) ? $data['collana'] : null;
        $numeroSerie = trim((string) ($data['numero_serie'] ?? '')) !== '' ? $data['numero_serie'] : null;
        // #7: normalize the free-text contributor columns like every other writer
        // (BookRepository), so "Rossi, Mario" from a CSV matches "Mario Rossi".
        $traduttore = !empty($data['traduttore']) ? \App\Support\AuthorNormalizer::normalizeStored((string) $data['traduttore']) : null;
        $illustratore = !empty($data['illustratore']) ? \App\Support\AuthorNormalizer::normalizeStored((string) $data['illustratore']) : null;
        $curatore = !empty($data['curatore']) ? \App\Support\AuthorNormalizer::normalizeStored((string) $data['curatore']) : null;
        $paroleChiave = !empty($data['parole_chiave'] ?? null) ? $data['parole_chiave'] : null;
        $dewey = !empty($data['classificazione_dewey'] ?? null) ? $data['classificazione_dewey'] : null;

        // #380: every UNCHECKED family writes back the book's current values,
        // so the single UPDATE statement (and its placeholder/type sequence)
        // stays identical while the preserved columns are effectively no-ops.
        // The fail-closed guard above guarantees the current row is available.
        if ($anyPreserved) {
            if (!$apply['isbn']) {
                $isbn10 = $existingDesc['isbn10'];
                $isbn13 = $existingDesc['isbn13'];
            }
            if (!$apply['ean']) {
                $ean = $existingDesc['ean'];
            }
            if (!$apply['titolo']) {
                // titolo is NOT NULL — the existing value is always a string.
                $titolo = (string) $existingDesc['titolo'];
            }
            if (!$apply['sottotitolo']) {
                $sottotitolo = $existingDesc['sottotitolo'];
            }
            if (!$apply['anno']) {
                $anno = $existingDesc['anno_pubblicazione'] !== null ? (int) $existingDesc['anno_pubblicazione'] : null;
            }
            if (!$apply['lingua']) {
                $lingua = $existingDesc['lingua'];
            }
            if (!$apply['edizione']) {
                $edizione = $existingDesc['edizione'];
            }
            if (!$apply['pagine']) {
                $pagine = $existingDesc['numero_pagine'] !== null ? (int) $existingDesc['numero_pagine'] : null;
            }
            if (!$apply['formato']) {
                $formato = $existingDesc['formato'];
            }
            if (!$apply['tipo_media']) {
                // tipo_media updates via COALESCE(?, tipo_media): NULL keeps it.
                $tipoMedia = null;
            }
            if (!$apply['prezzo']) {
                $prezzo = $existingDesc['prezzo'];
            }
            if (!$apply['collana']) {
                $collana = $existingDesc['collana'];
                $numeroSerie = $existingDesc['numero_serie'];
            }
            if (!$apply['dewey']) {
                $dewey = $existingDesc['classificazione_dewey'];
            }
            if (!$apply['genre']) {
                $genreId = $existingDesc['genere_id'] !== null ? (int) $existingDesc['genere_id'] : null;
            }
            if (!$apply['publisher']) {
                $editorId = $existingDesc['editore_id'] !== null ? (int) $existingDesc['editore_id'] : null;
            }
            if (!$apply['contributors']) {
                $traduttore = $existingDesc['traduttore'];
                $illustratore = $existingDesc['illustratore'];
                $curatore = $existingDesc['curatore'];
            }
            if (!$apply['keywords']) {
                $paroleChiave = $existingDesc['parole_chiave'];
            }
            if (!$apply['description']) {
                $descrizione = $existingDesc['descrizione'];
                $descrizionePlain = $hasDescPlain ? ($existingDesc['descrizione_plain'] ?? null) : null;
            }
        }

        $params = [
            $isbn10, $isbn13, $ean, $titolo, $sottotitolo,
            $anno, $lingua, $edizione, $pagine, $genreId,
            $descrizione,
        ];
        if ($hasDescPlain) {
            $params[] = $descrizionePlain;
        }
        $params[] = $formato;
        if ($hasTipoMedia) {
            $params[] = $tipoMedia;
        }
        $params = array_merge($params, [
            $prezzo, $editorId, $collana, $numeroSerie,
            $traduttore, $illustratore, $curatore, $paroleChiave, $dewey, $bookId,
        ]);

        $types = '';
        foreach ($params as $p) {
            if (is_int($p)) {
                $types .= 'i';
            } elseif (is_float($p)) {
                $types .= 'd';
            } else {
                $types .= 's';
            }
        }
        $stmt->bind_param($types, ...$params);

        $stmt->execute();
        $stmt->close();

        // A file without the column says nothing about the ISBN of the set; an
        // empty cell clears it, as for the other identifiers.
        if (($data['isbn_set_provided'] ?? false) === true && ($updateFields['isbn_set'] ?? $apply['isbn'])) {
            \App\Support\SetVolumeRow::store($db, $bookId, $data['isbn_set'] ?? null);
        }

        if ($apply['tipo_media']) {
            \App\Support\MediaDetails::importCell($db, $bookId, (string) ($data['media_details'] ?? ''));
        }

        // #380: with the family unchecked nothing CSV-driven changed, so the
        // dependent syncs are skipped entirely (they must not touch the
        // book's current series memberships / publisher junction).
        if ($apply['collana']) {
            $this->syncImportedSeries($db, $bookId, $collana, $numeroSerie);
        }
        if ($apply['publisher']) {
            $this->syncPrimaryPublisherJunction($db, $bookId, $editorId);
        }

        $activityAfter = \App\Support\ActivityLog::loadBookSnapshot($db, $bookId);
        \App\Support\ActivityLog::recordBookEvent(
            $db,
            $bookId,
            'aggiornamento',
            'import',
            'import.updated',
            $activityBefore,
            $activityAfter,
            bookTitle: (string) ($activityAfter['titolo'] ?? $activityBefore['titolo'] ?? ''),
            source: $this->importSource
        );
    }

    /**
     * Keep libri_editori in sync with a book's primary publisher (issue #143).
     *
     * CSV import writes libri.editore_id directly (not via
     * BookRepository::syncPublishers()), which would otherwise leave the
     * multi-publisher junction out of step with the primary column.
     *
     * Replaces the primary slot (ordine 0) so the junction never disagrees with
     * libri.editore_id, while preserving co-publishers curated in the admin form
     * (ordine > 0). The previous additive INSERT IGNORE left three drifts behind
     * on an UPDATE: a changed publisher kept the old primary stale, a cleared
     * publisher kept the old primary forever, and a publisher that already
     * existed as a co-publisher was never promoted to ordine 0. Non-destructive
     * on error (INSERT prepared before the DELETE) and a no-op on pre-migration
     * installs.
     */
    private function syncPrimaryPublisherJunction(\mysqli $db, int $bookId, ?int $editoreId): void
    {
        $editoreId = (int) $editoreId;
        if ($bookId <= 0) {
            return;
        }
        if (!\App\Support\SchemaInfo::hasLibriEditori($db)) {
            return;
        }

        // Prepare the upsert BEFORE the DELETE. A failure aborts the surrounding
        // import/enrichment transaction so the scalar editore_id and junction
        // can never commit in disagreement.
        $insert = null;
        if ($editoreId > 0) {
            $insert = $db->prepare('INSERT INTO libri_editori (libro_id, editore_id, ordine) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE ordine = 0');
            if ($insert === false) {
                throw new \RuntimeException('Unable to prepare primary publisher upsert');
            }
        }

        $del = $db->prepare('DELETE FROM libri_editori WHERE libro_id = ? AND ordine = 0');
        if ($del === false) {
            if ($insert !== null) {
                $insert->close();
            }
            throw new \RuntimeException('Unable to prepare primary publisher cleanup');
        }
        $del->bind_param('i', $bookId);
        $del->execute();
        $del->close();

        if ($insert === null) {
            return; // publisher cleared — primary slot emptied, co-publishers kept
        }
        $insert->bind_param('ii', $bookId, $editoreId);
        $insert->execute();
        $insert->close();
    }

    private function syncImportedSeries(\mysqli $db, int $bookId, ?string $collana, ?string $numeroSerie): void
    {
        $collana = trim((string) $collana);
        if ($bookId <= 0) {
            return;
        }

        try {
            // An empty selected series is meaningful: SeriesRepository clears
            // the main series of the book. Returning early here left stale
            // series links beside libri.collana = NULL. The other series of the
            // book are not in the file, so they stay (null).
            (new \App\Models\SeriesRepository($db))->syncBookMemberships($bookId, $collana, $numeroSerie, null);
        } catch (\Throwable $e) {
            \App\Support\SecureLogger::warning('CsvImportController::syncImportedSeries failed', [
                'error' => $e->getMessage(),
                'libro_id' => $bookId,
                'collana' => $collana,
            ]);
            throw $e;
        }
    }

    /**
     * Upsert: UPDATE se libro esiste (per ID/ISBN/EAN), altrimenti INSERT
     *
     * @return array ['id' => int, 'action' => 'created'|'updated']
     */
    /**
     * @param array<string,bool> $updateFields #380 — per-family selection;
     *        created books always import everything, only the update path gates
     * @param int|null $existingBookId Existing target resolved before related
     *        entities are created; null means this row must be inserted
     */
    private function upsertBook(
        \mysqli $db,
        array $data,
        ?int $editorId,
        ?int $genreId,
        array $updateFields = [],
        ?int $existingBookId = null
    ): array
    {
        if ($existingBookId !== null) {
            // UPDATE libro esistente
            $this->updateBook($db, $existingBookId, $data, $editorId, $genreId, $updateFields);
            return ['id' => $existingBookId, 'action' => 'updated'];
        } else {
            // INSERT nuovo libro
            $newBookId = $this->insertBook($db, $data, $editorId, $genreId);
            return ['id' => $newBookId, 'action' => 'created'];
        }
    }

    /**
     * Inserisci libro e crea copie fisiche
     */
    private function insertBook(\mysqli $db, array $data, ?int $editorId, ?int $genreId): int
    {
        $hasTipoMedia = $this->hasTipoMediaColumn($db);
        $tipoMediaCol = $hasTipoMedia ? ', tipo_media' : '';
        $tipoMediaVal = $hasTipoMedia ? ', ?' : '';
        $hasDescPlain = $this->hasDescrizionePlainColumn($db);
        $descPlainCol = $hasDescPlain ? ', descrizione_plain' : '';
        $descPlainVal = $hasDescPlain ? ', ?' : '';
        // A flagged row is a book the library does NOT own. Writing the flag
        // without also suppressing the copies below would be self-erasing: the
        // availability recalculation at the end of this method clears the flag
        // the moment a copy exists.
        $wanted = \App\Support\BookVisibility::hasDesiderata($db) && !empty($data['is_desiderata']);
        $desiderataCol = $wanted ? ', is_desiderata' : '';
        $desiderataVal = $wanted ? ', 1' : '';
        // An imported holding is catalogued from birth, so it carries the same
        // stamp BookRepository::create() writes; a flagged row gets none.
        // Without it the row is invisible to everCatalogued(), and withdrawing
        // it later emits no OAI-PMH tombstone.
        [$cataloguedCol, $cataloguedVal] = \App\Support\BookVisibility::catalogueBirth($db, $wanted);

        $stmt = $db->prepare("
            INSERT INTO libri (
                isbn10, isbn13, ean, titolo, sottotitolo, anno_pubblicazione,
                lingua, edizione, numero_pagine, genere_id,
                descrizione{$descPlainCol}, formato{$tipoMediaCol}, prezzo, copie_totali, copie_disponibili,
                editore_id, collana, numero_serie, traduttore, illustratore, curatore, parole_chiave,
                classificazione_dewey, stato, created_at{$desiderataCol}{$cataloguedCol}
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?{$descPlainVal}, ?{$tipoMediaVal}, ?, ?, ?,
                ?, ?, ?, ?, ?, ?, ?,
                ?, 'disponibile', NOW(){$desiderataVal}{$cataloguedVal}
            )
        ");

        $isbn10 = !empty($data['isbn10']) ? $data['isbn10'] : null;
        $isbn13 = !empty($data['isbn13']) ? $data['isbn13'] : null;
        $ean = !empty($data['ean']) ? $data['ean'] : null;
        $titolo = $data['titolo'];
        $sottotitolo = !empty($data['sottotitolo']) ? $data['sottotitolo'] : null;
        $anno = !empty($data['anno_pubblicazione']) ? (int) $data['anno_pubblicazione'] : null;
        $lingua = !empty($data['lingua']) ? $data['lingua'] : 'italiano';
        $edizione = !empty($data['edizione']) ? $data['edizione'] : null;
        $pagine = !empty($data['numero_pagine']) ? (int) $data['numero_pagine'] : null;
        $descrizione = !empty($data['descrizione']) ? (string) $data['descrizione'] : null;
        // #10: keep descrizione_plain in step with descrizione so the search
        // index (COALESCE(descrizione_plain, descrizione)) never indexes a stale
        // projection. On INSERT the incoming value is authoritative (no prior
        // rich text to preserve, unlike the update path).
        $descrizionePlain = \App\Support\DescriptionText::toPlain($descrizione);
        $tipoMedia = $hasTipoMedia ? \App\Support\MediaLabels::resolveTipoMedia($data['formato'] ?? null, $data['tipo_media'] ?? null) : null;
        $formato = !empty($data['formato']) ? $data['formato'] : (empty($tipoMedia) || $tipoMedia === 'libro' ? 'cartaceo' : null);
        $prezzo = $data['prezzo'] ?? null;
        $copie = !empty($data['copie_totali']) ? (int) $data['copie_totali'] : 1;
        // Bounds checking to prevent DoS. #20: the previous cap of 100 silently
        // dropped copies on a cross-install migration (export writes the real
        // count); raise it to a still-DoS-safe ceiling and log when it bites so a
        // truncation is diagnosable rather than invisible.
        //
        // The "< 1 becomes 1" clamp is corrected for FLAGGED ROWS ONLY: an
        // exported request carries copie_totali = 0, and a numeric zero falling
        // through that clamp is what fabricates a physical copy and an inventory
        // code for a book the library does not own. Ordinary zero-copy imports
        // keep the existing behaviour on purpose.
        if ($wanted) {
            $copie = 0;
        } elseif ($copie < 1) {
            $copie = 1;
        } elseif ($copie > 2000) {
            \App\Support\SecureLogger::warning('CsvImportController: copie_totali troncato all\'import', [
                'titolo' => $titolo,
                'requested' => $copie,
                'capped_to' => 2000,
            ]);
            $copie = 2000;
        }
        $collana = !empty($data['collana']) ? $data['collana'] : null;
        $numeroSerie = trim((string) ($data['numero_serie'] ?? '')) !== '' ? $data['numero_serie'] : null;
        // #7: normalize free-text contributor columns like every other writer.
        $traduttore = !empty($data['traduttore']) ? \App\Support\AuthorNormalizer::normalizeStored((string) $data['traduttore']) : null;
        $illustratore = !empty($data['illustratore']) ? \App\Support\AuthorNormalizer::normalizeStored((string) $data['illustratore']) : null;
        $curatore = !empty($data['curatore']) ? \App\Support\AuthorNormalizer::normalizeStored((string) $data['curatore']) : null;
        $paroleChiave = !empty($data['parole_chiave'] ?? null) ? $data['parole_chiave'] : null;
        $dewey = !empty($data['classificazione_dewey'] ?? null) ? $data['classificazione_dewey'] : null;

        $params = [
            $isbn10, $isbn13, $ean, $titolo, $sottotitolo, $anno,
            $lingua, $edizione, $pagine, $genreId,
            $descrizione,
        ];
        if ($hasDescPlain) {
            $params[] = $descrizionePlain;
        }
        $params[] = $formato;
        if ($hasTipoMedia) {
            $params[] = $tipoMedia;
        }
        $params = array_merge($params, [
            $prezzo, $copie, $copie,
            $editorId, $collana, $numeroSerie, $traduttore, $illustratore, $curatore, $paroleChiave,
            $dewey,
        ]);

        $types = '';
        foreach ($params as $p) {
            if (is_int($p)) {
                $types .= 'i';
            } elseif (is_float($p)) {
                $types .= 'd';
            } else {
                $types .= 's';
            }
        }
        $stmt->bind_param($types, ...$params);

        $stmt->execute();
        $bookId = $db->insert_id;
        $stmt->close();
        if (!empty($data['isbn_set'])) {
            \App\Support\SetVolumeRow::store($db, (int) $bookId, (string) $data['isbn_set']);
        }
        $this->syncImportedSeries($db, $bookId, $collana, $numeroSerie);
        $this->syncPrimaryPublisherJunction($db, $bookId, $editorId);

        \App\Support\MediaDetails::importCell($db, (int) $bookId, (string) ($data['media_details'] ?? ''));

        // Genera copie fisiche nella tabella copie.
        // A request gets none: the whole point is that no copy exists yet. The
        // availability recalculation below still runs, so the row lands in a
        // consistent state (stato 'non_disponibile', zero counters).
        if (!$wanted) {
            $copyRepo = new \App\Models\CopyRepository($db);

            // Genera numero inventario base (usa ISBN se disponibile, altrimenti LIB-{id})
            $baseInventario = $isbn13 ?: ($isbn10 ?: "LIB-{$bookId}");

            // Batch: one prefix pre-load + one multi-row INSERT instead of two
            // queries per copy, so a large copie_totali doesn't flood the per-row
            // transaction with thousands of statements.
            $copyRepo->createManyForBook($bookId, $baseInventario, $copie, 'disponibile', __("Copia %d di %d"));
        }

        // Ricalcola disponibilità dopo aver creato le copie
        $integrity = new \App\Support\DataIntegrity($db);
        if (!$integrity->recalculateBookAvailability($bookId, insideTransaction: true)) {
            throw new \RuntimeException(__('Impossibile ricalcolare la disponibilità del libro importato'));
        }

        $activityAfter = \App\Support\ActivityLog::loadBookSnapshot($db, $bookId);
        \App\Support\ActivityLog::recordBookEvent(
            $db,
            $bookId,
            'inserimento',
            'import',
            'import.created',
            [],
            $activityAfter,
            bookTitle: (string) ($activityAfter['titolo'] ?? $titolo),
            source: $this->importSource
        );

        return $bookId;
    }

    /**
     * Scrape book data from online services
     * Uses hooks system for scraping to avoid hardcoded localhost dependencies
     */
    private function scrapeBookData(string $isbn): array
    {
        // Single attempt during bulk import: retries with exponential backoff
        // (up to ~24s/book) are what pushed chunk requests past the timeout.
        return \App\Support\ScrapingService::scrapeBookData($isbn, 1, 'CSV Import');
    }

    /**
     * Download a scraped cover and return the local path to store ('' when the
     * download produced no file). On its own so the enrichment rules can be
     * exercised without a network.
     */
    protected function downloadScrapedCover(string $imageUrl): string
    {
        $coverData = (new \App\Controllers\CoverController())->downloadFromUrl($imageUrl);
        return $coverData['file_url'];
    }

    /**
     * Enrich book with scraped data
     *
     * #380: scraping only ever FILLS what the CSV left empty, but on an
     * EXISTING book an empty CSV cell may mean "family unchecked → preserve" —
     * without the gate below the scraper would overwrite a field the user
     * explicitly excluded. Each fill is therefore additionally gated on the
     * field's update family; created books always accept every enrichment.
     *
     * @param array<string,bool> $updateFields
     */
    private function enrichBookWithScrapedData(\mysqli $db, int $bookId, array $csvData, array $scrapedData, array $updateFields = [], string $action = 'created'): void
    {
        $allow = static function (string $family) use ($updateFields, $action): bool {
            return $action === 'created' || (bool) ($updateFields[$family] ?? true);
        };
        $activityBefore = \App\Support\ActivityLog::loadBookSnapshot($db, $bookId);
        $updates = [];
        $params = [];
        $types = '';

        // Copertina — download locally, never store remote URLs
        // The CSV cell being empty is not enough on an existing book: it may
        // already have a cover (uploaded by hand, or from an earlier import),
        // and scraping only ever fills what is missing.
        $hasCover = false;
        if ($action !== 'created') {
            $coverStmt = $db->prepare("SELECT 1 FROM libri WHERE id = ? AND deleted_at IS NULL AND copertina_url IS NOT NULL AND copertina_url <> '' LIMIT 1");
            $coverStmt->bind_param('i', $bookId);
            $coverStmt->execute();
            $hasCover = $coverStmt->get_result()->fetch_row() !== null;
            $coverStmt->close();
        }
        if (!$hasCover && empty($csvData['copertina_url']) && !empty($scrapedData['image'])) {
            try {
                $coverUrl = $this->downloadScrapedCover((string) $scrapedData['image']);
                if ($coverUrl !== '') {
                    $updates[] = 'copertina_url = ?';
                    $params[] = $coverUrl;
                    $types .= 's';
                }
            } catch (\Throwable $e) {
                error_log("[CSV Import] Cover download failed for book $bookId: " . $e->getMessage());
            }
        }

        // Descrizione
        if ($allow('description') && empty($csvData['descrizione']) && !empty($scrapedData['description'])) {
            $scrapedDescription = (string) $scrapedData['description'];
            $updates[] = 'descrizione = ?';
            $params[] = $scrapedDescription;
            $types .= 's';
            // Keep the search projection synchronized just like createBook()
            // and updateBook(). Otherwise an existing descrizione_plain wins
            // the SearchIndexBuilder COALESCE and keeps indexing stale text.
            if ($this->hasDescrizionePlainColumn($db)) {
                $updates[] = 'descrizione_plain = ?';
                $params[] = \App\Support\DescriptionText::toPlain($scrapedDescription);
                $types .= 's';
            }
        }

        // Sottotitolo
        if ($allow('sottotitolo') && empty($csvData['sottotitolo']) && !empty($scrapedData['subtitle'])) {
            $updates[] = 'sottotitolo = ?';
            $params[] = $scrapedData['subtitle'];
            $types .= 's';
        }

        // Prezzo — don't use empty() as it discards valid 0.00 prices
        if ($allow('prezzo') && ($csvData['prezzo'] === null || $csvData['prezzo'] === '') && !empty($scrapedData['price'])) {
            $priceClean = preg_replace('/[^0-9,.]/', '', $scrapedData['price']);
            $priceClean = str_replace(',', '.', $priceClean);
            if (is_numeric($priceClean)) {
                $updates[] = 'prezzo = ?';
                $params[] = (float) $priceClean;
                $types .= 'd';
            }
        }

        // Pagine
        if ($allow('pagine') && empty($csvData['numero_pagine']) && !empty($scrapedData['pages'])) {
            $pagesClean = preg_replace('/[^0-9]/', '', $scrapedData['pages']);
            if (is_numeric($pagesClean)) {
                $updates[] = 'numero_pagine = ?';
                $params[] = (int) $pagesClean;
                $types .= 'i';
            }
        }

        // Classificazione Dewey
        if ($allow('dewey') && empty($csvData['classificazione_dewey'] ?? null) && !empty($scrapedData['classificazione_dewey'] ?? null)) {
            // Validate Dewey format: 3 digits optionally followed by a decimal
            // point and up to 12 digits (DDC 23 numbers such as 973.0496073).
            $deweyCode = trim((string) $scrapedData['classificazione_dewey']);
            if (preg_match('/^[0-9]{3}(\.[0-9]{1,12})?$/', $deweyCode)) {
                $updates[] = 'classificazione_dewey = ?';
                $params[] = $deweyCode;
                $types .= 's';
            }
        }

        // Anno pubblicazione
        if ($allow('anno') && empty($csvData['anno_pubblicazione'] ?? null) && !empty($scrapedData['year'] ?? null)) {
            $yearClean = preg_replace('/[^0-9]/', '', (string) $scrapedData['year']);
            if (is_numeric($yearClean) && strlen($yearClean) === 4) {
                $updates[] = 'anno_pubblicazione = ?';
                $params[] = (int) $yearClean;
                $types .= 'i';
            }
        }

        // Lingua
        if ($allow('lingua') && empty($csvData['lingua'] ?? null) && !empty($scrapedData['language'] ?? null)) {
            $updates[] = 'lingua = ?';
            $params[] = $scrapedData['language'];
            $types .= 's';
        }

        // Parole chiave
        if ($allow('keywords') && empty($csvData['parole_chiave'] ?? null) && !empty($scrapedData['keywords'] ?? null)) {
            $updates[] = 'parole_chiave = ?';
            // Normalize keywords: handle both string and array formats
            $keywords = $scrapedData['keywords'];
            $params[] = is_array($keywords) ? implode(', ', $keywords) : $keywords;
            $types .= 's';
        }

        // Update libro if we have data
        if (!empty($updates)) {
            $sql = "UPDATE libri SET " . implode(', ', $updates) . ", updated_at = NOW() WHERE id = ? AND deleted_at IS NULL";
            $params[] = $bookId;
            $types .= 'i';

            $stmt = $db->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $stmt->close();
        }

        // Add authors if missing
        if ($allow('authors') && empty($csvData['autori']) && !empty($scrapedData['authors'])) {
            $order = 1;
            foreach ($scrapedData['authors'] as $authorName) {
                $authorName = trim($authorName);
                if (empty($authorName))
                    continue;

                $authorResult = $this->getOrCreateAuthor($db, $authorName);
                $authorId = $authorResult['id'];

                // Check if already linked
                // libri_autori has a composite PK (libro_id, autore_id, ruolo) —
                // no `id` column: selecting it made this whole branch throw the
                // first time scraping tried to add an author (pre-existing bug,
                // surfaced by the #380 gate test).
                $checkStmt = $db->prepare("SELECT 1 FROM libri_autori WHERE libro_id = ? AND autore_id = ? LIMIT 1");
                $checkStmt->bind_param('ii', $bookId, $authorId);
                $checkStmt->execute();
                if ($checkStmt->get_result()->num_rows === 0) {
                    $linkStmt = $db->prepare("INSERT INTO libri_autori (libro_id, autore_id, ruolo, ordine_credito) VALUES (?, ?, 'principale', ?)");
                    $linkStmt->bind_param('iii', $bookId, $authorId, $order);
                    $linkStmt->execute();
                    $linkStmt->close();
                }
                $checkStmt->close();
                $order++;
            }
        }

        // Add publisher if missing
        if ($allow('publisher') && empty($csvData['editore']) && !empty($scrapedData['publisher'])) {
            $publisherResult = $this->getOrCreatePublisher($db, $scrapedData['publisher']);
            $editorId = $publisherResult['id'];

            $stmt = $db->prepare("UPDATE libri SET editore_id = ?, updated_at = NOW() WHERE id = ? AND deleted_at IS NULL");
            $stmt->bind_param('ii', $editorId, $bookId);
            $stmt->execute();
            $stmt->close();
            $this->syncPrimaryPublisherJunction($db, $bookId, $editorId);
        }

        $activityAfter = \App\Support\ActivityLog::loadBookSnapshot($db, $bookId);
        if ($activityBefore !== $activityAfter) {
            \App\Support\ActivityLog::recordBookEvent(
                $db,
                $bookId,
                'aggiornamento',
                'enrich',
                'enrich.updated',
                $activityBefore,
                $activityAfter,
                bookTitle: (string) ($activityAfter['titolo'] ?? $activityBefore['titolo'] ?? ''),
                source: 'csv_scraping'
            );
        }
    }
}
