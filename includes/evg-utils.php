<?php
if (!defined('ABSPATH')) { exit; }
function evg__endpoint_key_from_url($url){
    $p = parse_url($url);
    $path = isset($p['path']) ? $p['path'] : '';
    if (preg_match('~\/api\/v2\.0\/(.+)$~i',$path,$m)){
        $tail = preg_replace('~[\/]+~','-', trim($m[1],'/'));
        $tail = preg_replace('~[^a-z0-9\-]~i','_', $tail);
        return strtolower($tail);
    }
    return 'root';
}
function evg_sanitize_table_prefix($prefix){
    $prefix=strtolower(preg_replace('/[^a-z0-9_]/','',(string)$prefix));
    return $prefix!==''?$prefix:'evg';
}
/**
 * Liefert das Debug-Verzeichnis und stellt sicher, dass es vor Webzugriff
 * geschützt ist – unabhängig davon, wer es zuerst angelegt hat.
 */
function evg_debug_dir(){
    $dir = trailingslashit(WP_CONTENT_DIR).'easyverein-debug';
    if (!is_dir($dir)) {
        wp_mkdir_p($dir);
    }
    if (!file_exists($dir.'/.htaccess')) {
        @file_put_contents($dir.'/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    }
    if (!file_exists($dir.'/index.html')) {
        @file_put_contents($dir.'/index.html', '');
    }
    return $dir;
}
function evg_debug_log_api($context){
    $status_raw = $context['status'] ?? 'ERR';
    $status_int = is_numeric($status_raw) ? (int) $status_raw : null;
    $debug_enabled = (int) get_option('evg_debug',0) === 1;
    if (!$debug_enabled){
        if ($status_int !== null && $status_int < 400){
            return;
        }
        if ($status_int === null && !empty($context['note']) && strpos($context['note'],'wp_error') === false){
            return;
        }
    }
    $dir = evg_debug_dir();
    $headers = (array)($context['headers']??[]);
    foreach($headers as $k=>$v){
        if (stripos($k,'authorization')!==false) $headers[$k] = 'Bearer XXXXX';
        if (stripos($k,'x-api-key')!==false)     $headers[$k] = 'XXXXX';
    }
    $status = $status_raw;
    $ep = evg__endpoint_key_from_url($context['url'] ?? '');
    $payload = [
        'ts'=>current_time('mysql'),
        'method'=>$context['method']??'GET',
        'url'=>$context['url']??'',
        'headers'=>$headers,
        'status'=>$status,
        'retry_after'=>$context['retry_after']??null,
        'body'=>$context['body']??null,
        'note'=>$context['note']??null,
    ];
    $file = sprintf('%s/%s-%s-%s-%s.json',$dir,gmdate('Ymd-His'),$status,$ep,substr(md5(($context['url']??'').wp_rand()),0,8));
    @file_put_contents($file, wp_json_encode($payload, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
}
/**
 * Stellt sicher, dass der Token-Refresh innerhalb eines PHP-Requests
 * nur einmal ausgeführt wird (statische Flag), und sendet bei Erfolg
 * oder Fehler eine kurze Info-Mail.
 */
function evg_maybe_refresh_token_once(){
    static $already_tried = false;
    if ($already_tried) {
        return;
    }
    $already_tried = true;

    $new_token = evg_refresh_api_token();

    $report_email = trim((string) get_option('evg_sync_report_email',''));
    if ($report_email === '' || !is_email($report_email)){
        $report_email = get_option('admin_email');
    }
    if (!$report_email || !is_email($report_email)){
        return;
    }

    $site_name = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES) ?: 'WordPress';
    $formatted_time = date_i18n('d.m.Y H:i', current_time('timestamp'));

    if ($new_token) {
        $expires_in_days = 30;
        $next_refresh    = date_i18n('d.m.Y', current_time('timestamp') + 15 * DAY_IN_SECONDS);
        wp_mail(
            $report_email,
            sprintf('[%s] Easyverein API-Token automatisch erneuert', $site_name),
            implode("\n", [
                'Der Easyverein API-Token wurde automatisch erneuert.',
                '',
                'Zeitpunkt: ' . $formatted_time,
                'Nächste empfohlene Erneuerung: ' . $next_refresh . ' (in 15 Tagen)',
                'Token-Gültigkeit laut API: ' . $expires_in_days . ' Tage ab heute',
                '',
                'Es ist keine weitere Aktion erforderlich.',
            ])
        );
    } else {
        wp_mail(
            $report_email,
            sprintf('[%s] Easyverein API-Token-Erneuerung fehlgeschlagen', $site_name),
            implode("\n", [
                'Die automatische Erneuerung des Easyverein API-Tokens ist fehlgeschlagen.',
                '',
                'Zeitpunkt: ' . $formatted_time,
                '',
                'Bitte erneuere den API-Token manuell in den EasyVerein-Einstellungen',
                'und trage den neuen Token unter Einstellungen → Easyverein Go → API-Schlüssel ein.',
                '',
                'Protokolldateien: wp-content/easyverein-debug/',
            ])
        );
    }
}

/**
 * Versucht, den API-Token über den refresh-token-Endpoint zu erneuern.
 * Gibt den neuen Token-String zurück oder false bei Fehler.
 */
function evg_refresh_api_token(){
    $base = rtrim((string)get_option('evg_api_base',''),'/');
    if ($base === '') {
        return false;
    }
    $refresh_url = $base . '/api/v3.0/refresh-token';
    $key         = (string) get_option('evg_api_key','');
    $hdr         = (string) get_option('evg_auth_header','Authorization Bearer');
    $req_headers = ['Accept' => 'application/json'];
    if ($hdr === 'Authorization Bearer') {
        $req_headers['Authorization'] = 'Bearer ' . $key;
    } else {
        $req_headers['X-API-Key'] = $key;
    }

    $resp = wp_remote_get($refresh_url, [
        'headers'     => $req_headers,
        'timeout'     => 20,
        'redirection' => 3,
    ]);

    if (is_wp_error($resp)) {
        evg_debug_log_api([
            'method'  => 'GET',
            'url'     => $refresh_url,
            'headers' => $req_headers,
            'status'  => 'ERR',
            'body'    => $resp->get_error_message(),
            'note'    => 'token-refresh wp_error',
        ]);
        return false;
    }

    $code = wp_remote_retrieve_response_code($resp);
    $body = wp_remote_retrieve_body($resp);

    evg_debug_log_api([
        'method'  => 'GET',
        'url'     => $refresh_url,
        'headers' => $req_headers,
        'status'  => $code,
        'body'    => ($code >= 200 && $code < 300) ? '[redacted: enthält Token]' : $body,
        'note'    => 'token-refresh',
    ]);

    if ($code < 200 || $code >= 300) {
        return false;
    }

    $data = json_decode($body, true);
    $new_token = null;
    foreach (['Bearer', 'token', 'key', 'api_key', 'apiKey', 'access_token', 'accessToken'] as $field) {
        if (!empty($data[$field]) && is_string($data[$field])) {
            $new_token = $data[$field];
            break;
        }
    }
    // Fallback: wenn die Antwort ein einfacher String-Token ist
    if ($new_token === null && is_string($data) && strlen($data) > 10) {
        $new_token = $data;
    }

    if ($new_token === null || $new_token === '') {
        return false;
    }

    update_option('evg_api_key', sanitize_text_field($new_token));
    update_option('evg_api_key_refreshed_at', time());

    return $new_token;
}

/**
 * Prüft anhand der gespeicherten Option, ob der Token bald abläuft (> 25 Tage alt).
 * Gibt die Anzahl Tage seit letztem Refresh zurück, oder null wenn unbekannt.
 */
function evg_api_token_age_days(){
    $refreshed_at = (int) get_option('evg_api_key_refreshed_at', 0);
    if ($refreshed_at === 0) {
        return null;
    }
    return (int) floor((time() - $refreshed_at) / DAY_IN_SECONDS);
}

/**
 * Täglicher Cron: erneuert den API-Token proaktiv, sobald er ≥ 15 Tage alt
 * (oder sein Alter unbekannt) ist. easyVerein-Tokens laufen nach 30 Tagen ab
 * und lassen sich danach nicht mehr per refresh-token erneuern.
 */
function evg_cron_token_refresh(){
    if ((string) get_option('evg_api_key','') === '') {
        return;
    }
    $age = evg_api_token_age_days();
    if ($age !== null && $age < 15) {
        return;
    }
    evg_maybe_refresh_token_once();
}

/** Neuer Key gespeichert → Token-Alter ab jetzt zählen. */
function evg_mark_api_key_refreshed(){
    update_option('evg_api_key_refreshed_at', time());
}

/**
 * Zentrale Drosselung aller Aufrufe der easyVerein-API in diesem PHP-Prozess.
 * Die API erlaubt 100 Anfragen pro Minute; Standard sind 90, damit Events-Sync
 * oder parallele Prozesse etwas Luft haben. Retries zählen mit.
 */
function evg_api_throttle(){
    static $last = 0.0;
    $per_min = (int) apply_filters('evg_api_requests_per_minute', (int) get_option('evg_api_requests_per_minute', 90));
    $per_min = min(100, max(10, $per_min));
    $gap  = 60.0 / $per_min;
    $wait = $last + $gap - microtime(true);
    if ($wait > 0){
        usleep((int) ceil($wait * 1000000));
    }
    $last = microtime(true);
}

/** Wartezeit (Sekunden) aus einer 429-Antwort: Retry-After-Header oder "… in N Sekunden" im Text. */
function evg_retry_after_seconds($resp){
    $h = trim((string) wp_remote_retrieve_header($resp,'retry-after'));
    if ($h !== '' && ctype_digit($h)){
        return (int) $h;
    }
    if (preg_match('/(\d+)\s*(?:Sekunde|second)/iu', (string) wp_remote_retrieve_body($resp), $m)){
        return (int) $m[1];
    }
    return 0;
}

function evg_http_get($url,$headers=[],$args=[]){
    $max_attempts = max(1, (int) apply_filters('evg_http_max_attempts', 4, $url));
    $base_backoff = max(1, (int) apply_filters('evg_http_retry_base_delay', 5, $url));
    $args = array_merge([
        'headers'     => $headers,
        'timeout'     => apply_filters('evg_http_timeout', 30, $url),
        'redirection' => 3,
    ], $args);
    $attempt = 0;
    $resp = null;
    while ($attempt < $max_attempts){
        $attempt++;
        $retry = 0;
        evg_api_throttle();
        $resp = wp_remote_get($url, $args);
        $ctx = ['method'=>'GET','url'=>$url,'headers'=>$headers,'note'=>'attempt '.$attempt.'/'.$max_attempts];
        if (is_wp_error($resp)){
            $ctx['status']='ERR';
            $ctx['body']=$resp->get_error_message();
            $ctx['note'].=' wp_error';
            evg_debug_log_api($ctx);
            if ($attempt >= $max_attempts){
                return $resp;
            }
        } else {
            $code = wp_remote_retrieve_response_code($resp);
            $body = wp_remote_retrieve_body($resp);
            $retry= $code === 429 ? evg_retry_after_seconds($resp) : 0;
            $ctx['status']=$code;
            $ctx['body']=$body;
            if($retry){
                $ctx['retry_after']=$retry;
            }
            evg_debug_log_api($ctx);
            // Automatische Token-Erneuerung wenn die API es signalisiert
            // v3.0 sendet token_refresh_needed, ältere Versionen tokenRefreshNeeded
            $token_refresh_needed = wp_remote_retrieve_header($resp,'token_refresh_needed')
                ?: wp_remote_retrieve_header($resp,'tokenRefreshNeeded');
            if (in_array(strtolower((string)$token_refresh_needed), ['true','1'], true)) {
                evg_maybe_refresh_token_once();
                // Request-Header für eventuell folgende Retries aktualisieren
                $new_key = (string) get_option('evg_api_key','');
                $hdr_style = (string) get_option('evg_auth_header','Authorization Bearer');
                if ($hdr_style === 'Authorization Bearer') {
                    $args['headers']['Authorization'] = 'Bearer ' . $new_key;
                } else {
                    $args['headers']['X-API-Key'] = $new_key;
                }
            }
            if ($code === 429 || $code >= 500){
                if ($attempt >= $max_attempts){
                    return $resp;
                }
            } else {
                return $resp;
            }
        }
        if ($attempt < $max_attempts){
            // Vorgabe der API (+1 s Puffer), sonst steigender Backoff 5/10/15 s
            $sleep = $retry > 0 ? $retry + 1 : ($base_backoff * $attempt);
            if ($sleep > 60){
                $sleep = 60;
            }
            if ($sleep > 0){
                if (function_exists('wp_sleep')){
                    wp_sleep($sleep);
                } else {
                    sleep($sleep);
                }
            }
        }
    }
    return $resp;
}

/**
 * Verwendet eine vorhandene OIDC-Verknüpfung oder legt sie an. App und Website
 * verwenden denselben Anmeldeweg.
 *
 * Der sub-Claim von easyVerein ist die Mitglieds-ID der angemeldeten Person. Darüber
 * wird zuerst zugeordnet, weil Familien oft eine E-Mail teilen und der easyVerein-Login
 * nicht mehr zwingend eine E-Mail ist. Nur wenn der sub kein bekanntes Mitglied ist,
 * greift die alte Zuordnung über eine eindeutige E-Mail.
 *
 * Gehört das WP-Konto mit der gemeinsamen E-Mail nachweislich einem anderen Mitglied oder
 * liefert der Login keine E-Mail, bekommt das Mitglied ein eigenes Konto ohne E-Mail
 * (WordPress erlaubt jede E-Mail nur einmal). Bei null steht der Grund in
 * evg_oidc_reject_reason() und im Fehlerprotokoll.
 */
function evg_find_or_provision_oidc_user($sub, array $userinfo){
    global $wpdb;
    evg_oidc_reject_reason('');
    $sub = sanitize_text_field((string) $sub);
    if ($sub === '') return evg_oidc_reject('no_member', $sub);

    // Zwei gleichzeitige Erstanmeldungen dürfen keine Verknüpfung überschreiben.
    $lock = 'evg_oidc_' . substr(hash('sha256', DB_NAME . ':' . $wpdb->users), 0, 48);
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') return evg_oidc_reject('busy', $sub);
    try {
        $users = get_users([
            'meta_key' => 'evg_oidc_sub',
            'meta_value' => $sub,
            'number' => 2,
            'fields' => 'ids',
        ]);
        if ($users) return count($users) === 1 ? (int) $users[0] : evg_oidc_reject('ambiguous', $sub);

        $email = strtolower(sanitize_email($userinfo['email'] ?? ''));
        if (array_key_exists('email_verified', $userinfo) &&
            !filter_var($userinfo['email_verified'], FILTER_VALIDATE_BOOLEAN)) $email = '';

        $member_id = '';
        $member    = null;
        if (ctype_digit($sub)) {
            $member = $wpdb->get_row($wpdb->prepare(
                "SELECT member_id, first_name, family_name, email_private FROM {$wpdb->prefix}evg_members WHERE member_id = %s LIMIT 1",
                $sub
            ));
            if ($wpdb->last_error) return evg_oidc_reject('busy', $sub);
            if ($member && (string) $member->member_id === $sub) $member_id = $sub;
        }
        $by_sub = $member_id !== '';

        if ($by_sub) {
            // Ein Konto, das schon zu genau diesem Mitglied gehört, wird übernommen.
            $owners = get_users([
                'meta_key' => 'evg_member_id',
                'meta_value' => $member_id,
                'number' => 2,
                'fields' => 'ids',
            ]);
            if (count($owners) > 1) return evg_oidc_reject('ambiguous', $sub);
            if ($owners) return evg_oidc_link_account((int) $owners[0], $sub, $member_id);
        } else {
            if ($email === '') return evg_oidc_reject('no_member', $sub);
            $members = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT member_id FROM {$wpdb->prefix}evg_members
                 WHERE LOWER(TRIM(email_private)) = %s LIMIT 2",
                $email
            ));
            if ($wpdb->last_error) return evg_oidc_reject('busy', $sub);
            if (count($members) !== 1 || (string) $members[0] === '') return evg_oidc_reject('no_member', $sub);
            $member_id = (string) $members[0];
        }

        // Ohne E-Mail aus dem Login zeigt die E-Mail aus der Mitgliederliste, ob es schon ein
        // Konto geben könnte. Verknüpft wird darüber nicht, denn sie ist nicht bestätigt.
        $lookup   = $email !== '' ? $email : strtolower(sanitize_email($member->email_private ?? ''));
        $accounts = $lookup === '' ? [] : $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->users} WHERE LOWER(TRIM(user_email)) = %s",
            $lookup
        ));
        if ($wpdb->last_error) return evg_oidc_reject('busy', $sub);
        if ($accounts) {
            // Nur wenn der sub das Mitglied beweist, darf neben fremden Konten ein eigenes entstehen.
            $unclear = $by_sub
                ? array_filter($accounts, fn($id) => !evg_oidc_account_is_foreign((int) $id, $member_id))
                : $accounts;
            if (count($unclear) > 1) return evg_oidc_reject('ambiguous', $sub);
            if ($unclear) {
                if ($email === '') return evg_oidc_reject('protected', $sub);
                return evg_oidc_link_account((int) reset($unclear), $sub, $member_id);
            }
            $email = '';
        }

        $name = sanitize_text_field($userinfo['name'] ?? '');
        if ($by_sub) {
            $first = sanitize_text_field($member->first_name ?? '');
            $last  = sanitize_text_field($member->family_name ?? '');
            $name  = trim($first . ' ' . $last) ?: $name;
        } else {
            $parts = explode(' ', $name, 2);
            $first = $parts[0] ?? '';
            $last  = $parts[1] ?? '';
        }
        $login   = $email !== '' ? $email : 'mitglied-' . $member_id;
        $user_id = wp_insert_user([
            'user_login'   => $login,
            'user_email'   => $email,
            'user_pass'    => wp_generate_password(32, true, true),
            'first_name'   => $first,
            'last_name'    => $last,
            'display_name' => $name ?: $login,
            'role'         => 'subscriber',
        ]);
        if (is_wp_error($user_id)) {
            error_log('[EVG OIDC] Auto-Provision fehlgeschlagen für sub=' . $sub . ': ' . $user_id->get_error_message());
            return evg_oidc_reject('failed', $sub);
        }

        if (!update_user_meta($user_id, 'evg_member_id', $member_id) ||
            !update_user_meta($user_id, 'evg_oidc_sub', $sub)) return evg_oidc_reject('failed', $sub);
        // Neue Konten haben keine Rolle und sehen damit keine Mitglieder (Rollen.md).
        return (int) $user_id;
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

