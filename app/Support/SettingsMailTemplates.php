<?php
declare(strict_types=1);

namespace App\Support;

final class SettingsMailTemplates
{
    /**
     * Templates managed via the backend settings UI.
     *
     * Italian is the in-code base. For a non-Italian installation the subject
     * and body of each template are replaced with the translation shipped in
     * app/Support/mail_templates/<locale>.php. Passing $locale = null resolves
     * the installation locale, so every caller (seeding, admin UI, send-time
     * fallback) becomes locale-aware automatically.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(?string $locale = null): array
    {
        $templates = [
            'user_registration_pending' => [
                'label' => __('Registrazione ricevuta'),
                'description' => __("Inviata all'utente al termine della registrazione per confermare la ricezione e l'attesa di approvazione."),
                'subject' => 'Registrazione ricevuta - In attesa di approvazione',
                'placeholders' => ['nome', 'cognome', 'email', 'codice_tessera', 'data_registrazione', 'sezione_verifica'],
                'body' => <<<'HTML'
<h2>Benvenuto {{nome}} {{cognome}}!</h2>
<p>La tua richiesta di registrazione è stata ricevuta con successo.</p>
<p><strong>Dettagli account:</strong></p>
<ul>
    <li>Email: {{email}}</li>
    <li>Codice tessera: {{codice_tessera}}</li>
    <li>Data registrazione: {{data_registrazione}}</li>
</ul>
{{sezione_verifica}}
<div style="background-color: #fef3c7; padding: 15px; border-radius: 5px; margin: 20px 0;">
    <p><strong>⏳ Account in attesa di approvazione</strong></p>
    <p>Il tuo account è in attesa di approvazione da parte di un amministratore.
    Riceverai una email di conferma una volta che l'account sarà stato attivato.</p>
</div>
<p>Grazie per aver scelto Pinakes!</p>
HTML,
            ],
            'user_registration_verification' => [
                'label' => __('Registrazione ricevuta - verifica email'),
                'description' => __("Inviata quando l'account si attiverà automaticamente dopo la verifica dell'email."),
                'subject' => 'Registrazione ricevuta - Verifica la tua email',
                'placeholders' => ['nome', 'cognome', 'email', 'codice_tessera', 'data_registrazione', 'sezione_verifica'],
                'body' => <<<'HTML'
<h2>Benvenuto {{nome}} {{cognome}}!</h2>
<p>La tua registrazione è stata ricevuta con successo.</p>
<p><strong>Dettagli account:</strong></p>
<ul>
    <li>Email: {{email}}</li>
    <li>Codice tessera: {{codice_tessera}}</li>
    <li>Data registrazione: {{data_registrazione}}</li>
</ul>
{{sezione_verifica}}
<div style="background-color: #ecfdf5; padding: 15px; border-radius: 5px; margin: 20px 0;">
    <p><strong>Conferma il tuo indirizzo email</strong></p>
    <p>Dopo la verifica il tuo account sarà attivo e potrai accedere subito.</p>
</div>
<p>Grazie per aver scelto Pinakes!</p>
HTML,
            ],
            'user_account_approved' => [
                'label' => __('Account attivato'),
                'description' => __("Inviata all'utente quando un amministratore approva l'account."),
                'subject' => 'Account approvato - Benvenuto in biblioteca!',
                'placeholders' => ['nome', 'cognome', 'email', 'codice_tessera', 'login_url'],
                'body' => <<<'HTML'
<h2>Il tuo account è stato approvato!</h2>
<p>Ciao {{nome}} {{cognome}},</p>
<p>Siamo lieti di informarti che il tuo account è stato approvato da un amministratore.</p>
<p>Ora puoi accedere al sistema e iniziare a prenotare libri!</p>
<p><strong>Dettagli del tuo account:</strong></p>
<ul>
    <li>Email: {{email}}</li>
    <li>Codice tessera: {{codice_tessera}}</li>
</ul>
<p><a href="{{login_url}}" style="background-color: #3b82f6; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px;">Accedi ora</a></p>
<p>Benvenuto nella nostra biblioteca digitale!</p>
HTML,
            ],
            'loan_request_notification' => [
                'label' => __('Richiesta prestito'),
                'description' => __("Notifica agli amministratori quando viene inoltrata una nuova richiesta di prestito."),
                'subject' => '📚 Nuova richiesta di prestito',
                'placeholders' => ['libro_titolo', 'utente_nome', 'utente_email', 'data_inizio', 'data_fine', 'data_richiesta', 'approve_url'],
                'body' => <<<'HTML'
<h2>Nuova richiesta di prestito</h2>
<p>È stata ricevuta una nuova richiesta di prestito:</p>
<p><strong>Dettagli:</strong></p>
<ul>
    <li>Libro: {{libro_titolo}}</li>
    <li>Utente: {{utente_nome}} ({{utente_email}})</li>
    <li>Data richiesta inizio: {{data_inizio}}</li>
    <li>Data richiesta fine: {{data_fine}}</li>
    <li>Data richiesta: {{data_richiesta}}</li>
</ul>
<p><a href="{{approve_url}}" style="background-color: #10b981; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px;">Gestisci Richiesta</a></p>
HTML,
            ],
            'wishlist_book_available' => [
                'label' => __('Wishlist disponibile'),
                'description' => __("Inviata agli utenti quando un libro nella wishlist torna disponibile. Il libro rimane nella wishlist ma non riceverà altre notifiche per lo stesso libro."),
                'subject' => '📖 Libro della tua wishlist ora disponibile!',
                'placeholders' => ['utente_nome', 'libro_titolo', 'libro_autore', 'libro_isbn', 'data_disponibilita', 'book_url', 'wishlist_url'],
                'body' => <<<'HTML'
<h2>Buone notizie! 📚</h2>
<p>Ciao {{utente_nome}},</p>
<p>Il libro che hai aggiunto alla tua wishlist è ora disponibile per il prestito:</p>
<ul>
    <li><strong>Titolo:</strong> {{libro_titolo}}</li>
    <li><strong>Autore:</strong> {{libro_autore}}</li>
    <li><strong>ISBN:</strong> {{libro_isbn}}</li>
    <li><strong>Data disponibilità:</strong> {{data_disponibilita}}</li>
</ul>
<div style="background: #ecfdf5; border-radius: 8px; padding: 16px; margin: 20px 0;">
    <p style="margin: 0 0 8px 0;">📍 Il libro è ora disponibile per il prestito immediato.</p>
    <p style="margin: 0;">⏰ Ti consigliamo di prenotarlo subito prima che vada esaurito!</p>
</div>
<p style="text-align: center;">
    <a href="{{book_url}}" style="background-color: #10b981; color: white; padding: 12px 24px; text-decoration: none; border-radius: 8px; display: inline-block; margin: 10px;">📚 Prenota ora</a>
    <a href="{{wishlist_url}}" style="background-color: #6b7280; color: white; padding: 12px 24px; text-decoration: none; border-radius: 8px; display: inline-block; margin: 10px;">❤️ Gestisci wishlist</a>
</p>
<p><em>📝 Puoi rimuovere questo libro dalla tua wishlist quando vuoi.</em></p>
HTML,
            ],
            'loan_expiring_warning' => [
                'label' => __('Promemoria scadenza'),
                'description' => __("Promemoria agli utenti prima della scadenza del prestito, con i giorni di preavviso impostati nelle impostazioni avanzate."),
                'subject' => '⚠️ Il tuo prestito sta per scadere',
                'placeholders' => ['utente_nome', 'libro_titolo', 'data_scadenza', 'giorni_rimasti'],
                'body' => <<<'HTML'
<h2>Promemoria scadenza prestito</h2>
<p>Ciao {{utente_nome}},</p>
<p>Ti ricordiamo che il tuo prestito sta per scadere:</p>
<ul>
    <li>Libro: {{libro_titolo}}</li>
    <li>Data scadenza: {{data_scadenza}}</li>
    <li>Giorni rimasti: {{giorni_rimasti}}</li>
</ul>
<div style="background-color: #fef3c7; padding: 15px; border-radius: 5px; margin: 20px 0;">
    <p><strong>⏰ Azione richiesta</strong></p>
    <p>Restituisci il libro entro la data di scadenza o contattaci per un eventuale rinnovo.</p>
</div>
<p>Grazie per la collaborazione!</p>
HTML,
            ],
            'loan_overdue_notification' => [
                'label' => __('Prestito scaduto'),
                'description' => __("Notifica agli utenti quando il prestito è scaduto e deve essere restituito."),
                'subject' => '🚨 Prestito scaduto - Azione richiesta',
                'placeholders' => ['utente_nome', 'libro_titolo', 'data_scadenza', 'giorni_ritardo'],
                'body' => <<<'HTML'
<h2>Prestito scaduto</h2>
<p>Ciao {{utente_nome}},</p>
<p>Il tuo prestito è scaduto e deve essere restituito immediatamente:</p>
<ul>
    <li>Libro: {{libro_titolo}}</li>
    <li>Data scadenza: {{data_scadenza}}</li>
    <li>Giorni di ritardo: {{giorni_ritardo}}</li>
</ul>
<div style="background-color: #fef2f2; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #ef4444;">
    <p><strong>❗️ Attenzione</strong></p>
    <p>Il mancato rientro del libro potrebbe comportare la sospensione del tuo account e penali.</p>
</div>
<p>Ti chiediamo di restituire il libro il prima possibile.</p>
HTML,
            ],
            // #360: sollecito (recall) — repeatable reminder for an overdue loan,
            // sent automatically at a configurable interval and/or manually by
            // staff from the loan detail page or the loans list bulk action.
            'loan_recall_notification' => [
                'label' => __('Sollecito restituzione'),
                'description' => __("Sollecito inviato all'utente per la restituzione di un prestito scaduto (automatico o manuale)."),
                'subject' => '📢 Sollecito n. {{numero_sollecito}} - Restituzione richiesta',
                'placeholders' => ['utente_nome', 'libro_titolo', 'data_scadenza', 'giorni_ritardo', 'numero_sollecito'],
                'body' => <<<'HTML'
<h2>Sollecito di restituzione</h2>
<p>Ciao {{utente_nome}},</p>
<p>Nonostante i precedenti avvisi, il seguente prestito risulta ancora scaduto e il libro non è stato restituito:</p>
<ul>
    <li>Libro: {{libro_titolo}}</li>
    <li>Data scadenza: {{data_scadenza}}</li>
    <li>Giorni di ritardo: {{giorni_ritardo}}</li>
    <li>Numero sollecito: {{numero_sollecito}}</li>
</ul>
<div style="background-color: #fef2f2; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #ef4444;">
    <p><strong>❗️ Azione richiesta</strong></p>
    <p>Ti chiediamo di restituire il libro al più presto o di contattare la biblioteca. Il mancato rientro potrebbe comportare la sospensione del tuo account e penali.</p>
</div>
<p>Se hai già restituito il libro, ignora questo messaggio.</p>
HTML,
            ],
            'loan_overdue_admin' => [
                'label' => __('Alert prestito in ritardo (Admin)'),
                'description' => __("Avvisa gli amministratori quando un prestito entra in ritardo."),
                'subject' => 'Prestito #{{prestito_id}} in ritardo',
                'placeholders' => ['prestito_id','libro_titolo','utente_nome','utente_email','data_prestito','data_scadenza'],
                'body' => <<<'HTML'
<h2>Prestito in ritardo</h2>
<p>Il prestito <strong>#{{prestito_id}}</strong> è entrato nello stato <strong>in ritardo</strong>.</p>
<ul>
  <li><strong>Libro:</strong> {{libro_titolo}}</li>
  <li><strong>Utente:</strong> {{utente_nome}} ({{utente_email}})</li>
  <li><strong>Data prestito:</strong> {{data_prestito}}</li>
  <li><strong>Data scadenza:</strong> {{data_scadenza}}</li>
</ul>
<p>Intervieni per contattare l'utente e sollecitare la restituzione.</p>
HTML,
            ],
            // #360: cover message for the loan receipt PDF sent by email from the
            // loan detail page (the PDF itself is attached by the sender).
            'loan_receipt_email' => [
                'label' => __('Ricevuta prestito via email'),
                'description' => __("Email inviata all'utente con la ricevuta PDF del prestito in allegato."),
                'subject' => '📄 Ricevuta del prestito #{{prestito_id}}',
                'placeholders' => ['utente_nome', 'libro_titolo', 'data_prestito', 'data_scadenza', 'prestito_id'],
                'body' => <<<'HTML'
<h2>Ricevuta del prestito</h2>
<p>Ciao {{utente_nome}},</p>
<p>In allegato trovi la ricevuta in PDF del tuo prestito:</p>
<ul>
    <li>Libro: {{libro_titolo}}</li>
    <li>Data prestito: {{data_prestito}}</li>
    <li>Data scadenza: {{data_scadenza}}</li>
</ul>
<p>Conserva questa ricevuta come promemoria della scadenza.</p>
<p>Buona lettura!</p>
HTML,
            ],
            'loan_approved' => [
                'label' => __('Prestito approvato'),
                'description' => __("Inviata quando un amministratore approva o crea un prestito che inizia in una data futura. Per un prestito che inizia subito parte invece «Pronto per il ritiro»."),
                'subject' => '✅ La tua richiesta di prestito è stata approvata!',
                'placeholders' => ['utente_nome', 'libro_titolo', 'data_inizio', 'data_fine', 'giorni_prestito', 'giorni_ritiro', 'scadenza_ritiro', 'pickup_instructions', 'sezione_calendario'],
                'body' => <<<'HTML'
<h2>La tua richiesta di prestito è stata approvata!</h2>
<p>Ciao {{utente_nome}},</p>
<p>Siamo lieti di informarti che la tua richiesta di prestito è stata <strong>approvata</strong>!</p>
<p><strong>Dettagli del prestito:</strong></p>
<ul>
    <li>Libro: {{libro_titolo}}</li>
    <li>Data inizio prestito: {{data_inizio}}</li>
    <li>Data scadenza: {{data_fine}}</li>
    <li>Durata: {{giorni_prestito}} giorni</li>
</ul>
<div style="background-color: #fef3c7; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #f59e0b;">
    <p><strong>⏰ Quando ritirarlo</strong></p>
    <p>Dal {{data_inizio}} avrai {{giorni_ritiro}} giorni per ritirare il libro, cioè entro il <strong>{{scadenza_ritiro}}</strong>. Se non lo ritiri entro questa data, il prestito verrà annullato automaticamente.</p>
</div>
<div style="background-color: #ecfdf5; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #10b981;">
    <p><strong>📦 Ritiro del libro</strong></p>
    <p>{{pickup_instructions}}</p>
</div>
{{sezione_calendario}}
<p><strong>Importante:</strong> Ricorda di restituire il libro entro la data di scadenza. Riceverai un promemoria alcuni giorni prima della scadenza.</p>
<p>Buona lettura!</p>
HTML,
            ],
            'loan_renewed' => [
                'label' => __('Prestito rinnovato'),
                'description' => __("Inviata all'utente quando un prestito viene rinnovato, con la nuova data di scadenza."),
                'subject' => '🔄 Il tuo prestito è stato rinnovato',
                'placeholders' => ['utente_nome', 'libro_titolo', 'data_fine', 'rinnovi_rimanenti'],
                'body' => <<<'HTML'
<h2>Il tuo prestito è stato rinnovato</h2>
<p>Ciao {{utente_nome}},</p>
<p>Il prestito del libro <strong>"{{libro_titolo}}"</strong> è stato rinnovato.</p>
<p><strong>Dettagli del rinnovo:</strong></p>
<ul>
    <li>Nuova data di scadenza: {{data_fine}}</li>
    <li>Rinnovi ancora disponibili: {{rinnovi_rimanenti}}</li>
</ul>
<p><strong>Importante:</strong> Ricorda di restituire il libro entro la nuova data di scadenza. Riceverai un promemoria alcuni giorni prima.</p>
<p>Buona lettura!</p>
HTML,
            ],
            // B1: conferma di ritiro — il lettore ha ritirato fisicamente il
            // libro e il prestito è ufficialmente iniziato.
            'loan_picked_up' => [
                'label' => __('Ritiro confermato'),
                'description' => __("Inviata quando il lettore ritira fisicamente il libro e il prestito inizia."),
                'subject' => '📖 Buona lettura! Il tuo prestito è iniziato',
                'placeholders' => ['utente_nome', 'libro_titolo', 'data_prestito', 'data_scadenza'],
                'body' => <<<'HTML'
<h2>Ritiro confermato</h2>
<p>Ciao {{utente_nome}},</p>
<p>Hai ritirato il libro e il tuo prestito è ufficialmente iniziato:</p>
<div style="background-color: #ecfdf5; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #10b981;">
    <p><strong>Libro:</strong> {{libro_titolo}}</p>
    <p><strong>Data ritiro:</strong> {{data_prestito}}</p>
    <p><strong>Data scadenza:</strong> {{data_scadenza}}</p>
</div>
<p><strong>Importante:</strong> Ricorda di restituire il libro entro la data di scadenza. Riceverai un promemoria alcuni giorni prima.</p>
<p>Buona lettura!</p>
HTML,
            ],
            'loan_rejected' => [
                'label' => __('Prestito rifiutato'),
                'description' => __("Inviata all'utente quando un amministratore rifiuta una richiesta di prestito."),
                'subject' => '❌ La tua richiesta di prestito non è stata approvata',
                'placeholders' => ['utente_nome', 'libro_titolo', 'motivo_rifiuto'],
                'body' => <<<'HTML'
<h2>La tua richiesta di prestito non è stata approvata</h2>
<p>Ciao {{utente_nome}},</p>
<p>Ci dispiace informarti che la tua richiesta di prestito per il libro <strong>"{{libro_titolo}}"</strong> non è stata approvata.</p>
<div style="background-color: #fef2f2; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #ef4444;">
    <p><strong>Motivo:</strong></p>
    <p>{{motivo_rifiuto}}</p>
</div>
<p>Se hai domande o desideri maggiori informazioni, non esitare a contattarci.</p>
<p>Cordiali saluti,<br>Il team della biblioteca</p>
HTML,
            ],
            'admin_new_review' => [
                'label' => __('Nuova recensione (Admin)'),
                'description' => __("Inviata agli amministratori quando viene ricevuta una nuova recensione da approvare."),
                'subject' => '⭐ Nuova recensione da approvare',
                'placeholders' => ['libro_titolo', 'utente_nome', 'utente_email', 'stelle', 'titolo_recensione', 'descrizione_recensione', 'data_recensione', 'link_approvazione'],
                'body' => <<<'HTML'
<h2>Nuova recensione da approvare</h2>
<p>È stata ricevuta una nuova recensione per il libro:</p>
<p><strong>Libro:</strong> {{libro_titolo}}</p>
<div style="background-color: #fff7ed; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #f59e0b;">
    <p><strong>Valutazione:</strong> {{stelle}} stelle ⭐</p>
    <p><strong>Utente:</strong> {{utente_nome}} ({{utente_email}})</p>
    <p><strong>Data recensione:</strong> {{data_recensione}}</p>
    <p><strong>Titolo:</strong> {{titolo_recensione}}</p>
    <p><strong>Descrizione:</strong></p>
    <p style="white-space: pre-line;">{{descrizione_recensione}}</p>
</div>
<p style="text-align: center;">
    <a href="{{link_approvazione}}" style="background-color: #10b981; color: white; padding: 12px 24px; text-decoration: none; border-radius: 8px; display: inline-block; margin: 10px;">Gestisci Recensione</a>
</p>
<p><em>Per approvare o rifiutare questa recensione, accedi al pannello admin.</em></p>
HTML,
            ],
            // NOTE: the legacy 'reservation_book_available' template was removed
            // from this registry (0.7.81): no sender references it anymore
            // (promotion uses 'reservation_awaiting_approval'), so it is no
            // longer listed in the settings editor nor re-seeded. Historical DB
            // rows from old installs stay in email_templates and are harmless.
            'reservation_awaiting_approval' => [
                'label' => __('Prenotazione assegnata, in attesa di approvazione'),
                'description' => __("Inviata quando una prenotazione ottiene una copia e attende l'approvazione del prestito."),
                'subject' => '📚 Copia assegnata — attendi la conferma di ritiro',
                'placeholders' => ['utente_nome', 'libro_titolo', 'libro_autore', 'libro_isbn', 'data_inizio', 'data_fine', 'book_url', 'profile_url'],
                'body' => <<<'HTML'
<h2>Una copia è stata assegnata alla tua prenotazione</h2>
<p>Ciao {{utente_nome}},</p>
<p>La tua prenotazione è arrivata al primo posto e una copia è stata riservata per il periodo richiesto.</p>
<div style="background-color: #f0f9ff; padding: 20px; border-radius: 10px; border-left: 4px solid #3b82f6; margin: 20px 0;">
    <h3 style="color: #1e40af; margin: 0 0 10px 0;">{{libro_titolo}}</h3>
    <p style="margin: 5px 0;"><strong>Autore:</strong> {{libro_autore}}</p>
    <p style="margin: 5px 0;"><strong>ISBN:</strong> {{libro_isbn}}</p>
    <p style="margin: 5px 0;"><strong>Periodo richiesto:</strong> {{data_inizio}} - {{data_fine}}</p>
</div>
<div style="background-color: #fef3c7; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #f59e0b;">
    <p><strong>Attendi la conferma prima di recarti in biblioteca</strong></p>
    <p>La richiesta deve ancora essere approvata. Riceverai un'altra email con la scadenza di ritiro quando il libro sarà effettivamente pronto.</p>
</div>
<p style="text-align: center;"><a href="{{book_url}}" style="background-color: #3b82f6; color: white; padding: 12px 24px; text-decoration: none; border-radius: 8px; display: inline-block; margin: 5px;">Vedi libro</a><a href="{{profile_url}}" style="background-color: #6b7280; color: white; padding: 12px 24px; text-decoration: none; border-radius: 8px; display: inline-block; margin: 5px;">I miei prestiti</a></p>
HTML,
            ],
            'loan_pickup_ready' => [
                'label' => __('Pronto per il ritiro'),
                'description' => __("Inviata quando il libro è pronto per il ritiro: quando un amministratore approva un prestito che inizia subito o ne crea uno da ritirare, e il giorno d'inizio di un prestito programmato."),
                'subject' => '📦 Libro pronto per il ritiro!',
                'placeholders' => ['utente_nome', 'libro_titolo', 'data_inizio', 'data_fine', 'giorni_prestito', 'scadenza_ritiro', 'pickup_instructions', 'sezione_calendario'],
                'body' => <<<'HTML'
<h2>Il tuo libro è pronto per il ritiro!</h2>
<p>Ciao {{utente_nome}},</p>
<p>Siamo lieti di informarti che la tua richiesta di prestito è stata <strong>approvata</strong> e il libro è pronto per il ritiro!</p>
<div style="background-color: #f0f9ff; padding: 20px; border-radius: 10px; border-left: 4px solid #3b82f6; margin: 20px 0;">
    <h3 style="color: #1e40af; margin: 0 0 10px 0;">{{libro_titolo}}</h3>
    <p style="margin: 5px 0;"><strong>Periodo prestito:</strong> {{data_inizio}} - {{data_fine}}</p>
    <p style="margin: 5px 0;"><strong>Durata:</strong> {{giorni_prestito}} giorni</p>
</div>
<div style="background-color: #fef3c7; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #f59e0b;">
    <p><strong>⏰ Scadenza ritiro: {{scadenza_ritiro}}</strong></p>
    <p>Ritira il libro entro questa data, altrimenti il prestito verrà annullato automaticamente.</p>
</div>
<div style="background-color: #ecfdf5; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #10b981;">
    <p><strong>📦 Come ritirare</strong></p>
    <p>{{pickup_instructions}}</p>
</div>
{{sezione_calendario}}
<p>Buona lettura!</p>
HTML,
            ],
            'loan_pickup_expired' => [
                'label' => __('Ritiro scaduto'),
                'description' => __("Inviata quando il tempo per ritirare un libro è scaduto e il prestito è stato annullato."),
                'subject' => '⏰ Tempo per il ritiro scaduto',
                'placeholders' => ['utente_nome', 'libro_titolo', 'scadenza_ritiro'],
                'body' => <<<'HTML'
<h2>Tempo per il ritiro scaduto</h2>
<p>Ciao {{utente_nome}},</p>
<p>Purtroppo non hai ritirato il libro entro il tempo previsto.</p>
<div style="background-color: #fef2f2; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #ef4444;">
    <p><strong>Libro:</strong> {{libro_titolo}}</p>
    <p><strong>Scadenza ritiro:</strong> {{scadenza_ritiro}}</p>
</div>
<p>Il prestito è stato automaticamente annullato e il libro è stato reso disponibile per altri utenti.</p>
<p>Se desideri ancora questo libro, ti invitiamo a effettuare una nuova richiesta di prestito.</p>
<p>Cordiali saluti,<br>Il team della biblioteca</p>
HTML,
            ],
            'loan_pickup_reminder' => [
                'label' => __('Promemoria ritiro'),
                'description' => __("Inviata qualche giorno prima della scadenza del ritiro se il libro non è ancora stato ritirato. I giorni di preavviso si impostano in Impostazioni → Prestiti."),
                'subject' => '⏰ Il tuo libro ti aspetta: ritiralo entro il {{scadenza_ritiro}}',
                'placeholders' => ['utente_nome', 'libro_titolo', 'giorni_rimasti', 'scadenza_ritiro', 'pickup_instructions'],
                'body' => <<<'HTML'
<h2>Il tuo libro ti aspetta</h2>
<p>Ciao {{utente_nome}},</p>
<p>il libro che hai chiesto in prestito è pronto e ti aspetta in biblioteca, ma non l'hai ancora ritirato.</p>
<div style="background-color: #fef3c7; padding: 20px; border-radius: 10px; border-left: 4px solid #f59e0b; margin: 20px 0;">
    <h3 style="color: #92400e; margin: 0 0 10px 0;">{{libro_titolo}}</h3>
    <p style="margin: 5px 0;"><strong>⏰ Scadenza ritiro: {{scadenza_ritiro}}</strong> (giorni rimasti: {{giorni_rimasti}})</p>
    <p style="margin: 5px 0;">Se non lo ritiri entro questa data, il prestito verrà annullato automaticamente e il libro tornerà disponibile per altri utenti.</p>
</div>
<div style="background-color: #ecfdf5; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #10b981;">
    <p><strong>📦 Come ritirare</strong></p>
    <p>{{pickup_instructions}}</p>
</div>
<p>Se non ti serve più, puoi annullare il prestito dalla pagina «Prenotazioni» del tuo account: il libro passerà subito a qualcun altro.</p>
<p>Buona lettura!</p>
HTML,
            ],
            'card_expiring' => [
                'label' => __('Tessera in scadenza'),
                'description' => __("Inviata qualche giorno prima della scadenza della tessera del lettore. I giorni di preavviso si impostano in Impostazioni → Prestiti (0 = disattivata)."),
                'subject' => '🪪 La tua tessera scade il {{data_scadenza_tessera}}',
                'placeholders' => ['utente_nome', 'codice_tessera', 'data_scadenza_tessera', 'giorni_rimasti'],
                'body' => <<<'HTML'
<h2>La tua tessera sta per scadere</h2>
<p>Ciao {{utente_nome}},</p>
<p>la tua tessera della biblioteca (n. {{codice_tessera}}) scade il <strong>{{data_scadenza_tessera}}</strong> (giorni rimasti: {{giorni_rimasti}}).</p>
<div style="background-color: #fef3c7; padding: 20px; border-radius: 10px; border-left: 4px solid #f59e0b; margin: 20px 0;">
    <p style="margin: 5px 0;">Dopo la scadenza non potrai più chiedere prestiti né prenotare libri finché la tessera non viene rinnovata.</p>
</div>
<p>Per rinnovarla rivolgiti al banco della biblioteca durante gli orari di apertura.</p>
<p>A presto!</p>
HTML,
            ],
            'loan_pickup_cancelled' => [
                'label' => __('Ritiro annullato'),
                'description' => __("Inviata quando un ritiro viene annullato dall'amministratore."),
                'subject' => '❌ Ritiro annullato',
                'placeholders' => ['utente_nome', 'libro_titolo', 'motivo'],
                'body' => <<<'HTML'
<h2>Ritiro annullato</h2>
<p>Ciao {{utente_nome}},</p>
<p>Ti informiamo che il ritiro del seguente libro è stato annullato:</p>
<div style="background-color: #fef2f2; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #ef4444;">
    <p><strong>Libro:</strong> {{libro_titolo}}</p>
    <p><strong>Motivo:</strong> {{motivo}}</p>
</div>
<p>Il libro è stato reso disponibile per altri utenti. Se desideri ancora questo libro, ti invitiamo a effettuare una nuova richiesta di prestito.</p>
<p>Cordiali saluti,<br>Il team della biblioteca</p>
HTML,
            ],
            'loan_returned' => [
                'label' => __('Restituzione confermata'),
                'description' => __("Inviata all'utente quando un prestito viene registrato come restituito."),
                'subject' => '✅ Restituzione confermata',
                'placeholders' => ['utente_nome', 'libro_titolo', 'data_restituzione', 'multa'],
                'body' => <<<'HTML'
<h2>Restituzione confermata</h2>
<p>Ciao {{utente_nome}},</p>
<p>Confermiamo la restituzione del seguente libro. Grazie!</p>
<div style="background-color: #ecfdf5; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #10b981;">
    <p><strong>Libro:</strong> {{libro_titolo}}</p>
    <p><strong>Data restituzione:</strong> {{data_restituzione}}</p>
</div>
<p>{{multa}}</p>
<p>Speriamo che la lettura ti sia piaciuta. A presto in biblioteca!</p>
<p>Cordiali saluti,<br>Il team della biblioteca</p>
HTML,
            ],
            'loan_copy_outcome' => [
                'label' => __('Copia persa o danneggiata'),
                'description' => __("Inviata quando un prestito viene chiuso dichiarando la copia persa o danneggiata."),
                'subject' => '⚠️ Aggiornamento sulla copia in prestito',
                'placeholders' => ['utente_nome', 'libro_titolo', 'esito_copia', 'data_chiusura', 'note', 'sanzione'],
                'body' => <<<'HTML'
<h2>Aggiornamento sul tuo prestito</h2>
<p>Ciao {{utente_nome}},</p>
<p>Il prestito seguente è stato chiuso con un esito relativo alla copia fisica:</p>
<div style="background-color: #fff7ed; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #f59e0b;">
    <p><strong>Libro:</strong> {{libro_titolo}}</p>
    <p><strong>Esito:</strong> {{esito_copia}}</p>
    <p><strong>Data chiusura:</strong> {{data_chiusura}}</p>
    <p><strong>Note:</strong> {{note}}</p>
    <p><strong>Importo registrato:</strong> {{sanzione}}</p>
</div>
<p>Per qualsiasi chiarimento contatta la biblioteca.</p>
HTML,
            ],
            'fine_charged' => [
                'label' => __('Multa per ritardo addebitata'),
                'description' => __("Inviata al lettore quando la restituzione in ritardo genera una multa. Si attiva in Impostazioni → Prestiti → Multe."),
                'subject' => '💶 Multa per ritardo: {{multa}}',
                'placeholders' => ['utente_nome', 'libro_titolo', 'data_scadenza', 'data_restituzione', 'giorni_ritardo', 'multa', 'saldo'],
                'body' => <<<'HTML'
<h2>Multa per ritardo nella restituzione</h2>
<p>Ciao {{utente_nome}},</p>
<p>il libro seguente è stato restituito dopo la scadenza e ti è stata addebitata una multa.</p>
<div style="background-color: #fff7ed; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #f59e0b;">
    <p><strong>Libro:</strong> {{libro_titolo}}</p>
    <p><strong>Scadenza:</strong> {{data_scadenza}}</p>
    <p><strong>Restituito il:</strong> {{data_restituzione}}</p>
    <p><strong>Giorni di ritardo:</strong> {{giorni_ritardo}}</p>
    <p><strong>Multa:</strong> {{multa}}</p>
    <p><strong>Saldo da pagare:</strong> {{saldo}}</p>
</div>
<p>Puoi saldare l'importo al banco della biblioteca.</p>
<p>Cordiali saluti,<br>Il team della biblioteca</p>
HTML,
            ],
            'reservation_expired' => [
                'label' => __('Prenotazione scaduta'),
                'description' => __("Inviata all'utente quando una prenotazione in coda scade automaticamente senza essere stata convertita in prestito."),
                'subject' => '⌛ Prenotazione scaduta',
                'placeholders' => ['utente_nome', 'libro_titolo', 'data_scadenza'],
                'body' => <<<'HTML'
<h2>Prenotazione scaduta</h2>
<p>Ciao {{utente_nome}},</p>
<p>La tua prenotazione per il seguente libro è scaduta ed è stata chiusa automaticamente:</p>
<div style="background-color: #fef2f2; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #ef4444;">
    <p><strong>Libro:</strong> {{libro_titolo}}</p>
    <p><strong>Scaduta il:</strong> {{data_scadenza}}</p>
</div>
<p>Se sei ancora interessato, puoi effettuare una nuova prenotazione in qualsiasi momento.</p>
<p>Cordiali saluti,<br>Il team della biblioteca</p>
HTML,
            ],
            'reservation_cancelled' => [
                'label' => __('Prenotazione annullata'),
                'description' => __("Inviata all'utente quando una prenotazione viene annullata dall'amministrazione."),
                'subject' => '❌ Prenotazione annullata',
                'placeholders' => ['utente_nome', 'libro_titolo', 'motivo'],
                'body' => <<<'HTML'
<h2>Prenotazione annullata</h2>
<p>Ciao {{utente_nome}},</p>
<p>Ti informiamo che la tua prenotazione per il seguente libro è stata annullata:</p>
<div style="background-color: #fef2f2; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #ef4444;">
    <p><strong>Libro:</strong> {{libro_titolo}}</p>
    <p><strong>Motivo:</strong> {{motivo}}</p>
</div>
<p>Se desideri ancora questo libro, puoi effettuare una nuova prenotazione in qualsiasi momento.</p>
<p>Cordiali saluti,<br>Il team della biblioteca</p>
HTML,
            ],
            'copy_unavailable_user' => [
                'label' => __('Copia non più disponibile'),
                'description' => __("Inviata all'utente quando la copia riservata per la sua prenotazione diventa indisponibile (persa o danneggiata)."),
                'subject' => 'ℹ️ Aggiornamento sulla tua prenotazione',
                'placeholders' => ['utente_nome', 'libro_titolo', 'motivo'],
                'body' => <<<'HTML'
<h2>Aggiornamento sulla tua prenotazione</h2>
<p>Ciao {{utente_nome}},</p>
<p>Ti informiamo che la copia riservata per la tua prenotazione del seguente libro non è più disponibile:</p>
<div style="background-color: #fffbeb; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #f59e0b;">
    <p><strong>Libro:</strong> {{libro_titolo}}</p>
    <p><strong>Motivo:</strong> {{motivo}}</p>
</div>
<p>Stiamo cercando di assegnarti un'altra copia appena possibile. Se non saranno disponibili altre copie, la tua prenotazione resterà in coda e ti avviseremo non appena il libro tornerà disponibile.</p>
<p>Ci scusiamo per il disagio.</p>
<p>Cordiali saluti,<br>Il team della biblioteca</p>
HTML,
            ],
            'user_password_setup' => [
                'label' => __('Imposta password'),
                'description' => __("Inviata ai nuovi utenti per impostare la password del loro account."),
                'subject' => '🔐 Imposta la tua password',
                'placeholders' => ['nome', 'cognome', 'app_name', 'reset_url'],
                'body' => <<<'HTML'
<h2>Imposta la tua password</h2>
<p>Ciao {{nome}} {{cognome}},</p>
<p>Il tuo account su <strong>{{app_name}}</strong> è stato creato. Per iniziare ad utilizzare il sistema, devi impostare la tua password.</p>
<div style="background-color: #f0f9ff; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #3b82f6;">
    <p><strong>🔑 Configura il tuo account</strong></p>
    <p>Clicca sul pulsante qui sotto per impostare la tua password:</p>
</div>
<p style="text-align: center; margin: 30px 0;">
    <a href="{{reset_url}}" style="background-color: #10b981; color: white; padding: 12px 30px; text-decoration: none; border-radius: 8px; font-size: 16px; display: inline-block;">🔐 Imposta Password</a>
</p>
<div style="background-color: #fef3c7; padding: 15px; border-radius: 5px; margin: 20px 0;">
    <p><strong>⏰ Importante</strong></p>
    <p>Il link è valido per 24 ore. Se scade, contatta un amministratore per riceverne uno nuovo.</p>
</div>
<p>Se non hai richiesto questa email, puoi ignorarla.</p>
HTML,
            ],
            'admin_invitation' => [
                'label' => __('Invito amministratore'),
                'description' => __("Inviata quando un utente viene invitato come amministratore."),
                'subject' => '🎉 Invito come Amministratore',
                'placeholders' => ['nome', 'cognome', 'app_name', 'reset_url', 'dashboard_url'],
                'body' => <<<'HTML'
<h2>Benvenuto nel team!</h2>
<p>Ciao {{nome}} {{cognome}},</p>
<p>Sei stato invitato come amministratore su <strong>{{app_name}}</strong>.</p>
<div style="background-color: #f0f9ff; padding: 20px; border-radius: 10px; border-left: 4px solid #3b82f6; margin: 20px 0;">
    <h3 style="color: #1e40af; margin: 0 0 10px 0;">Le tue credenziali</h3>
    <p>Come amministratore, avrai accesso a:</p>
    <ul>
        <li>Gestione catalogo libri</li>
        <li>Gestione utenti e prestiti</li>
        <li>Impostazioni del sistema</li>
        <li>Report e statistiche</li>
    </ul>
</div>
<p><strong>Per iniziare:</strong></p>
<ol>
    <li>Imposta la tua password cliccando il pulsante qui sotto</li>
    <li>Accedi al pannello di amministrazione</li>
</ol>
<p style="text-align: center; margin: 30px 0;">
    <a href="{{reset_url}}" style="background-color: #10b981; color: white; padding: 12px 30px; text-decoration: none; border-radius: 8px; font-size: 16px; display: inline-block; margin: 10px;">🔐 Imposta Password</a>
    <a href="{{dashboard_url}}" style="background-color: #3b82f6; color: white; padding: 12px 30px; text-decoration: none; border-radius: 8px; font-size: 16px; display: inline-block; margin: 10px;">📊 Dashboard Admin</a>
</p>
<div style="background-color: #fef3c7; padding: 15px; border-radius: 5px; margin: 20px 0;">
    <p><strong>⏰ Importante</strong></p>
    <p>Il link per impostare la password è valido per 24 ore.</p>
</div>
<p>Benvenuto nel team!</p>
HTML,
            ],
            'admin_new_registration' => [
                'label' => __('Nuova registrazione (admin)'),
                'description' => __("Notifica agli amministratori quando un nuovo utente si registra e attende approvazione."),
                'subject' => '👤 Nuova richiesta di registrazione',
                'placeholders' => ['nome', 'cognome', 'email', 'codice_tessera', 'data_registrazione', 'admin_users_url'],
                'body' => <<<'HTML'
<h2>Nuova richiesta di registrazione</h2>
<p>Un nuovo utente ha richiesto l'accesso a Pinakes:</p>
<p><strong>Dettagli utente:</strong></p>
<ul>
    <li>Nome: {{nome}} {{cognome}}</li>
    <li>Email: {{email}}</li>
    <li>Codice tessera: {{codice_tessera}}</li>
    <li>Data richiesta: {{data_registrazione}}</li>
</ul>
<p><a href="{{admin_users_url}}" style="background-color: #3b82f6; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px;">Gestisci Utenti</a></p>
HTML,
            ],
        ];

        return self::applyLocaleOverrides($templates, $locale);
    }

    /**
     * Replace subject/body with the shipped translation for $locale. Italian
     * (or an unknown/missing locale) returns the base templates unchanged.
     *
     * @param array<string, array<string, mixed>> $templates
     * @return array<string, array<string, mixed>>
     */
    private static function applyLocaleOverrides(array $templates, ?string $locale): array
    {
        $overrides = self::localeOverrides($locale);
        foreach ($overrides as $name => $trans) {
            if (!isset($templates[$name])) {
                continue;
            }
            if (isset($trans['subject']) && $trans['subject'] !== '') {
                $templates[$name]['subject'] = (string) $trans['subject'];
            }
            if (isset($trans['body']) && $trans['body'] !== '') {
                $templates[$name]['body'] = (string) $trans['body'];
            }
        }
        return $templates;
    }

