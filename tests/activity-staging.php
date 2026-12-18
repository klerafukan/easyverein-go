<?php
/** Isolierte Tests App-Aktivität: eigene Tabelle unter Testpräfix, Testkonto wird entfernt. */
if (!defined('WP_CLI') || !WP_CLI) exit;
if (wp_get_environment_type() !== 'staging') WP_CLI::error('Nur auf WordPress-Staging ausführen.');
global $wpdb;
$checks = 0; $fails = 0;
$check = function ($ok, $msg) use (&$checks, &$fails) { $checks++; if (!$ok) $fails++; WP_CLI::line(($ok ? 'ok' : 'not ok') . ' - ' . $msg); };
$original_prefix = $wpdb->prefix;
$prefix = $original_prefix . 'actest_' . substr(md5(wp_generate_uuid4()), 0, 8) . '_';
$uid = 0;
try {
    $wpdb->prefix = $prefix;
    EVG_Activity::ensure_table(true);
    $uid = wp_insert_user(['user_login' => 'actest_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(24), 'role' => 'subscriber', 'display_name' => '[testsuite] Aktivität']);
    if (is_wp_error($uid)) throw new Exception($uid->get_error_message());

    $check(EVG_Activity::label('GET', '/me') === 'App geöffnet', 'GET /me = App geöffnet');
    $check(EVG_Activity::label('POST', '/trainings') === 'Training erfasst', 'POST /trainings = Training erfasst');
    $check(EVG_Activity::label('POST', '/settlements/12/approve') === 'Abrechnung genehmigt', 'Pfade mit IDs werden erkannt');
    $check(EVG_Activity::label('GET', '/app-version') === null && EVG_Activity::label('GET', '/oidc/login') === null, 'Öffentliche und Anmelde-Aufrufe werden nicht protokolliert');
    $check(EVG_Activity::label('PATCH', '/neu') === 'PATCH /neu', 'Unbekannte Aufrufe erscheinen roh');

    $act = new EVG_Activity();
    $req = function ($method, $path, $version = '1.13.0') {
        $r = new WP_REST_Request($method, '/easyverein-go/v1' . $path);
        $r->set_header('X-App-Version', $version);
        return $r;
    };
    wp_set_current_user($uid);
    $act->record(new WP_REST_Response([], 200), rest_get_server(), $req('GET', '/me'));
    $act->record(new WP_REST_Response([], 200), rest_get_server(), $req('GET', '/me'));
    $act->record(new WP_REST_Response([], 403), rest_get_server(), $req('GET', '/roles/manage'));
    $act->record(new WP_REST_Response([], 200), rest_get_server(), $req('GET', '/app-version'));
    $rows = $wpdb->get_results("SELECT * FROM " . EVG_Activity::t() . " ORDER BY id", ARRAY_A);
    $check(count($rows) === 2, 'Gleiche Aktion kurz hintereinander zählt einmal, öffentliche nicht');
    $check($rows[0]['action'] === 'App geöffnet' && $rows[0]['app_version'] === '1.13.0' && (int)$rows[0]['wp_user_id'] === (int)$uid, 'Person, Aktion und App-Version gespeichert');
    $check((int)$rows[1]['status'] === 403, 'Fehlerstatus wird mitgeschrieben');
    $check(!array_key_exists('body', $rows[0]) && !array_key_exists('params', $rows[0]), 'Keine Inhalte gespeichert');
    wp_set_current_user(0);
    $act->record(new WP_REST_Response([], 200), rest_get_server(), $req('GET', '/tasks'));
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM " . EVG_Activity::t()) === 2, 'Ohne Anmeldung kein Eintrag');

    EVG_Activity::session_started($uid);
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM " . EVG_Activity::t() . " WHERE action = 'Angemeldet / neue Sitzung'") === 1, 'Anmeldung wird protokolliert');

    $wpdb->update(EVG_Activity::t(), ['created_at' => gmdate('Y-m-d H:i:s', time() - 91 * DAY_IN_SECONDS)], ['id' => $rows[0]['id']]);
    EVG_Activity::cleanup();
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM " . EVG_Activity::t()) === 2, 'Einträge älter als 90 Tage werden gelöscht');

    // Recht „App-Aktivität sehen“
    $req2 = function ($user, $params = []) { wp_set_current_user($user); $r = new WP_REST_Request('GET', '/easyverein-go/v1/activity'); $r->set_query_params($params); $res = rest_do_request($r); return [$res->get_status(), $res->get_data()]; };
    $check(!EVG_Activity::can_view($uid), 'Ohne Recht keine Einsicht');
    [$st] = $req2($uid);
    $check($st === 403 || $st === 401, 'GET /activity ohne Recht → verweigert');
    get_userdata($uid)->add_cap(EVG_Activity::CAP);
    clean_user_cache($uid);
    $check(EVG_Activity::can_view($uid) && in_array((int)$uid, EVG_Activity::viewers(), true), 'Recht vergeben → Einsicht');
    [$st, $d] = $req2($uid, ['days' => 7]);
    $names = array_column($d['people'] ?? [], 'name');
    $check($st === 200 && in_array('[testsuite] Aktivität', $names, true) && !empty($d['items']) && isset($d['items'][0]['at'], $d['items'][0]['action']), 'GET /activity liefert Personen und Verlauf');
    [$st, $d] = $req2($uid, ['days' => 7, 'q' => 'Rechte verwalten']);
    $check($st === 200 && count($d['items']) === 1 && $d['items'][0]['error'] === 403, 'Filter nach Aktion, Fehlerstatus in der App');
    get_userdata($uid)->remove_cap(EVG_Activity::CAP);
    clean_user_cache($uid);
    $check(!EVG_Activity::can_view($uid), 'Recht entzogen → keine Einsicht');

    $admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
    wp_set_current_user((int)$admin[0]);
    $_GET = ['page' => 'evg-activity', 'days' => 7];
    ob_start(); $act->page(); $html = ob_get_clean();
    $check(strpos($html, '[testsuite] Aktivität') !== false && strpos($html, 'Rechte verwalten geöffnet') !== false && strpos($html, 'Fehler 403') !== false, 'Admin-Seite zeigt Person, Aktion und Fehler');
    $_GET = ['page' => 'evg-activity', 'days' => 7, 'q' => 'angemeldet'];
    ob_start(); $act->page(); $html = ob_get_clean();
    $check(strpos($html, 'Angemeldet') !== false && strpos($html, 'Rechte verwalten geöffnet') === false, 'Suche nach Aktion filtert');
} catch (Throwable $e) {
    $fails++; WP_CLI::line('not ok - Ausnahme: ' . $e->getMessage() . ' @' . $e->getLine());
} finally {
    $wpdb->query("DROP TABLE IF EXISTS {$prefix}evg_app_activity");
    $wpdb->prefix = $original_prefix;
    if ($uid && !is_wp_error($uid)) wp_delete_user($uid);
    $_GET = [];
}
WP_CLI::line("{$checks} Prüfungen, {$fails} Fehler");
if ($fails) WP_CLI::error('Tests fehlgeschlagen.');
WP_CLI::success('Alle Tests bestanden.');
