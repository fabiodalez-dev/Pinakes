<?php
declare(strict_types=1);

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use App\Support\DeweyDataFiles;
use App\Support\I18n;
use App\Support\SecureLogger;

class DeweyApiController
{
    private static array $deweyDataCache = [];

    private function loadDeweyData(): array
    {
        // Cache per locale
        $locale = $this->getActiveLocale();

        if (!isset(self::$deweyDataCache[$locale])) {
            // Prefer the full-locale file written by Dewey Editor, retain the
            // language-prefix file as an upgrade fallback, then fall back to
            // Italian when the selected locale has no Dewey dataset.
            $jsonPath = DeweyDataFiles::resolveReadPath($locale, 'it_IT');

            if (!file_exists($jsonPath)) {
                throw new \Exception('Dewey JSON file not found');
            }

            $jsonContent = file_get_contents($jsonPath);
            if ($jsonContent === false) {
                throw new \Exception('Unable to read Dewey JSON file');
            }

            $data = json_decode($jsonContent, true);
            if ($data === null) {
                throw new \Exception('Invalid JSON in Dewey file');
            }

            self::$deweyDataCache[$locale] = $data;
        }

        return self::$deweyDataCache[$locale];
    }

    /**
     * Determina se i dati caricati sono nel nuovo formato (code, name, level, children)
     */
    private function isNewFormat(array $data): bool
    {
        // Il nuovo formato è un array diretto, non un oggetto con chiave
        return !empty($data) && isset($data[0]['code']) && isset($data[0]['level']) && isset($data[0]['children']);
    }

