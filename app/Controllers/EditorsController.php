<?php
declare(strict_types=1);

namespace App\Controllers;

use mysqli;
use App\Support\DbAtomic;
use App\Support\PublisherProfile;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class EditorsController
{
    private function sanitizeWebsiteUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            $url = 'https://' . ltrim($url, '/');
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                return '';
            }
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }
        return $url;
    }
    public function index(Request $request, Response $response, mysqli $db): Response
    {
        $repo = new \App\Models\PublisherRepository($db);
        $editori = $repo->listBasic();
        ob_start();
        $data = ['editori' => $editori];
        // extract(['editori'=>$editori]); 
        require __DIR__ . '/../Views/editori/index.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function show(Request $request, Response $response, mysqli $db, int $id): Response
    {
        $publisherRepo = new \App\Models\PublisherRepository($db);
        $authorRepo = new \App\Models\AuthorRepository($db);

        $editore = $publisherRepo->getById($id);
        if (!$editore) {
            return $response->withStatus(404);
        }

        $libri = $publisherRepo->getBooksByPublisherId($id);
        $autori = $publisherRepo->getAuthorsByPublisherId($id);

        ob_start();
        $data = ['editore' => $editore, 'libri' => $libri, 'autori' => $autori];
        // extract($data);
        require __DIR__ . '/../Views/editori/scheda_editore.php';
        $content = ob_get_clean();

        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();

        $response->getBody()->write($html);
        return $response;
    }

    /** Session key of the values an operator typed into a form that was refused. */
    private const FORM_OLD_KEY = 'publisher_form_old';

    /** Column widths of `editori` (indirizzo is TEXT: no limit worth enforcing here). */
    private const FIELD_LIMITS = [
        'nome' => 255,
        'sito_web' => 255,
        'email' => 255,
        'telefono' => 20,
        'referente_nome' => 100,
        'referente_telefono' => 20,
        'referente_email' => 255,
        'codice_fiscale' => 16,
        'public_description' => 4000,
    ];

    private const FIELDS = [
        'public_description',
        'nome', 'sito_web', 'email', 'telefono', 'indirizzo',
        'referente_nome', 'referente_telefono', 'referente_email', 'codice_fiscale',
    ];

    /**
     * The text fields of the form, trimmed, exactly as typed.
     *
     * @param array<array-key, mixed> $data
     * @return array<string, string>
     */
    private function typedFields(array $data): array
    {
        $typed = [];
        foreach (self::FIELDS as $field) {
            $value = $data[$field] ?? '';
            $typed[$field] = is_scalar($value) ? trim((string) $value) : '';
        }
        return $typed;
    }

    /**
     * Validate what was typed. A value that does not fit is an error for the
     * operator to fix: it is never shortened or dropped on the way to the
     * database, because the repository rewrites every column on each save.
     *
     * @param array<string, string> $typed
     * @return array{0: array<string, string>, 1: ?string} the payload for the repository and the error, if any
     */
    private function validatePublisher(array $typed): array
    {
        if ($typed['nome'] === '') {
            return [$typed, __('Il nome dell\'editore è obbligatorio.')];
        }
        foreach (['email', 'referente_email'] as $field) {
            if ($typed[$field] !== '' && filter_var($typed[$field], FILTER_VALIDATE_EMAIL) === false) {
                return [$typed, __('Indirizzo email non valido.')];
            }
        }
        $payload = $typed;
        $payload['sito_web'] = $this->sanitizeWebsiteUrl($typed['sito_web']);
        $payload['codice_fiscale'] = strtoupper($typed['codice_fiscale']);
        foreach (self::FIELD_LIMITS as $field => $max) {
            if (mb_strlen($payload[$field]) > $max) {
                return [$typed, __('Controlla i dati inseriti: un valore non è valido o è troppo lungo.')];
            }
        }
        return [$payload, null];
    }

    /**
     * Refuse a submission: tell the operator and keep what they typed for the
     * form they are sent back to.
     *
     * @param array<string, string> $typed
     */
    private function refuse(string $message, array $typed, ?int $id): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION['error_message'] = $message;
        $_SESSION[self::FORM_OLD_KEY] = ['id' => $id, 'fields' => $typed];
    }

    /**
     * The values typed into the refused form for this publisher (null id: the
     * create form), consumed on read so a later visit shows the stored record.
     *
     * @return array<string, string>
     */
    private function takeTypedFields(?int $id): array
    {
        $old = $_SESSION[self::FORM_OLD_KEY] ?? null;
        unset($_SESSION[self::FORM_OLD_KEY]);
        if (!is_array($old) || ($old['id'] ?? null) !== $id || !is_array($old['fields'] ?? null)) {
            return [];
        }
        return $this->typedFields($old['fields']);
    }

    private function publisherSubmission(Request $request, array $data, array $typed): array
    {
        [$payload, $error] = $this->validatePublisher($typed);
        $logo = null;
        if ($error === null && array_key_exists('public_description', $data)) {
            try {
                $logo = PublisherProfile::thumbnail($request->getUploadedFiles()['publisher_logo'] ?? null, isset($data['remove_logo']));
            } catch (\Throwable $e) {
                $error = __('Immagine non valida');
            }
        }
        return [$payload, $error, $logo];
    }

    private function isDuplicateKey(\Throwable $e, mysqli $db): bool
    {
        return ($e instanceof \mysqli_sql_exception && (int) $e->getCode() === 1062) || $db->errno === 1062;
    }

    public function createForm(Request $request, Response $response, ?mysqli $db = null): Response
    {
        // Values typed into a refused submission; empty on a fresh form.
        $editore = $this->takeTypedFields(null);
        ob_start();
        require __DIR__ . '/../Views/editori/crea_editore.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function store(Request $request, Response $response, mysqli $db): Response
    {
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware
        $typed = $this->typedFields($data);
        [$payload, $error, $logo] = $this->publisherSubmission($request, $data, $typed);
        if ($error !== null) {
            $this->refuse($error, $typed, null);
            return $response->withHeader('Location', url('/admin/publishers/create'))->withStatus(302);
        }
        $repo = new \App\Models\PublisherRepository($db);
        try {
            if (array_key_exists('public_description', $data)) {
                DbAtomic::run($db, static function () use ($db, $repo, $payload, $logo): void {
                    $id = $repo->create($payload);
                    PublisherProfile::save($db, $id, $payload['public_description'], $logo);
                }, 'PublisherProfile');
            } else {
                $repo->create($payload);
            }
        } catch (\Throwable $e) {
            // Never log the raw message: a duplicate-key error quotes the
            // offending value, which can be a contact email or a tax code.
            \App\Support\SecureLogger::error('EditorsController::store error', [
                'exception' => get_class($e),
                'code' => $e->getCode(),
            ]);
            // codice_fiscale is the only UNIQUE column of `editori`.
            $this->refuse(
                $this->isDuplicateKey($e, $db)
                    ? __('Codice fiscale già registrato')
                    : __('Impossibile creare l\'editore. Riprova più tardi.'),
                $typed,
                null
            );
            return $response->withHeader('Location', url('/admin/publishers/create'))->withStatus(302);
        }
        return $response->withHeader('Location', url('/admin/publishers'))->withStatus(302);
    }

    public function editForm(Request $request, Response $response, mysqli $db, int $id): Response
    {
        $repo = new \App\Models\PublisherRepository($db);
        $editore = $repo->getById($id);
        if (!$editore) {
            return $response->withStatus(404);
        }
        // A refused submission comes back with what the operator typed.
        $editore = array_merge($editore, PublisherProfile::read($db, $id), $this->takeTypedFields($id));
        ob_start();
        $data = ['editore' => $editore];
        // extract(['editore'=>$editore]); 
        require __DIR__ . '/../Views/editori/modifica_editore.php';
        $content = ob_get_clean();
        ob_start();
        require __DIR__ . '/../Views/layout.php';
        $html = ob_get_clean();
        $response->getBody()->write($html);
        return $response;
    }

    public function update(Request $request, Response $response, mysqli $db, int $id): Response
    {
        $data = (array) $request->getParsedBody();
        // CSRF validated by CsrfMiddleware
        $typed = $this->typedFields($data);
        [$payload, $error, $logo] = $this->publisherSubmission($request, $data, $typed);
        if ($error !== null) {
            $this->refuse($error, $typed, $id);
            return $response->withHeader('Location', url('/admin/publishers/edit/' . $id))->withStatus(302);
        }
        $repo = new \App\Models\PublisherRepository($db);
        $threw = false;
        $duplicate = false;
        try {
            // The rename and the linked books' change stamp run as one unit and
            // throw when it is rolled back; false means nothing was written.
            $saved = false;
            DbAtomic::run($db, static function () use ($db, $repo, $id, $payload, $logo, $data, &$saved): void {
                $saved = $repo->update($id, $payload);
                if ($saved && array_key_exists('public_description', $data)) {
                    PublisherProfile::save($db, $id, $payload['public_description'], $logo);
                }
            }, 'PublisherProfile');
        } catch (\Throwable $e) {
            // Never log the raw message: a duplicate-key error quotes the
            // offending value, which can be a contact email or a tax code.
            \App\Support\SecureLogger::error('EditorsController::update error', [
                'id' => $id,
                'exception' => get_class($e),
                'code' => $e->getCode(),
            ]);
            $saved = false;
            $threw = true;
            $duplicate = $this->isDuplicateKey($e, $db);
        }
        if (!$saved && !$threw) {
            \App\Support\SecureLogger::error('EditorsController::update returned false', ['id' => $id]);
        }
        if (!$saved) {
            $this->refuse(
                $duplicate
                    ? __('Codice fiscale già registrato')
                    : __('Impossibile aggiornare l\'editore. Riprova più tardi.'),
                $typed,
                $id
            );
            return $response->withHeader('Location', url('/admin/publishers/edit/' . $id))->withStatus(302);
        }
        return $response->withHeader('Location', url('/admin/publishers'))->withStatus(302);
    }
    public function delete(Request $request, Response $response, mysqli $db, int $id): Response
    {
        // CSRF validated by CsrfMiddleware
        $repo = new \App\Models\PublisherRepository($db);
        if ($repo->countBooks($id) > 0) {
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_start();
            }
            $_SESSION['error_message'] = __('Impossibile eliminare l\'editore: sono presenti libri associati.');
            // No Referer reflection: a crafted Referer (e.g. an external URL
            // containing "/admin/publishers") would pass str_contains() and turn
            // this into an open redirect. The publishers list is the only safe
            // target.
            return $response->withHeader('Location', url('/admin/publishers'))->withStatus(302);
        }

        $repo->delete($id);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION['success_message'] = __('Editore eliminato con successo.');
        return $response->withHeader('Location', url('/admin/publishers'))->withStatus(302);
    }
}