    /**
     * Load the per-locale subject/body overrides. Italian is the in-code base
     * and has no override file.
     *
     * @return array<string, array{subject?: string, body?: string}>
     */
    private static function localeOverrides(?string $locale): array
    {
        if ($locale === null || $locale === '') {
            $locale = \App\Support\I18n::getInstallationLocale();
        }
        $locale = str_replace('-', '_', (string) $locale);
        if ($locale === '' || str_starts_with($locale, 'it')) {
            return [];
        }
        // Map short and full codes to the locale files we ship.
        $map = ['en' => 'en_US', 'de' => 'de_DE', 'fr' => 'fr_FR', 'da' => 'da_DK', 'en_US' => 'en_US', 'de_DE' => 'de_DE', 'fr_FR' => 'fr_FR', 'da_DK' => 'da_DK', 'ru' => 'ru_RU', 'ru_RU' => 'ru_RU'];
        $key = $map[$locale] ?? ($map[substr($locale, 0, 2)] ?? null);
        if ($key === null) {
            return [];
        }
        $file = __DIR__ . '/mail_templates/' . $key . '.php';
        if (!is_file($file)) {
            return [];
        }
        $data = require $file;
        return is_array($data) ? $data : [];
    }

    public static function get(string $template, ?string $locale = null): ?array
    {
        $all = self::all($locale);
        return $all[$template] ?? null;
    }

