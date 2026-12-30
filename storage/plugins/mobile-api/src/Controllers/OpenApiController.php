<?php

declare(strict_types=1);

namespace App\Plugins\MobileApi\Controllers;

use App\Support\ConfigStore;
use App\Support\SecureLogger;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves the OpenAPI 3.1 document at GET /api/v1/openapi.json.
 *
 * The document is built dynamically so that the `servers[].url` and the
 * `info.version` always reflect the running instance. Everything else is a
 * static schema that mirrors the Mobile API spec exactly.
 *
 * Public endpoint — no bearer token required (same as /health and /docs).
 */
final class OpenApiController
{
    /** Optional hook manager: lets sibling plugins (e.g. book-club) extend the document. */
    private ?\App\Support\HookManager $hooks;

    public function __construct(?\App\Support\HookManager $hooks = null)
    {
        $this->hooks = $hooks;
    }

    public function document(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        try {
            $baseUrl = $this->baseUrl($request);
            $version = $this->appVersion();
            $doc     = $this->build($baseUrl, $version);
            $doc = $this->collectionsDocument($doc);
            $doc = \App\Plugins\MobileApi\Support\StaffOpenApi::extend($doc);
            $doc = \App\Plugins\MobileApi\Support\StaffCirculationOpenApi::extend($doc);
            $doc = \App\Plugins\MobileApi\Support\StaffContentOpenApi::extend($doc);
            $doc = \App\Plugins\MobileApi\Support\StaffPluginsOpenApi::extend($doc);
            $doc = \App\Plugins\MobileApi\Support\StaffTier2OpenApi::extend($doc);
            $doc = \App\Plugins\MobileApi\Staff090\AreaRegistry::openApi($doc);

            // Cross-plugin extension point: active plugins that mount routes under
            // /api/v1 (book-club bridge) document them here, so the add-endpoint ⇒
            // add-manifest-row guard in tests/mobile-api-idempotency.spec.js can
            // see the whole surface.
            if ($this->hooks !== null) {
                $extended = $this->hooks->applyFilters('mobile_api.openapi', $doc);
                if (is_array($extended)) {
                    $doc = $extended;
                }
            }

            $json = json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            if ($json === false) {
                throw new \RuntimeException('json_encode failed');
            }

            $response->getBody()->write($json);

            return $response
                ->withStatus(200)
                ->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withHeader('Cache-Control', 'public, max-age=300');
        } catch (\Throwable $e) {
            SecureLogger::error('[MobileApi] openapi document failed: ' . $e->getMessage());

            $err = json_encode(['error' => 'document_error']) ?: '{"error":"document_error"}';
            $response->getBody()->write($err);

            return $response
                ->withStatus(500)
                ->withHeader('Content-Type', 'application/json; charset=utf-8');
        }
    }