/**
 * Verknüpft ein bestehendes WP-Konto mit dem OIDC-sub. Privilegierte Konten, schon
 * verknüpfte Konten und Konten eines anderen Mitglieds bleiben unangetastet.
 */
function evg_oidc_link_account($user_id, $sub, $member_id){
    $existing = get_userdata($user_id);
    $existing_member_id = (string) get_user_meta($user_id, 'evg_member_id', true);
    if (!$existing || user_can($existing, 'edit_posts') || user_can($existing, 'manage_options') ||
        (string) get_user_meta($user_id, 'evg_oidc_sub', true) !== '' ||
        ($existing_member_id !== '' && $existing_member_id !== $member_id)) {
        return evg_oidc_reject('protected', $sub, 'WP-Konto ' . (int) $user_id);
    }

    if ($existing_member_id === '' && !update_user_meta($user_id, 'evg_member_id', $member_id)) return evg_oidc_reject('failed', $sub);
    return update_user_meta($user_id, 'evg_oidc_sub', $sub) ? (int) $user_id : evg_oidc_reject('failed', $sub);
}

/**
 * Gehört ein WP-Konto nachweislich einem anderen Mitglied? Konten ohne Mitglieds-ID zählen
 * nicht dazu, sie könnten der anmeldenden Person selbst gehören (z. B. ein Redaktionskonto).
 */