    public function getCategories(Request $request, Response $response): Response
    {
        try {
            $data = $this->loadDeweyData();
            $categories = [];

            if ($this->isNewFormat($data)) {
                // Nuovo formato: estrai tutti i nodi con level = 1 (classi principali)
                foreach ($data as $item) {
                    if ($item['level'] === 1) {
                        $categories[] = [
                            'id' => $item['code'],
                            'codice' => $item['code'],
                            'nome' => $item['name']
                        ];
                    }
                }
            } else {
                // Vecchio formato: mantieni la logica esistente
                $deweyKey = isset($data['classificazione_dewey']) ? 'classificazione_dewey' : 'dewey_classification';
                $typeKey = isset($data[$deweyKey][0]['type']) && $data[$deweyKey][0]['type'] === 'classe_principale' ? 'classe_principale' : 'main_class';
                $descKey = isset($data[$deweyKey][0]['descrizione']) ? 'descrizione' : 'description';
                $codeKey = isset($data[$deweyKey][0]['codice']) ? 'codice' : 'code';

                foreach ($data[$deweyKey] as $class) {
                    if ($class['type'] === $typeKey) {
                        $categories[] = [
                            'id' => $class[$codeKey],
                            'codice' => $class[$codeKey],
                            'nome' => $class[$descKey]
                        ];
                    }
                }
            }

            $response->getBody()->write(json_encode($categories, JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            // Log detailed error internally but don't expose to client
            error_log("Dewey API categories error: " . $e->getMessage());
            $response->getBody()->write(json_encode(['error' => __('Errore nel recupero delle categorie.')], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    public function getDivisions(Request $request, Response $response): Response
    {
        try {
            $params = $request->getQueryParams();
            $categoryId = $params['category_id'] ?? '';

            if (empty($categoryId)) {
                $response->getBody()->write(json_encode(['error' => __('Parametro category_id obbligatorio.')], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $data = $this->loadDeweyData();

            // Il nuovo formato non supporta questo endpoint legacy
            if ($this->isNewFormat($data)) {
                $response->getBody()->write(json_encode([
                    'error' => __('Questo endpoint è supportato solo per il formato Dewey legacy. Usa /api/dewey/children.')
                ], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $divisions = [];

            // Supporta sia la chiave italiana che quella inglese
            $deweyKey = isset($data['classificazione_dewey']) ? 'classificazione_dewey' : 'dewey_classification';
            $typeKey = isset($data[$deweyKey][0]['type']) && $data[$deweyKey][0]['type'] === 'classe_principale' ? 'classe_principale' : 'main_class';
            $divisionsKey = isset($data[$deweyKey][0]['divisioni']) ? 'divisioni' : 'divisions';
            $divisionTypeKey = 'divisione'; // Italian
            if (isset($data[$deweyKey][0][$divisionsKey][0]['type']) && $data[$deweyKey][0][$divisionsKey][0]['type'] === 'division') {
                $divisionTypeKey = 'division'; // English
            }
            $descKey = isset($data[$deweyKey][0]['descrizione']) ? 'descrizione' : 'description';
            $codeKey = isset($data[$deweyKey][0]['codice']) ? 'codice' : 'code';

            foreach ($data[$deweyKey] as $class) {
                if ($class['type'] === $typeKey && $class[$codeKey] === $categoryId) {
                    foreach ($class[$divisionsKey] as $division) {
                        $divisions[] = [
                            'id' => $division[$codeKey],
                            'codice' => $division[$codeKey],
                            'nome' => $division[$descKey]
                        ];
                    }
                    break;
                }
            }

            $response->getBody()->write(json_encode($divisions, JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            // Log detailed error internally but don't expose to client
            error_log("Dewey API divisions error: " . $e->getMessage());
            $response->getBody()->write(json_encode(['error' => __('Errore nel recupero delle divisioni.')], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    public function getSpecifics(Request $request, Response $response): Response
    {
        try {
            $params = $request->getQueryParams();
            $divisionId = $params['division_id'] ?? '';

            if (empty($divisionId)) {
                $response->getBody()->write(json_encode(['error' => __('Parametro division_id obbligatorio.')], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $data = $this->loadDeweyData();

            // Il nuovo formato non supporta questo endpoint legacy
            if ($this->isNewFormat($data)) {
                $response->getBody()->write(json_encode([
                    'error' => __('Questo endpoint è supportato solo per il formato Dewey legacy. Usa /api/dewey/children.')
                ], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $specifics = [];

            // Supporta sia la chiave italiana che quella inglese
            $deweyKey = isset($data['classificazione_dewey']) ? 'classificazione_dewey' : 'dewey_classification';
            $typeKey = isset($data[$deweyKey][0]['type']) && $data[$deweyKey][0]['type'] === 'classe_principale' ? 'classe_principale' : 'main_class';
            $divisionsKey = isset($data[$deweyKey][0]['divisioni']) ? 'divisioni' : 'divisions';
            $sectionsKey = 'sezioni';
            if (isset($data[$deweyKey][0][$divisionsKey][0]['sections'])) {
                $sectionsKey = 'sections';
            }
            $descKey = isset($data[$deweyKey][0]['descrizione']) ? 'descrizione' : 'description';
            $codeKey = isset($data[$deweyKey][0]['codice']) ? 'codice' : 'code';

            foreach ($data[$deweyKey] as $class) {
                if ($class['type'] === $typeKey) {
                    foreach ($class[$divisionsKey] as $division) {
                        if ($division[$codeKey] === $divisionId) {
                            if (isset($division[$sectionsKey])) {
                                foreach ($division[$sectionsKey] as $section) {
                                    $specifics[] = [
                                        'id' => $section[$codeKey],
                                        'codice' => $section[$codeKey],
                                        'nome' => $section[$descKey]
                                    ];
                                }
                            }
                            break 2;
                        }
                    }
                }
            }

            $response->getBody()->write(json_encode($specifics, JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            // Log detailed error internally but don't expose to client
            error_log("Dewey API specifics error: " . $e->getMessage());
            $response->getBody()->write(json_encode(['error' => __('Errore nel recupero delle specifiche.')], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Nuovo endpoint universale: ottieni i figli di un nodo Dewey (supporta livelli infiniti)
     * GET /api/dewey/children?parent_code=599
     * Risposta: [{"code": "599.2", "name": "Marsupiali", "level": 4, "has_children": false}, ...]
     */
    public function getChildren(Request $request, Response $response): Response
    {
        try {
            $params = $request->getQueryParams();
            $parentCode = $params['parent_code'] ?? null;

            $data = $this->loadDeweyData();
            $children = [];

            if ($this->isNewFormat($data)) {
                if ($parentCode === null) {
                    // Se non c'è parent_code, ritorna le classi principali (level 1)
                    foreach ($data as $item) {
                        if ($item['level'] === 1) {
                            $children[] = [
                                'code' => $item['code'],
                                'name' => $item['name'],
                                'level' => $item['level'],
                                'has_children' => !empty($item['children'])
                            ];
                        }
                    }
                } else {
                    // Cerca il nodo parent e ritorna i suoi figli.
                    //
                    // Parent non trovato = nessun figlio tracciato. Restituiamo
                    // array vuoto con 200 invece di 404: i codici Dewey legacy
                    // del DB possono essere più specifici del JSON (es. libri
                    // importati con '305.42097' quando il JSON ferma a '305.4').
                    // Il frontend usa len === 0 come segnale di leaf per
                    // interrompere la ricorsione naturalmente, così la navigazione
                    // del cascade si ferma senza errori 404 spuri in console.
                    $parent = $this->findNodeByCode($data, $parentCode);
                    if ($parent !== null && isset($parent['children'])) {
                        foreach ($parent['children'] as $child) {
                            // Skip children con name vuoto (dati sporchi nel JSON
                            // o nel DB): mostrerebbero un'opzione dropdown illeggibile.
                            $name = trim((string) ($child['name'] ?? ''));
                            if ($name === '') {
                                continue;
                            }
                            $children[] = [
                                'code' => $child['code'],
                                'name' => $name,
                                'level' => $child['level'],
                                'has_children' => !empty($child['children'])
                            ];
                        }
                    }
                }
            } else {
                // Per il vecchio formato, fai fallback ai vecchi endpoint
                $response->getBody()->write(json_encode(['error' => __('Usa gli endpoint specifici per il formato legacy.')], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $response->getBody()->write(json_encode($children, JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            error_log("Dewey API children error: " . $e->getMessage());
            $response->getBody()->write(json_encode(['error' => __('Errore nel recupero dei figli.')], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Ricerca ricorsiva di un nodo per codice
     */
    private function findNodeByCode(array $data, string $code): ?array
    {
        foreach ($data as $item) {
            if ($item['code'] === $code) {
                return $item;
            }
            if (!empty($item['children'])) {
                $found = $this->findNodeByCode($item['children'], $code);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * Autocomplete for the Dewey pickers (book form and Emeroteca article form):
     * GET /api/dewey/autocomplete?q=… returns up to 20 {code, name} nodes whose
     * code starts with q or whose name contains it, ignoring case and accents.
     * Code matches come first, in code order, then name matches, so "59"
     * lists 590, 591… and "mammif" lists the mammals wherever they sit.
     */
    public function autocomplete(Request $request, Response $response): Response
    {
        $query = trim((string) ($request->getQueryParams()['q'] ?? ''));
        $results = [];
        try {
            ['term' => $query, 'exact' => $exact] = \App\Support\ExactSearch::parseFilter($query);
            if (mb_strlen($query) >= 2) {
                $data = $this->loadDeweyData();
                if ($this->isNewFormat($data)) {
                    $needle = $exact ? mb_strtolower($query, 'UTF-8') : self::foldForSearch($query);
                    $byCode = [];
                    $byName = [];
                    $walk = function (array $nodes) use (&$walk, &$byCode, &$byName, $query, $needle, $exact): void {
                        foreach ($nodes as $node) {
                            $code = (string) ($node['code'] ?? '');
                            $name = (string) ($node['name'] ?? '');
                            if ($code !== '' && str_starts_with($code, $query)) {
                                $byCode[$code] = ['code' => $code, 'name' => $name];
                            } elseif ($name !== '' && str_contains($exact ? mb_strtolower($name, 'UTF-8') : self::foldForSearch($name), $needle)) {
                                $byName[$code] = ['code' => $code, 'name' => $name];
                            }
                            if (!empty($node['children']) && is_array($node['children'])) {
                                $walk($node['children']);
                            }
                        }
                    };
                    $walk($data);
                    ksort($byCode, SORT_STRING);
                    ksort($byName, SORT_STRING);
                    $results = array_slice(array_values($byCode + $byName), 0, 20);
                }
            }
        } catch (\Throwable $e) {
            SecureLogger::error('Dewey API autocomplete error: ' . $e->getMessage());
            $response->getBody()->write(json_encode(['error' => __('Errore nella ricerca.')], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
        $response->getBody()->write(json_encode($results, JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /** Lower case without accents, so "eta" finds "Età" and "societa" finds "Società". */
    private static function foldForSearch(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $text = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        }
        return $text;
    }

    /**
     * Cerca e ritorna un nodo Dewey con tutte le sue informazioni
     * GET /api/dewey/search?code=599.9
     */
    public function search(Request $request, Response $response): Response
    {
        try {
            $params = $request->getQueryParams();
            $code = $params['code'] ?? '';

            if (empty($code)) {
                $response->getBody()->write(json_encode(['error' => __('Parametro code obbligatorio.')], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $data = $this->loadDeweyData();
            $result = null;

            if ($this->isNewFormat($data)) {
                $node = $this->findNodeByCode($data, $code);
                if ($node) {
                    $result = [
                        'code' => $node['code'],
                        'name' => $node['name'],
                        'level' => $node['level'],
                        'has_children' => !empty($node['children'])
                    ];
                }
            } else {
                // Per il vecchio formato, fai fallback ai vecchi endpoint
                $response->getBody()->write(json_encode(['error' => __('Usa gli endpoint specifici per il formato legacy.')], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            if ($result) {
                $response->getBody()->write(json_encode($result, JSON_UNESCAPED_UNICODE));
            } else {
                $response->getBody()->write(json_encode(['error' => __('Codice Dewey non trovato.')], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
            }

            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            error_log("Dewey API search error: " . $e->getMessage());
            $response->getBody()->write(json_encode(['error' => __('Errore nella ricerca.')], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Returns the full ancestor path for a Dewey code with names
     * GET /api/dewey/path?code=135
     * Response: [{"code":"100","name":"Filosofia e psicologia"},{"code":"130","name":"Parapsicologia e occultismo"},{"code":"135","name":"Sogni e misteri"}]
     */
    public function getPath(Request $request, Response $response): Response
    {
        try {
            $params = $request->getQueryParams();
            $code = $params['code'] ?? '';

            if (empty($code)) {
                $response->getBody()->write(json_encode(['error' => __('Parametro code obbligatorio.')], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $data = $this->loadDeweyData();

            if (!$this->isNewFormat($data)) {
                $response->getBody()->write(json_encode(['error' => __('Usa gli endpoint specifici per il formato legacy.')], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Build hierarchical path codes (mirrors JS getCodePath logic)
            $codeParts = $this->getCodePath($code);

            // Resolve names for each code in the path
            $path = [];
            foreach ($codeParts as $pathCode) {
                $node = $this->findNodeByCode($data, $pathCode);
                $path[] = [
                    'code' => $pathCode,
                    'name' => $node ? $node['name'] : $pathCode,
                ];
            }

            $response->getBody()->write(json_encode($path, JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            error_log("Dewey API path error: " . $e->getMessage());
            $response->getBody()->write(json_encode(['error' => __('Errore nel recupero del percorso.')], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    /**
     * Compute the hierarchical code path for a Dewey code
     * e.g. "135" => ["100", "130", "135"]
     * e.g. "599.93" => ["500", "590", "599", "599.9", "599.93"]
     *
     * @return string[]
     */
    private function getCodePath(string $code): array
    {
        // Up to 12 decimals, like DeweyValidator::MAX_DECIMAL_DIGITS.
        if (!preg_match('/^\d{3}(\.\d{1,12})?\z/', $code)) {
            return [$code];
        }

        $path = [];

        // Main class (X00)
        $mainClass = $code[0] . '00';
        $path[] = $mainClass;

        if ($code === $mainClass) {
            return $path;
        }

        // Division (XX0) if different from main class
        $division = substr($code, 0, 2) . '0';
        if ($division !== $mainClass) {
            $path[] = $division;
        }

        // Section (XXX) if different from division and main class
        $intPart = explode('.', $code)[0];
        if (strlen($intPart) === 3 && $intPart !== $division && $intPart !== $mainClass) {
            $path[] = $intPart;
        }

        // Decimal parts (XXX.X, XXX.XX, etc.)
        if (str_contains($code, '.')) {
            [$base, $decimal] = explode('.', $code);
            if (!in_array($base, $path, true)) {
                $path[] = $base;
            }
            for ($i = 1; $i <= strlen($decimal); $i++) {
                $path[] = $base . '.' . substr($decimal, 0, $i);
            }
        }

        return $path;
    }

    public function reseed(Request $request, Response $response): Response
    {
        // CSRF validated by CsrfMiddleware
        // Per compatibilità con il codice esistente, ma ora non fa nulla
        // perché i dati vengono dal JSON
        $response->getBody()->write(json_encode(['success' => true, 'message' => __('I dati provengono dal file JSON, nessun seeding necessario.')], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Determina la lingua attiva tenendo conto di sessione, I18n e fallback.
     */
    private function getActiveLocale(): string
    {
        // Session override (es. utente che cambia lingua dal frontend)
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['locale'])) {
            $sessionLocale = I18n::normalizeLocaleCode((string) $_SESSION['locale']);
            if (I18n::isValidLocaleCode($sessionLocale)) {
                return $sessionLocale;
            }
        }

        // Usa il locale corrente impostato da I18n (che legge APP_LOCALE / languages)
        $locale = I18n::getLocale();
        if (!I18n::isValidLocaleCode($locale)) {
            $locale = I18n::getInstallationLocale();
        }

        // Fallback finale alla lingua italiana per sicurezza
        if (!I18n::isValidLocaleCode($locale)) {
            return 'it_IT';
        }

        return I18n::normalizeLocaleCode($locale);
    }
}
