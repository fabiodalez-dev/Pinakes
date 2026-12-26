<?php
declare(strict_types=1);

return [
    'admin_invitation' => [
        'subject' => 'Приглашение администратора',
        'body' => '<p>Здравствуйте, {{nome}} {{cognome}}! Вас пригласили управлять {{app_name}}. <a href="{{reset_url}}">Задайте пароль</a> и откройте <a href="{{dashboard_url}}">панель управления</a>.</p>',
    ],
    'admin_new_registration' => [
        'subject' => 'Новая заявка читателя',
        'body' => '<p>{{nome}} {{cognome}} ({{email}}) зарегистрировался {{data_registrazione}}. Номер билета {{codice_tessera}}. <a href="{{admin_users_url}}">Рассмотреть заявку</a></p>',
    ],
    'admin_new_review' => [
        'subject' => 'Новый отзыв',
        'body' => '<p>{{utente_nome}} ({{utente_email}}) оставил отзыв о книге «{{libro_titolo}}» {{data_recensione}}. {{stelle}}<br><strong>{{titolo_recensione}}</strong><br>{{descrizione_recensione}}<br><a href="{{link_approvazione}}">Проверить отзыв</a></p>',
    ],
    'copy_unavailable_user' => [
        'subject' => 'Экземпляр недоступен',
        'body' => '<p>{{utente_nome}}, экземпляр «{{libro_titolo}}» недоступен. Причина — {{motivo}}.</p>',
    ],
    'loan_approved' => [
        'subject' => 'Заявка одобрена',
        'body' => '<p>{{utente_nome}}, книга «{{libro_titolo}}» забронирована с {{data_inizio}} до {{data_fine}}. Срок выдачи в днях — {{giorni_prestito}}. Заберите книгу с {{data_inizio}} до {{scadenza_ritiro}}. Дней на получение — {{giorni_ritiro}}. {{pickup_instructions}} {{sezione_calendario}}</p>',
    ],
    'loan_expiring_warning' => [
        'subject' => 'Срок возврата истекает',
        'body' => '<p>{{utente_nome}}, верните «{{libro_titolo}}» до {{data_scadenza}}. Осталось дней — {{giorni_rimasti}}.</p>',
    ],
    'loan_overdue_admin' => [
        'subject' => 'Просроченная выдача №{{prestito_id}}',
        'body' => '<p>Выдача №{{prestito_id}}. {{utente_nome}} ({{utente_email}}) получил «{{libro_titolo}}» {{data_prestito}}. Срок возврата истёк {{data_scadenza}}.</p>',
    ],
    'loan_overdue_notification' => [
        'subject' => 'Срок возврата истёк',
        'body' => '<p>{{utente_nome}}, верните «{{libro_titolo}}». Срок истёк {{data_scadenza}}. Дней просрочки — {{giorni_ritardo}}.</p>',
    ],
    'loan_recall_notification' => [
        'subject' => 'Напоминание №{{numero_sollecito}}',
        'body' => '<p>{{utente_nome}}, верните «{{libro_titolo}}». Срок истёк {{data_scadenza}}. Дней просрочки — {{giorni_ritardo}}. Номер уведомления — {{numero_sollecito}}.</p>',
    ],
    'loan_receipt_email' => [
        'subject' => 'Подтверждение выдачи',
        'body' => '<p>{{utente_nome}}, выдача №{{prestito_id}} от {{data_prestito}}. Верните «{{libro_titolo}}» до {{data_scadenza}}.</p>',
    ],
    'loan_pickup_reminder' => [
        'subject' => 'Заберите книгу до {{scadenza_ritiro}}',
        'body' => '<p>{{utente_nome}}, книга «{{libro_titolo}}» ожидает вас до {{scadenza_ritiro}}. Осталось дней — {{giorni_rimasti}}. {{pickup_instructions}}</p>',
    ],
    'card_expiring' => [
        'subject' => 'Срок действия билета истекает {{data_scadenza_tessera}}',
        'body' => '<p>{{utente_nome}}, ваш билет {{codice_tessera}} действителен до {{data_scadenza_tessera}}. Осталось дней — {{giorni_rimasti}}. Обратитесь в библиотеку для продления.</p>',
    ],
    'loan_pickup_cancelled' => [
        'subject' => 'Выдача отменена',
        'body' => '<p>{{utente_nome}}, выдача «{{libro_titolo}}» отменена. Причина — {{motivo}}.</p>',
    ],
    'loan_pickup_expired' => [
        'subject' => 'Срок получения истёк',
        'body' => '<p>{{utente_nome}}, срок получения «{{libro_titolo}}» истёк {{scadenza_ritiro}}.</p>',
    ],
    'loan_pickup_ready' => [
        'subject' => 'Книга готова к выдаче',
        'body' => '<p>{{utente_nome}}, заберите «{{libro_titolo}}» до {{scadenza_ritiro}}. Период с {{data_inizio}} до {{data_fine}}. Срок выдачи в днях — {{giorni_prestito}}. {{pickup_instructions}} {{sezione_calendario}}</p>',
    ],
    'loan_renewed' => [
        'subject' => 'Срок продлён',
        'body' => '<p>{{utente_nome}}, новый срок возврата «{{libro_titolo}}» — {{data_fine}}. Осталось продлений — {{rinnovi_rimanenti}}.</p>',
    ],
    'loan_picked_up' => [
        'subject' => 'Приятного чтения!',
        'body' => '<p>{{utente_nome}}, книга «{{libro_titolo}}» выдана {{data_prestito}}. Верните её до {{data_scadenza}}.</p>',
    ],
    'loan_rejected' => [
        'subject' => 'Заявка отклонена',
        'body' => '<p>{{utente_nome}}, заявка на «{{libro_titolo}}» отклонена. Причина — {{motivo_rifiuto}}.</p>',
    ],
    'loan_request_notification' => [
        'subject' => 'Новая заявка на выдачу',
        'body' => '<p>{{utente_nome}} ({{utente_email}}) отправил заявку {{data_richiesta}} на «{{libro_titolo}}» с {{data_inizio}} до {{data_fine}}. <a href="{{approve_url}}">Рассмотреть заявку</a></p>',
    ],
    'fine_charged' => [
        'subject' => 'Штраф за просрочку {{multa}}',
        'body' => '<p>{{utente_nome}}, «{{libro_titolo}}» возвращена {{data_restituzione}} вместо {{data_scadenza}}. Дней просрочки — {{giorni_ritardo}}. Штраф — {{multa}}. Баланс — {{saldo}}.</p>',
    ],
    'loan_returned' => [
        'subject' => 'Возврат подтверждён',
        'body' => '<p>{{utente_nome}}, возврат «{{libro_titolo}}» зарегистрирован {{data_restituzione}}. {{multa}}</p>',
    ],
    'loan_copy_outcome' => [
        'subject' => 'Выдача закрыта',
        'body' => '<p>{{utente_nome}}, выдача «{{libro_titolo}}» закрыта {{data_chiusura}}. Состояние экземпляра — {{esito_copia}}. {{note}} {{sanzione}}</p>',
    ],
    'reservation_awaiting_approval' => [
        'subject' => 'Бронь ожидает подтверждения',
        'body' => '<p>{{utente_nome}}, заявка на <a href="{{book_url}}">{{libro_titolo}}</a> ({{libro_autore}}, ISBN {{libro_isbn}}) с {{data_inizio}} до {{data_fine}} ожидает подтверждения. <a href="{{profile_url}}">Проверить статус</a></p>',
    ],
    'reservation_cancelled' => [
        'subject' => 'Бронь отменена',
        'body' => '<p>{{utente_nome}}, бронь «{{libro_titolo}}» отменена. Причина — {{motivo}}.</p>',
    ],
    'reservation_expired' => [
        'subject' => 'Бронь истекла',
        'body' => '<p>{{utente_nome}}, бронь «{{libro_titolo}}» истекла {{data_scadenza}}.</p>',
    ],
    'user_account_approved' => [
        'subject' => 'Регистрация подтверждена',
        'body' => '<p>Здравствуйте, {{nome}} {{cognome}}! Ваш билет {{codice_tessera}} активирован. <a href="{{login_url}}">Войдите</a> с адресом {{email}}.</p>',
    ],
    'user_password_setup' => [
        'subject' => 'Создайте пароль',
        'body' => '<p>Здравствуйте, {{nome}} {{cognome}}! <a href="{{reset_url}}">Создайте пароль</a> для входа в {{app_name}}.</p>',
    ],
    'user_registration_pending' => [
        'subject' => 'Регистрация ожидает подтверждения',
        'body' => '<p>Здравствуйте, {{nome}} {{cognome}}! Заявка от {{data_registrazione}} для {{email}} принята. Номер билета {{codice_tessera}}. {{sezione_verifica}}</p>',
    ],
    'user_registration_verification' => [
        'subject' => 'Подтвердите адрес электронной почты',
        'body' => '<p>Здравствуйте, {{nome}} {{cognome}}! Подтвердите {{email}} для регистрации от {{data_registrazione}}. Номер билета {{codice_tessera}}. {{sezione_verifica}}</p>',
    ],
    'wishlist_book_available' => [
        'subject' => 'Книга из вашего списка доступна',
        'body' => '<p>{{utente_nome}}, с {{data_disponibilita}} доступна книга <a href="{{book_url}}">{{libro_titolo}}</a> ({{libro_autore}}, ISBN {{libro_isbn}}). <a href="{{wishlist_url}}">Избранное</a></p>',
    ],
];