function evg_oidc_account_is_foreign($user_id, $member_id){
    $owner = (string) get_user_meta($user_id, 'evg_member_id', true);
    return $owner !== '' && $owner !== (string) $member_id;
}

/** Grund der letzten Ablehnung im laufenden Aufruf ('' = keine). Mit Argument: setzen. */
function evg_oidc_reject_reason($set = null){
    static $reason = '';
    if ($set !== null) $reason = (string) $set;
    return $reason;
}

/** Merkt und protokolliert, warum eine Anmeldung keinem WP-Konto zugeordnet wurde. Gibt immer null zurück. */
function evg_oidc_reject($reason, $sub, $detail = ''){
    evg_oidc_reject_reason($reason);
    error_log('[EVG OIDC] Anmeldung nicht zugeordnet: Grund=' . $reason . ' sub=' . $sub . ($detail !== '' ? ' (' . $detail . ')' : ''));
    return null;
}

/** Verständlicher Text zu einem Ablehnungsgrund; '' bei unbekanntem Grund. */
function evg_oidc_reject_message($reason){
    $messages = [
        'no_member'   => 'Deine Anmeldung bei easyVerein hat geklappt, wir finden dich aber nicht in der Mitgliederliste. Neue Mitglieder erscheinen erst nach dem nächsten Abgleich. Klappt es morgen noch nicht, melde dich bitte beim IT-Admin.',
        'ambiguous'   => 'Deine Anmeldung bei easyVerein hat geklappt, zu dir gibt es aber mehrere Konten. Bitte melde dich beim IT-Admin.',
        'protected'   => 'Deine Anmeldung bei easyVerein hat geklappt, dein Konto muss aber von Hand verknüpft werden. Bitte melde dich beim IT-Admin.',
        'failed'      => 'Deine Anmeldung bei easyVerein hat geklappt, dein Konto konnte aber nicht eingerichtet werden. Bitte melde dich beim IT-Admin.',
        'busy'        => 'Die Anmeldung hat gerade nicht geklappt. Bitte versuche es in ein paar Minuten noch einmal.',
        'unavailable' => 'easyVerein antwortet gerade nicht. Bitte versuche es in ein paar Minuten noch einmal.',
    ];
    return $messages[$reason] ?? '';
}
