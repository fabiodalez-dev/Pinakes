<?php
declare(strict_types=1);

namespace App\Support;

use mysqli;

/** Detailed profiles refine the five existing circulation media types. */
final class MediaDetails
{
    public const MEDIA = ['libro' => 'L', 'audiolibro' => 'A', 'disco' => 'D', 'dvd' => 'F', 'altro' => 'O'];

    public static function profiles(): array
    {
        return [
            'L' => __('Libro'), 'A' => __('Audiolibro'), 'D' => __('Disco'), 'F' => __('Film e video'),
            'C' => __('Fumetto'), 'G' => __('Gioco da tavolo'), 'V' => __('Videogioco'), 'O' => __('Altro'),
        ];
    }

    /** @return array<string,array{string,string}> */
    public static function definitions(): array
    {
        return [
            'titolo_originale' => ['LAFVCG', __('Titolo originale')],
            'prima_uscita' => ['LAFVCGD', __('Prima pubblicazione')],
            'soggetti' => ['LACGVO', __('Soggetti')],
            'ambientazione' => ['LACFV', __('Ambientazione')],
            'periodo' => ['LACFO', __('Periodo storico')],
            'indice' => ['LA', __('Indice dei contenuti')],
            'legatura' => ['LC', __('Legatura')],
            'illustrazioni' => ['LC', __('Illustrazioni')],
            'copertinista' => ['LAC', __('Autore della copertina')],
            'bid' => ['LAC', __('Codice SBN')],
            'bni' => ['LAC', __('Numero BNI')],
            'doi' => ['LAC', __('DOI')],
            'pubblico' => ['LACFV', __('Pubblico di riferimento')],
            'generi' => ['DAFVG', __('Generi')],
            'stili' => ['D', __('Stili musicali')],
            'tipo_uscita' => ['D', __('Tipo di pubblicazione')],
            'supporti' => ['DAF', __('Numero di supporti')],
            'velocita' => ['D', __('Velocità di riproduzione')],
            'canali' => ['DAF', __('Canali audio')],
            'matrice' => ['D', __('Matrice e incisioni')],
            'confezione' => ['DFVG', __('Confezione')],
            'stampa' => ['D', __('Stabilimento di stampa')],
            'produttori' => ['DAFV', __('Produttori')],
            'formato_audio' => ['AF', __('Formato audio')],
            'versione_audio' => ['A', __('Versione integrale o ridotta')],
            'capitoli' => ['A', __('Numero di capitoli')],
            'studio_audio' => ['A', __('Studio di registrazione')],
            'sceneggiatura' => ['FV', __('Sceneggiatura')],
            'fotografia' => ['F', __('Direzione della fotografia')],
            'montaggio' => ['F', __('Montaggio')],
            'musiche' => ['FV', __('Musiche')],
            'lingue_audio' => ['AFV', __('Lingue audio')],
            'formato_video' => ['F', __('Formato video')],
            'proporzioni' => ['F', __('Rapporto d’aspetto')],
            'stagioni' => ['F', __('Stagioni')],
            'episodi' => ['F', __('Episodi')],
            'data_copertina' => ['C', __('Data di copertina')],
            'squadre' => ['C', __('Gruppi di personaggi')],
            'luoghi' => ['C', __('Luoghi della storia')],
            'variante' => ['C', __('Variante di copertina')],
            'colore' => ['CF', __('Colore o bianco e nero')],
            'modalita' => ['VG', __('Modalità di gioco')],
            'motore' => ['V', __('Motore grafico')],
            'distributore' => ['VF', __('Distributore')],
            'requisiti' => ['V', __('Requisiti di sistema')],
            'meccaniche' => ['GV', __('Meccaniche di gioco')],
            'espansioni' => ['GV', __('Espansioni')],
            'gioco_base' => ['GV', __('Gioco base')],
            'componenti' => ['G', __('Componenti')],
            'regole' => ['G', __('Lingua del regolamento')],
            'categoria' => ['O', __('Tipo di oggetto')],
            'materiale' => ['O', __('Materiali')],
            'tecnica' => ['O', __('Tecnica')],
            'fabbricante' => ['O', __('Fabbricante')],
            'modello' => ['O', __('Modello')],
            'seriale' => ['O', __('Numero di serie dell’oggetto')],
            'origine' => ['O', __('Luogo di origine')],
            'diritti' => ['O', __('Diritti e licenza')],
            'narratore' => ['A', __('Voce narrante')],
            'piattaforma' => ['V', __('Piattaforma')],
            'sviluppatore' => ['V', __('Sviluppatore')],
            'giocatori' => ['VG', __('Giocatori')],
            'durata_gioco' => ['G', __('Durata della partita')],
            'eta_gioco' => ['G', __('Età consigliata')],
            'arco' => ['C', __('Arco narrativo')],
            'personaggi' => ['C', __('Personaggi')],
            'numero_catalogo' => ['D', __('Numero di catalogo')],
        ];
    }