    // ─── Build ───────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function collectionsDocument(array $doc): array
    {
        $doc['components']['schemas']['HealthPayload']['properties']['features']['properties']['archives'] = ['type' => 'boolean'];
        $doc['components']['schemas']['HealthPayload']['properties']['features']['properties']['desiderata'] = ['type' => 'boolean'];
        $doc['components']['schemas']['BookDetail']['properties'] += [
            'edition' => ['type' => ['string', 'null']], 'publication_place' => ['type' => ['string', 'null']],
            'genre_path' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]]],
            'citations' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['key' => ['type' => 'string'], 'label' => ['type' => 'string'], 'text' => ['type' => 'string']]]],
            'ris_url' => ['type' => 'string'],
            'digital_attachments' => ['type' => 'array', 'description' => 'Digital files of the record the caller may see. A file they may open has a url (a Digital Library file is signed for the caller and expires after 24 hours); one that needs a login or a loan has url null and says why in access. Staff-only files are not listed to other readers.', 'items' => ['type' => 'object', 'properties' => [
                'url' => ['type' => ['string', 'null'], 'description' => 'null when the caller may not open the file yet (see access).'],
                'label' => ['type' => 'string'],
                'kind' => ['type' => 'string', 'enum' => ['ebook', 'audio', 'supplement']],
                'visibility' => ['type' => 'string', 'enum' => ['public', 'users', 'staff', 'loan'], 'description' => 'Who may open the file, the library default already applied.'],
                'access' => ['type' => 'string', 'enum' => ['granted', 'login_required', 'loan_required', 'staff_only']],
            ]]]];
        $doc['paths']['/catalog/search']['get']['parameters'][] = ['name' => 'author_id', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1], 'description' => 'Shared author identity, including all credited roles.'];
        $doc['tags'][] = ['name' => 'collections', 'description' => 'Optional archives and library desiderata; inactive plugins return 404.'];
        $query = static fn(string $name, string $type = 'string'): array => ['name' => $name, 'in' => 'query', 'schema' => ['type' => $type]];
        foreach (['archives', 'desiderata'] as $collection) {
            foreach (['' => 'Paginated public records', '/health' => 'Availability and staff management entry', '/{id}' => 'Public record detail'] as $suffix => $summary) {
                $parameters = $suffix === '/{id}' ? [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer', 'minimum' => 1]]]
                    : ($suffix === '' ? [$query('q'), $query('cursor'), $query('limit', 'integer')] : []);
                if ($collection === 'archives' && $suffix === '') {
                    array_push($parameters, $query('parent_id', 'integer'), $query('level'), $query('date_from', 'integer'), $query('date_to', 'integer'));
                }
                $doc['paths']['/' . $collection . $suffix] = ['get' => ['tags' => ['collections'], 'summary' => $summary,
                    'security' => [['bearerAuth' => []]], 'parameters' => $parameters,
                    'responses' => ['200' => ['description' => 'Core envelope with public data; list meta.next_cursor is the next page.', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Envelope']]]],
                        '401' => ['description' => 'Valid verified account token required.'], '404' => ['description' => 'Plugin disabled or record unavailable.']]]];
            }
        }
        $doc['paths']['/desiderata/offers/{submission}'] = ['get' => ['tags' => ['collections'],
            'summary' => 'Recover the outcome of your donation after a timeout.', 'security' => [['bearerAuth' => []]],
            'parameters' => [['name' => 'submission', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid']]],
            'responses' => ['200' => ['description' => 'Own proposal receipt in the core envelope.'], '401' => ['description' => 'Authentication required.'],
                '404' => ['description' => 'No proposal owned by this account, or plugin disabled.'], '422' => ['description' => 'UUID v4 required.']]]];
        $doc['paths']['/desiderata/offers'] = ['post' => ['tags' => ['collections'], 'summary' => 'Submit a donation proposal; no inventory is created.',
            'description' => 'Contact identity comes from the verified account. Reuse submission_id on retries; changing its payload returns 409. Anonymous website reCAPTCHA is unchanged.',
            'security' => [['bearerAuth' => []]], 'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/DonationOffer']]]],
            'responses' => ['201' => ['description' => 'Proposal submitted.'], '200' => ['description' => 'Same proposal replayed.'], '401' => ['description' => 'Authentication required.'],
                '404' => ['description' => 'Desiderata disabled.'], '409' => ['description' => 'Book received or UUID reused with different input.'], '422' => ['description' => 'Invalid fields or missing consent.'], '429' => ['description' => 'One new proposal per account per minute.']]]];
        $doc['components']['schemas']['DonationOffer'] = ['type' => 'object', 'required' => ['submission_id', 'title', 'consent'], 'properties' => [
            'submission_id' => ['type' => 'string', 'format' => 'uuid', 'description' => 'Client-generated UUID v4, stable for this proposal.'],
            'book_id' => ['type' => ['integer', 'null'], 'minimum' => 1], 'title' => ['type' => 'string', 'maxLength' => 255],
            'author' => ['type' => 'string', 'maxLength' => 255], 'publisher' => ['type' => 'string', 'maxLength' => 255],
            'isbn' => ['type' => 'string', 'maxLength' => 20], 'notes' => ['type' => 'string', 'maxLength' => 2000], 'consent' => ['type' => 'boolean', 'const' => true]]];
        $string = ['type' => ['string', 'null']];
        $doc['components']['schemas']['CollectionHealth'] = ['type' => 'object', 'properties' => [
            'status' => ['type' => 'string'], 'native_offers' => ['type' => 'boolean'], 'web_url' => $string, 'manage_url' => $string]];
        $doc['components']['schemas']['WantedBook'] = ['type' => 'object', 'required' => ['id', 'title', 'wanted'], 'properties' => [
            'id' => ['type' => 'integer'], 'title' => ['type' => 'string'], 'wanted' => ['type' => 'boolean', 'const' => true],
            'subtitle' => $string, 'description' => $string, 'author' => $string, 'publisher' => $string, 'isbn' => $string,
            'year' => ['type' => ['integer', 'null']], 'cover_url' => $string, 'web_url' => $string,
            'contributors' => ['type' => 'array', 'description' => 'Detail-only contributor credits; author remains the principal/co-author summary.',
                'items' => ['type' => 'object', 'required' => ['id', 'name', 'role'], 'properties' => [
                    'id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'role' => ['type' => 'string']]]]]];
        $doc['components']['schemas']['ArchiveRecord'] = ['type' => 'object', 'required' => ['id', 'title', 'reference_code', 'level'], 'properties' => [
            'id' => ['type' => 'integer'], 'parent_id' => ['type' => ['integer', 'null']], 'title' => ['type' => 'string'], 'formal_title' => $string,
            'reference_code' => ['type' => 'string'], 'level' => ['type' => 'string', 'enum' => ['fonds', 'series', 'file', 'item']],
            'date_start' => ['type' => ['integer', 'null']], 'date_end' => ['type' => ['integer', 'null']], 'extent' => $string, 'material' => $string,
            'cover_url' => $string, 'web_url' => $string, 'fields' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'ancestors' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ArchiveRecord']],
            'authorities' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'type' => ['type' => 'string'], 'role' => ['type' => 'string'], 'dates' => $string]]],
            'documents' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['url' => ['type' => 'string'], 'label' => ['type' => 'string'], 'mime' => ['type' => 'string']]]],
            'exports' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]]];
        foreach (['archives' => 'ArchiveRecord', 'desiderata' => 'WantedBook'] as $name => $schema) {
            foreach (['', '/{id}', '/health'] as $suffix) {
                $dataSchema = $suffix === '/health' ? ['$ref' => '#/components/schemas/CollectionHealth'] :
                    ($suffix === '' ? ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $schema]] : ['$ref' => '#/components/schemas/' . $schema]);
                $doc['paths']['/' . $name . $suffix]['get']['responses']['200']['content']['application/json']['schema'] =
                    ['allOf' => [['$ref' => '#/components/schemas/Envelope'], ['type' => 'object', 'properties' => ['data' => $dataSchema]]]];
            }
        }
        return $doc;
    }

    private function build(string $baseUrl, string $version): array
    {
        $envelope = $this->envelopeSchema();
        $errorObj = $this->errorObjectSchema();
        $metaObj  = $this->metaObjectSchema();

        return [
            'openapi' => '3.1.0',
            'info'    => [
                'title'       => (string) ConfigStore::get('app.name', 'Pinakes') . ' Mobile API',
                'description' => 'Versioned REST/JSON API for the Pinakes mobile companion app. '
                    . 'Every response uses the `{data, meta, error}` envelope. '
                    . 'Authenticated endpoints require `Authorization: Bearer <token>` obtained via POST /auth/login. '
                    . 'Send `Accept-Language` (e.g. `en-US`) to get labels and messages in that language when the installation has it; '
                    . 'the chosen language is echoed in `Content-Language`.',
                'version'     => $version,
                'contact'     => ['name' => 'Pinakes', 'url' => 'https://github.com/fabiodalez-dev/Pinakes'],
                'license'     => ['name' => 'AGPL-3.0', 'url' => 'https://www.gnu.org/licenses/agpl-3.0.html'],
            ],
            'servers' => [
                ['url' => rtrim($baseUrl, '/') . '/api/v1', 'description' => 'This instance'],
            ],
            'tags' => [
                ['name' => 'discovery',     'description' => 'Public discovery & health'],
                ['name' => 'auth',          'description' => 'Authentication & device management'],
                ['name' => 'catalog',       'description' => 'Book catalog (search, detail, genres)'],
                ['name' => 'loans',         'description' => 'Loans & reservations'],
                ['name' => 'wishlist',      'description' => 'Personal wishlist'],
                ['name' => 'profile',       'description' => 'User profile & password'],
                ['name' => 'messaging',     'description' => 'Contact messages & notifications'],
                ['name' => 'push',          'description' => 'Push notification subscriptions & preferences'],
                ['name' => 'docs',          'description' => 'API documentation'],
            ],
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type'         => 'http',
                        'scheme'       => 'bearer',
                        'bearerFormat' => 'opaque',
                        'description'  => 'Device-scoped, revocable opaque bearer token. Obtain via POST /auth/login. Store only the sha256 hash is kept server-side; compare with hash_equals.',
                    ],
                ],
                'schemas' => [
                    'Envelope'    => $envelope,
                    'ErrorObject' => $errorObj,
                    'MetaObject'  => $metaObj,

                    // Auth
                    'LoginRequest'      => $this->loginRequestSchema(),
                    'LoginResponse'     => $this->loginResponseSchema(),
                    'RegisterRequest'   => $this->registerRequestSchema(),
                    'RegistrationConfig'=> $this->registrationConfigSchema(),
                    'RegistrationFieldsPayload' => $this->registrationFieldsPayloadSchema(),
                    'CustomFieldDefinition' => $this->customFieldDefinitionSchema(),
                    'CustomProfileField'=> $this->customProfileFieldSchema(),
                    'ForgotRequest'     => $this->forgotRequestSchema(),
                    'DeviceItem'        => $this->deviceItemSchema(),

                    // Catalog
                    'BookSummary'       => $this->bookSummarySchema(),
                    'BookDetail'        => $this->bookDetailSchema(),
                    'PersonalHistory'   => $this->personalHistorySchema(),
                    'GenreNode'         => $this->genreNodeSchema(),
                    'SearchMeta'        => $this->searchMetaSchema(),

                    // Actions
                    'LoanItem'          => $this->loanItemSchema(),
                    'ReservationItem'   => $this->reservationItemSchema(),
                    'ReservationRequest'=> $this->reservationRequestSchema(),
                    'WishlistItem'      => $this->wishlistItemSchema(),
                    'WishlistAddRequest'=> $this->wishlistAddRequestSchema(),
                    'UserProfile'       => $this->userProfileSchema(),
                    'UpdateProfileRequest' => $this->updateProfileRequestSchema(),
                    'ChangePasswordRequest'=> $this->changePasswordRequestSchema(),
                    'MessageRequest'    => $this->messageRequestSchema(),
                    'NotificationItem'  => $this->notificationItemSchema(),

                    // Reviews
                    'Review'            => $this->reviewSchema(),
                    'ReviewRequest'     => $this->reviewRequestSchema(),
                    'BookReviews'       => $this->bookReviewsSchema(),
                    'MyReview'          => $this->myReviewSchema(),

                    // Push
                    'PushSubscribeRequest' => $this->pushSubscribeRequestSchema(),
                    'PushPrefs'         => $this->pushPrefsSchema(),

                    // Health
                    'HealthPayload'     => $this->healthPayloadSchema(),
                ],
                'responses' => [
                    'Unauthorized' => [
                        'description' => 'Missing or invalid bearer token.',
                        'content'     => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Envelope']]],
                    ],
                    'Forbidden' => [
                        'description' => 'App access disabled or action not allowed.',
                        'content'     => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Envelope']]],
                    ],
                    'NotFound' => [
                        'description' => 'Resource not found.',
                        'content'     => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Envelope']]],
                    ],
                    'TooManyRequests' => [
                        'description' => 'Rate limit exceeded.',
                        'headers'     => ['Retry-After' => ['schema' => ['type' => 'integer']]],
                        'content'     => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Envelope']]],
                    ],
                    'UnprocessableEntity' => [
                        'description' => 'Validation error.',
                        'content'     => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Envelope']]],
                    ],
                    'InternalError' => [
                        'description' => 'Unexpected server error.',
                        'content'     => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Envelope']]],
                    ],
                ],
            ],
            'security' => [],
            'paths'    => $this->paths(),
        ];
    }

    // ─── Paths ───────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function paths(): array
    {
        $json = ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Envelope']]];

        return [
            '/health' => [
                'get' => [
                    'tags'        => ['discovery'],
                    'summary'     => 'Instance discovery',
                    'description' => 'Public. Returns library identity, feature flags, app_access_enabled, registration_enabled, and whether the connection is HTTPS. The native app calls this first after the user types the instance URL.',
                    'operationId' => 'getHealth',
                    'responses'   => [
                        '200' => [
                            'description' => 'Discovery payload.',
                            'content'     => ['application/json' => ['schema' => [
                                'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                                'properties' => ['data' => ['$ref' => '#/components/schemas/HealthPayload']],
                            ]]],
                        ],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/openapi.json' => [
                'get' => [
                    'tags'        => ['docs'],
                    'summary'     => 'OpenAPI 3.1 document',
                    'description' => 'Returns this OpenAPI document (JSON). Public, no token required.',
                    'operationId' => 'getOpenApiDocument',
                    'responses'   => [
                        '200' => ['description' => 'OpenAPI 3.1 document.', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/docs' => [
                'get' => [
                    'tags'        => ['docs'],
                    'summary'     => 'Swagger UI',
                    'description' => 'Returns the Swagger UI HTML page, self-hosted. Public, no token required.',
                    'operationId' => 'getSwaggerUi',
                    'responses'   => [
                        '200' => ['description' => 'HTML page.', 'content' => ['text/html' => ['schema' => ['type' => 'string']]]],
                    ],
                ],
            ],

            '/auth/login' => [
                'post' => [
                    'tags'        => ['auth'],
                    'summary'     => 'Login and issue device token',
                    'description' => 'Validates credentials against the utenti table (same hashing as the web flow), issues a 256-bit opaque token, stores only its sha256 hash. Returns the plaintext token ONCE — store it securely. Throttled: 10 attempts / 5 min per IP, and, as on the web form and on the same counter, 5 failures / 15 min per account and client address (429, Retry-After). A successful login records the access.',
                    'operationId' => 'postAuthLogin',
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/LoginRequest']]],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Token issued.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['$ref' => '#/components/schemas/LoginResponse']],
                        ]]]],
                        '401' => ['description' => 'Invalid credentials.', 'content' => $json],
                        '403' => ['description' => 'App access disabled on this instance (code app_access_disabled), email not verified or account not active.', 'content' => $json],
                        '429' => ['$ref' => '#/components/responses/TooManyRequests'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/auth/register' => [
                'post' => [
                    'tags'        => ['auth'],
                    'summary'     => 'Register a new account',
                    'description' => 'Available only when the instance registration toggle is on. Reuses the exact web INSERT + email-verification flow. Throttled: 5 attempts / hour per IP.',
                    'operationId' => 'postAuthRegister',
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/RegisterRequest']]],
                    ],
                    'responses' => [
                        '201' => ['description' => 'Request accepted; a verification email is sent when the address is new. The answer is the same for an address that already has an account, to prevent member enumeration (the holder is notified by email instead). data carries email_verification and requires_approval.', 'content' => $json],
                        '400' => ['$ref' => '#/components/responses/UnprocessableEntity'],
                        '403' => ['$ref' => '#/components/responses/Forbidden'],
                        '429' => ['$ref' => '#/components/responses/TooManyRequests'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/auth/registration-fields' => [
                'get' => [
                    'tags'        => ['auth'],
                    'summary'     => 'Registration field discovery',
                    'description' => 'Public, no token. Advertises whether self-registration is enabled (registration_enabled) plus the fields the signup form should render: the config-driven built-ins (cognome / telefono / indirizzo, each with required + configurable flags) and the admin-defined custom_fields ({id, label, type, required}). The native app calls this before showing the registration form so it can render the right inputs and required markers. Gated on app access (403 app_access_disabled) like the other public auth endpoints.',
                    'operationId' => 'getAuthRegistrationFields',
                    'responses'   => [
                        '200' => [
                            'description' => 'Registration discovery payload.',
                            'content'     => ['application/json' => ['schema' => [
                                'allOf'      => [['$ref' => '#/components/schemas/Envelope']],
                                'properties' => ['data' => ['$ref' => '#/components/schemas/RegistrationFieldsPayload']],
                            ]]],
                        ],
                        '403' => ['$ref' => '#/components/responses/Forbidden'],
                        '429' => ['$ref' => '#/components/responses/TooManyRequests'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/auth/forgot-password' => [
                'post' => [
                    'tags'        => ['auth'],
                    'summary'     => 'Request password reset',
                    'description' => 'Sends a password-reset email using the same web reset flow. Always returns 200 to prevent email enumeration. Throttled: 5 attempts / hour per IP.',
                    'operationId' => 'postAuthForgotPassword',
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ForgotRequest']]],
                    ],
                    'responses' => [
                        '200' => ['description' => 'If the address exists, a reset email has been sent.', 'content' => $json],
                        '429' => ['$ref' => '#/components/responses/TooManyRequests'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/auth/logout' => [
                'post' => [
                    'tags'        => ['auth'],
                    'summary'     => 'Revoke current device token',
                    'description' => 'Sets `revoked_at` on the token presented in the Authorization header. Subsequent calls with the same token return 401.',
                    'operationId' => 'postAuthLogout',
                    'security'    => [['bearerAuth' => []]],
                    'responses'   => [
                        '200' => ['description' => 'Token revoked.', 'content' => $json],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me' => [
                'get' => [
                    'tags'        => ['profile'],
                    'summary'     => 'Get own profile',
                    'operationId' => 'getMe',
                    'security'    => [['bearerAuth' => []]],
                    'responses'   => [
                        '200' => ['description' => 'User profile.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['$ref' => '#/components/schemas/UserProfile']],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
                'patch' => [
                    'tags'        => ['profile'],
                    'summary'     => 'Update own profile',
                    'operationId' => 'patchMe',
                    'security'    => [['bearerAuth' => []]],
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/UpdateProfileRequest']]],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Updated profile.', 'content' => $json],
                        '400' => ['$ref' => '#/components/responses/UnprocessableEntity'],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/password' => [
                'post' => [
                    'tags'        => ['profile'],
                    'summary'     => 'Change own password',
                    'operationId' => 'postMePassword',
                    'security'    => [['bearerAuth' => []]],
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ChangePasswordRequest']]],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Password changed.', 'content' => $json],
                        '400' => ['$ref' => '#/components/responses/UnprocessableEntity'],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/devices' => [
                'get' => [
                    'tags'        => ['auth'],
                    'summary'     => 'List active devices',
                    'description' => 'Returns all non-revoked, non-expired tokens for the authenticated user. Scoped to own devices only.',
                    'operationId' => 'getMeDevices',
                    'security'    => [['bearerAuth' => []]],
                    'responses'   => [
                        '200' => ['description' => 'Device list.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/DeviceItem']]],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/devices/{id}' => [
                'delete' => [
                    'tags'        => ['auth'],
                    'summary'     => 'Revoke a device',
                    'description' => 'Revokes a specific device token. Only the owning user can revoke their own devices.',
                    'operationId' => 'deleteMeDevice',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => 'Device (token) ID'],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Device revoked.', 'content' => $json],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '403' => ['$ref' => '#/components/responses/Forbidden'],
                        '404' => ['$ref' => '#/components/responses/NotFound'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/catalog/search' => [
                'get' => [
                    'tags'        => ['catalog'],
                    'summary'     => 'Search the catalog',
                    'description' => 'Cursor-paginated, filtered catalog search. Soft-deleted books are never returned (`AND deleted_at IS NULL`). Personal history is NOT included here — use /catalog/books/{id} for that.',
                    'operationId' => 'getCatalogSearch',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [
                        [
                            'name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string'],
                            'description' => 'Weighted full-text search or one exact filter. series: includes secondary memberships. role: takes a stored contributor role. branch: matches an active branch by name or code. Keep the same filters when following the cursor.',
                            'examples' => [
                                'text' => ['value' => 'Italo Calvino'],
                                'isbn' => ['value' => 'ISBN 978-0-306-40615-7'],
                                'series' => ['value' => 'series:Super ET'],
                                'role' => ['value' => 'role:traduttore'],
                                'branch' => ['value' => 'branch:Centro'],
                            ],
                        ],
                        ['name' => 'author',    'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'Filter by author name'],
                        ['name' => 'publisher', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'Filter by publisher name'],
                        ['name' => 'genre',     'in' => 'query', 'schema' => ['type' => 'integer'], 'description' => 'Filter by genre ID (cascade: any level)'],
                        ['name' => 'language',  'in' => 'query', 'schema' => ['type' => 'string', 'example' => 'Italiano'], 'description' => 'Filter by catalogue language value (free text as returned by GET /catalog/languages; matched case- and whitespace-insensitively).'],
                        ['name' => 'available', 'in' => 'query', 'schema' => ['type' => 'boolean'], 'description' => 'If true, return only books with at least one loanable copy'],
                        ['name' => 'sort',      'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['relevance', 'newest', 'oldest', 'title_asc', 'title_desc', 'author_asc', 'author_desc']], 'description' => 'Sort order. Text queries default to relevance; facet-only browsing defaults to newest.'],
                        ['name' => 'cursor',    'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'Opaque pagination cursor from meta.next_cursor'],
                        ['name' => 'limit',     'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20], 'description' => 'Page size (max 50)'],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Search results.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => [
                                'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/BookSummary']],
                                'meta' => ['$ref' => '#/components/schemas/SearchMeta'],
                            ],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/catalog/books/{id}' => [
                'get' => [
                    'tags'        => ['catalog'],
                    'summary'     => 'Book detail',
                    'description' => 'Full book payload: availability, copies, shelf/location, absolute cover URL, full metadata, + personal history (has the user read/reserved/wishlisted it). Soft-deleted books return 404.',
                    'operationId' => 'getCatalogBook',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => 'Book ID'],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Book detail.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['$ref' => '#/components/schemas/BookDetail']],
                        ]]]],
                        '304' => ['description' => 'Not Modified (ETag / If-None-Match honored).'],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '404' => ['$ref' => '#/components/responses/NotFound'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/catalog/books/{id}/availability' => [
                'get' => [
                    'tags'        => ['catalog'],
                    'summary'     => 'Book loan availability (calendar)',
                    'description' => 'Per-day loan availability for the date-picker calendar: total_copies, earliest_available, unavailable_dates (fully-booked days), and days[] with per-day free/total counts, plus loan_duration_days, the configured loan duration that POST /reservations adds to the chosen start to set the return date (Mobile API 1.8.1). Same computation as the website; excludes the requesting user\'s own active reservations. Soft-deleted books return 404.',
                    'operationId' => 'getCatalogBookAvailability',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => 'Book ID'],
                    ],
                    'responses' => [
                        '200' => [
                            'description' => 'Availability calendar data.',
                            'content'     => ['application/json' => ['schema' => [
                                'allOf'      => [['$ref' => '#/components/schemas/Envelope']],
                                'properties' => ['data' => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'total_copies'       => ['type' => 'integer'],
                                        'earliest_available' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                                        'unavailable_dates'  => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date']],
                                        'closed_dates'       => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date'], 'description' => 'Days the library is closed (closures calendar): not selectable as a start/pickup day; a return date on one moves to the next open day (Mobile API 1.9.0).'],
                                        'days'               => ['type' => 'array', 'items' => [
                                            'type'       => 'object',
                                            'properties' => [
                                                'date'      => ['type' => 'string', 'format' => 'date'],
                                                'available' => ['type' => 'integer'],
                                                'loaned'    => ['type' => 'integer'],
                                                'reserved'  => ['type' => 'integer'],
                                                'state'     => ['type' => 'string', 'enum' => ['free', 'partial', 'full']],
                                            ],
                                        ]],
                                        'loan_duration_days' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Days POST /reservations adds to the chosen start to set the return date.'],
                                        'max_loan_duration_days' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Longest loan POST /reservations accepts through end_date (Mobile API 1.8.2).'],
                                        'loanable' => ['type' => 'boolean', 'description' => 'False when the title is consultation only for this reader (patron type × material rule, or every copy kept for consultation): POST /reservations answers 409 not_loanable (Mobile API 1.9.0).'],
                                        'reservations_enabled' => ['type' => 'boolean', 'description' => 'False when the reader\'s patron type does not allow waitlist reservations (409 reservations_disabled) (Mobile API 1.9.0).'],
                                    ],
                                ]],
                            ]]],
                        ],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '404' => ['$ref' => '#/components/responses/NotFound'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/catalog/genres' => [
                'get' => [
                    'tags'        => ['catalog'],
                    'summary'     => 'Genre cascade tree',
                    'description' => 'Full genre tree (up to 3 levels) for building filter UI dropdowns in the app.',
                    'operationId' => 'getCatalogGenres',
                    'security'    => [['bearerAuth' => []]],
                    'responses'   => [
                        '200' => ['description' => 'Genre tree.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/GenreNode']]],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/catalog/languages' => [
                'get' => [
                    'tags'        => ['catalog'],
                    'summary'     => 'Catalogue languages',
                    'description' => 'Distinct language values present in the catalogue, each with a book count, for building the app language filter from real data rather than a hardcoded list (#282).',
                    'operationId' => 'getCatalogLanguages',
                    'security'    => [['bearerAuth' => []]],
                    'responses'   => [
                        '200' => ['description' => 'Languages.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['type' => 'array', 'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'language' => ['type' => 'string'],
                                    'count'    => ['type' => 'integer'],
                                ],
                            ]]],
                        ]]]],
                        '304' => ['description' => 'Not Modified (ETag / If-None-Match honored).'],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/loans' => [
                'get' => [
                    'tags'        => ['loans'],
                    'summary'     => 'Own loans',
                    'description' => 'Returns pending requests, active loans (scheduled / holding / overdue), and recent concluded history. Scoped to the authenticated user only.',
                    'operationId' => 'getMeLoans',
                    'security'    => [['bearerAuth' => []]],
                    'responses'   => [
                        '200' => ['description' => 'Loans.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['type' => 'object', 'properties' => [
                                'pending' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/LoanItem']],
                                'active'  => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/LoanItem']],
                                'history' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/LoanItem']],
                            ]]],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/movements' => [
                'get' => [
                    'tags'        => ['loans'],
                    'summary'     => 'Own balance and movements',
                    'description' => 'Patron ledger (since 1.9.0): balance (positive = owed), charges, payments, waivers and reversals, newest first, plus the fines accruing today on overdue loans (charged only at return). Amounts in cents and as decimal strings in `currency`.',
                    'operationId' => 'getMeMovements',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [
                        ['name' => 'limit', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 200], 'description' => 'Movements per page (max 200)'],
                        ['name' => 'cursor', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Opaque `meta.next_cursor` of the previous page; `meta.has_more` says whether older movements exist'],
                    ],
                    'responses'   => [
                        '200' => ['description' => 'Balance and movements.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['type' => 'object', 'properties' => [
                                'currency' => ['type' => 'string'],
                                'balance_cents' => ['type' => 'integer'],
                                'balance' => ['type' => 'string'],
                                'accrued_cents' => ['type' => 'integer'],
                                'accrued' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                                    'loan_id' => ['type' => 'integer'], 'title' => ['type' => 'string'], 'due_at' => ['type' => 'string', 'format' => 'date'],
                                    'days_late' => ['type' => 'integer'], 'amount_cents' => ['type' => 'integer'],
                                ]]],
                                'debt_block_threshold_cents' => ['type' => ['integer', 'null'], 'description' => 'Effective debt threshold; null when debt blocking is switched off or no positive threshold applies.'],
                                'debt_blocked' => ['type' => 'boolean'],
                                'items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                                    'id' => ['type' => 'integer'],
                                    'type' => ['type' => 'string', 'enum' => ['multa_ritardo', 'addebito_perdita', 'addebito_danno', 'addebito_manuale', 'pagamento', 'condono', 'storno']],
                                    'type_label' => ['type' => 'string'], 'amount_cents' => ['type' => 'integer'], 'amount' => ['type' => 'string'],
                                    'description' => ['type' => 'string'], 'payment_method' => ['type' => ['string', 'null']],
                                    'loan_id' => ['type' => ['integer', 'null']], 'book_title' => ['type' => ['string', 'null']],
                                    'created_at' => ['type' => 'string'],
                                ]]],
                            ]]],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '404' => ['description' => 'feature_disabled: fines are switched off on this instance (features.fines false in /health) or catalogue mode is on.'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/reservations' => [
                'get' => [
                    'tags'        => ['loans'],
                    'summary'     => 'Own reservations',
                    'operationId' => 'getMeReservations',
                    'security'    => [['bearerAuth' => []]],
                    'responses'   => [
                        '200' => ['description' => 'Active reservations.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ReservationItem']]],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/reservations' => [
                'post' => [
                    'tags'        => ['loans'],
                    'summary'     => 'Request a reservation / loan',
                    'description' => 'Honors existing overlap, availability, max-active-loans, and automatic-approval settings (same as the web form). For immediate loans, data.auto_approved and data.status tell the client whether the request is pending (pendente), ready for pickup (da_ritirare) or, when the library is closed today, scheduled to start on the next open day (prenotato, with data.start_date; Pinakes 0.9.0).',
                    'operationId' => 'postReservation',
                    'security'    => [['bearerAuth' => []]],
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ReservationRequest']]],
                    ],
                    'responses' => [
                        '201' => [
                            'description' => 'Reservation or loan request created.',
                            'content' => ['application/json' => ['schema' => [
                                'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                                'properties' => ['data' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'type' => ['type' => 'string', 'enum' => ['loan', 'reservation']],
                                        'book_id' => ['type' => 'integer'],
                                        'loan_id' => ['type' => 'integer', 'nullable' => true],
                                        'auto_approved' => ['type' => 'boolean', 'nullable' => true],
                                        'status' => ['type' => 'string', 'nullable' => true, 'enum' => ['pendente', 'da_ritirare', 'prenotato']],
                                        'start_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true, 'description' => 'Start day of a scheduled (prenotato) loan; null otherwise.'],
                                    ],
                                ]],
                            ]]],
                        ],
                        '400' => ['$ref' => '#/components/responses/UnprocessableEntity'],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '403' => ['description' => 'not_eligible: the account is suspended or its card has expired, or (Mobile API 1.9.0) the balance owed is above the debt threshold, with meta.reason = debt_block.', 'content' => $json],
                        '409' => ['description' => 'Overlap or book unavailable. For not_available, when the start day is free but a scheduled loan or reservation begins inside the requested window, error.message names the longest loan still possible and meta carries max_duration_days, max_end_date and first_conflict_date (Mobile API 1.8.2) so the client can propose that return date. Circulation rules of the reader\'s patron type (Mobile API 1.9.0): max_loans_reached, media_limit_reached (limit for this material type), not_loanable (consultation only), reservations_disabled, reservation_limit_reached.', 'content' => $json],
                        '422' => ['description' => 'Invalid book id or date, or end_date beyond max_loan_duration_days (max_duration_exceeded).', 'content' => $json],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/reservations/{id}' => [
                'delete' => [
                    'tags'        => ['loans'],
                    'summary'     => 'Cancel own reservation',
                    'description' => 'Cancels a pending reservation or pending loan request. Only the owning user can cancel their own reservation.',
                    'operationId' => 'deleteReservation',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => 'Reservation ID'],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Reservation cancelled.', 'content' => $json],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '403' => ['$ref' => '#/components/responses/Forbidden'],
                        '404' => ['$ref' => '#/components/responses/NotFound'],
                        '409' => ['description' => 'Cannot cancel a reservation already picked up / concluded.', 'content' => $json],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/loans/{id}' => [
                'delete' => [
                    'tags'        => ['loans'],
                    'summary'     => 'Cancel own cancellable loan request',
                    'description' => 'Cancels an owned pending, scheduled, or ready-for-pickup loan (#381). Use this route for ids returned by /me/loans; it is unambiguous even when prestiti and prenotazioni contain the same numeric id.',
                    'operationId' => 'deleteLoan',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [[
                        'name' => 'id', 'in' => 'path', 'required' => true,
                        'schema' => ['type' => 'integer'],
                    ]],
                    'responses' => [
                        '200' => ['description' => 'Loan cancelled.', 'content' => $json],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '404' => ['$ref' => '#/components/responses/NotFound'],
                        '409' => ['description' => 'Loan can no longer be cancelled.', 'content' => $json],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/wishlist' => [
                'get' => [
                    'tags'        => ['wishlist'],
                    'summary'     => 'Own wishlist',
                    'operationId' => 'getMeWishlist',
                    'security'    => [['bearerAuth' => []]],
                    'responses'   => [
                        '200' => ['description' => 'Wishlist.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/WishlistItem']]],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
                'post' => [
                    'tags'        => ['wishlist'],
                    'summary'     => 'Add book to wishlist',
                    'operationId' => 'postMeWishlist',
                    'security'    => [['bearerAuth' => []]],
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/WishlistAddRequest']]],
                    ],
                    'responses' => [
                        '201' => ['description' => 'Added (or already present — idempotent).', 'content' => $json],
                        '400' => ['$ref' => '#/components/responses/UnprocessableEntity'],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '404' => ['$ref' => '#/components/responses/NotFound'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/wishlist/{book_id}' => [
                'delete' => [
                    'tags'        => ['wishlist'],
                    'summary'     => 'Remove book from wishlist',
                    'operationId' => 'deleteMeWishlistBook',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [
                        ['name' => 'book_id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => 'Book ID'],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Removed (or was not present — idempotent).', 'content' => $json],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/catalog/books/{id}/reviews' => [
                'get' => [
                    'tags'        => ['reviews'],
                    'summary'     => 'Book reviews (aggregate + own + approved others)',
                    'description' => 'Reviews are MODERATED: `items` and the aggregate cover approved reviews only; `mine` is returned regardless of moderation state. `meta.next_cursor` pages the nested `data.items`. `can_review` = the caller has borrowed the title.',
                    'operationId' => 'getBookReviews',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => 'Book ID'],
                        ['name' => 'cursor', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Opaque cursor for data.items'],
                        ['name' => 'limit', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20]],
                    ],
                    'responses'   => [
                        '200' => ['description' => 'Reviews payload.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['$ref' => '#/components/schemas/BookReviews']],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '404' => ['$ref' => '#/components/responses/NotFound'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
                'put' => [
                    'tags'        => ['reviews'],
                    'summary'     => 'Create or update own review (idempotent upsert)',
                    'description' => 'One review per (user, book): PUT updates the existing review or creates it. Requires having borrowed the title (403 `not_eligible` otherwise). The stored review goes back to moderation (`pending`) on every write; `meta.pending=true` signals it.',
                    'operationId' => 'putBookReview',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => 'Book ID'],
                    ],
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ReviewRequest']]],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Stored review (pending moderation).', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['$ref' => '#/components/schemas/Review']],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '403' => ['$ref' => '#/components/responses/Forbidden'],
                        '404' => ['$ref' => '#/components/responses/NotFound'],
                        '422' => ['$ref' => '#/components/responses/UnprocessableEntity'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
                'delete' => [
                    'tags'        => ['reviews'],
                    'summary'     => 'Delete own review (idempotent)',
                    'operationId' => 'deleteBookReview',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => 'Book ID'],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Review deleted.', 'content' => $json],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '404' => ['$ref' => '#/components/responses/NotFound'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/reviews' => [
                'get' => [
                    'tags'        => ['reviews'],
                    'summary'     => 'Own reviews across all books (any moderation state)',
                    'operationId' => 'getMeReviews',
                    'security'    => [['bearerAuth' => []]],
                    'parameters'  => [
                        ['name' => 'cursor', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string']],
                        ['name' => 'limit', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20]],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Own reviews.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/MyReview']]],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/messages' => [
                'post' => [
                    'tags'        => ['messaging'],
                    'summary'     => 'Send a contact message',
                    'description' => 'Same as the web contact form: the message is stored (Flamingo) and an email is sent to the library manager.',
                    'operationId' => 'postMessages',
                    'security'    => [['bearerAuth' => []]],
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/MessageRequest']]],
                    ],
                    'responses' => [
                        '201' => ['description' => 'Message sent.', 'content' => $json],
                        '400' => ['$ref' => '#/components/responses/UnprocessableEntity'],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/notifications' => [
                'get' => [
                    'tags'        => ['messaging'],
                    'summary'     => 'In-app notification feed',
                    'description' => 'Derived feed of loan/reservation/message events. This is the fallback when push notifications are off or not configured.',
                    'operationId' => 'getMeNotifications',
                    'security'    => [['bearerAuth' => []]],
                    'responses'   => [
                        '200' => ['description' => 'Notification list.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/NotificationItem']]],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/push/subscribe' => [
                'post' => [
                    'tags'        => ['push'],
                    'summary'     => 'Register push endpoint',
                    'description' => 'Registers a UnifiedPush or FCM endpoint for the current device. Always accepted even if the instance has no push credentials (NullProvider graceful fallback).',
                    'operationId' => 'postMePushSubscribe',
                    'security'    => [['bearerAuth' => []]],
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/PushSubscribeRequest']]],
                    ],
                    'responses' => [
                        '201' => ['description' => 'Subscription registered.', 'content' => $json],
                        '400' => ['$ref' => '#/components/responses/UnprocessableEntity'],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
                'delete' => [
                    'tags'        => ['push'],
                    'summary'     => 'Remove push subscription',
                    'description' => 'Removes the push endpoint(s) associated with the current device token.',
                    'operationId' => 'deleteMePushSubscribe',
                    'security'    => [['bearerAuth' => []]],
                    'responses'   => [
                        '200' => ['description' => 'Subscription removed.', 'content' => $json],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],

            '/me/push/prefs' => [
                'get' => [
                    'tags'        => ['push'],
                    'summary'     => 'Get push preferences',
                    'operationId' => 'getMePushPrefs',
                    'security'    => [['bearerAuth' => []]],
                    'responses'   => [
                        '200' => ['description' => 'Push preferences.', 'content' => ['application/json' => ['schema' => [
                            'allOf' => [['$ref' => '#/components/schemas/Envelope']],
                            'properties' => ['data' => ['$ref' => '#/components/schemas/PushPrefs']],
                        ]]]],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
                'put' => [
                    'tags'        => ['push'],
                    'summary'     => 'Set push preferences',
                    'description' => 'Per-type toggles + quiet hours. Partial update: only send the keys you want to change.',
                    'operationId' => 'putMePushPrefs',
                    'security'    => [['bearerAuth' => []]],
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/PushPrefs']]],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Preferences updated.', 'content' => $json],
                        '400' => ['$ref' => '#/components/responses/UnprocessableEntity'],
                        '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        '500' => ['$ref' => '#/components/responses/InternalError'],
                    ],
                ],
            ],
        ];
    }

    // ─── Shared envelope schemas ──────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function envelopeSchema(): array
    {
        return [
            'type'        => 'object',
            'description' => 'Standard API envelope. Every response is one of these two shapes.',
            'required'    => ['data', 'meta', 'error'],
            'properties'  => [
                'data'  => ['nullable' => true, 'description' => 'Payload on success, null on error.'],
                'meta'  => ['$ref' => '#/components/schemas/MetaObject'],
                'error' => ['oneOf' => [['$ref' => '#/components/schemas/ErrorObject'], ['type' => 'null']]],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function errorObjectSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['code', 'message'],
            'properties' => [
                'code'    => ['type' => 'string', 'description' => 'Machine-readable error code, e.g. invalid_credentials, app_access_disabled, rate_limited.'],
                'message' => ['type' => 'string', 'description' => 'Human-readable message in the instance locale. Safe to display; never leaks internals.'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function metaObjectSchema(): array
    {
        return [
            'type'        => 'object',
            'description' => 'Optional metadata. For search results includes next_cursor and total_count; cursor-paged lists add has_more, count and limit.',
            'properties'  => [
                'next_cursor'  => ['type' => 'string', 'nullable' => true, 'description' => 'Opaque cursor for the next page. Null when no further pages.'],
                'total_count'  => ['type' => 'integer', 'nullable' => true, 'description' => 'Total matching records (search only, may be null on large sets).'],
                'has_more'     => ['type' => 'boolean', 'nullable' => true, 'description' => 'Cursor-paged lists (staff lists, /me/movements): whether a further page exists.'],
                'count'        => ['type' => 'integer', 'nullable' => true, 'description' => 'Cursor-paged lists: number of items in this page.'],
                'limit'        => ['type' => 'integer', 'nullable' => true, 'description' => 'Cursor-paged lists: the page size applied.'],
                'https'        => ['type' => 'boolean', 'nullable' => true, 'description' => 'Health endpoint: whether the connection is HTTPS.'],
                'warning'      => ['type' => 'string', 'nullable' => true, 'description' => 'Health endpoint: insecure_transport when not HTTPS.'],
            ],
            'additionalProperties' => true,
        ];
    }

    // ─── Request / response schemas ───────────────────────────────────────────

    /** @return array<string, mixed> */
    private function loginRequestSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['email', 'password', 'device_name', 'device_id', 'platform'],
            'properties' => [
                'email'       => ['type' => 'string', 'format' => 'email'],
                'password'    => ['type' => 'string', 'minLength' => 1],
                'device_name' => ['type' => 'string', 'maxLength' => 190, 'example' => 'Fabio\'s Pixel 9'],
                'device_id'   => ['type' => 'string', 'maxLength' => 190, 'description' => 'Stable per-device identifier from the OS.'],
                'platform'    => ['type' => 'string', 'enum' => ['android', 'ios', 'other'], 'example' => 'android'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function loginResponseSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'token' => ['type' => 'string', 'description' => 'Plaintext bearer token — returned once, store securely.'],
                'user'  => ['$ref' => '#/components/schemas/UserProfile'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function registerRequestSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['nome', 'email', 'password', 'password_confirm', 'privacy_acceptance'],
            'properties' => [
                'nome'               => ['type' => 'string', 'maxLength' => 100],
                'cognome'            => ['type' => 'string', 'maxLength' => 100, 'description' => 'Required only when health.registration.require_cognome is true.'],
                'email'              => ['type' => 'string', 'format' => 'email', 'maxLength' => 255],
                'telefono'           => ['type' => 'string', 'description' => 'Required only when health.registration.require_telefono is true.'],
                'indirizzo'          => ['type' => 'string', 'description' => 'Required only when health.registration.require_indirizzo is true.'],
                'password'           => ['type' => 'string', 'minLength' => 8, 'maxLength' => 72],
                'password_confirm'   => ['type' => 'string', 'minLength' => 8, 'maxLength' => 72],
                'privacy_acceptance' => ['type' => 'boolean'],
                'custom_fields'      => [
                    'type'                 => 'object',
                    'description'          => 'Values keyed by the numeric field id advertised by health.registration.custom_fields.',
                    'additionalProperties' => ['type' => 'string', 'maxLength' => 1000],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function customFieldDefinitionSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['id', 'label', 'type', 'required'],
            'properties' => [
                'id'       => ['type' => 'integer'],
                'label'    => ['type' => 'string'],
                'type'     => ['type' => 'string', 'enum' => ['text', 'textarea', 'email', 'url', 'number', 'checkbox']],
                'required' => ['type' => 'boolean'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function customProfileFieldSchema(): array
    {
        $schema = $this->customFieldDefinitionSchema();
        $schema['required'][] = 'value';
        $schema['properties']['value'] = ['type' => 'string', 'maxLength' => 1000];
        return $schema;
    }

    /** @return array<string, mixed> */
    private function registrationConfigSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['require_cognome', 'require_telefono', 'require_indirizzo', 'show_sesso', 'show_cod_fiscale', 'custom_fields'],
            'properties' => [
                'require_cognome'   => ['type' => 'boolean'],
                'require_telefono'  => ['type' => 'boolean'],
                'require_indirizzo' => ['type' => 'boolean'],
                'show_sesso'        => ['type' => 'boolean', 'description' => 'False when the admin has hidden the sesso field (mirror of registration-fields profile_fields.sesso.visible).'],
                'show_cod_fiscale'  => ['type' => 'boolean', 'description' => 'False when the admin has hidden the cod_fiscale field (mirror of registration-fields profile_fields.cod_fiscale.visible).'],
                'custom_fields'     => [
                    'type'  => 'array',
                    'items' => ['$ref' => '#/components/schemas/CustomFieldDefinition'],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function registrationFieldsPayloadSchema(): array
    {
        $builtinRule = [
            'type'       => 'object',
            'required'   => ['required', 'configurable'],
            'properties' => [
                'required'     => ['type' => 'boolean', 'description' => 'Whether this built-in field is required at signup (admin-configurable).'],
                'configurable' => ['type' => 'boolean', 'description' => 'Always true — these built-ins can be toggled required/optional by the admin.'],
            ],
        ];

        $profileRule = [
            'type'       => 'object',
            'required'   => ['visible', 'configurable'],
            'properties' => [
                'visible'      => ['type' => 'boolean', 'description' => 'False when the admin has hidden this field: the client must not render or send it.'],
                'configurable' => ['type' => 'boolean', 'description' => 'True when the admin can hide the field (sesso / cod_fiscale); false for data_nascita, which is always shown.'],
            ],
        ];

        return [
            'type'        => 'object',
            'description' => 'Canonical signup form-render contract. builtin_fields carries the always-required core fields (nome / email / password, configurable=false) plus the three config-driven toggles (cognome / telefono / indirizzo, configurable=true). Profile-only fields (data_nascita / cod_fiscale / sesso) are always optional, are not part of builtin_fields and are edited through GET/PATCH /me; profile_fields says whether each one is shown at all (the admin can hide sesso and cod_fiscale). GET /health carries a lightweight mirror of the same RegistrationFields source; the two cannot drift.',
            'required'    => ['registration_enabled', 'builtin_fields', 'profile_fields', 'custom_fields'],
            'properties'  => [
                'registration_enabled' => ['type' => 'boolean'],
                'builtin_fields'       => [
                    'type'       => 'object',
                    'properties' => [
                        'nome'      => $builtinRule,
                        'email'     => $builtinRule,
                        'password'  => $builtinRule,
                        'cognome'   => $builtinRule,
                        'telefono'  => $builtinRule,
                        'indirizzo' => $builtinRule,
                    ],
                ],
                'profile_fields'       => [
                    'type'       => 'object',
                    'required'   => ['data_nascita', 'sesso', 'cod_fiscale'],
                    'properties' => [
                        'data_nascita' => $profileRule,
                        'sesso'        => $profileRule,
                        'cod_fiscale'  => $profileRule,
                    ],
                ],
                'custom_fields'        => [
                    'type'  => 'array',
                    'items' => ['$ref' => '#/components/schemas/CustomFieldDefinition'],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function forgotRequestSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['email'],
            'properties' => ['email' => ['type' => 'string', 'format' => 'email']],
        ];
    }

    /** @return array<string, mixed> */
    private function deviceItemSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'           => ['type' => 'integer'],
                'device_name'  => ['type' => 'string', 'nullable' => true],
                'device_id'    => ['type' => 'string', 'nullable' => true],
                'platform'     => ['type' => 'string', 'nullable' => true],
                'created_at'   => ['type' => 'string', 'format' => 'date-time'],
                'last_used_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'expires_at'   => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'is_current'   => ['type' => 'boolean', 'description' => 'True if this is the device making the request.'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function bookSummarySchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'               => ['type' => 'integer'],
                'title'            => ['type' => 'string'],
                'subtitle'         => ['type' => 'string', 'nullable' => true],
                'author'           => ['type' => 'string', 'nullable' => true],
                'publisher'        => ['type' => 'string', 'nullable' => true],
                'genre'            => ['type' => 'string', 'nullable' => true],
                'year'             => ['type' => 'integer', 'nullable' => true],
                'language'         => ['type' => 'string', 'nullable' => true],
                'media_type'       => ['type' => 'string', 'nullable' => true],
                'isbn13'           => ['type' => 'string', 'nullable' => true],
                'isbn_set'         => ['type' => 'string', 'nullable' => true, 'description' => 'ISBN shared by the volumes of a multi-volume set; not an identifier of this record alone.'],
                'cover_url'        => ['type' => 'string', 'format' => 'uri', 'nullable' => true, 'description' => 'Absolute URL.'],
                'copies_total'     => ['type' => 'integer'],
                'copies_available' => ['type' => 'integer'],
                'loanable_now'     => ['type' => 'boolean', 'description' => 'True if at least one copy is currently loanable.'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function bookDetailSchema(): array
    {
        return [
            'allOf' => [['$ref' => '#/components/schemas/BookSummary']],
            'type'  => 'object',
            'properties' => [
                'isbn10'           => ['type' => 'string', 'nullable' => true],
                'ean'              => ['type' => 'string', 'nullable' => true],
                'pages'            => ['type' => 'integer', 'nullable' => true],
                'description'      => ['type' => 'string', 'nullable' => true],
                'format'           => ['type' => 'string', 'nullable' => true],
                'series'           => ['type' => 'string', 'nullable' => true],
                'condition'        => ['type' => 'string', 'nullable' => true],
                'audio_url'        => ['type' => 'string', 'format' => 'uri', 'nullable' => true, 'description' => 'The first audiobook the caller may open (signed), or null.'],
                'has_audio'        => ['type' => 'boolean', 'description' => 'An audiobook exists, also when it is closed to the caller.'],
                'ebook_url'        => ['type' => 'string', 'format' => 'uri', 'nullable' => true, 'description' => 'The first digital edition the caller may open (signed), or null.'],
                'ebook_format'     => ['type' => 'string', 'nullable' => true],
                'has_ebook'        => ['type' => 'boolean'],
                'genre'            => ['type' => 'object', 'nullable' => true, 'properties' => [
                    'id'          => ['type' => 'integer', 'nullable' => true],
                    'name'        => ['type' => 'string', 'nullable' => true],
                    'parent'      => ['type' => 'string', 'nullable' => true],
                    'grandparent' => ['type' => 'string', 'nullable' => true],
                    'subgenre'    => ['type' => 'string', 'nullable' => true],
                ]],
                'publishers'       => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'id'   => ['type' => 'integer'],
                    'name' => ['type' => 'string'],
                ]]],
                'authors'          => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'id'             => ['type' => 'integer'],
                    'name'           => ['type' => 'string', 'description' => 'Preferred display label: pseudonym plus canonical name when present.'],
                    'canonical_name' => ['type' => 'string', 'description' => 'Canonical/real name used by authority providers and imports.'],
                    'pseudonym'      => ['type' => 'string', 'nullable' => true],
                    'role'           => ['type' => 'string', 'nullable' => true, 'enum' => ['principale', 'co-autore', 'traduttore', 'illustratore', 'curatore', 'colorista']],
                ]]],
                'availability'     => ['type' => 'object', 'properties' => [
                    'copies_total'     => ['type' => 'integer'],
                    'copies_available' => ['type' => 'integer'],
                    'loanable_now'     => ['type' => 'boolean'],
                    'state'            => ['type' => 'string', 'enum' => ['available', 'on_loan', 'reserved', 'unavailable']],
                ]],
                'location'         => ['type' => 'object', 'nullable' => true, 'properties' => [
                    'label'         => ['type' => 'string', 'nullable' => true],
                    'shelf_id'      => ['type' => 'integer', 'nullable' => true],
                    'shelf_unit_id' => ['type' => 'integer', 'nullable' => true],
                    'position'      => ['type' => 'integer', 'nullable' => true],
                ]],
                'personal_history' => ['$ref' => '#/components/schemas/PersonalHistory'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function personalHistorySchema(): array
    {
        return [
            'type'       => 'object',
            'description' => 'Authenticated user\'s relationship with this book.',
            'properties' => [
                'has_read'        => ['type' => 'boolean', 'description' => 'The user has a returned (past) loan of this book.'],
                'has_reserved'    => ['type' => 'boolean', 'description' => 'The user has a pending/active reservation for this book.'],
                'has_wishlisted'  => ['type' => 'boolean', 'description' => 'This book is in the user\'s wishlist.'],
                'has_active_loan' => ['type' => 'boolean', 'description' => 'The user currently has this book on loan.'],
                'has_pending_request' => ['type' => 'boolean', 'description' => 'The user has a pending loan request for this book.'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function genreNodeSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'       => ['type' => 'integer'],
                'name'     => ['type' => 'string'],
                'children' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/GenreNode']],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function searchMetaSchema(): array
    {
        return [
            'allOf' => [['$ref' => '#/components/schemas/MetaObject']],
            'type'  => 'object',
            'properties' => [
                'next_cursor' => ['type' => 'string', 'nullable' => true],
                'total_count' => ['type' => 'integer', 'nullable' => true],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function loanItemSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'          => ['type' => 'integer'],
                'book_id'     => ['type' => 'integer'],
                'title'       => ['type' => 'string'],
                'cover_url'   => ['type' => 'string', 'format' => 'uri', 'nullable' => true],
                'status'      => ['type' => 'string', 'description' => 'Raw prestiti.stato value.'],
                'status_label' => ['type' => 'string', 'description' => 'Server-localized label for status (since 1.4.3). Fallback for clients without a local mapping for a state; known states may keep device-localized wording.'],
                'requested_at' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'Date the loan request was created (since 1.4.3). The honest date for cancelled/expired loans, which never went out.'],
                'loaned_at'   => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                'due_at'      => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                'effective_due_at' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'Usable return day after the copy branch closures. Display this date; due_at retains the stored deadline.'],
                'is_overdue' => ['type' => 'boolean', 'description' => 'Server-authoritative lateness in the library timezone and branch calendar, even if raw status awaits reconciliation.'],
                'due_attention' => [
                    'type' => 'boolean',
                    'description' => 'True when the effective return day of an active in-progress/overdue loan is today or earlier in the application timezone.',
                ],
                'pickup_deadline' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'Last day to collect a ready-for-pickup (da_ritirare) loan, moved to the next open day of the copy branch (since 1.12.0). Null when no pickup day is stored, and for every other state.'],
                'returned_at' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                'renewals'    => ['type' => 'integer', 'nullable' => true],
                'cancellable' => ['type' => 'boolean', 'description' => 'Presentation hint: true for owned pending, scheduled, or ready-for-pickup rows accepted by DELETE /loans/{id} (since 1.4.4).'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function reservationItemSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'             => ['type' => 'integer'],
                'book_id'        => ['type' => 'integer'],
                'title'          => ['type' => 'string'],
                'cover_url'      => ['type' => 'string', 'format' => 'uri', 'nullable' => true],
                'status'         => ['type' => 'string'],
                'queue_position' => ['type' => 'integer', 'nullable' => true],
                'requested_from' => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                'requested_to'   => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                'reserved_at'    => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                'expires_at'     => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function reservationRequestSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['book_id'],
            'properties' => [
                'book_id'      => ['type' => 'integer'],
                'desired_date' => ['type' => 'string', 'format' => 'date', 'nullable' => true, 'description' => 'Requested start date. Today or omitted means immediate loan when a copy is free; future dates create reservations.'],
                'start_date'   => ['type' => 'string', 'format' => 'date', 'nullable' => true, 'deprecated' => true],
                'end_date'     => ['type' => 'string', 'format' => 'date', 'nullable' => true, 'description' => 'Optional return date (Mobile API 1.8.2). Omitted, the library\'s loan_duration_days is added to the start. Send the day before the first fully-booked day of GET /catalog/books/{id}/availability when the default would cross it; must not precede the start nor exceed max_loan_duration_days (422 max_duration_exceeded).'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function wishlistItemSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'book_id'          => ['type' => 'integer'],
                'title'            => ['type' => 'string'],
                'author'           => ['type' => 'string', 'nullable' => true],
                'year'             => ['type' => 'integer', 'nullable' => true],
                'cover_url'        => ['type' => 'string', 'format' => 'uri', 'nullable' => true],
                'copies_available' => ['type' => 'integer'],
                'loanable_now'     => ['type' => 'boolean'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function wishlistAddRequestSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['book_id'],
            'properties' => ['book_id' => ['type' => 'integer']],
        ];
    }

    /** @return array<string, mixed> */
    private function userProfileSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'                => ['type' => 'integer'],
                'nome'              => ['type' => 'string'],
                'cognome'           => ['type' => 'string'],
                'email'             => ['type' => 'string', 'format' => 'email'],
                'tipo_utente'       => ['type' => 'string', 'enum' => ['standard', 'premium', 'staff', 'admin']],
                'permissions' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => \App\Support\Permissions::ALL]],
                'role_name' => ['type' => 'string'],
                'backend_access' => ['type' => 'boolean'],
                'digital_access' => ['type' => 'boolean'],
                'email_verificata'  => ['type' => 'boolean'],
                'stato'             => ['type' => 'string'],
                'avatar_url'        => ['type' => 'string', 'format' => 'uri', 'nullable' => true],
                'telefono'          => ['type' => 'string', 'nullable' => true],
                'indirizzo'         => ['type' => 'string', 'nullable' => true],
                'data_nascita'      => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                'cod_fiscale'       => ['type' => 'string', 'nullable' => true, 'description' => 'Omitted when the admin has hidden the field (listed in hidden_fields).'],
                'sesso'             => ['type' => 'string', 'nullable' => true, 'description' => 'Omitted when the admin has hidden the field (listed in hidden_fields).'],
                'locale'            => ['type' => 'string', 'nullable' => true],
                'custom_fields'     => [
                    'type'  => 'array',
                    'items' => ['$ref' => '#/components/schemas/CustomProfileField'],
                ],
                'hidden_fields'     => [
                    'type'        => 'array',
                    'description' => 'Built-in fields the admin has hidden (Settings -> Registration). They are omitted from this payload and ignored by PATCH /me, which keeps the stored value. Empty when every field is shown.',
                    'items'       => ['type' => 'string', 'enum' => ['sesso', 'cod_fiscale']],
                ],
                'patron_type'       => [
                    'type'        => ['object', 'null'],
                    'description' => 'Since 1.10.0 (Pinakes 0.9.0): the patron type whose circulation rules apply to the reader, their own or the library default. Null with circulation_rules off or when no type exists.',
                    'properties'  => ['id' => ['type' => 'integer'], 'code' => ['type' => 'string'], 'name' => ['type' => 'string']],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function updateProfileRequestSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'nome'          => ['type' => 'string', 'maxLength' => 100],
                'cognome'       => ['type' => 'string', 'maxLength' => 100],
                'telefono'      => ['type' => 'string'],
                'indirizzo'     => ['type' => 'string'],
                'data_nascita'  => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                'cod_fiscale'   => ['type' => 'string', 'nullable' => true, 'description' => 'Ignored (stored value kept) when the admin has hidden the field.'],
                'sesso'         => ['type' => 'string', 'nullable' => true, 'description' => 'Ignored (stored value kept) when the admin has hidden the field.'],
                'locale'        => ['type' => 'string', 'nullable' => true],
                'custom_fields' => [
                    'type'                 => 'object',
                    'description'          => 'When omitted, all custom values are preserved. Within the map, omitted ids are preserved and an explicitly empty value clears that field.',
                    'additionalProperties' => ['type' => 'string', 'maxLength' => 1000],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function changePasswordRequestSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['current_password', 'password', 'password_confirm'],
            'properties' => [
                'current_password' => ['type' => 'string'],
                'password'         => ['type' => 'string', 'minLength' => 8, 'maxLength' => 72],
                'password_confirm' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 72],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function messageRequestSchema(): array
    {
        // Mirror the real ActionsController::sendMessage contract: the message
        // text is `messaggio` (aliases `message` / `body` are accepted); nome/
        // cognome/email default to the authenticated user when omitted; telefono/
        // indirizzo are optional. The previous schema wrongly required
        // subject/body — the controller never reads `subject`.
        return [
            'type'        => 'object',
            'required'    => ['messaggio'],
            'description' => 'nome/cognome/email default to the authenticated user when omitted. The message text is `messaggio` (aliases: `message`, `body`).',
            'properties'  => [
                'messaggio' => ['type' => 'string', 'maxLength' => 5000, 'description' => 'Message text.'],
                'message'   => ['type' => 'string', 'maxLength' => 5000, 'description' => 'Alias of `messaggio`.'],
                'body'      => ['type' => 'string', 'maxLength' => 5000, 'description' => 'Alias of `messaggio`.'],
                'nome'      => ['type' => 'string', 'maxLength' => 100],
                'cognome'   => ['type' => 'string', 'maxLength' => 100],
                'email'     => ['type' => 'string', 'format' => 'email'],
                'telefono'  => ['type' => 'string'],
                'indirizzo' => ['type' => 'string'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function notificationItemSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'         => ['type' => 'string', 'description' => 'Opaque notification identifier.'],
                'type'       => ['type' => 'string', 'enum' => ['loan_due', 'loan_overdue', 'reservation_ready', 'new_message', 'book_available']],
                'title'      => ['type' => 'string'],
                'message'    => ['type' => 'string'],
                'book_id'    => ['type' => 'integer', 'nullable' => true],
                'date'       => ['type' => 'string', 'nullable' => true, 'description' => 'ISO date or date-time associated with the notification.'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function pushSubscribeRequestSchema(): array
    {
        return [
            'type'        => 'object',
            'required'    => ['provider'],
            'description' => 'Register a push endpoint. For UnifiedPush provide `endpoint` + optional `public_key`/`auth`. For FCM provide `registration_id`.',
            'properties'  => [
                'provider'        => ['type' => 'string', 'enum' => ['unifiedpush', 'fcm']],
                'endpoint'        => ['type' => 'string', 'format' => 'uri', 'description' => 'UnifiedPush: the distributor-provided HTTPS endpoint URL.'],
                'public_key'      => ['type' => 'string', 'description' => 'UnifiedPush WebPush: base64url-encoded ECDH public key.'],
                'auth'            => ['type' => 'string', 'description' => 'UnifiedPush WebPush: base64url-encoded auth secret.'],
                'registration_id' => ['type' => 'string', 'description' => 'FCM: the registration token from the FCM SDK.'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function pushPrefsSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'loan_due'          => ['type' => 'boolean', 'description' => 'Notify when a loan is due soon.'],
                'loan_overdue'      => ['type' => 'boolean', 'description' => 'Notify when a loan is overdue.'],
                'reservation_ready' => ['type' => 'boolean', 'description' => 'Notify when a reservation is ready for pick-up.'],
                'new_message'       => ['type' => 'boolean', 'description' => 'Reserved: accepted and stored for forward compatibility, but no event produces a new_message push yet (the library has no in-app reply to contact messages). Messages sent with POST /messages are answered by e-mail.'],
                'book_available'    => ['type' => 'boolean', 'description' => 'Notify when a wishlisted/reserved book is available again.'],
                'quiet_start'       => ['type' => 'string', 'pattern' => '^\\d{2}:\\d{2}$', 'nullable' => true, 'example' => '22:00', 'description' => 'Quiet hours start (HH:MM, instance time zone).'],
                'quiet_end'         => ['type' => 'string', 'pattern' => '^\\d{2}:\\d{2}$', 'nullable' => true, 'example' => '08:00', 'description' => 'Quiet hours end (HH:MM).'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function healthPayloadSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'name'                 => ['type' => 'string', 'description' => 'Library name.'],
                'logo'                 => ['type' => 'string', 'format' => 'uri', 'nullable' => true],
                'version'              => ['type' => 'string', 'description' => 'Pinakes application version.'],
                'api_version'          => ['type' => 'string', 'example' => 'v1'],
                'features'             => [
                    'type'       => 'object',
                    'properties' => [
                        'catalog'       => ['type' => 'boolean'],
                        'loans'         => ['type' => 'boolean'],
                        'reservations'  => ['type' => 'boolean'],
                        'wishlist'      => ['type' => 'boolean'],
                        'messages'      => ['type' => 'boolean'],
                        'notifications' => ['type' => 'boolean'],
                        'push'          => ['type' => 'boolean'],
                        'fines'             => ['type' => 'boolean', 'description' => 'Since 1.9.0: the patron ledger is available (GET /me/movements answers). Automatic fines and debt blocking have independent switches. Absent on older servers: treat as false.'],
                        'automatic_fines'   => ['type' => 'boolean', 'description' => 'The ledger and automatic overdue fines are enabled. A positive resolved daily rate is also required.'],
                        'debt_block'        => ['type' => 'boolean', 'description' => 'The ledger and debt blocking are enabled. The effective threshold and blocked state are returned by GET /me/movements.'],
                        'consultation_only' => ['type' => 'boolean', 'description' => 'Reference-only copy restrictions apply independently of patron-type rules.'],
                        'closures_calendar' => ['type' => 'boolean', 'description' => 'Since 1.9.0: the closures calendar is applied (availability closed_dates may be non-empty).'],
                        'circulation_rules' => ['type' => 'boolean', 'description' => 'Since 1.9.0: patron types and the rules matrix apply (loanable / reservations_enabled may be false).'],
                    ],
                ],
                'catalogue_mode'       => [
                    'type'        => 'boolean',
                    'description' => 'True when the instance is in catalogue-only mode (loans, reservations and wishlist disabled).',
                ],
                'loan_approval_required' => [
                    'type' => 'boolean',
                    'description' => 'False when immediate loan requests are automatically approved and move directly to da_ritirare.',
                ],
                'app_access_enabled'   => ['type' => 'boolean'],
                'registration_enabled' => ['type' => 'boolean'],
                'registration'         => ['$ref' => '#/components/schemas/RegistrationConfig'],
                'private_mode'         => ['type' => 'boolean'],
                'vapid_public_key'     => [
                    'type'        => 'string',
                    'nullable'    => true,
                    'description' => 'VAPID public key (base64url uncompressed P-256 point) to use as the Web Push / UnifiedPush applicationServerKey. Null when push is not set up.',
                ],
            ],
        ];
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function baseUrl(ServerRequestInterface $request): string
    {
        $uri = $request->getUri();
        $base = $uri->getScheme() . '://' . $uri->getHost();
        $port = $uri->getPort();
        if ($port !== null && $port !== 80 && $port !== 443) {
            $base .= ':' . $port;
        }

        $basePath = defined('BASE_PATH') ? (string) BASE_PATH : '';

        return rtrim($base . $basePath, '/');
    }

    /** @return array<string, mixed> */
    private function reviewSchema(): array
    {
        return [
            'type'        => 'object',
            'description' => 'A single book review. `status` (pendente|approvata|rifiutata) is server-extra: reviews are moderated and a just-submitted/edited review is pending until an admin approves it.',
            'properties'  => [
                'id'         => ['type' => 'integer'],
                'rating'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
                'text'       => ['type' => 'string', 'nullable' => true],
                'user_name'  => ['type' => 'string'],
                'is_mine'    => ['type' => 'boolean'],
                'status'     => ['type' => 'string', 'enum' => ['pendente', 'approvata', 'rifiutata']],
                'created_at' => ['type' => 'string', 'format' => 'date-time', 'example' => '2026-07-06T09:30:00Z'],
                'updated_at' => ['type' => 'string', 'format' => 'date-time', 'example' => '2026-07-06T09:30:00Z'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function reviewRequestSchema(): array
    {
        return [
            'type'       => 'object',
            'required'   => ['rating'],
            'properties' => [
                'rating' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
                'text'   => ['type' => 'string', 'maxLength' => 2000, 'nullable' => true],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function bookReviewsSchema(): array
    {
        return [
            'type'        => 'object',
            'description' => 'Aggregate (approved reviews only) + the caller\'s own review (any state) + other users\' approved reviews. `meta.next_cursor` pages `items`.',
            'properties'  => [
                'average'      => ['type' => 'number', 'format' => 'float'],
                'count'        => ['type' => 'integer'],
                'distribution' => [
                    'type'       => 'object',
                    'properties' => [
                        '1' => ['type' => 'integer'],
                        '2' => ['type' => 'integer'],
                        '3' => ['type' => 'integer'],
                        '4' => ['type' => 'integer'],
                        '5' => ['type' => 'integer'],
                    ],
                ],
                'can_review'   => ['type' => 'boolean', 'description' => 'The caller has borrowed this title (eligibility only — independent of having already reviewed).'],
                'mine'         => ['allOf' => [['$ref' => '#/components/schemas/Review']], 'nullable' => true],
                'items'        => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Review']],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function myReviewSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'id'          => ['type' => 'integer'],
                'book_id'     => ['type' => 'integer'],
                'book_title'  => ['type' => 'string'],
                'book_author' => ['type' => 'string', 'nullable' => true],
                'cover_url'   => ['type' => 'string', 'format' => 'uri', 'nullable' => true],
                'rating'      => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
                'text'        => ['type' => 'string', 'nullable' => true],
                'status'      => ['type' => 'string', 'enum' => ['pendente', 'approvata', 'rifiutata']],
                'created_at'  => ['type' => 'string', 'format' => 'date-time', 'example' => '2026-07-06T09:30:00Z'],
                'updated_at'  => ['type' => 'string', 'format' => 'date-time', 'example' => '2026-07-06T09:30:00Z'],
            ],
        ];
    }

    private function appVersion(): string
    {
        $file = dirname(__DIR__, 5) . '/version.json';
        if (is_file($file)) {
            $raw = file_get_contents($file);
            if ($raw !== false) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && isset($decoded['version']) && is_string($decoded['version'])) {
                    return $decoded['version'];
                }
            }
        }

        return '0.0.0';
    }
}
