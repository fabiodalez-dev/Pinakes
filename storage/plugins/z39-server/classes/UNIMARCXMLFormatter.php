<?php

declare(strict_types=1);

namespace Z39Server;

/**
 * UNIMARC/XML formatter for the SRU endpoint.
 *
 * Produces UNIMARC Bibliographic records serialised in the MARCXchange XML
 * container (ISO 25577) following the IFLA UNIMARC 2008 field codes.
 * Mirrors the UNIMARC output of OaiPmhServerPlugin::writeBookUnimarc() but
 * works with the DOMDocument API used by the SRU record pipeline.
 *
 * recordSchema identifier: info:srw/schema/8/unimarcxml-v0.1
 *
 * FIX F092 (BREAKING CHANGE): record element is now emitted in the
 * MARCXchange namespace (info:lc/xmlns/marcxchange-v2) instead of the MARC21
 * slim namespace (http://www.loc.gov/MARC21/slim). The previous namespace
 * advertised the payload as MARC21 to clients that dispatch on XML namespace,
 * but the field codes (200/210/700 ...) are UNIMARC and would be misinterpreted
 * as MARC21 tags (245/260/100 ...). MARCXchange is the IFLA-sanctioned XML
 * container for UNIMARC. Harvesters/clients that hardcoded the MARC21 slim
 * namespace for this endpoint must be updated to handle MARCXchange.
 */
class UNIMARCXMLFormatter extends RecordFormatter
{
    /**
     * MARCXchange namespace (ISO 25577) — the IFLA-sanctioned XML container
     * for UNIMARC records. See: https://www.loc.gov/standards/iso25577/
     */
    private const NS_MARCXCHANGE = 'info:lc/xmlns/marcxchange-v2';

