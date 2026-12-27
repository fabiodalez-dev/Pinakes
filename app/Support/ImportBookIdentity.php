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
    /** @param array<string, mixed> $data */
    abstract private function findExistingBook(\mysqli $db, array $data): ?int;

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

    /**
     * The live book that has the row's ISBN only in its other form: an ISBN-10 and
     * its ISBN-13 are one number. For a row with one of the two; with both, the
     * lookup by column has already asked for each.
     *
     * @param array<string, mixed> $data
     */
    private function bookIdByOtherIsbnForm(\mysqli $db, array $data): ?int
    {
        $isbn10 = trim((string) ($data['isbn10'] ?? ''));
        $isbn13 = trim((string) ($data['isbn13'] ?? ''));
        if (($isbn10 === '') === ($isbn13 === '')) {
            return null;
        }
        [$column, $value] = $isbn13 === ''
            ? ['isbn13', IsbnFormatter::isbn10ToIsbn13($isbn10)]
            : ['isbn10', IsbnFormatter::isbn13ToIsbn10($isbn13)];
        if ($value === null) {
            return null;
        }
        $stmt = $db->prepare("SELECT id FROM libri WHERE {$column} = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->bind_param('s', $value);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return is_array($row) ? (int) $row['id'] : null;
    }

    /**
     * The row carries one form of the ISBN and the book has that same number in the
     * other form too: it is not a different ISBN, so it stays.
     *
     * @param array<string, mixed> $book
     * @return array{0: string|null, 1: string|null} ISBN-10 and ISBN-13 to store
     */
    private static function withStoredIsbnForm(?string $isbn10, ?string $isbn13, array $book): array
    {
        if ($isbn13 === null && $isbn10 !== null && !empty($book['isbn13'])
            && IsbnFormatter::isbn10ToIsbn13($isbn10) === $book['isbn13']) {
            $isbn13 = $book['isbn13'];
        } elseif ($isbn10 === null && $isbn13 !== null && !empty($book['isbn10'])
            && IsbnFormatter::isbn10ToIsbn13((string) $book['isbn10']) === $isbn13) {
            $isbn10 = $book['isbn10'];
        }
        return [$isbn10, $isbn13];
    }

    /**
     * The live books with this title and this author, oldest first: the last resort
     * for a row without an identifier that finds its book.
     *
     * @return list<array<string, mixed>>
     */
    private function booksByTitleAndAuthor(\mysqli $db, string $title, string $author): array
    {
        if ($title === '' || trim($author) === '') {
            return [];
        }
        // Normalize author name to match DB format (e.g. "Levi, Primo" → "Primo Levi").
        // A name in quotes keeps them through normalize() (#501): the
        // quotes are never part of a stored name, and they mean this
        // exact spelling, so a quoted author matches only an author
        // written the same way (accents distinct, case ignored), like
        // AuthorRepository::findByCanonicalName(). An unquoted author
        // keeps the accent-tolerant `a.nome = ?` comparison.
        $normalizedAuthor = AuthorNormalizer::normalize($author);
        $quotedAuthor = ExactSearch::quotedValue($normalizedAuthor);
        $authorMatch = $quotedAuthor !== null
            ? ExactSearch::equalsCondition('a.nome', $quotedAuthor)
            : ['sql' => 'a.nome = ?', 'params' => [$normalizedAuthor], 'types' => 's'];
        $stmt = $db->prepare("
            SELECT DISTINCT l.id, l.titolo, l.isbn13, l.isbn10, l.ean
            FROM libri l
            JOIN libri_autori al ON l.id = al.libro_id
            JOIN autori a ON al.autore_id = a.id
            WHERE l.titolo = ?
            AND al.ruolo = 'principale'
            AND {$authorMatch['sql']}
            AND l.deleted_at IS NULL
            ORDER BY l.id
        ");
        $stmt->bind_param('s' . $authorMatch['types'], $title, ...$authorMatch['params']);
        $stmt->execute();
        $books = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $books;
    }

    /**
     * The book a row refers to by title and first author, when nothing else found it.
     * Never another edition; a row without identifiers goes to the book without them
     * when there is one. A book that has them is taken only when $identifiedToo allows
     * it and it is the only one: between two editions nothing says which.
     *
     * @param array<string, mixed> $data
     * @param array<int, true> $exclude books that cannot be the one of this row
     */
    private function bookIdByTitleAndAuthor(\mysqli $db, array $data, string $firstAuthor, bool $identifiedToo, array $exclude = []): ?int
    {
        $withIdentifier = [];
        foreach ($this->booksByTitleAndAuthor($db, (string) ($data['titolo'] ?? ''), $firstAuthor) as $book) {
            if (self::conflictingIdentifiers($book, $data)) {
                continue;
            }
            if (!self::hasIdentifier($data) && self::hasIdentifier($book)) {
                $withIdentifier[] = (int) $book['id'];
            } elseif (!isset($exclude[(int) $book['id']])) {
                return (int) $book['id'];
            }
        }
        return $identifiedToo && count($withIdentifier) === 1 && !isset($exclude[$withIdentifier[0]]) ? $withIdentifier[0] : null;
    }

    /**
     * The volume a row of a set is about: by an identifier of its own when it has
     * one, else by title and series number among the volumes with that ISBN, else
     * a book of the catalogue that was recorded without it and joins the set now.
     *
     * @param array<string, mixed> $data
     * @param bool $foreignId the id of the row is another program's
     * @param array<int, true> $written the books this import has created
     */
    private function findVolume(\mysqli $db, array $data, string $setCode, bool $foreignId = false, array $written = []): ?int
    {
        $own = $data;
        $own['id'] = $own['external_id'] = null;
        $own['titolo'] = '';
        foreach (SharedIsbn::ownColumnsWith($data, $setCode) as $column) {
            $own[$column] = null;
        }
        $byOwn = self::hasIdentifier($own) ? $this->findExistingBook($db, $own) : null;
        if ($byOwn !== null && $this->codeOfAnotherVolume($db, $data, $byOwn, $written) !== null) {
            $byOwn = null; // a second code the volumes of the file share: not this one's
        }
        return $byOwn
            ?? SetVolumeRow::volume($db, $data, $setCode, $foreignId)
            ?? $this->bookJoiningSet($db, $data, $setCode, $foreignId);
    }

    /**
     * The book the row names by id and title, or the one without identifiers that
     * has its title and first author: until now a volume could only be recorded
     * without the ISBN of the set.
     *
     * @param array<string, mixed> $data
     * @throws \RuntimeException when more than one book could be the one
     */
    private function bookJoiningSet(\mysqli $db, array $data, string $setCode, bool $foreignId): ?int
    {
        $title = trim((string) ($data['titolo'] ?? ''));
        $load = static function (int $id) use ($db): ?array {
            $stmt = $db->prepare('SELECT id, titolo, isbn13, isbn10, ean, isbn_set, numero_serie FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $book = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return is_array($book) ? $book : null;
        };
        foreach (['id' => !$foreignId, 'external_id' => false] as $column => $ours) {
            $id = trim((string) ($data[$column] ?? ''));
            $book = ctype_digit($id) ? $load((int) $id) : null;
            if ($book !== null && (self::sameTitle((string) $book['titolo'], $title) || ($ours && $title === ''))
                // The id of another program can be equal by chance to one of ours.
                && ($ours || SetVolumeRow::sameNumber($data, $book))
                && SetVolumeRow::mayJoin($db, $data, $book, $setCode, $ours)) {
                return (int) $book['id'];
            }
        }
        $found = [];
        $firstAuthor = trim((string) (preg_split('/[;|]/', (string) ($data['autori'] ?? '')) ?: [''])[0]);
        foreach ($this->booksByTitleAndAuthor($db, $title, $firstAuthor) as $row) {
            $book = self::hasIdentifier($row) ? null : $load((int) $row['id']);
            if ($book !== null && SetVolumeRow::mayJoin($db, $data, $book, $setCode, false)) {
                $found[(int) $book['id']] = SetVolumeRow::sameNumber($data, $book);
            }
        }
        $numbered = array_filter($found);
        $found = $numbered !== [] ? $numbered : $found;
        if (count($found) > 1) {
            throw new \RuntimeException(SetVolumeRow::ambiguousMessage());
        }
        return array_key_first($found);
    }

    /**
     * The ISBN of the set the row belongs to: SetVolumeRow::code(), or the one it
     * shares with a volume this import has already created. To be asked before the
     * transaction starts, so that the lock of the set is held from then on.
     *
     * @param array<string, mixed> $data
     * @param array<int, true> $written the books this import has created
     */
    private function setCodeOfRow(\mysqli $db, array $data, array $written): ?string
    {
        $code = SetVolumeRow::code($db, $data);
        if ($code !== null || $written === [] || trim((string) ($data['collana'] ?? '')) === ''
            || trim((string) ($data['numero_serie'] ?? '')) === '' || !self::hasIdentifier($data)) {
            return $code;
        }
        $bookId = $this->findExistingBook($db, $data);
        return $bookId !== null ? $this->codeOfAnotherVolume($db, $data, $bookId, $written) : null;
    }

    /**
     * Start the transaction of a row, holding the lock of the set it belongs to.
     * The lock is taken first, so that what another import has just committed is
     * seen; the code is then read again in the transaction, whose first read fixes
     * what the rest of it sees: a set recorded in between would be written unlocked.
     *
     * @param array<string, mixed> $data
     * @param array<int, true> $written the books this import has created
     * @return array{0: string|null, 1: string|null} the ISBN of the set and the lock, for SetVolumeRow::unlock()
     */
    private function beginRow(\mysqli $db, array $data, array $written): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $code = $this->setCodeOfRow($db, $data, $written);
            $lock = $code !== null ? SetVolumeRow::lock($db, $code) : null;
            try {
                $db->begin_transaction();
                if ($this->setCodeOfRow($db, $data, $written) === $code) {
                    return [$code, $lock];
                }
                $db->rollback();
            } catch (\Throwable $e) {
                SetVolumeRow::unlock($db, $lock);
                throw $e;
            }
            SetVolumeRow::unlock($db, $lock);
        }
        throw new \RuntimeException('The multi-volume set of the row keeps changing.');
    }

    /**
     * Two rows of the same file with one ISBN, in the same series with two
     * numbers, are two volumes of a set and not the same book twice: the ISBN
     * they share, or null.
     *
     * @param array<string, mixed> $data
     * @param array<int, true> $written the books this import has created
     */
    private function codeOfAnotherVolume(\mysqli $db, array $data, int $bookId, array $written): ?string
    {
        if (!isset($written[$bookId]) || !SharedIsbn::available($db)) {
            return null;
        }
        $stmt = $db->prepare('SELECT isbn13, isbn10, ean, collana, numero_serie FROM libri WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->bind_param('i', $bookId);
        $stmt->execute();
        $book = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!is_array($book) || !SetVolumeRow::twoVolumes($data, $book)) {
            return null;
        }
        foreach (['isbn13', 'isbn10', 'ean'] as $column) {
            $code = SharedIsbn::canonical((string) ($data[$column] ?? ''));
            if ($code !== null && SharedIsbn::ownColumnsWith($book, $code) !== []) {
                return $code;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $record a row of the file or a book */
    private static function hasIdentifier(array $record): bool
    {
        return trim(($record['isbn13'] ?? '') . ($record['isbn10'] ?? '') . ($record['ean'] ?? '')) !== '';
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
