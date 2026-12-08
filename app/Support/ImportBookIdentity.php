<?php
declare(strict_types=1);

namespace App\Support;

/**
 * What tells one book from another in a row of an import file, shared by the
 * CSV and the LibraryThing importers. A number in an "id" column can be ours or
 * another program's: it may only select a catalogue book that the rest of the
 * row does not contradict.
 */
trait ImportBookIdentity
{
    /**
     * Whether the row and the catalogue book both carry identifiers and none
     * of them is shared: another edition, which an id found in the file
     * must not select (the update would replace its ISBN and
     * metadata). ISBN-10, ISBN-13 and a numeric EAN are compared in one form, the
     * 13-digit one (an ISBN-10 is converted), so "9780441172719" on the book
     * and "0441172717" on the row are the same book.
     *
     * @param array<string, mixed> $book
     * @param array<string, mixed> $data
     */
    private static function conflictingIdentifiers(array $book, array $data): bool
    {
        $identities = static function (array $r): array {
            $out = [];
            foreach (['isbn13', 'isbn10', 'ean'] as $column) {
                $raw = strtoupper(trim((string) ($r[$column] ?? '')));
                if ($raw === '') {
                    continue;
                }
                // Only an ISBN-10 or an all-digit EAN/UPC (8, 12, 13 or 14
                // digits, spaces and hyphens aside) is reduced to digits; any
                // other code (an inventory barcode such as "INV-A1") stays
                // as typed, so two different codes never become one key.
                $compact = (string) preg_replace('/[\s\-]+/', '', $raw);
                if (preg_match('/^\d{9}[\dX]$/', $compact) === 1) {
                    $out['n:' . (\App\Support\IsbnFormatter::isbn10ToIsbn13($compact) ?? $compact)] = true;
                } elseif (preg_match('/^(\d{8}|\d{12,14})$/', $compact) === 1) {
                    $out['n:' . $compact] = true;
                } else {
                    $out['s:' . $raw] = true;
                }
            }
            return $out;
        };
        $mine = $identities($book);
        $theirs = $identities($data);
        return $mine !== [] && $theirs !== [] && array_intersect_key($mine, $theirs) === [];
    }

    /** Titles compared the way a reader would: entities, case and spacing aside. */
    private static function sameTitle(string $a, string $b): bool
    {
        $normalize = static function (string $title): string {
            $title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $title)), 'UTF-8');
        };
        return $normalize($a) !== '' && $normalize($a) === $normalize($b);
    }
}