    public function format(array $record): \DOMElement
    {
        // FIX F092: emit in MARCXchange namespace (not MARC21 slim) — UNIMARC
        // field codes (200/210/700) belong to the MARCXchange container, not
        // MARC21. Clients that dispatch on namespace previously misread this
        // record as MARC21.
        $recordEl = $this->doc->createElementNS(self::NS_MARCXCHANGE, 'record');
        $recordEl->setAttribute('type', 'Bibliographic');

        // Issue #140: Emeroteca mastheads reuse this formatter, flagged by
        // _record_type; serial-only fields (011/207/326) key off it.
        $isSerial = ($record['_record_type'] ?? '') === 'periodical';

        $isFilm = !$isSerial && \App\Support\MediaLabels::isFilm($record['formato'] ?? null, $record['tipo_media'] ?? null);

        // Record label — 'nam': text language material, monograph.
        // 'nas' for a serial (position 7 = bibliographic level 's').
        // UNIMARC leaves position 9 undefined (blank: 'a' is the MARC 21
        // Unicode flag) and position 18 blank means full ISBD form; 'u' is
        // not a defined value there.
        $label = match (true) {
            $isSerial => '00000nas  2200000   4500',
            $isFilm => '00000ngm  2200000   4500',
            default => '00000nam  2200000   4500',
        };
        $recordEl->appendChild($this->doc->createElement('leader', $label));

        // 001 — Control number (local book ID)
        $recordEl->appendChild($this->cf('001', (string) ($record['id'] ?? '')));

        // 003 — Identifier source
        $recordEl->appendChild($this->cf('003', 'IT-Pinakes'));

        // 005 — Date/time of last modification
        $recordEl->appendChild($this->cf('005', gmdate('YmdHis') . '.0'));

        // 100 — General processing data (UNIMARC fixed 36-char field)
        // Layout: 0-7 date entered, 8 type of date, 9-12 year1, 13-16 year2,
        //         17 audience, 18-21 illustrations, 22-24 language, 25 transliteration, 26-35 charset
        $langCode = $this->langCode((string) ($record['lingua'] ?? ''));
        $installLanguage = $this->installLanguage();
        // 100/22-24 is the language of CATALOGUING (the agency's language,
        // i.e. the install locale), not the language of the item (101).
        $catalogingLang = match ($installLanguage) {
            'it' => 'ita',
            'en' => 'eng',
            'de' => 'ger',
            'fr' => 'fre',
            'da' => 'dan',
            'ru' => 'rus',
            default => 'und',
        };
        $country = match ($installLanguage) {
            'it' => 'IT',
            'en' => 'GB',
            'de' => 'DE',
            'fr' => 'FR',
            'da' => 'DK',
            'ru' => 'RU',
            default => 'XX', // UNIMARC "unknown country"
        };
        $year     = (string) ($record['anno_pubblicazione'] ?? '');
        $date1    = str_pad(
            (strlen($year) === 4 && ctype_digit($year)) ? $year : '',
            4,
            '0',
            STR_PAD_LEFT
        );
        $endYear = (string) ($record['anno_fine'] ?? '');
        $closedSerial = $isSerial && preg_match('/^\d{4}$/', $endYear) === 1;
        $f100 = gmdate('Ymd')   // 0-7:  date entered
              . ($closedSerial ? 'b' : 'a') // 8: ceased / ongoing serial (legacy books unchanged)
              . $date1           // 9-12: year 1
              . ($closedSerial ? $endYear : ($isSerial ? '9999' : '    ')) // 13-16: year 2
              . ' '              // 17:   target audience
              . '    '           // 18-21: illustrations
              . $catalogingLang  // 22-24: language of cataloguing
              . ' '              // 25:   transliteration
              . '          ';    // 26-35: character set (10 spaces)
        $recordEl->appendChild($this->cf('100', $f100));

        // 010 — ISBN
        $isbn13 = trim((string) ($record['isbn13'] ?? ''));
        $isbn10 = trim((string) ($record['isbn10'] ?? ''));
        $isbn   = $isbn13 !== '' ? $isbn13 : $isbn10;
        if ($isbn !== '') {
            $recordEl->appendChild($this->df('010', ' ', ' ', [['a', $isbn]]));
        }

        // 011 — ISSN ($a print, $f electronic, $y ISSN-L is not defined:
        // the linking ISSN travels in $a of a dedicated field per UNIMARC use)
        //
        // FIX (issue #140 review): serials only. UNIMARC 011 is the ISSN of a
        // continuing resource; `libri.issn` exists and reaches this formatter
        // through the SRU book query, so an unguarded block put an 011 on
        // monograph records that never carried one before.
        $issn   = trim((string) ($record['issn'] ?? ''));
        $eIssn  = trim((string) ($record['e_issn'] ?? ''));
        $issnL  = trim((string) ($record['issn_l'] ?? ''));
        if ($isSerial && ($issn !== '' || $eIssn !== '' || $issnL !== '')) {
            $subs011 = [];
            if ($issn !== '')  { $subs011[] = ['a', $issn]; }
            if ($eIssn !== '') { $subs011[] = ['f', $eIssn]; }
            if ($issnL !== '') { $subs011[] = ['g', $issnL]; }
            $recordEl->appendChild($this->df('011', ' ', ' ', $subs011));
        }

        // 101 — Language of document
        $recordEl->appendChild($this->df('101', '0', ' ', [['a', $langCode]]));

        // 102 — Country of publication (the library's country, from the
        // install locale: the catalogue has no per-book country field)
        $recordEl->appendChild($this->df('102', ' ', ' ', [['a', $country]]));

        // 200 — Title and statement of responsibility
        $contributors = $this->contributorRows($record);
        $authorList = array_values(array_map(
            static fn (array $row): string => $row['nome'],
            array_filter($contributors, fn (array $row): bool => $this->isCreatorRole($row['ruolo']))
        ));
        $subs200    = [['a', (string) ($record['titolo'] ?? '')]];
        if (!empty($record['sottotitolo'])) {
            $subs200[] = ['e', (string) $record['sottotitolo']];
        }
        if ($authorList !== []) {
            $subs200[] = ['f', $authorList[0]];
        }
        $recordEl->appendChild($this->df('200', '1', ' ', $subs200));

        // 205 — Edition statement
        if (!empty($record['edizione'])) {
            $recordEl->appendChild($this->df('205', ' ', ' ', [['a', (string) $record['edizione']]]));
        }

        // 207 — Numbering of a serial: the holdings/numbering statement.
        if ($isSerial && !empty($record['numerazione'])) {
            $recordEl->appendChild($this->df('207', ' ', '0', [['a', (string) $record['numerazione']]]));
        }

        // 210 — Publication, distribution, manufacture
        $subs210 = [];
        // $a — place of publication (mastheads carry luogo_pubblicazione).
        if (!empty($record['luogo_pubblicazione'])) {
            $subs210[] = ['a', (string) $record['luogo_pubblicazione']];
        }
        // Repeatable $c — primary publisher plus co-publishers (#143)
        foreach ($this->publisherNames($record) as $publisherName) {
            $subs210[] = ['c', $publisherName];
        }
        if ($year !== '' && $isSerial) {
            // Serials state the run, not a single year.
            $subs210[] = ['d', !empty($record['anno_fine'])
                ? $year . '-' . (string) $record['anno_fine']
                : $year . '-'];
        } elseif ($year !== '') {
            $subs210[] = ['d', $year];
        }
        if ($subs210 !== []) {
            $recordEl->appendChild($this->df('210', ' ', ' ', $subs210));
        }

        // 215 — Physical description
        if ($isFilm) {
            $extent = [['a', \App\Support\Marc\BookMarcBuilder::filmExtent($record)]];
            if (!empty($record['dimensioni'])) {
                $extent[] = ['d', (string) $record['dimensioni']];
            }
            $recordEl->appendChild($this->df('215', ' ', ' ', $extent));
        } elseif (!empty($record['numero_pagine'])) {
            $recordEl->appendChild($this->df('215', ' ', ' ', [
                ['a', $record['numero_pagine'] . ' p.'],
            ]));
        }

        // 225 — Collection / series
        if (!empty($record['collana'])) {
            $subs225 = [['a', (string) $record['collana']]];
            if (!empty($record['numero_serie'])) {
                $subs225[] = ['v', (string) $record['numero_serie']];
            }
            $recordEl->appendChild($this->df('225', '0', ' ', $subs225));
        }

        if ($isFilm && ($cast = \App\Support\FilmFields::castLine($record['interpreti'] ?? null)) !== '') {
            $recordEl->appendChild($this->df('323', ' ', ' ', [['a', $cast]]));
        }

        // 326 — Frequency statement (continuing resources only)
        if ($isSerial && !empty($record['periodicita'])) {
            $recordEl->appendChild($this->df('326', ' ', ' ', [['a', (string) $record['periodicita']]]));
        }

        // 330 — Abstract / summary
        if (!empty($record['descrizione'])) {
            $recordEl->appendChild($this->df('330', ' ', ' ', [
                ['a', strip_tags((string) $record['descrizione'])],
            ]));
        }

        if ($isFilm && trim((string) ($record['classificazione_eta'] ?? '')) !== '') {
            $recordEl->appendChild($this->df('333', ' ', ' ', [['a', trim((string) $record['classificazione_eta'])]]));
        }

        // 606 — Subject — keywords
        if (!empty($record['parole_chiave'])) {
            foreach (explode(',', (string) $record['parole_chiave']) as $kw) {
                $kw = trim($kw);
                if ($kw !== '') {
                    $recordEl->appendChild($this->df('606', ' ', ' ', [['a', $kw]]));
                }
            }
        }

        // 608 — the genre, as every UNIMARC record of this application
        // writes it (BookMarcBuilder::unimarcGenreField(): 608 $2 local), so a
        // copy catalogued from this server gets it back as the genre.
        $genreField = \App\Support\Marc\BookMarcBuilder::unimarcGenreField((string) ($record['genere'] ?? ''));
        if ($genreField !== null) {
            $recordEl->appendChild($this->df($genreField[0], $genreField[1], $genreField[2], $genreField[3]));
        }

        // 700/701/702 — creators and secondary intellectual responsibility.
        // UNIMARC ind1=undefined (space), ind2=form of name: '1' entry under
        // surname ($a surname, $b forename), '0' direct order (whole name in $a).
        $primaryCreatorIndex = null;
        foreach ($contributors as $index => $contributor) {
            if ($contributor['ruolo'] === 'principale') {
                $primaryCreatorIndex = $index;
                break;
            }
            if ($primaryCreatorIndex === null && $contributor['ruolo'] === 'co-autore') {
                $primaryCreatorIndex = $index;
            }
        }
        require_once __DIR__ . '/UnimarcLibriParser.php';
        foreach ($contributors as $index => $contributor) {
            $tag = $index === $primaryCreatorIndex
                ? '700'
                : ($this->isCreatorRole($contributor['ruolo']) ? '701' : '702');
            [$ind2, $nameSubfields] = $this->personalName($contributor['nome']);
            $nameSubfields[] = ['4', UnimarcLibriParser::relatorForRole($contributor['ruolo'], $isFilm)];
            $recordEl->appendChild($this->df($tag, ' ', $ind2, $nameSubfields));
        }

        // 856 — Electronic location and access (public record URL)
        if (!empty($record['public_url'])) {
            $recordEl->appendChild($this->df('856', '4', ' ', [['u', (string) $record['public_url']]]));
        }

        // 856 — the cover image, for copy cataloguing between Pinakes
        // installations (and any client that reads 856 $u). Additive: the
        // record URL above is unchanged.
        if (!empty($record['copertina_url'])) {
            $recordEl->appendChild($this->df('856', '4', ' ', [
                ['u', $this->absoluteCoverUrl((string) $record['copertina_url'])],
                ['z', 'Cover image'],
            ]));
        }

        // 801 — Originating source
        $recordEl->appendChild($this->df('801', ' ', '0', [
            ['a', $country],
            ['b', 'Pinakes'],
            ['c', gmdate('Ymd')],
        ]));

        return $recordEl;
    }

