<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Single source of truth for how an author's name is shown *on a book*.
 *
 * When an author has a pseudonym, readers expect the pseudonym — but the real
 * name still disambiguates it — so the display form is "Pseudonimo (Nome vero)"
 * (issue #237). When there is no pseudonym, it is just the real name.
 *
 * Two entry points keep PHP-side rendering (Choices.js chips, initial values)
 * and SQL-side rendering (GROUP_CONCAT on list/detail queries) in lockstep.
 */
final class AuthorName
{
    /**
     * SQL display expression for the conventional `a` table alias.
     *
     * This is a class constant so SQL held in another class constant (for
     * example the Book Club base selects) can still reuse the canonical name
     * contract. {@see displaySql()} rewrites only the validated alias prefix.
     */
    public const DISPLAY_SQL_A = "CASE WHEN TRIM(COALESCE(`a`.`pseudonimo`, '')) <> ''"
        . " AND TRIM(COALESCE(`a`.`nome`, '')) <> ''"
        . " AND CAST(TRIM(COALESCE(`a`.`pseudonimo`, '')) AS BINARY) <> CAST(TRIM(COALESCE(`a`.`nome`, '')) AS BINARY)"
        . " THEN CONCAT(TRIM(COALESCE(`a`.`pseudonimo`, '')), ' (', TRIM(COALESCE(`a`.`nome`, '')), ')')"
        . " WHEN TRIM(COALESCE(`a`.`nome`, '')) <> '' THEN TRIM(COALESCE(`a`.`nome`, ''))"
        . " ELSE TRIM(COALESCE(`a`.`pseudonimo`, '')) END";

    /**
     * PHP-side display name from an author row (keys: nome, pseudonimo).
     *
     * @param array<string,mixed> $author
     */
    public static function display(array $author): string
    {
        // MySQL TRIM() removes ASCII spaces, not every character in PHP's
        // default trim mask. Use the same rule here; the SQL comparison is
        // BINARY so case/accent differences also match PHP's !== exactly.
        $nome = trim((string)($author['nome'] ?? ''), ' ');
        $pseudonimo = trim((string)($author['pseudonimo'] ?? ''), ' ');

        if ($pseudonimo !== '' && $pseudonimo !== $nome) {
            return $nome !== '' ? $pseudonimo . ' (' . $nome . ')' : $pseudonimo;
        }
        return $nome !== '' ? $nome : $pseudonimo;
    }

    /**
     * Citation (heading) form of an author row: "Surname, Forename".
     *
     * Uses the name readers cite — the pseudonym when there is one, otherwise
     * the real name — and never the "Pseudonimo (Nome vero)" display suffix.
     * Core names are stored in direct order (AuthorNormalizer::normalize()
     * turns "Levi, Primo" into "Primo Levi"), so this undoes that: a name
     * that already carries a comma is returned as it is, otherwise the last
     * whitespace-separated token moves to the front. A single-token name
     * ("Plato") is returned unchanged, never with a dangling comma.
     *
     * @param array<string,mixed> $author
     */
    public static function citation(array $author): string
    {
        $nome = trim((string)($author['nome'] ?? ''), ' ');
        $pseudonimo = trim((string)($author['pseudonimo'] ?? ''), ' ');
        $name = $pseudonimo !== '' ? $pseudonimo : $nome;
        return self::invert($name);
    }

    /** "Primo Levi" → "Levi, Primo"; names with a comma or a single token stay as they are. */
    public static function invert(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        if ($name === '' || str_contains($name, ',')) {
            return $name;
        }
        $position = mb_strrpos($name, ' ');
        if ($position === false) {
            return $name;
        }
        return mb_substr($name, $position + 1) . ', ' . mb_substr($name, 0, $position);
    }

    /**
     * SQL expression producing the same display name, for use inside SELECT /
     * GROUP_CONCAT. `$alias` is the table alias of `autori` in the query (the
     * columns `nome`/`pseudonimo` are referenced through it). The alias is
     * validated to a bare identifier so it can never carry injection.
     */
    public static function displaySql(string $alias = 'a'): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            $alias = 'a';
        }
        // Match display(): trim both fields and tolerate old rows containing
        // NULL/whitespace-only values. Keeping PHP and SQL output identical is
        // important because the same author is rendered by both query-backed
        // lists and PHP-backed detail views.
        return $alias === 'a'
            ? self::DISPLAY_SQL_A
            : str_replace('`a`.', "`{$alias}`.", self::DISPLAY_SQL_A);
    }

    /**
     * Conditions for an author whose name or pseudonym holds every typed word,
     * in any order ("Eco Umberto" finds Umberto Eco). Each word is one LIKE.
     *
     * @return array{conditions: list<string>, params: list<string>}
     */
    public static function searchSql(string $search, string $alias = 'a'): array
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            $alias = 'a';
        }
        $words = preg_split('/[\s,]+/u', mb_substr($search, 0, 200, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $conditions = [];
        $params = [];
        foreach (array_slice($words, 0, 20) as $word) {
            $conditions[] = "CONCAT_WS(' ', `{$alias}`.`nome`, `{$alias}`.`pseudonimo`) LIKE ? ESCAPE '='";
            $params[] = '%' . strtr($word, ['=' => '==', '%' => '=%', '_' => '=_']) . '%';
        }

        return ['conditions' => $conditions, 'params' => $params];
    }

    /**
     * SQL expression for the name readers use to alphabetize an author.
     * Unlike displaySql(), this intentionally omits the real-name suffix so
     * an author displayed as "Lewis Carroll (Charles Dodgson)" sorts under
     * Carroll rather than Dodgson.
     */
    public static function preferredSql(string $alias = 'a'): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            $alias = 'a';
        }

        return "COALESCE(NULLIF(TRIM(`{$alias}`.`pseudonimo`), ''), TRIM(COALESCE(`{$alias}`.`nome`, '')))";
    }
}
