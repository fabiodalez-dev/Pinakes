<?php
declare(strict_types=1);

namespace App\Support;

/**
 * "Sort Character" of a LibraryThing file: the number of the character a title is
 * sorted from, counted from 1. "The Hobbit" sorts from 5, the H.
 */
final class LibraryThingSortCharacter
{
    /** Initial articles by language, as LibraryThingLanguages names it. */
    private const ARTICLES = [
        'Italian' => "il|lo|la|i|gli|le|un|uno|una|l'|un'|gl'",
        'English' => 'the|a|an',
        'French' => "le|la|les|un|une|des|l'",
        'German' => 'der|die|das|ein|eine',
        'Spanish' => 'el|la|lo|los|las|un|una|unos|unas',
        'Portuguese' => 'o|a|os|as|um|uma|uns|umas',
        'Dutch' => 'de|het|een',
        'Danish' => 'den|det|de|en|et',
        'Norwegian' => 'den|det|de|en|ei|et',
        'Swedish' => 'den|det|de|en|ett',
    ];

    /** @param string $languages the language of the book; with several, the first is the title's */
    public static function of(string $title, string $languages): string
    {
        if (trim($title) === '') {
            return '';
        }
        $language = explode(', ', LibraryThingLanguages::toEnglish($languages))[0];
        $articles = self::ARTICLES[$language] ?? null;
        // An article ends with a space, or with its own apostrophe
        if ($articles !== null
            && preg_match("/^\s*(?:{$articles})(?:(?<=')\s*|\s+)(?=\S)/iu", str_replace('’', "'", $title), $m) === 1) {
            return (string) (mb_strlen($m[0], 'UTF-8') + 1);
        }

        return '1';
    }
}