    public static function effectiveProfile(string $profile, ?string $media): string
    {
        if (!isset(self::MEDIA[$media]) || ($media === 'libro' && $profile === 'C')
            || ($media === 'altro' && in_array($profile, ['G', 'V'], true))) {
            return $profile;
        }
        return self::MEDIA[$media];
    }

    public static function read(mysqli $db, int $id, bool $public = false, ?string $media = null): array
    {
        if (!SchemaInfo::hasTable($db, 'media_details')) {
            return [];
        }
        $stmt = $db->prepare('SELECT profile, fields_json FROM media_details WHERE libro_id = ?');
        $stmt->execute([$id]);
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) {
            return [];
        }
        $row['profile'] = self::effectiveProfile($row['profile'], $media);
        $fields = json_decode($row['fields_json'], true);
        $values = [];
        foreach (self::definitions() as $key => [$types, $label]) {
            if (!isset($fields[$key]) || !is_string($fields[$key])) {
                continue;
            }
            if ($public && ($key === 'seriale' || !str_contains($types, $row['profile']))) {
                continue;
            }
            $values[$key] = $fields[$key];
        }
        return ['profile' => $row['profile'], 'values' => $values];
    }

    public static function save(mysqli $db, int $id, array $input): void
    {
        $profile = $input['details_profile'] ?? null;
        $posted = $input['details_fields'] ?? [];
        if (!is_string($profile) || !isset(self::profiles()[$profile]) || !is_array($posted)
            || !SchemaInfo::hasTable($db, 'media_details')) {
            return;
        }
        // Keep values from other profiles for a subsequent switch back.
        $fields = self::read($db, $id)['values'] ?? [];
        foreach (self::definitions() as $key => [$types]) {
            if (!str_contains($types, $profile) || !is_string($posted[$key] ?? null)) {
                continue;
            }
            $value = trim(str_replace(["\r\n", "\r"], "\n", $posted[$key]));
            if ($value === '') {
                unset($fields[$key]);
            } elseif (mb_strlen($value) > self::limit($key)) {
                throw new \InvalidArgumentException('media_details');
            } else {
                $fields[$key] = $value;
            }
        }
        self::write($db, $id, $profile, $fields);
    }

    private static function write(mysqli $db, int $id, string $profile, array $fields): void
    {
        $stmt = $db->prepare('INSERT INTO media_details (libro_id, profile, fields_json) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE profile = VALUES(profile), fields_json = VALUES(fields_json)');
        $stmt->execute([$id, $profile, json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    /** Standard staff CSV only. An absent value never erases a manual edit. */
    public static function importCell(mysqli $db, int $id, string $cell): void
    {
        if (trim($cell) === '') {
            return;
        }
        $entry = json_decode($cell, true, 5, JSON_THROW_ON_ERROR);
        $profile = $entry['profile'] ?? null;
        $values = $entry['values'] ?? null;
        if (!is_string($profile) || !isset(self::profiles()[$profile]) || !is_array($values)
            || !SchemaInfo::hasTable($db, 'media_details')) {
            throw new \InvalidArgumentException('media_details');
        }
        $definitions = self::definitions();
        $fields = self::read($db, $id)['values'] ?? [];
        foreach ($values as $key => $value) {
            if (is_string($value)) {
                $value = str_replace(["\r\n", "\r"], "\n", $value);
            }
            if (!is_string($key) || !isset($definitions[$key]) || !is_string($value) || mb_strlen($value) > self::limit($key)) {
                throw new \InvalidArgumentException('media_details');
            }
            if (trim($value) !== '') {
                $fields[$key] = trim($value);
            }
        }
        self::write($db, $id, $profile, $fields);
    }

    public static function limit(string $key): int
    {
        return in_array($key, ['indice', 'componenti', 'requisiti'], true) ? 4000 : 500;
    }
}
