<?php
declare(strict_types=1);

namespace App\Support;

use TCPDF;
use mysqli;
use App\Models\LoanRepository;

/**
 * Helper class for generating PDF receipts for loans
 *
 * Generates professional A4 PDF documents with library branding,
 * loan details, book information, and user data.
 */
class LoanPdfGenerator
{
    protected mysqli $db;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    /**
     * Generate PDF receipt for a loan
     *
     * @param int $loanId Loan ID
     * @return string PDF binary content
     * @throws \Exception If loan not found
     */
    public function generate(int $loanId): string
    {
        // 1. Load loan data with all related information
        $repo = new LoanRepository($this->db);
        $loan = $repo->getById($loanId);

        if (!$loan) {
            throw new \Exception(__('Prestito non trovato'));
        }

        return $this->generateFromLoan($loan);
    }

    /** Render the same loan snapshot used for authorization or email delivery. */
    public function generateFromLoan(array $loan): string
    {
        // 2. Get library settings
        $appName = ConfigStore::get('app.name', 'Biblioteca');
        $logoPath = $this->resolveLogoPath();

        // 3. Initialize TCPDF with A4 portrait
        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);

        // 4. Configure document metadata and settings
        $this->configurePdf($pdf, $appName);

        // 5. Add page
        $pdf->AddPage();

        // 6. Render content sections
        $this->renderHeader($pdf, $appName, $logoPath);
        $this->renderLoanDetails($pdf, $loan);
        $this->renderFooter($pdf);

