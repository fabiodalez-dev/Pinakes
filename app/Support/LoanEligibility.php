<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Punto unico di verifica dell'idoneità utente ai prestiti (finding M7).
 *
 * Ogni gate di creazione/approvazione di prestiti e prenotazioni (web,
 * admin, API mobile) deve passare da checkUser() PRIMA di scrivere:
 * lo stato utente e la tessera sono verificati solo al login, quindi un
 * utente sospeso dall'admin o con tessera scaduta a sessione aperta
 * continuerebbe altrimenti a richiedere prestiti.
 *
 * Regole (enum utenti.stato: attivo|sospeso|scaduto):
 * - utente inesistente            -> 'user_not_found'
 * - stato diverso da 'attivo'     -> 'user_suspended' (sospeso, che è anche
 *                                    il marcatore di "utente cancellato")
 *                                    oppure 'card_expired' per stato 'scaduto'
 * - tessera scaduta (data_scadenza_tessera < oggi) -> 'card_expired',
 *   solo per tipo_utente standard/premium: admin e staff non hanno tessera
 *   (un trigger DB la azzera).
 *
 * - saldo a debito oltre la soglia della tipologia lettore
 *   (tipologie_lettore.soglia_blocco_debito), altrimenti di quella globale
 *   (Impostazioni → Prestiti → Multe, loans.debt_block_threshold);
 *   0/vuoto = nessun blocco -> 'debt_block'.
 *
 * Il confronto date usa DateHelper::today() così PHP e MySQL concordano
 * sul confine di giornata (vedi docblock di DateHelper::today()).
 */
class LoanEligibility
{
    /**
     * Verifica l'idoneità di un utente a richiedere/ricevere un prestito.
     *
     * $lockingRead is for callers that have a transaction open. A plain read
     * there answers from the snapshot taken at the transaction's first plain
     * read, so an account suspended after that point (while the caller waited
     * for the patron's row lock, for instance) still looks active. A locking
     * read returns the latest committed row whatever the snapshot, and keeps
     * the row until commit, so the state cannot change under the write that
     * follows. The debt balance is read the same way. Outside a transaction it
     * would only wait behind a writer.
     *
     * @return string|null Codice errore ('user_not_found', 'user_suspended',
     *                     'card_expired', 'debt_block') oppure null se l'utente è idoneo.
     * @phpstan-impure Reads mutable database state; repeated calls can differ.
     */
    public static function checkUser(\mysqli $db, int $userId, bool $lockingRead = false): ?string
    {
        $stmt = $db->prepare(
            'SELECT stato, tipo_utente, data_scadenza_tessera FROM utenti WHERE id = ?' . ($lockingRead ? ' FOR UPDATE' : '')
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$user) {
            return 'user_not_found';
        }

        if (($reason = self::checkUserState($user)) !== null) {
            return $reason;
        }

        // Debt block (plan §7): threshold of the patron type, else the global one.
        // Under $lockingRead the balance is a locking read too: a charge or a
        // payment committed while the caller waited for the patron's lock
        // (ledger writers take the same lock) must count.
        $debt = (new \App\Services\CirculationPolicy($db))->debtBlockError($userId, $lockingRead);
        if ($debt !== null) {
            return $debt;
        }

        return null;
    }

    /** State/card part shared with batch readers that already have the row.
     * Debt eligibility must still be checked separately.
     * @param array<string, mixed> $user
     */
    public static function checkUserState(array $user): ?string
    {
        if ($user['stato'] !== 'attivo') {
            // 'scaduto' è l'equivalente lato stato della tessera scaduta:
            // stesso codice così il chiamante mostra un messaggio coerente.
            return $user['stato'] === 'scaduto' ? 'card_expired' : 'user_suspended';
        }

        if (
            in_array($user['tipo_utente'], ['standard', 'premium'], true)
            && $user['data_scadenza_tessera'] !== null
            && $user['data_scadenza_tessera'] < DateHelper::today()
        ) {
            return 'card_expired';
        }

        return null;
    }

    /**
     * Messaggio utente localizzato per un codice restituito da checkUser().
     */
    public static function errorMessage(string $code): string
    {
        switch ($code) {
            case 'user_not_found':
                return __('Utente non trovato');
            case 'user_suspended':
                return __('Utente sospeso: prestiti non consentiti');
            case 'card_expired':
                return __('Tessera scaduta: rinnovala per richiedere prestiti');
            // Circulation rules (CirculationPolicy: patron type × material).
            case 'max_loans_reached':
                return __('Hai raggiunto il numero massimo di prestiti attivi consentiti');
            case 'media_limit_reached':
                return __('Hai raggiunto il numero massimo di prestiti per questo tipo di materiale');
            case 'not_loanable':
                return __('Questo materiale è solo in consultazione: non può essere preso in prestito');
            case 'reservations_disabled':
                return __('Le prenotazioni non sono consentite per la tua tipologia di lettore');
            case 'reservation_limit_reached':
                return __('Hai raggiunto il numero massimo di prenotazioni e richieste in attesa');
            case 'debt_block':
                return __('Saldo a debito oltre la soglia consentita: prestiti bloccati fino al pagamento');
            default:
                return __('Utente non idoneo al prestito');
        }
    }

