<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Internationalization (i18n) Support
 *
 * Provides translation functions for multilingual support.
 * Currently uses a simple no-op implementation that returns the original string.
 *
 * Future enhancement: Integrate with gettext (.po/.mo files) for full i18n support.
 *
 * @package App\Support
 */
final class I18n
{
    private const LOCALE_PATTERN = '/^[a-z]{2}_[A-Z]{2}$/';
    /**
     * Current locale (default: Italian or APP_LOCALE/system_settings if available)
     */
    private static string $locale = 'it_IT';

    /**
     * Installation locale (fixed at installation time, never changes)
     * This is the default locale from the database (is_default=1)
     */
    private static string $installationLocale = 'it_IT';

    /**
     * Available locales (fallback/default when DB not available)
     */
    private static array $availableLocales = [
        'it_IT' => 'Italiano',
        'en_US' => 'English',
        'de_DE' => 'Deutsch',
        'fr_FR' => 'Français',
        'da_DK' => 'Dansk',
        'ru_RU' => 'Русский',
    ];

    /**
     * Languages cache loaded from database
     */
    private static ?array $languagesCache = null;

    /**
     * Flag to track if languages have been loaded from database
     */
    private static bool $languagesLoadedFromDb = false;

    /**
     * Translation cache
     */
    private static array $translations = [];

    /**
     * Flag to track if translations have been loaded
     */
    private static bool $translationsLoaded = false;

    /**
     * Initialize locale from environment and database.
     *
     * - Reads APP_LOCALE from .env (via getenv) if present.
     * - Reads default language from languages table if available.
     * - Falls back to it_IT.
     *
     * This SHOULD be called once early in bootstrap, with a valid mysqli $db.
     */
    public static function bootstrap(?\mysqli $db = null): void
    {
        // 1) Start with APP_LOCALE from environment if valid
        $envLocale = getenv('APP_LOCALE') ?: '';
        $envLocale = self::normalizeLocaleCode($envLocale);
        if (self::isValidLocaleCode($envLocale)) {
            self::$locale = $envLocale;
            self::$installationLocale = $envLocale;
        }

        // 2) Prefer locale stored in system settings if available
        if ($db instanceof \mysqli) {
            $systemLocale = self::fetchSystemLocale($db);
            if ($systemLocale !== null) {
                self::$locale = $systemLocale;
                self::$installationLocale = $systemLocale;
            }
        }

        // 3) If DB available, prefer active default language from languages table
        if ($db instanceof \mysqli) {
            try {
                $result = $db->query("SELECT code FROM languages WHERE is_default = 1 AND is_active = 1 LIMIT 1");
                if ($result && ($row = $result->fetch_assoc())) {
                    $code = self::normalizeLocaleCode((string)$row['code']);
                    if (self::isValidLocaleCode($code)) {
                        self::$locale = $code;
                        self::$installationLocale = $code;
                    }
                }
            } catch (\Throwable $e) {
                // Ignore DB bootstrap errors, keep env/fallback locale
            }
        }
    }

