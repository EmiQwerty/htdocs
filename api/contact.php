<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config.php';

require_method(array('POST'));
app_start_session();

if (!request_origin_is_same_site()) {
    api_error('Richiesta non autorizzata.', 403);
}

enforce_rate_limit('contact_submit', 5, 600);
$payload = request_json(12288);

if (!csrf_is_valid(request_csrf_token($payload))) {
    api_error('Sessione scaduta. Ricarica la pagina e riprova.', 403);
}

$honeypot = normalize_text($payload['website'] ?? '', 200, false);
$startedAt = filter_var($payload['_form_started'] ?? null, FILTER_VALIDATE_INT);
$elapsed = $startedAt ? time() - (int) $startedAt : 0;

if ($honeypot !== '' || $elapsed < 3 || $elapsed > 7200) {
    app_log('notice', 'contact_spam_rejected');
    api_json(array(
        'message' => 'Richiesta ricevuta.',
        'csrf' => csrf_rotate(),
    ));
}

$name = validate_name($payload['nome'] ?? '');
$email = validate_email_address($payload['email'] ?? '');
$reason = normalize_text($payload['motivo'] ?? '', 80, false);
$message = normalize_text($payload['messaggio'] ?? '', 3000, true);
$privacyAccepted = validate_checkbox($payload['privacy'] ?? null);
$allowedReasons = array(
    'Partecipare a una uscita',
    'Proporre un evento',
    'Diventare sponsor',
    'Richiesta generale',
);

$errors = array();
if ($name === null) {
    $errors['nome'] = 'Inserisci un nome valido.';
}
if ($email === null) {
    $errors['email'] = 'Inserisci un indirizzo email valido.';
}
if (!in_array($reason, $allowedReasons, true)) {
    $errors['motivo'] = 'Seleziona un motivo valido.';
}
if (strlen($message) < 10 || strlen($message) > 3000) {
    $errors['messaggio'] = 'Il messaggio deve contenere tra 10 e 3000 caratteri.';
}
if (!$privacyAccepted) {
    $errors['privacy'] = 'Devi confermare di aver letto l’informativa privacy.';
}

if ($errors) {
    api_json(array(
        'error' => 'Controlla i dati inseriti.',
        'fields' => $errors,
    ), 422);
}

if (!send_contact_email($name, $email, $reason, $message)) {
    app_log('error', 'contact_delivery_failed', array('reason' => $reason));
    api_error('Invio temporaneamente non disponibile. Riprova più tardi.', 503);
}

api_json(array(
    'message' => 'Richiesta inviata correttamente.',
    'csrf' => csrf_rotate(),
));