    /**
     * Bodies a template shipped with BEFORE its current default, so an
     * upgraded install's stored row can be told apart from a customised one:
     * SettingsRepository::ensureEmailTemplates() moves a row that still
     * equals one of them to the current default and leaves any other text
     * alone. Empty for a template whose default never changed.
     *
     * loan_returned (0.9.0): the only change was the added `<p>{{multa}}</p>`
     * line, so the previous in-code/mail_templates default is the current one
     * without that line; the English, German and French installer seeds of
     * the same template carried their own wording (and the {{user_name}} /
     * {{book_title}} aliases), listed as they were shipped.
     *
     * @return list<string>
     */
    public static function retiredBodies(string $template, ?string $locale = null): array
    {
        if ($template !== 'loan_returned') {
            return [];
        }
        $current = (string) (self::get($template, $locale)['body'] ?? '');
        $bodies = [];
        $previous = str_replace("<p>{{multa}}</p>\n", '', $current);
        if ($previous !== $current) {
            $bodies[] = $previous;
        }
        $seeds = [
            'en_US' => <<<'HTML'
<h2>Return Confirmed</h2>
<p>Hello {{user_name}},</p>
<p>We confirm the return of the following book. Thank you!</p>
<div style="background-color: #ecfdf5; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #10b981;">
    <p><strong>Book:</strong> {{book_title}}</p>
    <p><strong>Return date:</strong> {{data_restituzione}}</p>
</div>
<p>We hope you enjoyed the book. See you soon at the library!</p>
<p>Best regards,<br>The Library Team</p>
HTML,
            'de_DE' => <<<'HTML'
<h2>Rückgabe bestätigt</h2>
<p>Guten Tag {{user_name}},</p>
<p>wir bestätigen die Rückgabe des folgenden Buches. Vielen Dank!</p>
<div style="background-color: #ecfdf5; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #10b981;">
    <p><strong>Buch:</strong> {{book_title}}</p>
    <p><strong>Rückgabedatum:</strong> {{data_restituzione}}</p>
</div>
<p>Wir hoffen, die Lektüre hat Ihnen gefallen. Bis bald in der Bibliothek!</p>
<p>Mit freundlichen Grüßen,<br>Das Bibliotheksteam</p>
HTML,
            'fr_FR' => <<<'HTML'
<h2>Retour confirmé</h2>
<p>Bonjour {{user_name}},</p>
<p>Nous confirmons le retour du livre suivant. Merci !</p>
<div style="background-color: #ecfdf5; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #10b981;">
    <p><strong>Livre :</strong> {{book_title}}</p>
    <p><strong>Date de retour :</strong> {{data_restituzione}}</p>
</div>
<p>Nous espérons que la lecture vous a plu. À bientôt à la bibliothèque !</p>
<p>Cordialement,<br>L'équipe de la bibliothèque</p>
HTML,
        ];
        $key = self::shippedLocaleKey($locale);
        if ($key !== null && isset($seeds[$key])) {
            $bodies[] = $seeds[$key];
        }
        return $bodies;
    }

