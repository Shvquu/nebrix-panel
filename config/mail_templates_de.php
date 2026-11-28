<?php

declare(strict_types=1);

/*
 * German default e-mail templates (keys as in mail_templates.php). Used for
 * recipients whose account language is German; administrators can override
 * them per language in Admin → E-mail templates.
 */
return [
    'account_registration' => [
        'subject' => 'Willkommen bei {{ company_name }}',
        'html' => '<p>Hallo {{ name }},</p><p>vielen Dank für Ihre Registrierung bei {{ company_name }}. Sie können sich jederzeit anmelden:</p><p><a class="button" href="{{ login_url }}">Anmelden</a></p><p>Falls Sie dieses Konto nicht erstellt haben, wenden Sie sich bitte an {{ support_email }}.</p>',
    ],
    'email_verification' => [
        'subject' => 'Bitte bestätigen Sie Ihre E-Mail-Adresse',
        'html' => '<p>Hallo {{ name }},</p><p>bitte bestätigen Sie Ihre E-Mail-Adresse, um Ihr Konto zu aktivieren:</p><p><a class="button" href="{{ verification_url }}">E-Mail-Adresse bestätigen</a></p><p>Der Link ist {{ expires_hours }} Stunden gültig. Falls Sie sich nicht registriert haben, können Sie diese E-Mail ignorieren.</p>',
    ],
    'password_reset' => [
        'subject' => 'Passwort zurücksetzen',
        'html' => '<p>Hallo {{ name }},</p><p>wir haben eine Anfrage zum Zurücksetzen Ihres Passworts erhalten (von der IP-Adresse {{ ip }}). Über die Schaltfläche wählen Sie ein neues Passwort:</p><p><a class="button" href="{{ reset_url }}">Passwort zurücksetzen</a></p><p>Der Link ist {{ expires_minutes }} Minuten gültig und kann einmal verwendet werden. Falls Sie das nicht angefordert haben, können Sie diese E-Mail ignorieren – Ihr Passwort bleibt unverändert.</p>',
    ],
    'api_token_created' => [
        'subject' => 'Für Ihr Konto wurde ein neues API-Token erstellt',
        'html' => '<p>Hallo {{ name }},</p><p>für Ihr Konto bei {{ company_name }} wurde das API-Token „{{ token_name }}“ erstellt (IP-Adresse {{ ip }}). Berechtigungen: {{ scopes }}. Das Token läuft am {{ expires }} ab.</p><p>Falls Sie dieses Token nicht erstellt haben, widerrufen Sie es sofort, ändern Sie Ihr Passwort und wenden Sie sich an {{ support_email }}.</p><p><a class="button" href="{{ tokens_url }}">API-Tokens verwalten</a></p>',
    ],
    'password_changed' => [
        'subject' => 'Ihr Passwort wurde geändert',
        'html' => '<p>Hallo {{ name }},</p><p>das Passwort Ihres Kontos bei {{ company_name }} wurde am {{ time }} geändert (IP-Adresse {{ ip }}). Alle anderen Sitzungen wurden abgemeldet und alle API-Tokens widerrufen.</p><p>Falls Sie das nicht waren, setzen Sie Ihr Passwort sofort zurück und wenden Sie sich an {{ support_email }}.</p>',
    ],
    'account_locked' => [
        'subject' => 'Die Anmeldung bei Ihrem Konto wurde gesperrt',
        'html' => '<p>Hallo {{ name }},</p><p>nach {{ attempts }} fehlgeschlagenen Anmeldeversuchen ist die Anmeldung bei Ihrem Konto bei {{ company_name }} für {{ minutes }} Minute(n) gesperrt (letzter Versuch am {{ time }} von der IP-Adresse {{ ip }}).</p><p>Falls Sie das waren, warten Sie kurz oder setzen Sie Ihr Passwort zurück. Falls nicht, hat jemand versucht, Ihr Passwort zu erraten: Ihr Konto ist sicher, solange das Passwort nicht richtig eingegeben wurde. Verwenden Sie ein starkes, nur hier genutztes Passwort und aktivieren Sie die Zwei-Faktor-Authentifizierung.</p><p><a class="button" href="{{ security_url }}">Sicherheitseinstellungen</a></p><p>Fragen? Schreiben Sie an {{ support_email }}.</p>',
    ],
    'two_factor_failed' => [
        'subject' => 'Anmeldeversuch mit Ihrem Passwort',
        'html' => '<p>Hallo {{ name }},</p><p>am {{ time }} hat sich jemand mit dem <strong>richtigen Passwort</strong> von der IP-Adresse {{ ip }} bei Ihrem Konto bei {{ company_name }} angemeldet, aber einen falschen Zwei-Faktor-Code eingegeben. Die Zwei-Faktor-Authentifizierung hat die Anmeldung verhindert.</p><p>Falls Sie das nicht waren, kennt jemand anderes Ihr Passwort: Ändern Sie es sofort (dabei werden auch alle Sitzungen abgemeldet und API-Tokens widerrufen).</p><p><a class="button" href="{{ security_url }}">Passwort ändern</a></p><p>Fragen? Schreiben Sie an {{ support_email }}.</p>',
    ],
    'order_confirmation' => [
        'subject' => 'Bestellung {{ order_number }} eingegangen',
        'html' => '<p>Hallo {{ name }},</p><p>vielen Dank für Ihre Bestellung <strong>{{ order_number }}</strong> ({{ order_total }}).</p><p>Ihre Dienste werden automatisch eingerichtet, sobald die Zahlung bestätigt ist.</p><p><a class="button" href="{{ invoice_url }}">Rechnung ansehen und bezahlen</a></p>',
    ],
    'invoice_created' => [
        'subject' => 'Rechnung {{ invoice_number }}',
        'html' => '<p>Hallo {{ name }},</p><p>die Rechnung <strong>{{ invoice_number }}</strong> über {{ invoice_total }} ist am {{ due_date }} fällig.</p><p><a class="button" href="{{ invoice_url }}">Rechnung ansehen und bezahlen</a></p>',
    ],
    'payment_confirmation' => [
        'subject' => 'Zahlung für Rechnung {{ invoice_number }} eingegangen',
        'html' => '<p>Hallo {{ name }},</p><p>wir haben Ihre Zahlung über {{ amount }} per {{ gateway }} für die Rechnung {{ invoice_number }} erhalten. Vielen Dank!</p>',
    ],
    'service_provisioned' => [
        'subject' => 'Ihr Dienst „{{ service_name }}“ ist bereit',
        'html' => '<p>Hallo {{ name }},</p><p>Ihr Dienst <strong>{{ service_name }}</strong> wurde eingerichtet. Aus Sicherheitsgründen versenden wir Zugangsdaten nicht per E-Mail; Sie finden sie in Ihrem Kundenbereich:</p><p><a class="button" href="{{ service_url }}">Dienst öffnen</a></p>',
    ],
    'service_suspended' => [
        'subject' => 'Ihr Dienst „{{ service_name }}“ wurde gesperrt',
        'html' => '<p>Hallo {{ name }},</p><p>Ihr Dienst <strong>{{ service_name }}</strong> wurde gesperrt. Grund: {{ reason }}</p><p>Begleichen Sie die offene Rechnung, dann wird der Dienst automatisch wieder freigeschaltet.</p><p><a class="button" href="{{ service_url }}">Dienst öffnen</a></p>',
    ],
    'service_expiring' => [
        'subject' => 'Verlängerung Ihres Dienstes „{{ service_name }}“',
        'html' => '<p>Hallo {{ name }},</p><p>Ihr Dienst <strong>{{ service_name }}</strong> verlängert sich am {{ due_date }}. Bitte bezahlen Sie die Verlängerungsrechnung, um eine Unterbrechung zu vermeiden. Ist die automatische Zahlung aus dem Guthaben aktiv und reicht Ihr Guthaben aus, wird die Rechnung automatisch beglichen.</p><p><a class="button" href="{{ invoice_url }}">Verlängerungsrechnung bezahlen</a></p>',
    ],
    'invoice_reminder' => [
        'subject' => 'Zahlungserinnerung: Rechnung {{ invoice_number }}',
        'html' => '<p>Hallo {{ name }},</p><p>die Rechnung {{ invoice_number }} über {{ invoice_total }} ist am {{ due_date }} fällig und noch nicht bezahlt. Bitte begleichen Sie sie rechtzeitig – Dienste mit unbezahlter Verlängerungsrechnung werden nach dem Fälligkeitsdatum gesperrt.</p><p><a class="button" href="{{ invoice_url }}">Rechnung bezahlen</a></p><p>Falls Sie bereits bezahlt haben, betrachten Sie diese E-Mail bitte als gegenstandslos.</p>',
    ],
    'cancellation_received' => [
        'subject' => 'Eingangsbestätigung: {{ kind }} {{ reference }}',
        'html' => '<p>Hallo {{ name }},</p><p>wir haben Ihre Erklärung erhalten und bestätigen den Eingang:</p><p>Referenz: <strong>{{ reference }}</strong><br>Art: {{ kind }}<br>Vertrag: {{ contract }}<br>Eingegangen: {{ received_at }}<br>Gewünschtes Vertragsende: {{ effective }}<br>Grund: {{ reason }}</p><p>Das genaue Vertragsende bestätigen wir Ihnen gesondert. Falls Sie diese Erklärung nicht abgegeben haben, wenden Sie sich bitte umgehend an {{ support_email }}.</p>',
    ],
    'cancellation_confirmed' => [
        'subject' => 'Ihre Kündigung von „{{ service_name }}“ wird zum {{ effective_date }} wirksam',
        'html' => '<p>Hallo {{ name }},</p><p>Ihr Dienst <strong>{{ service_name }}</strong> endet am <strong>{{ effective_date }}</strong> (Referenz {{ reference }}). Für die Zeit nach diesem Datum werden keine Verlängerungsrechnungen mehr gestellt; Rechnungen für die Zeit davor bleiben zahlbar. Bitte sichern Sie Ihre Daten vorher – mit dem Vertragsende werden der Dienst und seine Daten gelöscht.</p><p>Wenn Sie den Dienst behalten möchten, nehmen Sie die Kündigung vor diesem Datum in Ihrem Kundenbereich zurück oder wenden Sie sich an unseren Support.</p><p><a class="button" href="{{ service_url }}">Dienst öffnen</a></p>',
    ],
    'cancellation_rejected' => [
        'subject' => 'Ihre Erklärung {{ reference }}',
        'html' => '<p>Hallo {{ name }},</p><p>wir konnten Ihre Erklärung {{ reference }} nicht bearbeiten:</p><p>{{ note }}</p><p>Bei Fragen wenden Sie sich bitte an {{ support_email }}.</p>',
    ],
    'invoice_correction' => [
        'subject' => 'Beleg {{ document_number }} zu Rechnung {{ invoice_number }}',
        'html' => '<p>Hallo {{ name }},</p><p>wir haben den Beleg <strong>{{ document_number }}</strong> über {{ amount }} zur Rechnung {{ invoice_number }} ausgestellt (Storno oder Erstattung). Sie finden ihn im Anhang und in Ihrem Kundenbereich.</p><p><a class="button" href="{{ document_url }}">Beleg ansehen</a></p>',
    ],
    'service_package_changed' => [
        'subject' => 'Ihr Dienst {{ service_name }} läuft jetzt mit {{ package }}',
        'html' => '<p>Hallo {{ name }},</p><p>das Paket Ihres Dienstes <strong>{{ service_name }}</strong> wurde auf <strong>{{ package }}</strong> umgestellt. Ab der nächsten Verlängerung beträgt der Preis {{ price }} (netto) pro Zeitraum.</p><p>{{ note }}</p><p><a class="button" href="{{ service_url }}">Dienst öffnen</a></p>',
    ],
    'status_maintenance' => [
        'subject' => 'Wartungsarbeiten: {{ title }}',
        'html' => '<p>Hallo {{ name }},</p><p>wir kündigen Wartungsarbeiten an, die Ihre Dienste betreffen können:</p><p><strong>{{ title }}</strong><br>{{ window }}<br>Status: {{ status }}</p><p>{{ message }}</p><p><a class="button" href="{{ status_url }}">Statusseite öffnen</a></p>',
    ],
    'status_incident' => [
        'subject' => 'Störung: {{ title }}',
        'html' => '<p>Hallo {{ name }},</p><p>wir beheben gerade eine Störung, die Ihre Dienste betreffen kann:</p><p><strong>{{ title }}</strong><br>Status: {{ status }}</p><p>{{ message }}</p><p>Die Statusseite halten wir aktuell.</p><p><a class="button" href="{{ status_url }}">Statusseite öffnen</a></p>',
    ],
    'referral_reward' => [
        'subject' => 'Danke für Ihre Empfehlung – {{ amount }} Guthaben',
        'html' => '<p>Hallo {{ name }},</p><p>ein von Ihnen geworbener Kunde ist jetzt zahlender Kunde bei {{ company_name }}. Als Dankeschön haben wir Ihrem Kundenkonto <strong>{{ amount }}</strong> Guthaben gutgeschrieben. Es wird für Ihre nächsten Rechnungen verwendet.</p><p><a class="button" href="{{ referrals_url }}">Ihre Empfehlungen ansehen</a></p>',
    ],
    'referral_welcome' => [
        'subject' => 'Ihr Willkommensguthaben über {{ amount }}',
        'html' => '<p>Hallo {{ name }},</p><p>Sie sind über eine Empfehlung zu {{ company_name }} gekommen. Zur Begrüßung haben wir Ihrem Kundenkonto <strong>{{ amount }}</strong> Guthaben gutgeschrieben. Es wird für Ihre nächsten Rechnungen verwendet.</p><p><a class="button" href="{{ invoices_url }}">Rechnungen ansehen</a></p>',
    ],
    'gift_card_purchased' => [
        'subject' => 'Ihr Gutschein über {{ value }}',
        'html' => '<p>Hallo {{ name }},</p><p>vielen Dank für Ihre Zahlung der Rechnung {{ invoice_number }}. Hier ist Ihr Gutschein für {{ company_name }}:</p><p><strong>{{ code }}</strong></p><p>Wert: {{ value }} · gültig bis: {{ valid_until }}</p><p>Der Code kann einmal im Kundenbereich unter „Gutscheine“ eingelöst werden; der Wert wird dem Guthaben des Kundenkontos gutgeschrieben. Bewahren Sie diese E-Mail sicher auf – der Code ist bei uns nicht gespeichert und kann nicht erneut angezeigt werden.</p><p><a class="button" href="{{ redeem_url }}">Gutschein einlösen</a></p>',
    ],
    'gift_card_review' => [
        'subject' => 'Ihr Gutscheinkauf {{ invoice_number }} wird geprüft',
        'html' => '<p>Hallo {{ name }},</p><p>vielen Dank für Ihre Zahlung der Rechnung <strong>{{ invoice_number }}</strong>. Bevor wir Ihnen den Gutscheincode senden, prüft unser Team den Kauf kurz. Das dauert meist nur wenige Stunden; falls wir etwas benötigen, melden wir uns bei Ihnen.</p>',
    ],
    'partner_payout_paid' => [
        'subject' => 'Ihre Partner-Auszahlung über {{ amount }}',
        'html' => '<p>Hallo {{ name }},</p><p>wir haben Ihre Partnerprovision von <strong>{{ amount }}</strong> auf Ihr Konto {{ iban }} überwiesen (Referenz {{ reference }}). Sie ist in der Regel innerhalb von ein bis zwei Bankarbeitstagen gutgeschrieben.</p><p>Bitte denken Sie daran, die Provision gegenüber {{ company_name }} abzurechnen bzw. die Aufstellung für Ihre Steuerunterlagen aufzubewahren.</p><p><a class="button" href="{{ partner_url }}">Aufstellung ansehen</a></p>',
    ],
    'ticket_reply' => [
        'subject' => 'Neue Antwort auf Ihr Ticket „{{ ticket_subject }}“',
        'html' => '<p>Hallo {{ name }},</p><p>unser Support-Team hat auf Ihr Ticket <strong>{{ ticket_subject }}</strong> geantwortet.</p><p><a class="button" href="{{ ticket_url }}">Ticket ansehen</a></p>',
    ],
    'ticket_closed' => [
        'subject' => 'Ihr Ticket „{{ ticket_subject }}“ wurde geschlossen',
        'html' => '<p>Hallo {{ name }},</p><p>wir haben Ihr Ticket <strong>{{ ticket_subject }}</strong> geschlossen. Falls Sie noch Hilfe benötigen, antworten Sie einfach im Ticket – es wird dann wieder geöffnet.</p><p>Wie zufrieden waren Sie mit unserem Support? Ihre Bewertung dauert keine Minute:</p><p><a class="button" href="{{ rating_url }}">Support bewerten</a></p>',
    ],
    'ticket_assigned' => [
        'subject' => 'Ticket #{{ ticket_id }} wurde Ihnen zugewiesen',
        'html' => '<p>Hallo {{ name }},</p><p>{{ assigned_by }} hat Ihnen das Ticket <strong>#{{ ticket_id }} – {{ ticket_subject }}</strong> (Priorität: {{ priority }}) zugewiesen.</p><p><a class="button" href="{{ ticket_url }}">Ticket öffnen</a></p>',
    ],
    'status_subscription_confirm' => [
        'subject' => 'Bitte bestätigen Sie Ihr Abonnement der Statusseite von {{ company_name }}',
        'html' => '<p>Hallo,</p><p>Sie (oder jemand mit Ihrer Adresse) möchten E-Mails zu Störungen und Wartungsarbeiten auf der Statusseite von {{ company_name }} erhalten. Bitte bestätigen Sie innerhalb von {{ expires_hours }} Stunden:</p><p><a class="button" href="{{ confirm_url }}">Abonnement bestätigen</a></p><p>Falls Sie das nicht angefordert haben, ignorieren Sie diese E-Mail einfach – Sie erhalten dann keine weiteren Nachrichten.</p>',
    ],
    'status_subscriber_update' => [
        'subject' => '{{ kind }}: {{ title }}',
        'html' => '<p>Hallo,</p><p>es gibt Neuigkeiten auf der Statusseite von {{ company_name }}:</p><p><strong>{{ title }}</strong><br>{{ window }}<br>Status: {{ status }}</p><p>{{ message }}</p><p><a class="button" href="{{ status_url }}">Statusseite öffnen</a></p><p>Sie erhalten diese E-Mail, weil Sie Status-Updates abonniert haben. <a href="{{ unsubscribe_url }}">Abmelden</a></p>',
    ],
    'test' => [
        'subject' => 'Test-E-Mail von {{ company_name }}',
        'html' => '<p>Dies ist eine Testnachricht. Ihre SMTP-Einstellungen funktionieren.</p>',
    ],
    'sepa_prenotification' => [
        'subject' => 'Ankündigung der Lastschrift für Rechnung {{ invoice_number }}',
        'html' => '<p>Hallo {{ name }},</p><p>wir ziehen <strong>{{ invoice_total }}</strong> für die Rechnung <strong>{{ invoice_number }}</strong> per SEPA-Lastschrift von Ihrem Konto mit der Endung {{ account_last4 }} am oder kurz nach dem <strong>{{ debit_date }}</strong> ein.</p><p>Mandatsreferenz: {{ mandate_reference }}. Der Einzug erfolgt über unseren Zahlungsdienstleister Stripe.</p><p>Bitte sorgen Sie für ausreichende Deckung. Ihre Zahlungsart können Sie jederzeit im Kundenbereich ändern.</p><p><a class="button" href="{{ invoice_url }}">Rechnung ansehen</a></p>',
    ],
    'autopay_failed' => [
        'subject' => 'Automatische Zahlung für Rechnung {{ invoice_number }} fehlgeschlagen',
        'html' => '<p>Hallo {{ name }},</p><p>wir konnten <strong>{{ invoice_total }}</strong> für die Rechnung <strong>{{ invoice_number }}</strong> nicht mit Ihrer gespeicherten Zahlungsart einziehen.</p><p>{{ retry_note }}</p><p><a class="button" href="{{ invoice_url }}">Rechnung bezahlen</a></p>',
    ],
    'autopay_action_required' => [
        'subject' => 'Bitte bestätigen Sie die Zahlung für Rechnung {{ invoice_number }}',
        'html' => '<p>Hallo {{ name }},</p><p>Ihre Bank verlangt für die Zahlung von <strong>{{ invoice_total }}</strong> für die Rechnung <strong>{{ invoice_number }}</strong> eine zusätzliche Bestätigung. Deshalb konnte sie nicht automatisch eingezogen werden.</p><p>{{ retry_note }}</p><p><a class="button" href="{{ invoice_url }}">Rechnung bezahlen</a></p>',
    ],
    'team_invitation' => [
        'subject' => '{{ owner_name }} lädt Sie zu seinem Kundenkonto ein',
        'html' => '<p>Hallo,</p><p><strong>{{ owner_name }}</strong> lädt Sie ein, auf Dienste seines Kundenkontos zuzugreifen.</p><p>Melden Sie sich mit dieser E-Mail-Adresse an (oder registrieren Sie sich damit) und nehmen Sie die Einladung an. Der Link ist {{ expires_days }} Tage gültig.</p><p><a class="button" href="{{ invitation_url }}">Einladung annehmen</a></p><p>Wenn Sie den Absender nicht kennen, können Sie diese E-Mail ignorieren.</p>',
    ],
    'order_review' => [
        'subject' => 'Ihre Bestellung {{ order_number }} wird geprüft',
        'html' => '<p>Hallo {{ name }},</p><p>vielen Dank für Ihre Bestellung <strong>{{ order_number }}</strong>. Bevor wir sie einrichten, prüft unser Team sie kurz. Das dauert meist nur wenige Stunden; falls wir etwas benötigen, melden wir uns bei Ihnen.</p>',
    ],
    'review_invitation' => [
        'subject' => 'Wie zufrieden sind Sie mit {{ company_name }}?',
        'html' => '<p>Hallo {{ name }},</p><p>Sie nutzen unsere Dienste nun schon eine Weile. Wir würden uns freuen, wenn Sie Ihre Erfahrungen teilen – es dauert nur eine Minute:</p><p><a class="button" href="{{ review_url }}">Bewertung auf Trustpilot schreiben</a></p><p>Ihre ehrliche Meinung hilft anderen Kunden und hilft uns, besser zu werden. Vielen Dank!</p><p><small>Sie erhalten diese einmalige E-Mail, weil Sie Bewertungseinladungen zugestimmt haben. Sie können Ihre Einwilligung jederzeit widerrufen: <a href="{{ optout_url }}">keine Bewertungseinladungen mehr</a>.</small></p>',
    ],
    'newsletter_confirm' => [
        'subject' => 'Bitte bestätigen Sie Ihre Newsletter-Anmeldung',
        'html' => '<p>Hallo,</p><p>bitte bestätigen Sie, dass Sie den Newsletter von {{ company_name }} an diese E-Mail-Adresse erhalten möchten:</p><p><a class="button" href="{{ confirm_url }}">Anmeldung bestätigen</a></p><p>Der Link ist {{ expires_hours }} Stunden gültig. Falls Sie den Newsletter nicht angefordert haben, ignorieren Sie diese E-Mail einfach – Sie erhalten dann keinen Newsletter.</p>',
    ],
    'newsletter' => [
        'subject' => '{{ subject }}',
        'html' => '{{ content }}<hr><p><small>Sie erhalten diesen Newsletter, weil Sie ihn bei {{ company_name }} abonniert haben. <a href="{{ unsubscribe_url }}">Abmelden</a></small></p>',
    ],
    'addon_ready' => [
        'subject' => 'Ihre Zusatzoption {{ addon_name }} für {{ service_name }} ist bereit',
        'html' => '<p>Hallo {{ name }},</p><p>die Zusatzoption <strong>{{ addon_name }}</strong> Ihres Dienstes <strong>{{ service_name }}</strong> wurde eingerichtet.</p><p>{{ details }}</p><p><a class="button" href="{{ service_url }}">Dienst öffnen</a></p>',
    ],
    'addon_cancelled' => [
        'subject' => 'Ihre Kündigung der Zusatzoption {{ addon_name }} wird zum {{ effective_date }} wirksam',
        'html' => '<p>Hallo {{ name }},</p><p>wir haben Ihre Kündigung der Zusatzoption <strong>{{ addon_name }}</strong> Ihres Dienstes <strong>{{ service_name }}</strong> am {{ received_at }} erhalten. Die Zusatzoption endet am <strong>{{ effective_date }}</strong> und wird danach nicht mehr berechnet.</p><p>Bis dahin können Sie die Kündigung auf der Seite des Dienstes zurücknehmen.</p><p><a class="button" href="{{ service_url }}">Dienst öffnen</a></p>',
    ],
];