        // 7. Return PDF as binary string
        return $pdf->Output('', 'S');
    }

    /**
     * Configure PDF document metadata and settings
     */
    protected function configurePdf(TCPDF $pdf, string $appName): void
    {
        // Document metadata
        $pdf->SetCreator($appName);
        $pdf->SetAuthor($appName);
        $pdf->SetTitle(__('Ricevuta Prestito'));
        $pdf->SetSubject(__('Ricevuta di prestito bibliotecario'));

        // Remove default header/footer
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        // Set margins (15mm all around)
        $pdf->SetMargins(15, 15, 15);
        $pdf->SetAutoPageBreak(true, 15);
    }

    /**
     * Resolve absolute path to library logo
     *
     * @return string|null Absolute path to logo file, or null if not found
     */
    protected function resolveLogoPath(): ?string
    {
        $logoRelative = Branding::fullLogo(); // e.g., '/assets/brand/logo.png'

        // Absolute URLs are passed on: renderHeader() fetches them through SsrfGuard
        if ($logoRelative && preg_match('/^https?:\/\//i', $logoRelative)) {
            return $logoRelative;
        }

        $publicDir = realpath(__DIR__ . '/../../public');

        if ($logoRelative && $publicDir) {
            $logoAbsolute = $publicDir . $logoRelative;
            if (file_exists($logoAbsolute)) {
                return $logoAbsolute;
            }
        }

        return null;
    }

    /**
     * Whether TCPDF can write image bytes passed as '@...' into its cache folder.
     * When it cannot, TCPDF::Error() destroys the document, so the caller must
     * leave the image out rather than hand it over.
     */
    protected static function tcpdfCanStoreImage(string $cacheDir): bool
    {
        return $cacheDir !== '' && is_dir($cacheDir) && is_writable($cacheDir);
    }

    /**
     * Render PDF header with logo and library name
     */
    protected function renderHeader(TCPDF $pdf, string $appName, ?string $logoPath, ?string $documentTitle = null): void
    {
        // Logo (scaled to fit max 60x25mm)
        if ($logoPath) {
            $imageInfo = false;
            $imageSource = $logoPath;
            if (preg_match('/^https?:\/\//i', $logoPath)) {
                // A remote logo is fetched here, through SsrfGuard (every
                // redirect hop validated, connection pinned to a public IP),
                // and handed to TCPDF as bytes. TCPDF's own fetcher follows
                // redirects to any host (PKSA-2q83-1815-s24b), so it is never
                // given a URL. Only JPEG and PNG: what TCPDF reads from memory.
                $fetched = SsrfGuard::fetchImage($logoPath, 2 * 1024 * 1024);
                $reason = null;
                if ($fetched === null) {
                    $reason = 'not fetched';
                } elseif (!in_array($fetched[1], ['image/jpeg', 'image/png'], true)) {
                    $reason = 'type ' . $fetched[1] . ' (JPEG or PNG only)';
                } elseif (!self::tcpdfCanStoreImage(defined('K_PATH_CACHE') ? (string) K_PATH_CACHE : sys_get_temp_dir())) {
                    // TCPDF writes '@' bytes to its cache folder first; if it cannot,
                    // Error() destroys the whole document. Leave the logo out instead.
                    $reason = 'TCPDF cache folder not writable';
                } else {
                    $imageInfo = @getimagesizefromstring($fetched[0]);
                    $imageSource = '@' . $fetched[0];
                }
                if ($reason !== null) {
                    // Only the host: the path or query of a logo URL may carry a token.
                    SecureLogger::warning('Receipt logo left out: remote logo not usable', [
                        'host' => (string) parse_url($logoPath, PHP_URL_HOST),
                        'reason' => $reason,
                    ]);
                }
            } else {
                $imageInfo = @getimagesize($logoPath);
            }
            if ($imageInfo && $imageInfo[0] > 0 && $imageInfo[1] > 0) {
                $width = $imageInfo[0];
                $height = $imageInfo[1];
                $aspectRatio = $width / $height;

                // Calculate scaled dimensions
                if ($aspectRatio > 2.4) {
                    // Wide logo
                    $logoWidth = 60;
                    $logoHeight = 60 / $aspectRatio;
                } else {
                    // Square/tall logo
                    $logoHeight = 25;
                    $logoWidth = 25 * $aspectRatio;
                }

                $logoX = (210 - $logoWidth) / 2; // Center on A4 page
                $pdf->Image($imageSource, $logoX, 15, $logoWidth, $logoHeight, '', '', '', false, 300, '', false, false, 0);
                $pdf->SetY(15 + $logoHeight + 5);
            } else {
                $pdf->SetY(15);
            }
        } else {
            $pdf->SetY(15);
        }

        // Library name (centered, bold, large)
        $pdf->SetFont('dejavusans', 'B', 18);
        $pdf->Cell(0, 10, $appName, 0, 1, 'C');

        // Document title (centered, regular, medium)
        $pdf->SetFont('dejavusans', '', 14);
        $pdf->Cell(0, 8, $documentTitle ?? __('Ricevuta di Prestito'), 0, 1, 'C');

        // Separator line
        $pdf->Ln(3);
        $pdf->SetLineWidth(0.5);
        $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
        $pdf->Ln(5);
    }

    /**
     * Render loan details in organized sections
     */
    private function renderLoanDetails(TCPDF $pdf, array $loan): void
    {
        $pdf->SetFont('dejavusans', '', 10);

        // Section 1: Loan Information
        $this->renderSection($pdf, __('Informazioni Prestito'), [
            __('ID Prestito:') => $loan['id'],
            __('Data Prestito:') => format_date($loan['data_prestito'], false, '/'),
            __('Data Scadenza:') => format_date($loan['effective_due_at'] ?? $loan['data_scadenza'], false, '/'),
            __('Stato:') => $this->translateStatus($loan['stato']),
        ]);

        $pdf->Ln(3);

        // Section 2: Book Information. Subtitle and per-copy inventory code are
        // conditional: not every book has a subtitle, and a loan predating the
        // copy-tracking work (or on an unnumbered copy) has no numero_inventario.
        $bookFields = [
            __('Titolo:') => $loan['libro'] ?? __('Non disponibile'),
        ];
        if (!empty($loan['libro_sottotitolo'])) {
            $bookFields[__('Sottotitolo:')] = $loan['libro_sottotitolo'];
        }
        $bookFields[__('Autori:')] = $loan['autori'] ?? __('Non specificato');
        $bookFields[__('ISBN:')] = $loan['isbn13'] ?? $loan['isbn10'] ?? __('Non disponibile');
        if (!empty($loan['copia_inventario'])) {
            $bookFields[__('Codice copia:')] = $loan['copia_inventario'];
        }
        $this->renderSection($pdf, __('Dettagli Libro'), $bookFields);

        $pdf->Ln(3);

        // Section 3: User Information
        $userFields = [
            __('Nome:') => $loan['utente'] ?? __('Non disponibile'),
        ];
        if (!empty($loan['utente_tessera'])) {
            $userFields[__('Codice Tessera:')] = $loan['utente_tessera'];
        }
        if (!empty($loan['utente_email'])) {
            $userFields[__('Email:')] = $loan['utente_email'];
        }
        if (!empty($loan['utente_telefono'])) {
            $userFields[__('Telefono:')] = $loan['utente_telefono'];
        }
        if (!empty($loan['utente_indirizzo'])) {
            $userFields[__('Indirizzo:')] = $loan['utente_indirizzo'];
        }
        $this->renderSection($pdf, __('Dati Utente'), $userFields);

        $pdf->Ln(3);

        // Section 4: Notes (if present)
        if (!empty($loan['note'])) {
            $this->renderSection($pdf, __('Note'), [
                '' => $loan['note']
            ]);
        }
    }

    /**
     * Render a section with title and field-value pairs
     */
    protected function renderSection(TCPDF $pdf, string $title, array $fields): void
    {
        // Section title (gray background)
        $pdf->SetFont('dejavusans', 'B', 12);
        $pdf->SetFillColor(240, 240, 240);
        $pdf->Cell(0, 8, $title, 0, 1, 'L', true);
        $pdf->Ln(2);

        // Fields (label: value pairs)
        $pdf->SetFont('dejavusans', '', 10);
        foreach ($fields as $label => $value) {
            if ($label === '') {
                // Special case: no label (e.g., notes)
                $pdf->MultiCell(0, 5, (string)$value, 0, 'L');
            } else {
                // Label in first column (60mm), value in remaining space
                $pdf->Cell(60, 6, $label, 0, 0, 'L');
                $pdf->MultiCell(0, 6, (string)$value, 0, 'L');
            }
        }
    }

    /**
     * Render PDF footer with generation timestamp
     */
    protected function renderFooter(TCPDF $pdf): void
    {
        $pdf->Ln(10);

        // Separator line
        $pdf->SetLineWidth(0.3);
        $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
        $pdf->Ln(3);

        // Generation timestamp (centered, small, gray)
        $pdf->SetFont('dejavusans', 'I', 8);
        $pdf->SetTextColor(128, 128, 128);
        $tz = ConfigStore::get('app.timezone', 'Europe/Rome');
        try {
            $timezone = new \DateTimeZone($tz);
        } catch (\Throwable $e) {
            $timezone = new \DateTimeZone('Europe/Rome');
        }
        $now = new \DateTime('now', $timezone);
        $generatedAt = __('Documento generato il %s alle %s', format_date($now->format('Y-m-d'), false, '/'), $now->format('H:i'));
        $pdf->Cell(0, 5, $generatedAt, 0, 1, 'C');
    }

    /**
     * Translate loan status to localized string
     */
    private function translateStatus(string $status): string
    {
        return translate_loan_status($status);
    }
}
