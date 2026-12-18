<?php
/** Isolierte Tests Zusatzvergütung der Abteilung (Choreografiebonus): eigene Tabellen/Testkonten, Mail und HTTP abgefangen. */
if (!defined('WP_CLI') || !WP_CLI) exit;
if (wp_get_environment_type() !== 'staging') WP_CLI::error('Nur auf WordPress-Staging ausführen.');
if (!class_exists('EVG_Bonus')) WP_CLI::error('EVG_Bonus ist auf Staging nicht geladen. Erst den Plugin-Stand bereitstellen.');
global $wpdb;
require_once ABSPATH . 'wp-admin/includes/user.php';
$original_prefix = $wpdb->prefix;
$prefix = $original_prefix . 'bntest_' . substr(md5(wp_generate_uuid4()), 0, 8) . '_';
$tables = ['evg_members', 'evg_groups', 'evg_member_groups', 'evg_events', 'evg_app_devices', 'evg_app_push_jobs', 'evg_trainings', 'evg_training_attendance', 'evg_departments',
    'evg_department_groups', 'evg_department_heads', 'evg_trainer_rates', 'evg_settlements', 'evg_role_assignments', 'evg_department_co_heads', 'evg_department_bonus', 'evg_bonus_eligibility'];
$users = []; $checks = 0; $fails = 0; $mails = [];
foreach (['evg_cashier_email' => 'kasse@example.org', 'evg_tax_notice_text' => 'Steuerhinweis Test', 'evg_tax_allowance' => 3300] as $k => $v) add_filter('pre_option_' . $k, fn() => $v);
add_filter('pre_wp_mail', function ($r, $atts) use (&$mails) { $mails[] = $atts; return true; }, 10, 2);
add_filter('pre_http_request', fn() => new WP_Error('testsuite_blocked', 'Externer HTTP-Aufruf im Test blockiert.'), 999);
add_filter('pre_schedule_event', fn($pre, $e) => $e->hook === 'evg_app_push' ? false : $pre, 10, 2);
$check = function ($ok, $label) use (&$checks, &$fails) { $checks++; if (!$ok) $fails++; WP_CLI::line(($ok ? 'ok ' : 'not ok ') . $checks . ' - ' . $label); };
$call = function ($user, $method, $path, $body = []) {
    wp_set_current_user($user);
    $r = new WP_REST_Request($method, '/easyverein-go/v1' . $path);
    if ($method === 'GET') $r->set_query_params($body);
    else { $r->set_header('Content-Type', 'application/json'); $r->set_body(wp_json_encode($body)); }
    $res = rest_do_request($r);
    $data = $res->get_data();
    return [$res->get_status(), $data, is_array($data) ? ($data['code'] ?? null) : null];
};
$today = current_time('Y-m-d');
[$cy, $cq] = EVG_Trainings::quarter_of($today);
[$d1] = EVG_Trainings::quarter_range($cy, $cq);
try {
    $wpdb->prefix = $prefix;
    $cc = $wpdb->get_charset_collate();
    $wpdb->query("CREATE TABLE {$prefix}evg_members (member_id varchar(191) PRIMARY KEY, first_name varchar(120), family_name varchar(120), birth_year int NULL, email_private varchar(190) DEFAULT '') {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_groups (group_id varchar(191) PRIMARY KEY, name varchar(255)) {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_member_groups (member_id varchar(191), group_id varchar(191), PRIMARY KEY(member_id, group_id)) {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_events (id bigint unsigned PRIMARY KEY, name varchar(500), canceled tinyint(1) DEFAULT 0) {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_app_devices (installation_id varchar(64) PRIMARY KEY, user_id bigint unsigned, token_hash char(64)) {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_app_push_jobs (id bigint unsigned AUTO_INCREMENT PRIMARY KEY, user_id bigint unsigned, token_hash char(64), event_key char(64) UNIQUE, payload longtext, status varchar(16) DEFAULT 'pending', available_at datetime) {$cc}");
    EVG_Trainings::ensure_tables(true);
    EVG_Roles::ensure_table(true);
    EVG_Bonus::ensure_tables(true);
    $cols = $wpdb->get_col("SHOW COLUMNS FROM " . EVG_Trainings::t('settlements'));
    $check(in_array('bonus_amount', $cols, true) && in_array('snap_bonus_rate', $wpdb->get_col("SHOW COLUMNS FROM " . EVG_Trainings::t('trainings')), true), 'Neue Spalten für den Bonus vorhanden');

    $mk = function ($login, $meta = []) use (&$users) {
        $id = wp_insert_user(['user_login' => 'bn_' . $login . '_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(24), 'user_email' => 'bn_' . $login . '_' . wp_generate_password(6, false) . '@example.org', 'display_name' => ucfirst($login), 'role' => 'subscriber']);
        if (is_wp_error($id)) throw new Exception($id->get_error_message());
        $users[] = $id;
        foreach ($meta as $k => $v) update_user_meta($id, $k, $v);
        return $id;
    };
    $trainer = $mk('tanz', ['evg_member_id' => 'M1', 'evg_qualification' => 'assistant']);
    $head = $mk('leitung');
    $co = $mk('coleitung');
    $plain = $mk('fremd');
    $wpdb->insert("{$prefix}evg_members", ['member_id' => 'M1', 'first_name' => 'Tara', 'family_name' => 'Tanz']);
    $depts = array_flip(EVG_Trainings::departments());
    $turnen = $depts['Turnen/Tanzen/Leichtathletik']; $handball = $depts['Handball'];
    foreach ([['G1', 'TA Wettkampf', $turnen], ['G2', 'TU Kinder', $turnen], ['G9', 'HB Jugend', $handball]] as [$g, $n, $d]) {
        $wpdb->insert("{$prefix}evg_groups", ['group_id' => $g, 'name' => $n]);
        $wpdb->insert(EVG_Trainings::t('department_groups'), ['group_ev_id' => $g, 'department_id' => $d]);
        $wpdb->insert(EVG_Roles::t(), ['wp_user_id' => $trainer, 'role' => 'trainer', 'group_ev_id' => $g, 'granted_at' => current_time('mysql')]);
    }
    $wpdb->insert(EVG_Trainings::t('department_heads'), ['department_id' => $turnen, 'wp_user_id' => $head]);
    $wpdb->insert(EVG_Roles::t_co(), ['department_id' => $turnen, 'wp_user_id' => $co, 'granted_by' => $head, 'granted_at' => current_time('mysql')]);

    // Einstellung
    $r = EVG_Bonus::save_config($turnen, 'Choreografiebonus', '5,00', 'kein-mail', $d1, true);
    $check(is_wp_error($r) && $r->get_error_code() === 'evg_bonus_email', 'Ungültige E-Mail wird abgelehnt');
    $r = EVG_Bonus::save_config($turnen, 'Choreografiebonus', '5,00', 'finanzenturnen@example.org', $d1, true);
    $check(!is_wp_error($r) && (float)$r['hourly_rate'] === 5.0, 'Einstellung gespeichert (5,00 € pro Stunde)');

    // Berechtigte Personen
    $r = EVG_Bonus::set_person($plain, $turnen, $trainer, ['G1']);
    $check(is_wp_error($r) && $r->get_error_code() === 'evg_bonus_forbidden', 'Ohne Leitung kein Eintrag');
    $r = EVG_Bonus::set_person($head, $turnen, $head, ['G1']);
    $check(is_wp_error($r) && $r->get_error_code() === 'evg_bonus_self', 'Eigenen Bonus trägt nur der Vorstand ein');
    $r = EVG_Bonus::set_person($head, $turnen, $trainer, ['G9']);
    $check(is_wp_error($r) && $r->get_error_code() === 'evg_bonus_groups', 'Nur Gruppen der Abteilung');
    $r = EVG_Bonus::set_person($head, $handball, $trainer, ['G9']);
    $check(is_wp_error($r) && $r->get_error_code() === 'evg_bonus_none', 'Abteilung ohne Einstellung → kein Bonus');
    [$st, $ov] = $call($co, 'POST', '/roles/bonus', ['department_id' => $turnen, 'user_id' => $trainer, 'group_ids' => ['G1']]);
    $dep = array_values(array_filter($ov['departments'] ?? [], fn($d) => $d['id'] === $turnen))[0] ?? [];
    $check($st === 200 && ($dep['bonus']['label'] ?? '') === 'Choreografiebonus' && ($dep['bonus']['persons'][0]['group_ids'] ?? []) === ['G1'] && !empty($dep['bonus']['can_edit']), 'Co-Leitung setzt Bonus in der App, /roles/manage zeigt ihn');

    // Trainings: G1 mit Bonus, G2 ohne
    [$st1] = $call($trainer, 'POST', '/trainings', ['client_uuid' => wp_generate_uuid4(), 'group_ev_id' => 'G1', 'training_date' => $d1, 'start_time' => '17:00', 'end_time' => '18:30', 'qualification_key' => 'assistant']);
    [$st2, $t2] = $call($trainer, 'POST', '/trainings', ['client_uuid' => wp_generate_uuid4(), 'group_ev_id' => 'G2', 'training_date' => $d1, 'start_time' => '10:00', 'end_time' => '11:00', 'qualification_key' => 'assistant']);
    $check($st1 === 201 || $st1 === 200, 'Training Tanzgruppe erfasst');
    $sid = (int)($t2['settlement_id'] ?? 0);
    [$st, $s] = $call($trainer, 'GET', "/settlements/{$sid}");
    $hv = (float)$s['total_amount'];
    $check(($s['bonus']['amount'] ?? 0) == 7.5 && ($s['bonus']['hours'] ?? 0) == 1.5 && ($s['bonus']['label'] ?? '') === 'Choreografiebonus', 'Entwurf: Bonus nur für 1,5 h Tanzgruppe = 7,50 €');
    $tg1 = array_values(array_filter($s['trainings'], fn($t) => $t['group_ev_id'] === 'G1'))[0];
    $tg2 = array_values(array_filter($s['trainings'], fn($t) => $t['group_ev_id'] === 'G2'))[0];
    $check($tg1['bonus_amount'] == 7.5 && $tg2['bonus_amount'] === null, 'Bonus je Training sichtbar');
    $rate = (float)EVG_Trainings::rate_on('assistant', $d1);
    $check(abs($hv - EVG_Trainings::amount(2.5, $rate)) < 0.001, 'Honorar des Hauptvereins bleibt ohne Bonus');

    // Startdatum
    EVG_Bonus::save_config($turnen, 'Choreografiebonus', '5', 'finanzenturnen@example.org', date('Y-m-d', strtotime($d1 . ' +1 day')), true);
    EVG_Trainings::refresh_totals($sid);
    [, $s] = $call($trainer, 'GET', "/settlements/{$sid}");
    $check($s['bonus'] === null, 'Trainings vor dem Startdatum ohne Bonus');
    EVG_Bonus::save_config($turnen, 'Choreografiebonus', '5', 'finanzenturnen@example.org', $d1, true);

    // Einreichen friert ein
    $profile = ['name' => 'Tara Tanz', 'iban' => 'DE89370400440532013000', 'bic' => 'COBADEFFXXX', 'bank' => 'Testbank'];
    [$st, $s] = $call($trainer, 'POST', "/settlements/{$sid}/submit", ['confirmed_tax_notice' => true, 'confirmed_accuracy' => true, 'profile' => $profile]);
    $check($st === 200 && ($s['bonus']['amount'] ?? 0) == 7.5 && abs((float)$s['total_amount'] - $hv) < 0.001, 'Eingereicht: Honorar und Bonus getrennt');
    EVG_Bonus::set_person($head, $turnen, $trainer, []);
    EVG_Trainings::refresh_totals($sid);
    [, $s] = $call($head, 'GET', "/settlements/{$sid}");
    $check(($s['bonus']['amount'] ?? 0) == 7.5, 'Nach dem Einreichen bleibt der Bonus eingefroren');

    // Genehmigen → zwei Mails
    $mails = [];
    [$st, $s] = $call($head, 'POST', "/settlements/{$sid}/approve");
    $to = fn($m) => implode(',', (array)$m['to']);
    $kasse = array_values(array_filter($mails, fn($m) => strpos($to($m), 'kasse@') !== false))[0] ?? null;
    $abt = array_values(array_filter($mails, fn($m) => strpos($to($m), 'finanzenturnen@') !== false))[0] ?? null;
    $check($st === 200 && $s['status'] === 'approved', 'Genehmigt');
    $check($kasse && strpos($kasse['message'], number_format($hv, 2, ',', '.') . ' €') !== false && strpos($kasse['message'], 'nicht enthalten') !== false, 'Mail Hauptverein: Honorar ohne Bonus, mit Hinweis');
    $check($abt && strpos($abt['subject'], 'Zusatzabrechnung Choreografiebonus: Tara Tanz') !== false && strpos($abt['message'], '7,50 €') !== false && strpos($abt['message'], 'DE89 3704') !== false && strpos($abt['message'], 'TA Wettkampf') !== false && strpos($abt['message'], 'TU Kinder') === false, 'Mail Abteilung: Zusatzabrechnung mit IBAN und nur Tanzstunden');

    // Übersicht des Übungsleiters zählt den Bonus mit (Freibetrag)
    [, $mine] = $call($trainer, 'GET', '/settlements', ['year' => $cy]);
    $check(abs($mine['total_confirmed'] - ($hv + 7.5)) < 0.001, 'Jahressumme enthält den Bonus');

    // Ohne Bonus keine zweite Mail
    $wpdb->update(EVG_Trainings::t('settlements'), ['status' => 'submitted', 'bonus_amount' => 0], ['id' => $sid]);
    $mails = [];
    $call($head, 'POST', "/settlements/{$sid}/approve");
    $check(count(array_filter($mails, fn($m) => strpos($to($m), 'finanzenturnen@') !== false)) === 0, 'Ohne Bonus keine Zusatzabrechnung');

    // Backend-Seite
    $admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
    wp_set_current_user((int)$admin[0]);
    EVG_Bonus::set_person((int)$admin[0], $turnen, $trainer, ['G1']);
    $_GET = ['page' => 'evg-bonus', 'department' => $turnen];
    ob_start(); (new ReflectionClass('EVG_Bonus'))->newInstanceWithoutConstructor()->page(); $html = ob_get_clean();
    $check(strpos($html, 'Choreografiebonus') !== false && strpos($html, 'Tara Tanz') !== false && strpos($html, 'finanzenturnen@example.org') !== false, 'WordPress-Seite zeigt Einstellung und Person');
} catch (Throwable $e) {
    $fails++; WP_CLI::line('not ok - Ausnahme: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
} finally {
    $wpdb->prefix = $original_prefix;
    $_GET = [];
    foreach ($tables as $t) $wpdb->query("DROP TABLE IF EXISTS {$prefix}{$t}");
    foreach ($users as $u) wp_delete_user($u);
}
WP_CLI::line("{$checks} Prüfungen, {$fails} Fehler");
if ($fails) WP_CLI::error('Tests fehlgeschlagen.');
WP_CLI::success('Alle Tests bestanden; Testtabellen und Konten entfernt.');
