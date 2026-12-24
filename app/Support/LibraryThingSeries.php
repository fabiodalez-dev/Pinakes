<?php
declare(strict_types=1);

namespace App\Support;

/**
 * The "Series" cell of a LibraryThing file: the name of the series and the number
 * of the book in it, in one text. Written by both exports, read by the import.
 */
final class LibraryThingSeries
{
    /** "14", "3A", "vol. 2", "XIV" after " ; ", the ISBD way of numbering a series. */
    private const NUMBER = '(?:[^\s;()]+\s+)?[^\s;()]*\d[^\s;()]*|[IVXLCDM]+';

    /**
     * @return array{name: string, number: string|null}
     */
    public static function parse(string $cell): array
    {
        $cell = trim($cell);
        // "Name ;" is a name without a number, whatever the name ends with
        if (preg_match('/^(.+?)\s+;\z/us', $cell, $m)) {
            return ['name' => $m[1], 'number' => null];
        }
        // "BookBlock : strumenti di autodifesa culturale ; 14"
        // "Harry Potter (3)"
        if (preg_match('/^(.+?)\s*;\s*(\d+)\z/us', $cell, $m)
            || preg_match('/^(.+?)\s+;\s+(' . self::NUMBER . ')\z/us', $cell, $m)
            || preg_match('/^(.+?)\s*\((\d+)\)\z/us', $cell, $m)) {
            return ['name' => trim($m[1]), 'number' => $m[2]];
        }

        return ['name' => $cell, 'number' => null];
    }

    /**
     * The cell parse() reads back as the same name and number. A number it could
     * not tell from the name (free text) is left out: the name stays right.
     */
    public static function format(string $name, string $number): string
    {
        $name = trim($name);
        $number = trim($number);
        if ($name === '') {
            return '';
        }
        if ($number !== '' && self::parse("{$name} ; {$number}") === ['name' => $name, 'number' => $number]) {
            return "{$name} ; {$number}";
        }

        return self::parse($name) === ['name' => $name, 'number' => null] ? $name : "{$name} ;";
    }
}
