<?php
/** Isolierte Integrationstests Trainings & Abrechnung: eigene Tabellen/Testkonten, HTTP und Mail abgefangen. */
if (!defined('WP_CLI') || !WP_CLI) exit;
if (wp_get_environment_type() !== 'staging') WP_CLI::error('Nur auf WordPress-Staging ausführen.');
global $wpdb;
require_once ABSPATH . 'wp-admin/includes/user.php';
$source = $args[0] ?? '';
foreach (['EVG_Trainings' => 'class-evg-trainings.php', 'EVG_Trainings_Api' => 'class-evg-trainings-api.php'] as $class => $file) {
    if (class_exists($class)) {
        if (hash_file('sha256', (new ReflectionClass($class))->getFileName()) !== hash_file('sha256', $source . '/' . $file)) {
            WP_CLI::error('Geladener Plugin-Stand weicht von der Testquelle ab. Erst den passenden Stand auf Staging bereitstellen.');
        }
    } else {
        require $source . '/' . $file;
    }
}
$api = new EVG_Trainings_Api(); $api->routes();
$original_prefix = $wpdb->prefix;
$prefix = $original_prefix . 'trtest_' . substr(md5(wp_generate_uuid4()), 0, 8) . '_';
$tables = ['evg_calendars', 'evg_members', 'evg_groups', 'evg_member_groups', 'evg_events', 'evg_app_devices', 'evg_app_push_jobs', 'evg_training_hours',
    'evg_trainings', 'evg_training_attendance', 'evg_departments', 'evg_department_groups', 'evg_department_heads', 'evg_trainer_rates', 'evg_settlements', 'evg_role_assignments', 'evg_department_co_heads', 'evg_group_join_requests', 'evg_department_bonus', 'evg_bonus_eligibility'];
