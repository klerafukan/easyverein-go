<?php
/** Nur Staging, über tests/run-oidc-staging.sh. Prüft das ausgelieferte Plugin; alles wird zurückgerollt. */
if (!defined('WP_CLI') || wp_get_environment_type() !== 'staging') { fwrite(STDERR, "Nur für Staging.\n"); exit(2); }
global $wpdb;
if (!defined('REST_REQUEST')) define('REST_REQUEST', true);
add_filter('pre_wp_mail', '__return_true');
ini_set('error_log', '/dev/null');

$ok = 0;
$fail = 0;
$check = function ($cond, $label) use (&$ok, &$fail) {
    $cond ? $ok++ : $fail++;
    echo ($cond ? 'OK: ' : 'FAIL: ') . $label . "\n";
};
$mail = 'oidc-test-' . wp_generate_password(8, false) . '@example.invalid';
$ids = ['990000001', '990000002', '990000003'];
$userinfo = null; // Antwort von easyVerein: Status und Daten
$tokens = [];
add_filter('pre_http_request', function ($pre, $args, $url) use (&$userinfo) {
    if (strpos($url, 'easyverein.com') === false) return new WP_Error('blocked', 'Im Test gesperrt');
    return ['headers' => [], 'body' => wp_json_encode($userinfo[1]), 'response' => ['code' => $userinfo[0], 'message' => ''], 'cookies' => [], 'filename' => null];
}, 10, 3);
$me = function ($token) use (&$tokens) {
    $tokens[] = $token;
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    $GLOBALS['current_user'] = null; // Anmeldung wie bei einem neuen Aufruf ermitteln
    $res = rest_do_request(new WP_REST_Request('GET', '/easyverein-go/v1/me'));
    return [$res->get_status(), $res->get_data()];
};
$run = wp_generate_password(12, false);

$wpdb->query('START TRANSACTION');
try {
    foreach (['Eltern', 'Kind', 'Ohnemail'] as $i => $first) {
        $wpdb->insert($wpdb->prefix . 'evg_members', ['member_id' => $ids[$i], 'first_name' => $first, 'family_name' => 'Test', 'email_private' => $i < 2 ? $mail : '']);
    }
    $check($wpdb->last_error === '', 'Testmitglieder angelegt');
    $parent = wp_insert_user(['user_login' => $mail, 'user_email' => $mail, 'user_pass' => wp_generate_password(32), 'role' => 'subscriber']);
    update_user_meta($parent, 'evg_member_id', $ids[0]);

    $userinfo = [200, ['sub' => $ids[1], 'email' => $mail, 'name' => 'Kind Test']];
    [$status, $data] = $me($run . 'a');
    $child = (int) ($data['wp_user_id'] ?? 0);
    $check($status === 200 && $child && $child !== $parent, 'Kind mit gemeinsamer E-Mail wird angemeldet, mit eigenem Konto');
    $check(($data['display_name'] ?? '') === 'Kind Test' && ($data['email'] ?? null) === '' && ($data['ev_sub'] ?? '') === $ids[1], 'Eigenes Konto trägt Name und Mitglieds-ID, keine E-Mail');
    $check(($data['roles'] ?? null) === ['member'] && ($data['allowed_group_ids'] ?? null) === [] && !user_can($child, 'edit_posts') && empty($data['allow_all_groups']) && empty($data['can_manage_roles']), 'Eigenes Konto hat nur die Grundrolle Mitglied');
    $check((string) get_user_meta($child, 'evg_member_id', true) === $ids[1], 'Eigenes Konto gehört dem Kind');
    $check((string) get_user_meta($parent, 'evg_member_id', true) === $ids[0] && get_user_meta($parent, 'evg_oidc_sub', true) === '', 'Konto des Elternteils ist unverändert');
    [, $data] = $me($run . 'b');
    $check((int) ($data['wp_user_id'] ?? 0) === $child, 'Zweite Anmeldung nimmt dasselbe Konto');

    $userinfo = [200, ['sub' => $ids[0], 'email' => $mail, 'name' => 'Eltern Test']];
    [$status, $data] = $me($run . 'c');
    $check($status === 200 && (int) $data['wp_user_id'] === $parent, 'Elternteil bekommt weiter sein eigenes Konto');

    $userinfo = [200, ['sub' => $ids[2], 'email' => 'ohne.mail', 'name' => 'Ohnemail Test']];
    [$status, $data] = $me($run . 'd');
    $check($status === 200 && $data['email'] === '', 'Mitglied ohne E-Mail wird angemeldet');

    $userinfo = [200, ['sub' => '990000009', 'email' => 'niemand-' . $mail, 'name' => 'Niemand']];
    foreach (['erster Aufruf', 'aus dem Zwischenspeicher'] as $label) {
        [$status, $data] = $me($run . 'e');
        $check($status === 401 && ($data['code'] ?? '') === 'rest_forbidden' && ($data['message'] ?? '') === evg_oidc_reject_message('no_member'), "Unbekannte Person: verständliche Meldung ($label)");
    }
    $userinfo = [503, []];
    [$status, $data] = $me($run . 'f');
    $check($status === 401 && $data['message'] === evg_oidc_reject_message('unavailable'), 'easyVerein nicht erreichbar: eigene Meldung');
    $userinfo = [401, []];
    [$status, $data] = $me($run . 'g');
    $check($status === 401 && !in_array($data['message'], array_map('evg_oidc_reject_message', ['no_member', 'unavailable', 'busy', 'failed']), true), 'Abgelaufenes Token: allgemeine Meldung bleibt');
} finally {
    foreach ($tokens as $t) { delete_transient('evg_ui_' . md5($t)); delete_transient('evg_tok_seen_' . md5($t)); }
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}
$left = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}evg_members WHERE member_id IN (%s,%s,%s)", $ids))
      + (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE 'mitglied-99000000%' OR user_login LIKE 'oidc-test-%'");
$check($left === 0, 'Keine Testdaten übrig');
echo "\n$ok bestanden, $fail fehlgeschlagen\n";
exit($fail ? 1 : 0);
