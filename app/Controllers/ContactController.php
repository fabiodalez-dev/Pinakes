<?php

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Support\ClientIpResolver;
use App\Support\ConfigStore;
use App\Support\RouteTranslator;
use App\Support\SecureLogger;
use ReCaptcha\ReCaptcha;

class ContactController
{
    /**
     * Transport for the reCAPTCHA verifier. Null means the library's own POST
     * to Google, which is what production uses; a test injects a fake, as the
     * desiderata plugin allows for its donation form.
     */
    private ?\ReCaptcha\RequestMethod $recaptchaTransport = null;

    public function setRecaptchaTransport(?\ReCaptcha\RequestMethod $transport): void
    {
        $this->recaptchaTransport = $transport;
    }

    public function showPage(Request $request, Response $response, mixed $container = null): Response
    {
        $config = ConfigStore::get('contacts', []);

        $title = $config['page_title'] ?? 'Contattaci';
        $content = $config['page_content'] ?? '';
        $contactEmail = $config['contact_email'] ?? '';
        $contactPhone = $config['contact_phone'] ?? '';
        $googleMapsEmbed = $config['google_maps_embed'] ?? '';
        $privacyText = $config['privacy_text'] ?? '';
        $recaptchaSiteKey = $config['recaptcha_site_key'] ?? '';
        // The page's own text, not the site description every page falls back to.
        $seoDescription = \App\Support\HtmlHelper::metaExcerpt((string) $content);

        ob_start();
        include __DIR__ . '/../Views/frontend/contact.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    public function submitForm(Request $request, Response $response, \mysqli $db): Response
    {
        $rawBody = $request->getParsedBody();
        $data = is_array($rawBody) ? $rawBody : [];
        // The form is anonymous: a field sent as an array (nome[]=x) is not a
        // name. Read as empty, it fails the validation below instead of
        // reaching trim() as an array, which is a TypeError and a 500.
        $field = static fn (string $name): string => is_scalar($data[$name] ?? null) ? trim((string) $data[$name]) : '';
        // Behind a trusted proxy REMOTE_ADDR is the proxy for every visitor.
        $ipAddress = $this->resolveClientIp($request);

        // Validazione CSRF
        // CSRF validated by CsrfMiddleware

        // Validazione ReCAPTCHA v3
        // ConfigStore hands the secret already decrypted (it is stored
        // encrypted; clear text saved by an older release reads the same).
        $config = ConfigStore::get('contacts', []);
        $recaptchaSecret = $config['recaptcha_secret_key'] ?? '';

        if (!empty($recaptchaSecret)) {
            $recaptchaToken = $field('recaptcha_token');

            if ($recaptchaToken === '') {
                return $response
                    ->withHeader('Location', RouteTranslator::route('contact') . '?error=recaptcha')
                    ->withStatus(302);
            }

            $recaptcha = new ReCaptcha($recaptchaSecret, $this->recaptchaTransport);
            $resp = $recaptcha->setExpectedAction('contact_form')
                ->setScoreThreshold(0.5)
                ->verify($recaptchaToken, $ipAddress !== 'unknown' ? $ipAddress : '');

            if (!$resp->isSuccess()) {
                return $response
                    ->withHeader('Location', RouteTranslator::route('contact') . '?error=recaptcha')
                    ->withStatus(302);
            }
        }

        // Validazione campi
        $nome = $field('nome');
        $cognome = $field('cognome');
        $email = $field('email');
        $telefono = $field('telefono');
        $indirizzo = $field('indirizzo');
        $messaggio = $field('messaggio');
        $privacyAccepted = isset($data['privacy']) ? 1 : 0;

        if ($nome === '' || $cognome === '' || $email === '' || $messaggio === '') {
            return $response
                ->withHeader('Location', RouteTranslator::route('contact') . '?error=required')
                ->withStatus(302);
        }

        // The sizes of the contact_messages columns. Checked here because the
        // connection is strict: a longer value is not truncated, it is an
        // exception — and the message has no column limit of its own short of
        // 64 KB, which is not a contact message.
        if (
            mb_strlen($nome) > 100
            || mb_strlen($cognome) > 100
            || mb_strlen($email) > 255
            || mb_strlen($telefono) > 50
            || mb_strlen($indirizzo) > 500
            || mb_strlen($messaggio) > 10000
        ) {
            return $response
                ->withHeader('Location', RouteTranslator::route('contact') . '?error=length')
                ->withStatus(302);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $response
                ->withHeader('Location', RouteTranslator::route('contact') . '?error=email')
                ->withStatus(302);
        }

        if (!$privacyAccepted) {
            return $response
                ->withHeader('Location', RouteTranslator::route('contact') . '?error=privacy')
                ->withStatus(302);
        }

        // Salva nel database
        $storedIp = $ipAddress !== 'unknown' ? substr($ipAddress, 0, 45) : '';
        $userAgent = mb_substr($request->getHeaderLine('User-Agent'), 0, 1000);

        $stmt = $db->prepare("
            INSERT INTO contact_messages
            (nome, cognome, email, telefono, indirizzo, messaggio, privacy_accepted, ip_address, user_agent)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $stmt->bind_param(
            'sssssssss',
            $nome,
            $cognome,
            $email,
            $telefono,
            $indirizzo,
            $messaggio,
            $privacyAccepted,
            $storedIp,
            $userAgent
        );

        if (!$stmt->execute()) {
            $stmt->close();
            return $response
                ->withHeader('Location', RouteTranslator::route('contact') . '?error=db')
                ->withStatus(302);
        }

        $messageId = (int) $db->insert_id;
        $stmt->close();

        // Invia email di notifica all'admin
        $this->sendNotificationEmail($nome, $cognome, $email, $telefono, $indirizzo, $messaggio, $messageId);

        // Crea notifica in-app per l'admin
        $this->createInAppNotification($nome, $cognome, $email, $messageId, $db);

        return $response
            ->withHeader('Location', RouteTranslator::route('contact') . '?success=1')
            ->withStatus(302);
    }

    private function resolveClientIp(Request $request): string
    {
        $headers = [];
        foreach (['X-Forwarded-For', 'X-Real-IP', 'CF-Connecting-IP', 'True-Client-IP', 'X-Client-IP'] as $name) {
            $headers[$name] = $request->getHeaderLine($name);
        }

        return ClientIpResolver::resolve((string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''), $headers);
    }

    private function sendNotificationEmail(
        string $nome,
        string $cognome,
        string $email,
        string $telefono,
        string $indirizzo,
        string $messaggio,
        int $messageId
    ): void {
        try {
            $config = ConfigStore::get('contacts', []);
            $notificationEmail = $config['notification_email'] ?? '';

            if (empty($notificationEmail)) {
                return;
            }

            $appName = ConfigStore::get('app.name', 'Biblioteca');
            $nomeSafe = $this->sanitizeMailField($nome);
            $cognomeSafe = $this->sanitizeMailField($cognome);
            $emailSafe = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
            $telefonoSafe = htmlspecialchars($this->sanitizeMailField($telefono), ENT_QUOTES, 'UTF-8');
            $indirizzoSafe = htmlspecialchars($this->sanitizeMailField($indirizzo), ENT_QUOTES, 'UTF-8');
            $appNameSafe = $this->sanitizeMailField($appName);

            $subject = "Nuovo messaggio da {$nomeSafe} {$cognomeSafe} - {$appNameSafe}";

            $body = "
                <h2>Nuovo messaggio di contatto</h2>
                <p><strong>Da:</strong> " . htmlspecialchars($nomeSafe . ' ' . $cognomeSafe, ENT_QUOTES, 'UTF-8') . "</p>
                <p><strong>Email:</strong> " . ($emailSafe !== '' ? '<a href=\'mailto:' . htmlspecialchars($emailSafe, ENT_QUOTES, 'UTF-8') . '\'>' . htmlspecialchars($emailSafe, ENT_QUOTES, 'UTF-8') . '</a>' : 'N/D') . "</p>
                " . (!empty($telefonoSafe) ? "<p><strong>Telefono:</strong> {$telefonoSafe}</p>" : "") . "
                " . (!empty($indirizzoSafe) ? "<p><strong>Indirizzo:</strong> {$indirizzoSafe}</p>" : "") . "
                <p><strong>Messaggio:</strong></p>
                <p>" . nl2br(htmlspecialchars($messaggio, ENT_QUOTES, 'UTF-8')) . "</p>
                <hr>
                <p><small>Messaggio ID: #" . htmlspecialchars((string) $messageId, ENT_QUOTES, 'UTF-8') . "</small></p>
            ";

            $mailer = new \App\Support\Mailer();
            $mailer->send($notificationEmail, $subject, $body);

        } catch (\Throwable $e) {
            SecureLogger::error('Errore invio email contatto: ' . $e->getMessage());
        }
    }

    private function createInAppNotification(
        string $nome,
        string $cognome,
        string $email,
        int $messageId,
        \mysqli $db
    ): void {
        try {
            $notificationService = new \App\Support\NotificationService($db);
            $notificationService->notifyNewContactMessage(
                $messageId,
                $this->sanitizeMailField($nome . ' ' . $cognome),
                $this->sanitizeMailField($email)
            );
        } catch (\Throwable $e) {
            SecureLogger::error('Errore creazione notifica in-app: ' . $e->getMessage());
        }
    }

    private function sanitizeMailField(string $value): string
    {
        $clean = str_replace(["\r", "\n"], ' ', $value);
        return trim($clean);
    }
}