    /**
     * Shared WHERE fragment selecting reservations eligible for promotion, used
     * by both the single-book path (ReservationManager::processBookAvailability)
     * and the batch path (MaintenanceService::processScheduledReservations) so a
     * future edge-case fix cannot drift between them.
     *
     * Matches a real requested start that has arrived — with a '1000-01-01'
     * floor (MySQL's minimum valid DATE) that rejects 0000-00-00 dump rows
     * without embedding the literal a NO_ZERO_DATE server refuses at prepare
     * time — OR a legacy no-start row, and in both cases only while the window
     * can still be used: a start that has arrived says nothing about the end,
     * and a window that is over would become a loan dated in the past. The end
     * is the one the promotion resolves (requested end, else the legacy
     * deadline, else the start); a legacy row keeps reading its deadline.
     *
     * Requires TWO positional placeholders: today, then the oldest stored end
     * that could still be usable (today; an earlier day only when the days in
     * between were closed, see LibraryCalendar::legacyReservationDeadlineFloor).
     * The promotion checks the effective end again under its lock.
     * $alias is the `prenotazioni` table alias: a fixed literal, never user input.
     */
    public static function promotableReservationWhere(string $alias): string
    {
        return "(
                    (
                        ({$alias}.data_inizio_richiesta >= '1000-01-01' AND {$alias}.data_inizio_richiesta <= ?)
                        OR ({$alias}.data_inizio_richiesta IS NULL
                            AND {$alias}.data_scadenza_prenotazione IS NOT NULL)
                    )
                    AND COALESCE(
                        IF({$alias}.data_inizio_richiesta IS NULL, NULL, {$alias}.data_fine_richiesta),
                        DATE({$alias}.data_scadenza_prenotazione),
                        {$alias}.data_inizio_richiesta
                    ) >= ?
                )";
    }

    /**
     * Shared SQL predicate for users that are eligible to receive a loan.
     *
     * This mirrors checkUser() and is intended for queue selection, where
     * filtering before LIMIT avoids head-of-line starvation from suspended or
     * expired patrons. A final checkUser() under the caller's transaction still
     * provides the authoritative race-safe decision.
     *
     * Requires ONE positional placeholder bound to the application date.
     * $alias is a fixed table alias supplied by application code.
     *
     * The debt block reads its thresholds (patron type, default type, global
     * setting) inside the fragment, so no caller has to bind an extra value:
     * with no threshold anywhere the predicate is the pre-0.9.0 one. The
     * balance subquery is served by the covering index
     * movimenti_lettore(utente_id, importo). $db is probed once per request
     * for the 0.9.0 tables (code ships before its migration runs): without
     * the ledger table the fragment carries no debt predicate at all.
     */
    public static function eligibleUserWhere(string $alias, \mysqli $db, bool $lockingReads = false): string
    {
        return "(
                    {$alias}.stato = 'attivo'
                    AND (
                        {$alias}.tipo_utente NOT IN ('standard', 'premium')
                        OR {$alias}.data_scadenza_tessera IS NULL
                        OR {$alias}.data_scadenza_tessera >= ?
                    )
                    AND " . self::debtBlockSql($alias, $db, $lockingReads) . "
                )";
    }

    /**
     * SQL twin of CirculationPolicy::debtBlockError(): true when the user is
     * NOT debt-blocked. $alias is the `utenti` alias, a fixed literal.
     *
     * Threshold, first non-NULL of: the patron's own type, the default type
     * (first predefinita = 1 in display order, as CirculationPolicy::types()),
     * the global loans.debt_block_threshold when it is a well-formed amount.
     * A threshold of NULL or 0 never blocks. With no movimenti_lettore table
     * (PatronLedger::schemaReadyOrFail()) or with the fines module off
     * (PatronLedger::activeOrFail()) nobody is blocked: "1 = 1"; a failed
     * probe throws rather than dropping the predicate. While the legacy
     * penalty backfill is pending the unconverted prestiti.sanzione amounts
     * count too (PatronLedger::debtBalanceSql()).
     */
    public static function debtBlockSql(string $alias, \mysqli $db, bool $lockingReads = false): string
    {
        if (!\App\Services\PatronLedger::activeOrFail($db) || !Features::enabled('debt_block')) {
            return '1 = 1';
        }
        $threshold = self::debtThresholdSql($alias, $db);
        return "(
                        COALESCE({$threshold}, 0) <= 0
                        OR " . \App\Services\PatronLedger::debtBalanceSql($alias . '.id', $db, $lockingReads) . " <= {$threshold}
                    )";
    }

    /**
     * SQL expression for the debt threshold that applies to the `utenti` row
     * $alias (NULL = none). Without the patron type tables
     * (CirculationPolicy::schemaReady()) only the global setting applies.
     */
    public static function debtThresholdSql(string $alias, \mysqli $db): string
    {
        $global = "(SELECT CAST(REPLACE(dbt_g.setting_value, ',', '.') AS DECIMAL(10,2)) FROM system_settings dbt_g
                          WHERE dbt_g.category = 'loans' AND dbt_g.setting_key = 'debt_block_threshold'
                            AND dbt_g.setting_value REGEXP '^[0-9]{1,8}([.,][0-9]{1,2}){0,1}$'
                          LIMIT 1)";
        if (!(new \App\Services\CirculationPolicy($db))->rulesActive()) {
            return $global;
        }
        return "COALESCE(
                        (SELECT dbt_t.soglia_blocco_debito FROM tipologie_lettore dbt_t
                          WHERE dbt_t.id = COALESCE(
                              (SELECT dbt_o.id FROM tipologie_lettore dbt_o WHERE dbt_o.id = {$alias}.tipologia_id),
                              (SELECT dbt_d.id FROM tipologie_lettore dbt_d WHERE dbt_d.predefinita = 1
                                ORDER BY dbt_d.ordinamento ASC, dbt_d.nome ASC, dbt_d.id ASC LIMIT 1))),
                        {$global}
                    )";
    }
}