    /**
     * Load languages from database
     *
     * This method should be called during application bootstrap to load
     * available languages from the database. Falls back to hardcoded locales
     * if database is not available.
     *
     * @param \mysqli $db Database connection
     * @return bool True if languages loaded successfully
     */
    public static function loadFromDatabase(\mysqli $db): bool
    {
        if (self::$languagesLoadedFromDb) {
            return true; // Already loaded
        }

        try {
            // Active languages barely ever change: serve them from the
            // cross-request cache (invalidated by the languages admin) and hit
            // the DB only on miss.
            $rows = QueryCache::get('i18n_languages');
            if (!is_array($rows)) {
                $result = $db->query("
                    SELECT code, native_name, is_default
                    FROM languages
                    WHERE is_active = 1
                    ORDER BY is_default DESC, code ASC
                ");

                if (!$result) {
                    return false; // Query failed, use fallback
                }

                $rows = $result->fetch_all(MYSQLI_ASSOC);
                QueryCache::set('i18n_languages', $rows, 300);
            }

            $languages = [];
            $defaultLocale = null;

            foreach ($rows as $row) {
                $code = self::normalizeLocaleCode((string)$row['code']);

                if (!self::isValidLocaleCode($code)) {
                    continue; // Skip invalid locale codes to prevent injection
                }

                $languages[$code] = $row['native_name'];

                if ($row['is_default']) {
                    $defaultLocale = $code;
                }
            }

            if (!empty($languages)) {
                self::$languagesCache = $languages;
                self::$languagesLoadedFromDb = true;

                // Set default locale from database (installation locale)
                if ($defaultLocale) {
                    self::$locale = $defaultLocale;
                    self::$installationLocale = $defaultLocale;
                }

                return true;
            }

            return false;
        } catch (\Throwable $e) {
            // If database query fails, fall back to hardcoded locales
            return false;
        }
    }

    /**
     * Load translations from JSON file for current locale
     */
    private static function loadTranslations(): void
    {
        if (self::$translationsLoaded) {
            return;
        }

        $locale = self::$locale;
        $localeDir = __DIR__ . '/../../locale/';
        $translations = [];

        // Base (shipped) translations. In the Docker image these are re-seeded on
        // every boot, so they must NOT hold admin edits.
        $translationFile = $localeDir . $locale . '.json';
        if (file_exists($translationFile)) {
            $decoded = json_decode((string) file_get_contents($translationFile), true);
            if (is_array($decoded)) {
                $translations = $decoded;
            }
        }

        // Admin overrides live in a non-reseeded subdirectory (locale/overrides/),
        // so an in-app edit of a shipped locale survives a Docker image re-seed.
        // Override values win; keys shipped only in a later base image still flow
        // through because they are absent from the override.
        $overrideFile = $localeDir . 'overrides/' . $locale . '.json';
        if (file_exists($overrideFile)) {
            $decoded = json_decode((string) file_get_contents($overrideFile), true);
            if (is_array($decoded)) {
                // Re-filter on load: an override written before the upload filter
                // existed (or edited on disk) must not reach a view unfiltered.
                $translations = array_merge($translations, TranslationSanitizer::sanitizeLoaded($decoded));
            }
        }

        self::$translations = $translations;
        self::$translationsLoaded = true;
    }

    private static function fetchSystemLocale(\mysqli $db): ?string
    {
        try {
            $stmt = $db->prepare("SELECT setting_value FROM system_settings WHERE category = 'app' AND setting_key = 'locale' LIMIT 1");
            if ($stmt === false) {
                return null;
            }

            $stmt->execute();
            $result = $stmt->get_result();
            $row = $result ? $result->fetch_assoc() : null;
            $stmt->close();

            if (!empty($row['setting_value'])) {
                $normalized = self::normalizeLocaleCode((string)$row['setting_value']);
                if (self::isValidLocaleCode($normalized)) {
                    return $normalized;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    /**
     * Translate a string
     *
     * This is the main translation function. Looks up translations from JSON files.
     *
     * Usage:
     *   I18n::translate('Hello World');
     *   I18n::translate('Welcome %s', 'John');
     *   I18n::translate('You have %d messages', 5);
     *
     * @param string $message The message to translate
     * @param mixed ...$args Optional arguments for sprintf formatting
     * @return string Translated message
     */
    public static function translate(string $message, ...$args): string
    {
        // Load translations if not already loaded
        self::loadTranslations();

        // Look for translation in current locale
        $translated = self::$translations[$message] ?? $message;

        // Apply sprintf formatting if args provided
        if (empty($args)) {
            return $translated;
        }

        return sprintf($translated, ...$args);
    }

    /**
     * Set the current locale
     *
     * @param string $locale Locale code (e.g., 'it_IT', 'en_US')
     * @return bool True if locale was set successfully, false otherwise
     */
    public static function setLocale(string $locale): bool
    {
        $locale = self::normalizeLocaleCode($locale);

        // Check against database languages if loaded, otherwise use fallback
        $availableLocales = self::$languagesLoadedFromDb && self::$languagesCache !== null
            ? self::$languagesCache
            : self::$availableLocales;

        if (!isset($availableLocales[$locale])) {
            return false;
        }

        self::$locale = $locale;

        // Reset translations cache to force reload for new locale
        self::$translations = [];
        self::$translationsLoaded = false;

        return true;
    }

    /**
     * Get current locale
     *
     * @return string Current locale code
     */
    public static function getLocale(): string
    {
        return self::$locale;
    }

    /**
     * Get installation locale (fixed at installation time)
     *
     * This returns the default locale from the database (is_default=1).
     * This locale is set during installation and never changes,
     * unlike getLocale() which can be overridden by session.
     *
     * Use this for route definitions and other system-level translations
     * that should be fixed at installation time.
     *
     * @return string Installation locale code
     */
    public static function getInstallationLocale(): string
    {
        return self::$installationLocale;
    }

    /**
     * Get available locales
     *
     * Returns languages from database if loaded, otherwise returns fallback locales.
     *
     * @return array<string, string> Array of locale codes => language names
     */
    public static function getAvailableLocales(): array
    {
        // Return database languages if loaded, otherwise use fallback
        if (self::$languagesLoadedFromDb && self::$languagesCache !== null) {
            return self::$languagesCache;
        }

        return self::$availableLocales;
    }

    /**
     * The site's content editors use its configured language, independently
     * of the operator's session language and the installed translation packs.
     * An explicitly requested active translation can be edited separately;
     * the initial editor always uses the site language.
     *
     * @return array<string, string>
     */
    public static function getContentLocales(mixed $requested = null): array
    {
        $locale = self::resolveUserLocale($requested ?? self::getInstallationLocale());
        $available = self::getAvailableLocales();
        return [$locale => $available[$locale] ?? $locale];
    }

    /**
     * Resolve a stored user preference to an active locale.
     *
     * NULL, empty and obsolete locale codes inherit the installation default.
     */
    public static function resolveUserLocale(mixed $locale): string
    {
        $availableLocales = self::getAvailableLocales();
        $requested = self::normalizeLocaleCode(is_string($locale) ? trim($locale) : '');
        if ($requested !== '' && isset($availableLocales[$requested])) {
            return $requested;
        }

        $installationLocale = self::normalizeLocaleCode(self::getInstallationLocale());
        if ($installationLocale !== '' && isset($availableLocales[$installationLocale])) {
            return $installationLocale;
        }

        $firstAvailable = array_key_first($availableLocales);
        return is_string($firstAvailable) ? $firstAvailable : 'it_IT';
    }

    /**
     * Normalize locale codes to canonical format (xx_YY)
     */
    public static function normalizeLocaleCode(string $locale): string
    {
        $locale = trim(str_replace('-', '_', $locale));

        if (preg_match('/^([a-zA-Z]{2})_([a-zA-Z]{2})$/', $locale, $matches)) {
            return strtolower($matches[1]) . '_' . strtoupper($matches[2]);
        }

        return $locale;
    }

    /**
     * Validate locale codes
     */
    public static function isValidLocaleCode(?string $locale): bool
    {
        if ($locale === null) {
            return false;
        }

        $normalized = self::normalizeLocaleCode($locale);
        return (bool)preg_match(self::LOCALE_PATTERN, $normalized);
    }

    /**
     * Translate a plural form
     *
     * Usage:
     *   I18n::translatePlural('%d book', '%d books', $count);
     *
     * @param string $singular Singular form
     * @param string $plural Plural form
     * @param int $count Count to determine which form to use
     * @param mixed ...$args Optional arguments for sprintf formatting
     * @return string Translated message
     */
    public static function translatePlural(string $singular, string $plural, int $count, ...$args): string
    {
        if (self::$locale === 'ru_RU') {
            $forms = require __DIR__ . '/russian_plurals.php';
            if (isset($forms[$singular])) {
                $last = abs($count % 10);
                $end = abs($count % 100);
                $index = ($end >= 11 && $end <= 14) ? 2 : ($last === 1 ? 0 : ($last >= 2 && $last <= 4 ? 1 : 2));
                return sprintf($forms[$singular][$index], ...($args ?: [$count]));
            }
        }

        // 1. Choose singular or plural form
        $message = ($count === 1) ? $singular : $plural;

        // 2. Translate the chosen form
        $translated = self::translate($message);

        // 3. Format with sprintf
        if (empty($args)) {
            return sprintf($translated, $count);
        }

        return sprintf($translated, $count, ...$args);
    }
}