$users = []; $checks = 0; $fails = 0; $mails = [];
$opts = ['evg_cashier_email' => 'kasse@example.org', 'evg_tax_notice_text' => 'Steuerhinweis Test', 'evg_tax_allowance' => 3300, 'evg_attendance_retention_months' => 24];
foreach ($opts as $k => $v) add_filter('pre_option_' . $k, fn() => $v);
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
[$qstart] = EVG_Trainings::quarter_range($cy, $cq);
$d1 = $qstart; // erster Tag des laufenden Quartals – liegt nie in der Zukunft
try {
    $wpdb->prefix = $prefix;
    $cc = $wpdb->get_charset_collate(); // wie die echten Tabellen, sonst scheitern JOINs an der Kollation
    $wpdb->query("CREATE TABLE {$prefix}evg_members (member_id varchar(191) PRIMARY KEY, first_name varchar(120), family_name varchar(120), birth_year int NULL, email_private varchar(190) DEFAULT '') {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_groups (group_id varchar(191) PRIMARY KEY, name varchar(255)) {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_member_groups (member_id varchar(191), group_id varchar(191), PRIMARY KEY(member_id, group_id)) {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_calendars (id bigint unsigned PRIMARY KEY, name varchar(200)) {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_events (id bigint unsigned PRIMARY KEY, name varchar(500), canceled tinyint(1) DEFAULT 0) {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_app_devices (installation_id varchar(64) PRIMARY KEY, user_id bigint unsigned, token_hash char(64)) {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_app_push_jobs (id bigint unsigned AUTO_INCREMENT PRIMARY KEY, user_id bigint unsigned, token_hash char(64), event_key char(64) UNIQUE, payload longtext, status varchar(16) DEFAULT 'pending', available_at datetime) {$cc}");
    $wpdb->query("CREATE TABLE {$prefix}evg_training_hours (id bigint unsigned AUTO_INCREMENT PRIMARY KEY, wp_user_id bigint unsigned, member_name varchar(200), group_ev_id varchar(191), group_name varchar(200), training_date date, hours decimal(4,1), note text, status varchar(16), admin_note text, approved_by bigint unsigned NULL, approved_at datetime NULL, paid_at datetime NULL, created_at datetime, updated_at datetime) {$cc}");
    EVG_Trainings::ensure_tables(true);
    EVG_Roles::ensure_table(true);
    if (class_exists('EVG_Bonus')) EVG_Bonus::ensure_tables(true);
    $wpdb->query("CREATE TABLE {$prefix}evg_group_join_requests (id bigint unsigned AUTO_INCREMENT PRIMARY KEY, group_id varchar(191), requested_by bigint unsigned, status varchar(20)) {$cc}");

    $mk = function ($login, $meta = []) use (&$users) {
        $id = wp_insert_user(['user_login' => $login . '_' . wp_generate_password(6, false), 'user_pass' => wp_generate_password(24), 'user_email' => $login . '_' . wp_generate_password(6, false) . '@example.org', 'display_name' => ucfirst($login), 'role' => 'subscriber']);
        if (is_wp_error($id)) throw new Exception($id->get_error_message());
        $users[] = $id;
        foreach ($meta as $k => $v) update_user_meta($id, $k, $v);
        return $id;
    };
    $trainer = $mk('trainer', ['evg_member_id' => 'M1', 'evg_qualification' => 'license', 'evg_license_no' => 'L-1', 'evg_license_valid_until' => date('Y-m-d', strtotime($d1 . ' +1 day'))]);
    $other = $mk('anderer', ['evg_member_id' => 'M9']);
    $head = $mk('leiter');
    $head2 = $mk('fremdleiter');
    $cashier = $mk('kassier');
    get_userdata($cashier)->add_cap('evg_cashier');

    $wpdb->insert("{$prefix}evg_groups", ['group_id' => 'G1', 'name' => 'TU Kinder 6-9']);
    $wpdb->insert("{$prefix}evg_groups", ['group_id' => 'G2', 'name' => 'HB Jugend']);
    $wpdb->insert("{$prefix}evg_groups", ['group_id' => 'G3', 'name' => 'Sonstige']);
    foreach ([['M1', 'G1'], ['M1', 'G2'], ['M1', 'G3'], ['K1', 'G1'], ['K2', 'G1'], ['K3', 'G2'], ['M9', 'G1']] as [$m, $g]) $wpdb->insert("{$prefix}evg_member_groups", ['member_id' => $m, 'group_id' => $g]);
    // Übungsleiter-Rolle je Gruppe (Rollen.md)
    foreach ([[$trainer, 'G1'], [$trainer, 'G2'], [$trainer, 'G3'], [$other, 'G1']] as [$u, $g]) $wpdb->insert(EVG_Roles::t(), ['wp_user_id' => $u, 'role' => 'trainer', 'group_ev_id' => $g, 'granted_at' => current_time('mysql')]);
    foreach ([['M1', 'Tina', 'Trainer', 1990], ['K1', 'Anna', 'Kind', 2017], ['K2', 'Ben', 'Kind', 2018], ['K3', 'Cem', 'Anders', 2010], ['M9', 'Otto', 'Other', 1980]] as [$id, $f, $l, $y]) {
        $wpdb->insert("{$prefix}evg_members", ['member_id' => $id, 'first_name' => $f, 'family_name' => $l, 'birth_year' => $y, 'email_private' => strtolower($f) . '@example.org']);
    }
    $wpdb->insert("{$prefix}evg_events", ['id' => 4711, 'name' => 'Training Kinder', 'canceled' => 1]);

    // Einheiten
    $check(EVG_Trainings::hours_between('17:00', '18:20') === 1.25, 'Dauer 80 Min. → 1,25 h');
    $check(EVG_Trainings::hours_between('17:00', '18:23') === 1.5, 'Dauer 83 Min. → 1,5 h');
    $check(EVG_Trainings::hours_between('18:00', '17:00') === 0.0, 'Ende vor Beginn → 0');
    $check(EVG_Trainings::iban_valid('DE89 3704 0044 0532 0130 00') && !EVG_Trainings::iban_valid('DE89370400440532013001'), 'IBAN-Prüfziffer');
    $check(EVG_Trainings::decrypt(EVG_Trainings::encrypt('DE89370400440532013000')) === 'DE89370400440532013000', 'IBAN ver- und entschlüsseln');
    $check(count(EVG_Trainings::departments()) === 9, 'Startbestand 9 Abteilungen');
    $sugg = EVG_Trainings::suggested_department_groups();
    $depts = array_flip(EVG_Trainings::departments());
    $turnen = $depts['Turnen/Tanzen/Leichtathletik']; $handball = $depts['Handball'];
    $check(($sugg['G1'] ?? 0) === $turnen && ($sugg['G2'] ?? 0) === $handball && !isset($sugg['G3']), 'Vorschlag Gruppe → Abteilung über Kürzel');

    // Ohne bestätigte Zuordnung kein Training
    [$st, , $code] = $call($trainer, 'POST', '/trainings', ['group_ev_id' => 'G1', 'training_date' => $d1, 'start_time' => '17:00', 'end_time' => '18:30']);
    $check($st === 422 && $code === 'evg_group_department', 'Gruppe ohne Abteilung → 422');
    $wpdb->insert(EVG_Trainings::t('department_groups'), ['group_ev_id' => 'G1', 'department_id' => $turnen]);
    $wpdb->insert(EVG_Trainings::t('department_groups'), ['group_ev_id' => 'G2', 'department_id' => $handball]);
    $wpdb->insert(EVG_Trainings::t('department_heads'), ['department_id' => $turnen, 'wp_user_id' => $head]);
    $wpdb->insert(EVG_Trainings::t('department_heads'), ['department_id' => $handball, 'wp_user_id' => $head2]);

    $plain = $mk('ohnerolle');
    [$st, , $code] = $call($plain, 'GET', '/trainings');
    $check($st === 403, 'Ohne Rolle darf niemand Trainings lesen');
    [$st] = $call($head, 'GET', '/trainings');
    $check($st === 200, 'Abteilungsleiter darf Trainings erfassen');
    [$st, $groups] = $call($trainer, 'GET', '/training-groups');
    $g1 = array_values(array_filter($groups, fn($g) => $g['group_ev_id'] === 'G1'))[0] ?? [];
    $check($st === 200 && count($groups) === 3 && ($g1['department_id'] ?? 0) === $turnen, 'Trainingsgruppen mit Abteilung');

    [$st, $parts] = $call($trainer, 'GET', '/training-groups/G1/participants');
    $check($st === 200 && count($parts) === 4 && !isset($parts[0]['email_private']) && isset($parts[0]['birth_year']), 'Teilnehmerliste nur Name, ID, Jahrgang');
    [$st] = $call($other, 'GET', '/training-groups/G2/participants');
    $check($st === 403, 'Teilnehmer fremder Gruppe → 403');

    // Anlegen
    $uuid = wp_generate_uuid4();
    $body = ['client_uuid' => $uuid, 'group_ev_id' => 'G1', 'event_id' => '4711', 'training_date' => $d1, 'start_time' => '17:00', 'end_time' => '18:20',
        'qualification_key' => 'license', 'note' => 'Bodenturnen', 'attendance' => [['member_ev_id' => 'K1'], ['member_ev_id' => 'K3'], ['guest_name' => ' Lisa  Gast ']]];
    [$st, $t1] = $call($trainer, 'POST', '/trainings', $body);
    $check($st === 201 && $t1['hours'] === 1.25 && $t1['attendance_count'] === 3 && $t1['settlement_status'] === 'draft', 'Training angelegt, Dauer und Anwesenheit');
    $byname = array_column($t1['attendance'] ?? [], null, 'display_name');
    $check(($byname['Anna Kind']['is_group_member'] ?? null) === true && ($byname['Cem Anders']['is_group_member'] ?? null) === false && isset($byname['Lisa Gast']), 'Gruppenmitglied, anderes Mitglied, Gast');
    $check($t1['event_name'] === 'Training Kinder' && $t1['event_canceled'] === true, 'Termin übernommen, Absage erkannt');
    $check(abs($t1['amount'] - 16.25) < 0.001, 'Honorar 1,25 h × 13,00 €');
    [$st, $again] = $call($trainer, 'POST', '/trainings', $body);
    $check($st === 200 && $again['id'] === $t1['id'], 'Gleiche client_uuid → kein Doppel');
    [$st, , $code] = $call($other, 'POST', '/trainings', $body + []);
    $check($st === 409 && $code === 'evg_uuid_taken', 'Fremde client_uuid → 409');

    [$st, , $code] = $call($trainer, 'POST', '/trainings', ['group_ev_id' => 'G1', 'training_date' => date('Y-m-d', strtotime($today . ' +1 day'))]);
    $check($st === 400 && $code === 'evg_future', 'Zukunftsdatum → 400');
    [$st, , $code] = $call($trainer, 'POST', '/trainings', ['group_ev_id' => 'G9', 'training_date' => $d1]);
    $check($st === 403, 'Fremde Gruppe → 403');
    [$st, , $code] = $call($trainer, 'POST', '/trainings', ['group_ev_id' => 'G1', 'training_date' => $d1, 'start_time' => '17:00']);
    $check($st === 400 && $code === 'evg_time', 'Nur Beginn → 400');

    // Lizenzablauf: am Tag nach Ablauf nur noch Assistent/in (nur prüfbar, wenn der Tag nicht in der Zukunft liegt)
    $after = date('Y-m-d', strtotime($d1 . ' +2 days'));
    if ($after <= $today) {
        [$st, , $code] = $call($trainer, 'POST', '/trainings', ['group_ev_id' => 'G1', 'training_date' => $after, 'start_time' => '10:00', 'end_time' => '11:00', 'qualification_key' => 'license']);
        $check($st === 422 && $code === 'evg_qualification', 'Lizenz nach Ablauf → 422');
    }
    $check(EVG_Trainings::allowed_levels_on($trainer, '2099-01-01') === ['none', 'assistant'] && EVG_Trainings::allowed_levels_on($trainer, $d1) === ['none', 'assistant', 'license'], 'Erlaubte Stufen taggenau');
    [$st, , $code] = $call($other, 'POST', '/trainings', ['group_ev_id' => 'G1', 'training_date' => $d1, 'qualification_key' => 'assistant']);
    $check($st === 422 && $code === 'evg_qualification', 'Über Höchstqualifikation → 422');

    // Training ohne Zeit, Gäste
    [$st, $t2] = $call($trainer, 'POST', '/trainings', ['group_ev_id' => 'G1', 'training_date' => $d1, 'attendance' => [['guest_name' => 'lisa gast']]]);
    $check($st === 201 && $t2['missing'] === ['time'] && $t2['qualification_key'] === 'license', 'Ohne Zeit gespeichert, als fehlend markiert, Höchstqualifikation vorbelegt');
    [$st, $t3] = $call($trainer, 'POST', '/trainings', ['group_ev_id' => 'G1', 'training_date' => $d1, 'start_time' => '09:00', 'end_time' => '10:00', 'qualification_key' => 'assistant']);
    $check($st === 201 && $t3['without_attendance'] === true && $t3['attendance_count'] === null, 'Ohne Anwesenheit markiert');
    [$st, $guests] = $call($trainer, 'GET', '/training-guests', ['date' => $d1]);
    $check($st === 200 && count($guests) === 1 && $guests[0]['quarter_count'] === 2, 'Gastnamen zusammengefasst und im Quartal gezählt');

    // Einreichen
    $sid = $t1['settlement_id'];
    $profile = ['name' => 'Tina Trainer', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'COBADEFFXXX', 'bank' => 'Commerzbank'];
    [$st, $err] = $call($trainer, 'POST', "/settlements/{$sid}/submit", ['confirmed_tax_notice' => true, 'confirmed_accuracy' => true, 'profile' => $profile]);
    $check($st === 422 && ($err['code'] ?? '') === 'evg_incomplete' && ($err['data']['training_ids'] ?? []) === [$t2['id']], 'Fehlende Zeit blockiert das Einreichen');
    [$st, $t2] = $call($trainer, 'PUT', "/trainings/{$t2['id']}", ['start_time' => '18:00', 'end_time' => '19:00']);
    $check($st === 200 && $t2['hours'] === 1.0 && $t2['attendance_count'] === 1, 'Zeit nachgetragen, Anwesenheit unverändert');
    [$st, , $code] = $call($trainer, 'POST', "/settlements/{$sid}/submit", ['confirmed_tax_notice' => true, 'profile' => $profile]);
    $check($st === 422 && $code === 'evg_confirm', 'Ohne beide Haken → 422');
    [$st, , $code] = $call($trainer, 'POST', "/settlements/{$sid}/submit", ['confirmed_tax_notice' => true, 'confirmed_accuracy' => true, 'profile' => ['iban' => 'DE00123'] + $profile]);
    $check($st === 422 && $code === 'evg_iban', 'Ungültige IBAN → 422');
    [$st, , $code] = $call($other, 'POST', "/settlements/{$sid}/submit", ['confirmed_tax_notice' => true, 'confirmed_accuracy' => true, 'profile' => $profile]);
    $check($st === 404, 'Fremde Abrechnung einreichen → 404');
    [$st, $s] = $call($trainer, 'POST', "/settlements/{$sid}/submit", ['confirmed_tax_notice' => true, 'confirmed_accuracy' => true, 'profile' => $profile]);
    $check($st === 200 && $s['status'] === 'submitted' && $s['total_trainings'] === 3 && abs($s['total_amount'] - (16.25 + 13.00 + 9.50)) < 0.001 && $s['iban_masked'] === '•••• 3000', 'Eingereicht mit Summen und maskierter IBAN');
    $raw = EVG_Trainings::settlement($sid);
    $check(strpos((string)$raw['snap_iban_enc'], '3704') === false && $raw['snap_tax_notice'] === 'Steuerhinweis Test' && $raw['confirmed_at'], 'IBAN verschlüsselt, Steuerhinweis und Zeitstempel gespeichert');

    // Gesperrt
    [$st, , $code] = $call($trainer, 'PUT', "/trainings/{$t1['id']}", ['note' => 'x']);
    $check($st === 409 && $code === 'evg_period_locked', 'Bearbeiten nach Einreichen → 409');
    [$st, $hb] = $call($trainer, 'POST', '/trainings', ['group_ev_id' => 'G2', 'training_date' => $d1, 'start_time' => '19:00', 'end_time' => '20:00', 'qualification_key' => 'none']);
    $check($st === 201 && $hb['settlement_id'] !== $sid, 'Andere Abteilung → eigene Abrechnung');
    [$st, $mine] = $call($trainer, 'GET', '/settlements', ['year' => $cy]);
    $check($st === 200 && count($mine['items']) === 2 && abs($mine['total_confirmed'] - 38.75) < 0.001 && abs($mine['total_expected'] - 6.50) < 0.001, 'Jahreszähler: eingereicht und voraussichtlich');

    // Nachtrag: eingereichtes Quartal → nächste offene Abrechnung, Datum bleibt echt
    [$ny, $nq] = EVG_Trainings::next_quarter($cy, $cq);
    [$st, $carry] = $call($trainer, 'POST', '/trainings', ['group_ev_id' => 'G1', 'training_date' => $d1, 'start_time' => '17:00', 'end_time' => '18:00', 'qualification_key' => 'none']);
    $check($st === 201 && $carry['settlement_id'] !== $sid && $carry['settlement_year'] === $ny && $carry['settlement_quarter'] === $nq && $carry['training_date'] === $d1 && $carry['editable'] === true, 'Nachtrag in eingereichtes Quartal → nächste offene Abrechnung');
    [$st, $cs] = $call($trainer, 'GET', "/settlements/{$carry['settlement_id']}");
    $check($st === 200 && ($cs['carryover']['count'] ?? 0) === 1 && $cs['carryover']['from'] === $d1 && count($cs['trainings']) === 1, 'Nachtrag in der Abrechnung ausgewiesen');
    [$st, $carry2] = $call($trainer, 'PUT', "/trainings/{$carry['id']}", ['note' => 'Nachtrag']);
    $check($st === 200 && $carry2['settlement_id'] === $carry['settlement_id'], 'Bearbeiten lässt den Nachtrag in seiner Abrechnung');

    // Prüfen
    [$st] = $call($trainer, 'GET', '/settlements/review');
    $check($st === 403, 'ÜL ohne Abteilungsleitung → 403');
    [$st, $rl] = $call($head, 'GET', '/settlements/review');
    $check($st === 200 && count($rl['items']) === 1 && $rl['items'][0]['id'] === $sid, 'Abteilungsleiter sieht Eingereichte seiner Abteilung');
    [$st, $rl2] = $call($head2, 'GET', '/settlements/review');
    $check($st === 200 && count($rl2['items']) === 0, 'Fremder Abteilungsleiter sieht nichts (Entwürfe nie)');
    [$st, $det] = $call($head, 'GET', "/settlements/{$sid}");
    $check($st === 200 && count($det['trainings']) === 3 && count(array_filter($det['trainings'], fn($t) => count($t['attendance'] ?? []) === 3)) === 1, 'Detail mit Anwesenheit für Abteilungsleiter');
    [$st] = $call($head2, 'GET', "/settlements/{$sid}");
    $check($st === 404, 'Detail fremder Abteilung → 404');
    [$st] = $call($head, 'GET', "/settlements/{$hb['settlement_id']}");
    $check($st === 404, 'Entwurf fremd → 404');
    [$st, , $code] = $call($head2, 'POST', "/settlements/{$sid}/approve");
    $check($st === 403, 'Fremder Abteilungsleiter genehmigt nicht');
    [$st, , $code] = $call($head, 'POST', "/settlements/{$sid}/reject", ['note' => '']);
    $check($st === 400 && $code === 'evg_note_required', 'Zurückweisen ohne Grund → 400');
    [$st, $s] = $call($head, 'POST', "/settlements/{$sid}/reject", ['note' => 'Datum 3 prüfen']);
    $check($st === 200 && $s['status'] === 'rejected' && $s['review_note'] === 'Datum 3 prüfen', 'Zurückgewiesen mit Kommentar');
    $snap = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . EVG_Trainings::t('trainings') . " WHERE settlement_id = %d AND snap_amount IS NOT NULL", $sid));
    $check((int)$snap === 0, 'Snapshot nach Zurückweisung verworfen');
    [$st, $carry3] = $call($trainer, 'PUT', "/trainings/{$carry['id']}", ['end_time' => '18:30']);
    $check($st === 200 && $carry3['settlement_id'] === $carry['settlement_id'], 'Nach Zurückweisung bleibt der Nachtrag in der nächsten Abrechnung');
    [$st] = $call($trainer, 'DELETE', "/trainings/{$carry['id']}");
    $check($st === 200 && !EVG_Trainings::settlement($carry['settlement_id']), 'Leere Nachtrags-Abrechnung wird entfernt');
    [$st, $t3] = $call($trainer, 'PUT', "/trainings/{$t3['id']}", ['end_time' => '10:30']);
    $check($st === 200 && $t3['hours'] === 1.5 && $t3['settlement_status'] === 'rejected', 'Nach Zurückweisung wieder änderbar');
    [$st, $s] = $call($trainer, 'POST', "/settlements/{$sid}/submit", ['confirmed_tax_notice' => true, 'confirmed_accuracy' => true, 'profile' => $profile]);
    $check($st === 200 && $s['status'] === 'submitted' && $s['review_note'] === null, 'Neu eingereicht');
    $mails = [];
    [$st, $bulk] = $call($head, 'POST', '/settlements/bulk-action', ['action' => 'approve', 'ids' => [$sid, $hb['settlement_id']]]);
    $check($st === 200 && $bulk['updated'] === 1 && count($bulk['failed']) === 1, 'Sammel-Genehmigung nur für zulässige');
    $check(count($mails) === 1 && strpos((string)$mails[0]['to'][0], 'kasse@') === 0 && strpos($mails[0]['message'], 'Tina Trainer') !== false, 'E-Mail an Kassier');
    $r = EVG_Trainings::mark_paid($sid, $head);
    $check(is_wp_error($r), 'Abteilungsleiter darf nicht auszahlen');
    $r = EVG_Trainings::mark_paid($sid, $cashier);
    $check(!is_wp_error($r) && $r['status'] === 'paid' && $r['paid_by'] == $cashier, 'Kassier markiert ausgezahlt');

    // Eigene Abrechnung nie selbst prüfen
    $wpdb->insert(EVG_Trainings::t('department_heads'), ['department_id' => $handball, 'wp_user_id' => $trainer]);
    $r = EVG_Trainings::review($hb['settlement_id'], $trainer, 'approve');
    $check(is_wp_error($r) && $r->get_error_code() === 'evg_settlement_own', 'Eigene Abrechnung nicht genehmigen');

    // Verschieben und Löschen
    [$st, $hb2] = $call($trainer, 'PUT', "/trainings/{$hb['id']}", ['group_ev_id' => 'G1']);
    $check($st === 200 && $hb2['settlement_id'] !== $sid && $hb2['settlement_quarter'] === $nq && !EVG_Trainings::settlement($hb['settlement_id']), 'Verschieben in Abteilung mit abgeschlossenem Quartal → Nachtrag, alter Entwurf entfernt');
    [$st, $del] = $call($trainer, 'DELETE', "/trainings/{$hb['id']}");
    $check($st === 200 && !EVG_Trainings::settlement($hb2['settlement_id']), 'Löschen entfernt leeren Entwurf');

    // Löschfrist
    [$st, $old] = $call($trainer, 'POST', '/trainings', ['group_ev_id' => 'G2', 'training_date' => '2023-10-02', 'start_time' => '10:00', 'end_time' => '11:00', 'qualification_key' => 'none', 'attendance' => [['member_ev_id' => 'K3']]]);
    $purged = EVG_Trainings::purge_attendance('2025-11-01');
    $cnt = $wpdb->get_var($wpdb->prepare("SELECT attendance_count FROM " . EVG_Trainings::t('trainings') . " WHERE id = %d", $old['id']));
    $check($st === 201 && $purged === 1 && (int)$cnt === 1, 'Löschfrist entfernt Namen, Anzahl bleibt');

    // Übernahme der Alt-Einheiten
    $now = current_time('mysql');
    foreach ([['pending', '2024-02-05', 1.5], ['approved', '2024-02-06', 2.0], ['paid', '2024-05-07', 1.0], ['rejected', '2024-02-08', 1.0]] as [$status, $date, $h]) {
        $wpdb->insert("{$prefix}evg_training_hours", ['wp_user_id' => $other, 'member_name' => 'Anderer', 'group_ev_id' => 'G1', 'group_name' => 'TU Kinder 6-9', 'training_date' => $date, 'hours' => $h, 'status' => $status, 'created_at' => $now, 'updated_at' => $now]);
    }
    $wpdb->insert("{$prefix}evg_training_hours", ['wp_user_id' => $other, 'member_name' => 'Anderer', 'group_ev_id' => 'G3', 'group_name' => 'Sonstige', 'training_date' => '2024-02-09', 'hours' => 1, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
    $m = EVG_Trainings::migrate_legacy();
    $check($m['migrated'] === 3 && $m['skipped_no_department'] === 1, 'Übernahme: 3 übernommen, abgelehnte nicht, ohne Abteilung übersprungen');
    $q1 = EVG_Trainings::find_settlement($other, 2024, 1, $turnen);
    $q1a = EVG_Trainings::find_settlement($other, 2024, 1, $turnen, 1);
    $q2 = EVG_Trainings::find_settlement($other, 2024, 2, $turnen, 1);
    $check($q1 && $q1['status'] === 'draft' && (int)$q1['total_trainings'] === 1, 'Erfasste Alt-Einheit im Entwurf');
    $check($q1a && $q1a['status'] === 'approved' && (int)$q1a['total_trainings'] === 1 && (float)$q1a['total_hours'] === 2.0, 'Freigegebene Alt-Einheit getrennt im Archiv, nicht im Entwurf');
    $m2 = EVG_Trainings::migrate_legacy();
    $check($m2['migrated'] === 0, 'Übernahme ist wiederholbar ohne Doppel');
    $check($q2 && $q2['status'] === 'paid' && (int)$q2['is_legacy'] === 1 && (float)$q2['total_amount'] === 6.5, 'Ausgezahlte Alt-Einheit in Archiv-Abrechnung');
    [$st, $leg] = $call($other, 'GET', '/trainings', ['year' => 2024]);
    $check($st === 200 && count($leg) === 3 && count(array_filter($leg, fn($t) => $t['is_legacy'] && $t['start_time'] === null)) === 3, 'Alt-Einheiten ohne Uhrzeit sichtbar');
    $pend = array_values(array_filter($leg, fn($t) => $t['settlement_status'] === 'draft'))[0];
    [$st, $pe] = $call($other, 'PUT', "/trainings/{$pend['id']}", ['note' => 'nachgetragen']);
    $check($st === 200 && $pe['hours'] === 1.5 && $pe['missing'] === [], 'Alt-Einheit ohne Uhrzeit behält Dauer beim Bearbeiten');

    // Qualifikation selbst angeben
    $archive_before = (float)EVG_Trainings::find_settlement($other, 2024, 1, $turnen, 1)['total_amount'];
    [$st, , $code] = $call($other, 'PUT', '/trainer-profile', ['qualification' => 'license', 'license_no' => 'X-1']);
    $check($st === 422 && $code === 'evg_license_date', 'Lizenz ohne Ablaufdatum → 422');
    [$st] = $call($plain, 'PUT', '/trainer-profile', ['qualification' => 'license', 'license_valid_until' => '2030-01-01']);
    $check($st === 403, 'Ohne Trainingsrecht kein ÜL-Profil');
    [$st, $pr] = $call($other, 'PUT', '/trainer-profile', ['qualification' => 'license', 'license_no' => 'X-1', 'license_valid_until' => '2024-02-04']);
    $q1 = EVG_Trainings::find_settlement($other, 2024, 1, $turnen);
    $check($st === 200 && $pr['qualification'] === 'license' && $pr['license_no'] === 'X-1' && (float)$q1['total_amount'] === 14.25, 'Lizenz vor dem Trainingstag abgelaufen → Entwurf auf Assistent/in (14,25 €)');
    [$st] = $call($other, 'PUT', '/trainer-profile', ['qualification' => 'license', 'license_valid_until' => '2030-12-31']);
    $q1 = EVG_Trainings::find_settlement($other, 2024, 1, $turnen);
    $q1a = EVG_Trainings::find_settlement($other, 2024, 1, $turnen, 1);
    $check($st === 200 && (float)$q1['total_amount'] === 19.5, 'Gültige Lizenz → Entwurf auf 13 € (19,50 €)');
    $check((float)$q1a['total_amount'] === $archive_before, 'Archiv-Abrechnung bleibt unverändert');
    [$st, $pr] = $call($other, 'PUT', '/trainer-profile', ['qualification' => 'none', 'license_no' => 'X-1', 'license_valid_until' => '2030-12-31']);
    $q1 = EVG_Trainings::find_settlement($other, 2024, 1, $turnen);
    $check($st === 200 && $pr['license_no'] === '' && $pr['license_valid_until'] === null && (float)$q1['total_amount'] === 9.75, 'Ohne Lizenz: Lizenzangaben geleert, Entwurf 6,50 €');

    // ── Rollen & Rechte (Rollen.md) ─────────────────────────────────────────
    $co = $mk('coleiter'); $neu = $mk('neu');
    [$all, $vis] = EVG_Roles::member_scope($head);
    $check(!$all && $vis === ['G1'], 'Abteilungsleiter sieht alle Gruppen seiner Abteilung');
    [$all, $vis] = EVG_Roles::member_scope($neu);
    $check(!$all && $vis === [], 'Mitglied ohne Rolle sieht keine Mitglieder');
    $r = EVG_Roles::grant($head, $co, 'co_head', ['G1']);
    $check(is_wp_error($r) && $r->get_error_code() === 'evg_role', 'Co-AL gibt es nicht mehr je Gruppe');
    $check(EVG_Roles::change_co_head($head, $co, [$turnen], true) === [$turnen] && EVG_Roles::co_head_departments($co) === [$turnen], 'AL ernennt Co-AL für seine Abteilung');
    $r = EVG_Roles::change_co_head($head, $co, [$handball], true);
    $check(is_wp_error($r) && $r->get_error_code() === 'evg_role_forbidden', 'AL kann keinen Co-AL in fremder Abteilung ernennen');
    $r = EVG_Roles::change_co_head($co, $neu, [$turnen], true);
    $check(is_wp_error($r) && $r->get_error_code() === 'evg_role_forbidden', 'Co-AL kann keine Co-AL ernennen');
    $r = EVG_Roles::change_head($co, $co, [$turnen], false);
    $check(is_wp_error($r) && in_array($head, EVG_Roles::heads_of($turnen), true), 'Co-AL kann den AL nicht absetzen');
    $check(EVG_Roles::grant($co, $neu, 'trainer', ['G1']) === ['G1'] && EVG_Roles::is_trainer($neu), 'Co-AL ernennt Übungsleiter in seiner Abteilung');
    $check(EVG_Roles::revoke($co, $neu, 'trainer', ['G1']) === ['G1'] && EVG_Roles::grant($co, $neu, 'trainer', ['G1']) === ['G1'], 'Co-AL entzieht und vergibt Übungsleiter');
    $r = EVG_Roles::change_co_head($co, $co, [$turnen], false);
    $check(is_wp_error($r) && $r->get_error_code() === 'evg_role_self', 'Eigene Leitungsrolle nicht selbst entziehen');
    $check(EVG_Roles::can_manage($co) && EVG_Roles::grantable($co)['co_head'] === [] && in_array('G1', EVG_Roles::grantable($co)['trainer'], true), 'Co-AL verwaltet Rechte, aber nur Übungsleiter');
    [$all, $vis] = EVG_Roles::member_scope($co);
    $check(!$all && $vis === ['G1'], 'Co-AL sieht alle Gruppen der Abteilung');
    $sid_tu = (int)$wpdb->get_var($wpdb->prepare("SELECT settlement_id FROM " . EVG_Trainings::t('trainings') . " WHERE wp_user_id = %d AND group_ev_id = 'G1' LIMIT 1", $trainer));
    $sid_hb = (int)$wpdb->get_var($wpdb->prepare("SELECT settlement_id FROM " . EVG_Trainings::t('trainings') . " WHERE wp_user_id = %d AND group_ev_id = 'G2' LIMIT 1", $trainer));
    $s_tu = EVG_Trainings::settlement($sid_tu); $s_hb = EVG_Trainings::settlement($sid_hb);
    $check($s_tu && EVG_Roles::can_review_settlement($co, $s_tu) && in_array($co, EVG_Roles::settlement_reviewers($s_tu), true), 'Co-AL prüft Abrechnungen der Abteilung und wird benachrichtigt');
    $check($s_hb && !EVG_Roles::can_review_settlement($co, $s_hb), 'Co-AL prüft keine Abrechnungen fremder Abteilungen');
    $check(EVG_Roles::can_review_settlement($head, $s_tu) && !EVG_Roles::can_review_settlement($trainer, $s_tu), 'AL prüft weiterhin, eigene nie');
    $keys = array_column(EVG_Roles::my_roles($trainer), 'key');
    $check(in_array('trainer', $keys, true) && in_array('head', $keys, true), 'Meine Rollen listet alle Rollen');
    $cr = array_values(array_filter(EVG_Roles::my_roles($co), fn($r) => $r['key'] === 'co_head'));
    $check($cr && $cr[0]['departments'][0]['id'] === $turnen && $cr[0]['groups'][0]['group_id'] === 'G1', 'Meine Rollen zeigt Co-AL mit Abteilung und Gruppen');
    $contacts = array_column(EVG_Roles::contacts($neu), 'user_id');
    sort($contacts); $exp = [$head, $co]; sort($exp);
    $check($contacts === $exp, 'Ansprechpartner eines ÜL sind AL und Co-AL der Abteilung');
    $contacts = array_column(EVG_Roles::contacts($co), 'user_id');
    $check($contacts === [$head], 'Ansprechpartner eines Co-AL ist der Abteilungsleiter');
    [$st, $me] = $call($co, 'GET', '/me');
    $check($st === 200 && $me['can_approve_hours'] === true && $me['allowed_group_ids'] === ['G1'] && in_array('co_head', $me['roles'], true) && $me['can_manage_roles'] === true, '/me leitet alte Felder aus Rollen ab');
    $check(EVG_Trainings::is_trainer($head) && in_array('G1', EVG_Trainings::trainer_group_ids($head), true), 'AL darf Trainings für Gruppen seiner Abteilung erfassen');
    $check(in_array('G1', EVG_Trainings::trainer_group_ids($co), true) && $me['is_uebungsleiter'] === true, 'Co-AL darf Trainings für die Abteilung erfassen');
    $check(in_array($turnen, EVG_Trainings::head_departments($co), true), 'Co-AL sieht die Abteilung im Backend');
    // Offene Aufgaben (Badge)
    $sub = (int)$wpdb->get_var("SELECT COUNT(*) FROM " . EVG_Trainings::t('settlements') . " WHERE status = 'submitted' AND department_id = " . (int)$turnen);
    $ot = EVG_Roles::open_tasks($co);
    $check($ot['settlements'] === $sub && $ot['total'] === $sub + $ot['group_requests'], 'Offene Aufgaben: eingereichte Abrechnungen der Abteilung');
    $check(isset($me['open_tasks']['total']), '/me liefert offene Aufgaben');
    [$st, $ov] = $call($co, 'GET', '/roles/manage');
    $dep = $ov['departments'][0] ?? [];
    $check($st === 200 && count($ov['departments']) === 1 && $dep['id'] === $turnen && $dep['can_grant_co_head'] === false && in_array($co, array_column($dep['co_heads'], 'user_id'), true) && $dep['groups'][0]['can_grant'] === ['trainer'], 'Rechte verwalten (Co-AL): Abteilung mit Co-Leitung, nur ÜL vergebbar');
    [$st, $ov] = $call($head, 'GET', '/roles/manage');
    $check($st === 200 && $ov['departments'][0]['can_grant_co_head'] === true, 'Rechte verwalten (AL): Co-AL vergebbar');
    [$st, $res] = $call($head, 'POST', '/roles', ['user_id' => $neu, 'role' => 'co_head', 'group_ids' => ['G1']]);
    $check($st === 400 && ($res['code'] ?? '') === 'evg_app_outdated', 'Alte App (Co-AL je Gruppe) bekommt Hinweis zum Aktualisieren');
    [$st, $res] = $call($head, 'POST', '/roles/revoke', ['user_id' => $co, 'role' => 'co_head', 'department_ids' => [$turnen]]);
    $check($st === 200 && $res['changed'] === [$turnen] && !EVG_Roles::can_review_settlement($co, $s_tu), 'Entzogene Rolle wirkt sofort');
    $check(!in_array('G1', EVG_Trainings::trainer_group_ids($co), true), 'Nach Entzug keine Trainings mehr für die Abteilung');
    // Migration vom alten Modell
    $wpdb->insert(EVG_Roles::t(), ['wp_user_id' => $co, 'role' => 'co_head', 'group_ev_id' => 'G1', 'granted_by' => $head, 'granted_at' => current_time('mysql')]);
    $wpdb->insert(EVG_Roles::t(), ['wp_user_id' => $head, 'role' => 'co_head', 'group_ev_id' => 'G1', 'granted_by' => $head, 'granted_at' => current_time('mysql')]);
    EVG_Roles::migrate_co_heads();
    $check(EVG_Roles::co_heads_of($turnen) === [$co] && !(int)$wpdb->get_var("SELECT COUNT(*) FROM " . EVG_Roles::t() . " WHERE role = 'co_head'"), 'Migration: Co-AL je Gruppe → je Abteilung, AL ohne Doppel-Eintrag');
    EVG_Roles::change_co_head($head, $co, [$turnen], false);
    $board = $mk('vorstand'); get_userdata($board)->add_cap('evg_board');
    $r = EVG_Roles::change_head($head, $neu, [$handball], true);
    $check(is_wp_error($r) && $r->get_error_code() === 'evg_role_forbidden', 'Nur der Vorstand ernennt Abteilungsleiter');
    $check(EVG_Roles::change_head($board, $neu, [$handball], true) === [$handball] && EVG_Roles::head_departments($neu) === [$handball] && in_array('G2', EVG_Roles::member_scope($neu)[1], true), 'Vorstand ernennt Abteilungsleiter, der sieht sofort die Gruppen');
    [$st, $ov] = $call($board, 'GET', '/roles/manage');
    $check($st === 200 && $ov['can_grant_head'] === true && in_array($handball, array_column($ov['departments'], 'id'), true), 'Vorstand sieht alle Abteilungen in Rechte verwalten');
    [$st, $res] = $call($board, 'POST', '/roles/revoke', ['user_id' => $neu, 'role' => 'head', 'department_ids' => [$handball]]);
    $check($st === 200 && $res['changed'] === [$handball] && EVG_Roles::head_departments($neu) === [], 'Vorstand beruft Abteilungsleiter per API ab');
    if ($st !== 200 || $res['changed'] !== [$handball]) WP_CLI::line('# ' . $st . ' ' . wp_json_encode($res['changed'] ?? $res));
    [$st, $res] = $call($head, 'POST', '/roles', ['user_id' => $neu, 'role' => 'head', 'department_ids' => [$turnen]]);
    if ($st !== 403) WP_CLI::line('# ' . $st . ' ' . wp_json_encode($res));
    $check($st === 403, 'AL kann per API keinen Abteilungsleiter ernennen');
} catch (Throwable $e) {
    $fails++;
    WP_CLI::line('not ok - Ausnahme: ' . $e->getMessage() . ' @' . $e->getLine());
} finally {
    $wpdb->prefix = $original_prefix;
    foreach ($tables as $t) $wpdb->query("DROP TABLE IF EXISTS {$prefix}{$t}");
    foreach ($users as $u) wp_delete_user($u);
}
WP_CLI::line("{$checks} Prüfungen, {$fails} Fehler");
if ($fails) WP_CLI::error('Tests fehlgeschlagen.');
WP_CLI::success('Alle Tests bestanden.');
