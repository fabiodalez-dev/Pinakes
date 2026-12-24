<?php
declare(strict_types=1);

namespace App\Support;

/**
 * The language of a book as LibraryThing files name it, in English. Shared by the
 * two exports, so that the same book does not go out in two ways.
 */
final class LibraryThingLanguages
{
    /** Lower-case name in the catalogue => English name. */
    private const ENGLISH = [
        // Native names, the form the catalogue stores
        'italiano' => 'Italian', 'english' => 'English', 'français' => 'French',
        'deutsch' => 'German', 'español' => 'Spanish', 'português' => 'Portuguese',
        'русский' => 'Russian', '中文' => 'Chinese', '日本語' => 'Japanese',
        'العربية' => 'Arabic', 'nederlands' => 'Dutch', 'svenska' => 'Swedish',
        'norsk' => 'Norwegian', 'dansk' => 'Danish', 'suomi' => 'Finnish',
        'polski' => 'Polish', 'čeština' => 'Czech', 'magyar' => 'Hungarian',
        'română' => 'Romanian', 'ελληνικά' => 'Greek', 'türkçe' => 'Turkish',
        'עברית' => 'Hebrew', 'हिन्दी' => 'Hindi', '한국어' => 'Korean', 'ไทย' => 'Thai',
        'latina' => 'Latin',
        // Italian names, in older records
        'inglese' => 'English', 'francese' => 'French', 'tedesco' => 'German',
        'spagnolo' => 'Spanish', 'portoghese' => 'Portuguese', 'russo' => 'Russian',
        'cinese' => 'Chinese', 'giapponese' => 'Japanese', 'arabo' => 'Arabic',
        'olandese' => 'Dutch', 'svedese' => 'Swedish', 'norvegese' => 'Norwegian',
        'danese' => 'Danish', 'finlandese' => 'Finnish', 'polacco' => 'Polish',
        'ceco' => 'Czech', 'ungherese' => 'Hungarian', 'rumeno' => 'Romanian',
        'greco' => 'Greek', 'turco' => 'Turkish', 'ebraico' => 'Hebrew',
        'hindi' => 'Hindi', 'coreano' => 'Korean', 'thai' => 'Thai', 'latino' => 'Latin',
    ];

    /** One language or several separated by commas; an unknown one is kept as written. */
    public static function toEnglish(string $languages): string
    {
        $names = [];
        foreach (array_map('trim', explode(',', $languages)) as $name) {
            $names[] = self::ENGLISH[mb_strtolower($name, 'UTF-8')] ?? ucfirst($name);
        }

        return implode(', ', array_unique($names));
    }
}