    /** The mail_templates file key ($locale → en_US/de_DE/fr_FR/da_DK), null for Italian or an unknown locale. */
    private static function shippedLocaleKey(?string $locale): ?string
    {
        $locale = str_replace('-', '_', trim((string) $locale));
        if ($locale === '' || str_starts_with($locale, 'it')) {
            return null;
        }
        $map = ['en' => 'en_US', 'de' => 'de_DE', 'fr' => 'fr_FR', 'da' => 'da_DK', 'en_US' => 'en_US', 'de_DE' => 'de_DE', 'fr_FR' => 'fr_FR', 'da_DK' => 'da_DK', 'ru' => 'ru_RU', 'ru_RU' => 'ru_RU'];
        return $map[$locale] ?? ($map[substr($locale, 0, 2)] ?? null);
    }

    /**
     * #360: whether this locale has SHIPPED template texts — the in-code
     * Italian base or a mail_templates/<locale>.php override. Distinguishes a
     * genuinely translated default from all()'s silent Italian fallback for
     * unknown locales, so callers (EmailService::getEmailTemplate) can prefer
     * a translated shipped default over another locale's stored row without
     * ever serving Italian under a foreign locale's name.
     */
    public static function hasShippedLocale(?string $locale): bool
    {
        $locale = trim((string) $locale);
        if ($locale === '') {
            return false;
        }
        if (str_starts_with($locale, 'it')) {
            return true; // in-code Italian base
        }
        $map = ['en' => 'en_US', 'de' => 'de_DE', 'fr' => 'fr_FR', 'da' => 'da_DK', 'en_US' => 'en_US', 'de_DE' => 'de_DE', 'fr_FR' => 'fr_FR', 'da_DK' => 'da_DK', 'ru' => 'ru_RU', 'ru_RU' => 'ru_RU'];
        $key = $map[$locale] ?? ($map[substr($locale, 0, 2)] ?? null);
        return $key !== null && is_file(__DIR__ . '/mail_templates/' . $key . '.php');
    }