    // ── DOM helpers ───────────────────────────────────────────────────────────

    private function cf(string $tag, string $value): \DOMElement
    {
        $field = $this->doc->createElement('controlfield');
        $field->setAttribute('tag', $tag);
        $field->appendChild($this->doc->createTextNode($value));
        return $field;
    }

    /**
     * @param list<array{0:string,1:string}> $subfields
     */
    private function df(string $tag, string $ind1, string $ind2, array $subfields): \DOMElement
    {
        $field = $this->doc->createElement('datafield');
        $field->setAttribute('tag', $tag);
        $field->setAttribute('ind1', $ind1);
        $field->setAttribute('ind2', $ind2);
        foreach ($subfields as [$code, $value]) {
            $sub = $this->doc->createElement('subfield');
            $sub->setAttribute('code', $code);
            $sub->appendChild($this->doc->createTextNode($value));
            $field->appendChild($sub);
        }
        return $field;
    }

    // ── Utilities ─────────────────────────────────────────────────────────────

    /**
     * Personal name as UNIMARC 70X subfields.
     *
     * Core names are stored in direct order ("Umberto Eco"). An invertible
     * name becomes ind2 '1', $a surname (last word, or the part before the
     * comma of "Eco, Umberto"), $b forename; UnimarcLibriParser::composeName()
     * turns that back into "Umberto Eco". A single word or a display name
     * with a parenthetical ("Pseudonym (Real Name)") cannot be split safely:
     * ind2 '0', the whole name in $a, imported back unchanged.
     *
     * @return array{0:string,1:list<array{0:string,1:string}>}
     */
    private function personalName(string $name): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        if (!str_contains($name, '(')) {
            if (str_contains($name, ',')) {
                [$surname, $forename] = array_map('trim', explode(',', $name, 2));
                if ($surname !== '' && $forename !== '') {
                    return ['1', [['a', $surname], ['b', $forename]]];
                }
            } else {
                $position = mb_strrpos($name, ' ');
                if ($position !== false) {
                    return ['1', [
                        ['a', mb_substr($name, $position + 1)],
                        ['b', mb_substr($name, 0, $position)],
                    ]];
                }
            }
        }
        return ['0', [['a', $name]]];
    }

    /** Two-letter language of the install locale ('it' for it_IT). */
    private function installLanguage(): string
    {
        $locale = class_exists(\App\Support\I18n::class)
            ? \App\Support\I18n::getInstallationLocale()
            : 'it_IT';
        return strtolower(substr($locale, 0, 2));
    }

    private function langCode(string $italianName): string
    {
        return match (strtolower(trim($italianName))) {
            'italiano', 'italian'      => 'ita',
            'inglese', 'english'       => 'eng',
            'tedesco', 'german'        => 'ger',
            'francese', 'french'       => 'fre',
            'spagnolo', 'spanish'      => 'spa',
            'portoghese', 'portuguese' => 'por',
            'russo', 'russian'         => 'rus',
            'cinese', 'chinese'        => 'chi',
            'giapponese', 'japanese'   => 'jpn',
            'arabo', 'arabic'          => 'ara',
            default                    => 'und',
        };
    }
}