    /**
     * @return string[]
     */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /**
     * Localised human-readable descriptions for every placeholder token, keyed
     * by token name. The settings UI shows these as a translated tooltip next to
     * each {{token}} chip (issue #304). The tokens themselves are substitution
     * keys and are never translated; only the description is localised.
     *
     * @return array<string, string>
     */
    public static function placeholderDescriptions(): array
    {
        return [
            'admin_users_url'        => __('Link alla gestione utenti (area amministrazione)'),
            'app_name'               => __('Nome della biblioteca o applicazione'),
            'approve_url'            => __('Link per approvare la richiesta'),
            'book_url'               => __('Link alla scheda del libro'),
            'codice_tessera'         => __('Codice tessera dell\'utente'),
            'cognome'                => __('Cognome dell\'utente'),
            'dashboard_url'          => __('Link alla dashboard'),
            'data_disponibilita'     => __('Data in cui il libro torna disponibile'),
            'data_fine'              => __('Data di fine del prestito'),
            'data_inizio'            => __('Data di inizio del prestito'),
            'data_prestito'          => __('Data del prestito'),
            'data_recensione'        => __('Data della recensione'),
            'data_registrazione'     => __('Data di registrazione dell\'utente'),
            'data_restituzione'      => __('Data di restituzione del libro'),
            'data_chiusura'           => __('Data di chiusura del prestito'),
            'data_richiesta'         => __('Data della richiesta'),
            'data_scadenza'          => __('Data di scadenza del prestito'),
            'descrizione_recensione' => __('Testo della recensione'),
            'email'                  => __('Indirizzo email dell\'utente'),
            'esito_copia'             => __('Esito registrato per la copia fisica'),
            'giorni_prestito'        => __('Durata del prestito in giorni'),
            'giorni_rimasti'         => __('Giorni rimanenti alla scadenza'),
            'giorni_ritiro'          => __('Giorni a disposizione per ritirare il libro (Impostazioni → Prestiti)'),
            'giorni_ritardo'         => __('Giorni di ritardo nella restituzione'),
            'libro_autore'           => __('Autore del libro'),
            'libro_isbn'             => __('ISBN del libro'),
            'libro_titolo'           => __('Titolo del libro'),
            'link_approvazione'      => __('Link per approvare la richiesta di prestito'),
            'login_url'              => __('Link alla pagina di accesso'),
            'motivo'                 => __('Motivo'),
            'motivo_rifiuto'         => __('Motivo del rifiuto'),
            'note'                   => __('Note registrate dall\'operatore'),
            'nome'                   => __('Nome dell\'utente'),
            'numero_sollecito'       => __('Numero progressivo del sollecito inviato'),
            'pickup_deadline'        => __('Scadenza per il ritiro del libro'),
            'pickup_instructions'    => __('Istruzioni per il ritiro del libro'),
            'prestito_id'            => __('Identificativo del prestito'),
            'profile_url'            => __('Link al profilo dell\'utente'),
            'reset_url'              => __('Link per reimpostare la password'),
            'rinnovi_rimanenti'      => __('Numero di rinnovi ancora disponibili'),
            'scadenza_ritiro'        => __('Scadenza entro cui ritirare il libro'),
            'sanzione'               => __('Importo addebitato per la copia'),
            'sezione_calendario'     => __('Sezione con i link per aggiungere il prestito al calendario (Google Calendar e file .ics)'),
            'sezione_verifica'       => __('Sezione di verifica dell\'account'),
            'stelle'                 => __('Valutazione in stelle'),
            'titolo_recensione'      => __('Titolo della recensione'),
            'utente_email'           => __('Email dell\'utente'),
            'utente_nome'            => __('Nome completo dell\'utente'),
            'wishlist_url'           => __('Link alla lista dei desideri'),
        ];
    }
}
