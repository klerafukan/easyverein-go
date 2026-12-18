<?php
/**
 * EVG_Trainings_Admin – Backend „Übungsleiter“: Abrechnungen (Prüfen, Auszahlen, CSV),
 * Abteilungen, Stundensätze, Einstellungen und Profilfelder am WP-Benutzer.
 */
if (!defined('ABSPATH')) { exit; }

class EVG_Trainings_Admin {

    const MENU = 'evg-settlements';

    public function __construct() {
        add_action('admin_menu', [$this, 'menu'], 30);
        foreach (['settlement_action', 'settlement_csv', 'departments_save', 'departments_migrate', 'rates_save', 'trainings_settings_save'] as $a) {
            add_action('admin_post_evg_' . $a, [$this, $a]);
        }
        add_action('show_user_profile', [$this, 'profile_fields']);
        add_action('edit_user_profile', [$this, 'profile_fields']);
        add_action('personal_options_update', [$this, 'save_profile_fields']);
        add_action('edit_user_profile_update', [$this, 'save_profile_fields']);
    }

    private static function can_open($uid) {
        return EVG_Trainings::is_cashier($uid) || EVG_Trainings::can_review($uid);
    }

    public function menu() {
        $uid = get_current_user_id();
        if (!self::can_open($uid)) return;
        add_menu_page('Übungsleiter', 'Übungsleiter', 'read', self::MENU, [$this, 'settlements_page'], 'dashicons-clipboard', 59);
        add_submenu_page(self::MENU, 'Abrechnungen', 'Abrechnungen', 'read', self::MENU, [$this, 'settlements_page']);
        add_submenu_page(self::MENU, 'Abteilungen', 'Abteilungen', 'manage_options', 'evg-departments', [$this, 'departments_page']);
        add_submenu_page(self::MENU, 'Stundensätze', 'Stundensätze', 'manage_options', 'evg-trainer-rates', [$this, 'rates_page']);
        add_submenu_page(self::MENU, 'Einstellungen', 'Einstellungen', 'manage_options', 'evg-trainings-settings', [$this, 'settings_page']);
    }

    private static function money($v) { return number_format((float)$v, 2, ',', '.') . ' €'; }
    private static function num($v) { return number_format((float)$v, 2, ',', '.'); }
    private static function date_de($d) { return $d ? date_i18n('d.m.Y', strtotime($d)) : '–'; }

    private static function notice() {
        if (!empty($_GET['evg_msg'])) {
            $cls = !empty($_GET['evg_err']) ? 'notice-error' : 'notice-success';
            echo '<div class="notice ' . $cls . ' is-dismissible"><p>' . esc_html(wp_unslash($_GET['evg_msg'])) . '</p></div>';
        }
    }

    private static function back($page, $msg, $err = false, array $args = []) {
        wp_safe_redirect(add_query_arg(array_merge(['page' => $page, 'evg_msg' => rawurlencode($msg), 'evg_err' => $err ? 1 : null], $args), admin_url('admin.php')));
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Abrechnungen
    // ─────────────────────────────────────────────────────────────────────────

    /** Abteilungen, deren Abrechnungen jemand sehen darf. Kassier: alle (aber keine Entwürfe). */
    private static function visible_departments($uid) {
        if (EVG_Trainings::is_cashier($uid)) return array_keys(EVG_Trainings::departments());
        return EVG_Trainings::head_departments($uid);
    }

    private static function filters() {
        $year = isset($_GET['year']) ? absint($_GET['year']) : (int)current_time('Y');
        $quarter = isset($_GET['quarter']) ? absint($_GET['quarter']) : 0;
        $dept = isset($_GET['department']) ? absint($_GET['department']) : 0;
        $status = isset($_GET['status']) ? sanitize_key($_GET['status']) : '';
        if ($status === '') {
            $uid = get_current_user_id();
            $status = EVG_Trainings::can_review($uid) && !EVG_Trainings::is_admin($uid) ? 'submitted' : (EVG_Trainings::is_cashier($uid) ? 'approved' : 'submitted');
        }
        return compact('year', 'quarter', 'dept', 'status');
    }

    private static function query(array $f) {
        global $wpdb;
        $uid = get_current_user_id();
        $depts = self::visible_departments($uid);
        if (!$depts) return [];
        $where = $wpdb->prepare('department_id IN (' . implode(',', array_fill(0, count($depts), '%d')) . ") AND status <> 'draft' AND year = %d", ...array_merge($depts, [$f['year']]));
        if ($f['quarter']) $where .= $wpdb->prepare(' AND quarter = %d', $f['quarter']);
        if ($f['dept']) $where .= $wpdb->prepare(' AND department_id = %d', $f['dept']);
        if ($f['status'] !== 'all' && isset(EVG_Trainings::STATUS_LABELS[$f['status']])) $where .= $wpdb->prepare(' AND status = %s', $f['status']);
        return (array)$wpdb->get_results("SELECT * FROM " . EVG_Trainings::t('settlements') . " WHERE {$where} ORDER BY quarter, department_id, snap_name", ARRAY_A);
    }

    public function settlements_page() {
        $uid = get_current_user_id();
        if (!self::can_open($uid)) wp_die('Kein Zugriff.');
        if (!empty($_GET['id'])) { $this->settlement_detail((int)$_GET['id']); return; }
        $f = self::filters();
        $rows = self::query($f);
        $depts = EVG_Trainings::departments();
        $cashier = EVG_Trainings::is_cashier($uid);
        $heads = EVG_Trainings::head_departments($uid);
        echo '<div class="wrap"><h1>Übungsleiter-Abrechnungen</h1>';
        self::notice();
        echo '<form method="get"><input type="hidden" name="page" value="' . self::MENU . '">';
        echo '<select name="year">';
        for ($y = (int)current_time('Y'); $y >= 2025; $y--) echo '<option value="' . $y . '"' . selected($f['year'], $y, false) . '>' . $y . '</option>';
        echo '</select> <select name="quarter"><option value="0">Alle Quartale</option>';
        for ($q = 1; $q <= 4; $q++) echo '<option value="' . $q . '"' . selected($f['quarter'], $q, false) . '>Q' . $q . '</option>';
        echo '</select> <select name="department"><option value="0">Alle Abteilungen</option>';
        foreach (self::visible_departments($uid) as $d) echo '<option value="' . $d . '"' . selected($f['dept'], $d, false) . '>' . esc_html($depts[$d] ?? $d) . '</option>';
        echo '</select> <select name="status">';
        foreach (['submitted', 'approved', 'paid', 'rejected', 'all'] as $s) echo '<option value="' . $s . '"' . selected($f['status'], $s, false) . '>' . esc_html(EVG_Trainings::STATUS_LABELS[$s] ?? 'Alle') . '</option>';
        echo '</select> <button class="button">Filtern</button></form>';

        if (!$rows) { echo '<p>Keine Abrechnungen für diesen Filter.</p></div>'; return; }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('evg_settlement_action');
        echo '<input type="hidden" name="action" value="evg_settlement_action"><input type="hidden" name="back" value="' . esc_attr(wp_unslash($_SERVER['QUERY_STRING'] ?? '')) . '">';
        echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" onclick="document.querySelectorAll(\'.evg-sel\').forEach(c=>c.checked=this.checked)"></td><th>Zeitraum</th><th>Name</th><th>Abteilung</th><th>IBAN</th><th>Qualifikation</th><th>Trainings</th><th>Stunden</th><th>Betrag</th><th>Status</th><th>Eingereicht</th><th>Geprüft</th></tr></thead><tbody>';
        $sum = 0.0;
        foreach ($rows as $s) {
            $sum += (float)$s['total_amount'];
            $iban = $cashier && $s['snap_iban_enc'] ? self::format_iban(EVG_Trainings::decrypt($s['snap_iban_enc'])) : EVG_Trainings::mask_iban_last4($s['snap_iban_last4']);
            $reviewer = $s['reviewed_by'] ? get_userdata((int)$s['reviewed_by']) : null;
            echo '<tr><th class="check-column"><input type="checkbox" class="evg-sel" name="ids[]" value="' . (int)$s['id'] . '"></th>';
            echo '<td><a href="' . esc_url(admin_url('admin.php?page=' . self::MENU . '&id=' . (int)$s['id'])) . '">Q' . (int)$s['quarter'] . ' ' . (int)$s['year'] . '</a>' . ($s['is_legacy'] ? ' <small>(Alt)</small>' : '') . '</td>';
            echo '<td>' . esc_html($s['snap_name']) . '</td><td>' . esc_html($depts[(int)$s['department_id']] ?? '') . '</td>';
            echo '<td><code>' . esc_html($iban) . '</code>' . ($s['snap_bank'] ? '<br><small>' . esc_html($s['snap_bank']) . '</small>' : '') . '</td>';
            echo '<td>' . esc_html(EVG_Trainings::LEVELS[$s['snap_qualification']] ?? '') . ($s['snap_license_no'] ? '<br><small>' . esc_html($s['snap_license_no']) . '</small>' : '') . '</td>';
            echo '<td>' . (int)$s['total_trainings'] . '</td><td>' . self::num($s['total_hours']) . '</td><td>' . self::money($s['total_amount']) . ((float)$s['bonus_amount'] > 0 ? '<br><small>+ ' . self::money($s['bonus_amount']) . ' ' . esc_html($s['bonus_label']) . ' (Abteilung)</small>' : '') . '</td>';
            echo '<td>' . esc_html(EVG_Trainings::STATUS_LABELS[$s['status']] ?? $s['status']) . ($s['paid_at'] ? '<br><small>' . self::date_de($s['paid_at']) . '</small>' : '') . '</td>';
            echo '<td>' . self::date_de($s['submitted_at']) . '</td><td>' . ($reviewer ? esc_html($reviewer->display_name) . '<br><small>' . self::date_de($s['reviewed_at']) . '</small>' : '–') . '</td></tr>';
        }
        echo '</tbody><tfoot><tr><td></td><th colspan="7">Summe</th><th>' . self::money($sum) . '</th><td colspan="3"></td></tr></tfoot></table><p>';
        if ($heads) echo '<button class="button button-primary" name="do" value="approve">Markierte genehmigen</button> ';
        if ($cashier) echo '<button class="button" name="do" value="pay" onclick="return confirm(\'Markierte als ausgezahlt markieren?\')">Markierte als ausgezahlt markieren</button> ';
        echo '</p></form>';
        if ($cashier) {
            $csv = wp_nonce_url(add_query_arg(['action' => 'evg_settlement_csv', 'year' => $f['year'], 'quarter' => $f['quarter'], 'department' => $f['dept'], 'status' => $f['status']], admin_url('admin-post.php')), 'evg_settlement_csv');
            echo '<p><a class="button" href="' . esc_url($csv) . '">CSV exportieren (mit IBAN)</a></p>';
        }
        echo '</div>';
    }

    private static function format_iban($iban) {
        return trim(chunk_split($iban, 4, ' '));
    }

    private function settlement_detail($id) {
        global $wpdb;
        $uid = get_current_user_id();
        $s = EVG_Trainings::settlement($id);
        if (!$s || $s['status'] === 'draft' || !in_array((int)$s['department_id'], self::visible_departments($uid), true)) wp_die('Abrechnung nicht gefunden.');
        $cashier = EVG_Trainings::is_cashier($uid);
        $head = in_array((int)$s['department_id'], EVG_Trainings::head_departments($uid), true);
        $names = $head || EVG_Trainings::is_admin($uid); // Kassier sieht nur Anzahlen
        $rows = (array)$wpdb->get_results($wpdb->prepare("SELECT * FROM " . EVG_Trainings::t('trainings') . " WHERE settlement_id = %d ORDER BY training_date, start_time, id", $id), ARRAY_A);
        $trainings = EVG_Trainings_Api::format_trainings($rows, $names);
        $iban = $cashier && $s['snap_iban_enc'] ? self::format_iban(EVG_Trainings::decrypt($s['snap_iban_enc'])) : EVG_Trainings::mask_iban_last4($s['snap_iban_last4']);
        echo '<div class="wrap"><h1>Abrechnung Q' . (int)$s['quarter'] . ' ' . (int)$s['year'] . ' – ' . esc_html($s['snap_name']) . '</h1>';
        self::notice();
        echo '<p><a href="' . esc_url(admin_url('admin.php?page=' . self::MENU)) . '">← Zur Übersicht</a></p>';
        echo '<table class="form-table"><tr><th>Abteilung</th><td>' . esc_html(EVG_Trainings::department_name($s['department_id'])) . '</td></tr>';
        echo '<tr><th>Status</th><td>' . esc_html(EVG_Trainings::STATUS_LABELS[$s['status']] ?? $s['status']) . ($s['review_note'] ? '<br><em>' . esc_html($s['review_note']) . '</em>' : '') . '</td></tr>';
        echo '<tr><th>IBAN / Bank</th><td><code>' . esc_html($iban) . '</code> ' . esc_html(trim(($s['snap_bic'] ?? '') . ' ' . ($s['snap_bank'] ?? ''))) . '</td></tr>';
        echo '<tr><th>Höchstqualifikation</th><td>' . esc_html(EVG_Trainings::LEVELS[$s['snap_qualification']] ?? '–') . ($s['snap_license_no'] ? ', Lizenz ' . esc_html($s['snap_license_no']) : '') . ($s['snap_license_valid_until'] ? ', gültig bis ' . self::date_de($s['snap_license_valid_until']) : '') . '</td></tr>';
        echo '<tr><th>Bestätigt</th><td>' . ($s['confirmed_at'] ? self::date_de($s['confirmed_at']) . ' ' . esc_html(substr($s['confirmed_at'], 11, 5)) . '<br><small>' . esc_html($s['snap_tax_notice']) . '</small>' : '–') . '</td></tr></table>';
        echo '<table class="widefat striped"><thead><tr><th>Datum</th><th>Gruppe</th><th>Zeit</th><th>Dauer</th><th>Qualifikation</th><th>Satz</th><th>Honorar</th><th>Anwesend</th>' . ($names ? '<th>Teilnehmer</th>' : '') . '<th>Notiz</th></tr></thead><tbody>';
        foreach ($trainings as $t) {
            $who = '';
            if ($names) {
                $who = implode(', ', array_map(fn($a) => esc_html($a['display_name']) . ($a['guest_name'] !== null ? ' <em>(Gast)</em>' : (!$a['is_group_member'] ? ' <em>(andere Gruppe)</em>' : '')), $t['attendance'] ?? []));
            }
            echo '<tr><td>' . self::date_de($t['training_date']) . '</td><td>' . esc_html($t['group_name']) . '</td><td>' . esc_html($t['start_time'] ? $t['start_time'] . '–' . $t['end_time'] : '–') . '</td>';
            echo '<td>' . self::num($t['hours']) . ' h</td><td>' . esc_html(EVG_Trainings::LEVELS[$t['qualification_key']] ?? '') . '</td><td>' . ($t['hourly_rate'] !== null ? self::money($t['hourly_rate']) : '–') . '</td><td>' . ($t['amount'] !== null ? self::money($t['amount']) : '–') . '</td>';
            echo '<td>' . ($t['without_attendance'] ? '<em>ohne Anwesenheit</em>' : (int)$t['attendance_count']) . '</td>' . ($names ? '<td>' . $who . '</td>' : '') . '<td>' . esc_html((string)$t['note']) . '</td></tr>';
        }
        echo '</tbody><tfoot><tr><th colspan="3">Gesamt</th><th>' . self::num($s['total_hours']) . ' h</th><th colspan="2"></th><th>' . self::money($s['total_amount']) . '</th><td colspan="' . ($names ? 3 : 2) . '"></td></tr></tfoot></table>';
        if ((float)$s['bonus_amount'] > 0) {
            echo '<p><strong>' . esc_html($s['bonus_label']) . ' (zahlt die Abteilung):</strong> ' . self::num($s['bonus_hours']) . ' h = ' . self::money($s['bonus_amount']) . '. Nicht im Honorar enthalten; geht nach der Genehmigung als Zusatzabrechnung an die Abteilungskasse.</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:1em">';
        wp_nonce_field('evg_settlement_action');
        echo '<input type="hidden" name="action" value="evg_settlement_action"><input type="hidden" name="ids[]" value="' . (int)$id . '"><input type="hidden" name="back" value="page=' . self::MENU . '&id=' . (int)$id . '">';
        if ($head && $s['status'] === 'submitted' && (int)$s['wp_user_id'] !== $uid) {
            echo '<button class="button button-primary" name="do" value="approve">Genehmigen</button> ';
            echo '<input type="text" name="note" placeholder="Grund für Zurückweisung" style="width:300px"> <button class="button" name="do" value="reject">Zurückweisen</button> ';
        }
        if ($cashier && $s['status'] === 'approved') echo '<button class="button button-primary" name="do" value="pay">Als ausgezahlt markieren</button>';
        echo '</form></div>';
    }

    public function settlement_action() {
        check_admin_referer('evg_settlement_action');
        $uid = get_current_user_id();
        $do = sanitize_key($_POST['do'] ?? '');
        $ids = array_filter(array_map('absint', (array)($_POST['ids'] ?? [])));
        parse_str((string)wp_unslash($_POST['back'] ?? ''), $back);
        $back = array_intersect_key($back, array_flip(['year', 'quarter', 'department', 'status', 'id']));
        if (!$ids) self::back(self::MENU, 'Keine Abrechnung ausgewählt.', true, $back);
        $ok = 0; $errors = [];
        foreach ($ids as $id) {
            $r = $do === 'pay' ? EVG_Trainings::mark_paid($id, $uid)
                : EVG_Trainings::review($id, $uid, $do, sanitize_textarea_field(wp_unslash($_POST['note'] ?? '')));
            if (is_wp_error($r)) $errors[] = $r->get_error_message(); else $ok++;
        }
        $verb = ['approve' => 'genehmigt', 'reject' => 'zurückgewiesen', 'pay' => 'als ausgezahlt markiert'][$do] ?? 'bearbeitet';
        $msg = $ok . ' Abrechnung(en) ' . $verb . '.' . ($errors ? ' ' . implode(' ', array_unique($errors)) : '');
        self::back(self::MENU, $msg, (bool)$errors && !$ok, $back);
    }

    public function settlement_csv() {
        check_admin_referer('evg_settlement_csv');
        if (!EVG_Trainings::is_cashier(get_current_user_id())) wp_die('Nur Kassier oder Administrator.');
        $f = self::filters();
        $rows = self::query($f);
        $depts = EVG_Trainings::departments();
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="uebungsleiter-' . $f['year'] . ($f['quarter'] ? '-q' . $f['quarter'] : '') . '.csv"');
        echo "\xEF\xBB\xBF";
        $fp = fopen('php://output', 'w');
        fputcsv($fp, ['Jahr', 'Quartal', 'Name', 'Abteilung', 'IBAN', 'BIC', 'Bank', 'Qualifikation', 'Lizenz-Nr.', 'Trainings', 'Stunden', 'Betrag', 'Zusatzvergütung (Abteilung)', 'Status', 'Eingereicht', 'Genehmigt', 'Ausgezahlt'], ';');
        foreach ($rows as $s) {
            fputcsv($fp, [
                $s['year'], 'Q' . $s['quarter'], $s['snap_name'], $depts[(int)$s['department_id']] ?? '',
                $s['snap_iban_enc'] ? EVG_Trainings::decrypt($s['snap_iban_enc']) : '', $s['snap_bic'], $s['snap_bank'],
                EVG_Trainings::LEVELS[$s['snap_qualification']] ?? '', $s['snap_license_no'],
                $s['total_trainings'], self::num($s['total_hours']), number_format((float)$s['total_amount'], 2, ',', ''),
                (float)$s['bonus_amount'] > 0 ? number_format((float)$s['bonus_amount'], 2, ',', '') . ' (' . $s['bonus_label'] . ')' : '',
                EVG_Trainings::STATUS_LABELS[$s['status']] ?? $s['status'], self::date_de($s['submitted_at']),
                self::date_de($s['reviewed_at']), self::date_de($s['paid_at']),
            ], ';');
        }
        fclose($fp);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Abteilungen
    // ─────────────────────────────────────────────────────────────────────────

    public function departments_page() {
        global $wpdb;
        if (!current_user_can('manage_options')) wp_die('Kein Zugriff.');
        $depts = (array)$wpdb->get_results("SELECT * FROM " . EVG_Trainings::t('departments') . " ORDER BY name", ARRAY_A);
        $heads = [];
        foreach ((array)$wpdb->get_results("SELECT * FROM " . EVG_Trainings::t('department_heads'), ARRAY_A) as $h) $heads[(int)$h['department_id']][] = (int)$h['wp_user_id'];
        $co_heads = [];
        foreach ((array)$wpdb->get_results("SELECT * FROM " . EVG_Roles::t_co(), ARRAY_A) as $h) $co_heads[(int)$h['department_id']][] = (int)$h['wp_user_id'];
        $assigned = [];
        foreach ((array)$wpdb->get_results("SELECT * FROM " . EVG_Trainings::t('department_groups'), ARRAY_A) as $g) $assigned[(string)$g['group_ev_id']] = (int)$g['department_id'];
        $suggested = EVG_Trainings::suggested_department_groups();
        $groups = (array)$wpdb->get_results("SELECT group_id, COALESCE(NULLIF(name,''), group_id) AS name FROM {$wpdb->prefix}evg_groups ORDER BY name", ARRAY_A);
        $users = get_users(['orderby' => 'display_name', 'fields' => ['ID', 'display_name']]);
        $open = array_filter($groups, fn($g) => !isset($assigned[(string)$g['group_id']]) && isset($suggested[(string)$g['group_id']]));

        echo '<div class="wrap"><h1>Abteilungen</h1>';
        self::notice();
        self::departments_overview($depts, $heads, $groups, $assigned);
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('evg_departments_save');
        echo '<input type="hidden" name="action" value="evg_departments_save">';
        echo '<h2>Abteilungen und Abteilungsleiter</h2><table class="widefat striped" style="max-width:900px"><thead><tr><th>Name</th><th>Aktiv</th><th>Abteilungsleiter (Strg/⌘ für mehrere)</th><th>Co-Abteilungsleiter</th></tr></thead><tbody>';
        foreach ($depts as $d) {
            $id = (int)$d['id'];
            echo '<tr><td><input type="text" name="dept[' . $id . '][name]" value="' . esc_attr($d['name']) . '"></td><td><input type="checkbox" name="dept[' . $id . '][active]" value="1"' . checked($d['active'], 1, false) . '></td><td><select multiple size="4" name="dept[' . $id . '][heads][]" style="min-width:300px">';
            foreach ($users as $u) echo '<option value="' . (int)$u->ID . '"' . selected(in_array((int)$u->ID, $heads[$id] ?? [], true), true, false) . '>' . esc_html($u->display_name) . '</option>';
            echo '</select></td><td><select multiple size="4" name="dept[' . $id . '][co_heads][]" style="min-width:240px">';
            foreach ($users as $u) echo '<option value="' . (int)$u->ID . '"' . selected(in_array((int)$u->ID, $co_heads[$id] ?? [], true), true, false) . '>' . esc_html($u->display_name) . '</option>';
            echo '</select></td></tr>';
        }
        echo '<tr><td colspan="4">Neue Abteilung: <input type="text" name="new_department" placeholder="Name"></td></tr></tbody></table>';

        echo '<h2 id="evg-dg">Gruppen → Abteilung</h2><p>Nur Gruppen mit Abteilung können für Trainings verwendet werden. Abteilungsleiter sehen und leiten alle Gruppen ihrer Abteilung. Vorschläge aus dem Kürzel des Gruppennamens sind vorausgewählt und gelten erst nach dem Speichern' . ($open ? ' (<strong>' . count($open) . ' offene Vorschläge</strong>)' : '') . '.</p>';
        echo '<p>Wird eine Gruppe verschoben, bleiben bereits erfasste Trainings in der Abrechnung der bisherigen Abteilung; neue Trainings zählen zur neuen.</p>';
        echo '<p style="display:flex;gap:12px;flex-wrap:wrap;align-items:center"><label>Gruppe suchen <input type="search" id="evg-dg-q"></label> <label>Abteilung <select id="evg-dg-f"><option value="">alle</option><option value="0">– keine –</option>';
        foreach ($depts as $d) echo '<option value="' . (int)$d['id'] . '">' . esc_html($d['name']) . '</option>';
        echo '</select></label> <span>Markierte (<strong id="evg-dg-n">0</strong>) verschieben nach <select id="evg-dg-to"><option value="0">– keine –</option>';
        foreach ($depts as $d) echo '<option value="' . (int)$d['id'] . '">' . esc_html($d['name']) . '</option>';
        echo '</select> <button type="button" class="button" id="evg-dg-move">Übernehmen</button></span></p>';
        echo '<table class="widefat striped" style="max-width:900px"><thead><tr><td class="check-column"><input type="checkbox" id="evg-dg-all" aria-label="Alle sichtbaren markieren"></td><th>Gruppe</th><th>Abteilung</th></tr></thead><tbody>';
        foreach ($groups as $g) {
            $gid = (string)$g['group_id'];
            $cur = $assigned[$gid] ?? ($suggested[$gid] ?? 0);
            $hint = !isset($assigned[$gid]) && isset($suggested[$gid]) ? ' <em>Vorschlag</em>' : '';
            echo '<tr data-evg-dg="' . esc_attr(mb_strtolower($g['name'] . ' ' . $gid)) . '"><th class="check-column"><input type="checkbox" class="evg-dg-pick" aria-label="' . esc_attr($g['name']) . ' markieren"></th><td>' . esc_html($g['name']) . ' <small>(' . esc_html($gid) . ')</small></td><td><select name="group[' . esc_attr($gid) . ']"><option value="0">– keine –</option>';
            foreach ($depts as $d) echo '<option value="' . (int)$d['id'] . '"' . selected($cur, (int)$d['id'], false) . '>' . esc_html($d['name']) . '</option>';
            echo '</select>' . $hint . '</td></tr>';
        }
        echo '</tbody></table>';
        submit_button('Abteilungen und Zuordnung speichern');
        echo '</form>';
        ?>
<script>
(function () {
    var q = document.getElementById('evg-dg-q'), f = document.getElementById('evg-dg-f'), rows = [].slice.call(document.querySelectorAll('[data-evg-dg]'));
    var sel = function (r) { return r.querySelector('select'); }, pick = function (r) { return r.querySelector('.evg-dg-pick'); };
    var count = function () { document.getElementById('evg-dg-n').textContent = rows.filter(function (r) { return pick(r).checked; }).length; };
    var filter = function () {
        var t = q.value.toLowerCase(), d = f.value;
        rows.forEach(function (r) { r.hidden = (t && r.dataset.evgDg.indexOf(t) < 0) || (d !== '' && sel(r).value !== d); });
    };
    q.addEventListener('input', filter); f.addEventListener('change', filter);
    rows.forEach(function (r) { pick(r).addEventListener('change', count); sel(r).addEventListener('change', function () { r.style.background = '#fff8e5'; }); });
    document.getElementById('evg-dg-all').addEventListener('change', function () { var on = this.checked; rows.forEach(function (r) { if (!r.hidden) pick(r).checked = on; }); count(); });
    document.getElementById('evg-dg-move').addEventListener('click', function () {
        var to = document.getElementById('evg-dg-to').value;
        rows.forEach(function (r) { if (pick(r).checked) { sel(r).value = to; pick(r).checked = false; r.style.background = '#fff8e5'; } });
        document.getElementById('evg-dg-all').checked = false; count();
    });
    document.querySelectorAll('[data-evg-show-dept]').forEach(function (a) {
        a.addEventListener('click', function () { f.value = a.dataset.evgShowDept; q.value = ''; filter(); });
    });
})();
</script>
        <?php

        $old = $wpdb->prefix . 'evg_training_hours';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $old)) === $old) {
            $left = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$old} h LEFT JOIN " . EVG_Trainings::t('trainings') . " t ON t.legacy_id = h.id WHERE t.id IS NULL AND h.status IN ('pending','approved','paid')");
            echo '<h2>Alt-Einheiten übernehmen</h2><p>Einheiten aus der bisherigen Stundenerfassung: erfasste werden Trainings ohne Uhrzeit im Entwurf, freigegebene und ausgezahlte landen in einer Archiv-Abrechnung, abgelehnte werden nicht übernommen. Nur Einheiten, deren Gruppe einer Abteilung zugeordnet ist. Mehrfaches Ausführen ist unschädlich.</p>';
            echo '<p>Noch nicht übernommen: <strong>' . $left . '</strong></p>';
            if ($left) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                wp_nonce_field('evg_departments_migrate');
                echo '<input type="hidden" name="action" value="evg_departments_migrate">';
                submit_button('Alt-Einheiten jetzt übernehmen', 'secondary');
                echo '</form>';
            }
        }
        echo '</div>';
    }

    /** Übersicht: welche Gruppen gehören zu welcher Abteilung, wer leitet sie. */
    private static function departments_overview(array $depts, array $heads, array $groups, array $assigned) {
        $names = []; foreach ($groups as $g) $names[(string)$g['group_id']] = $g['name'];
        $by = []; foreach ($assigned as $gid => $d) if (isset($names[$gid])) $by[$d][] = $names[$gid];
        $none = array_diff_key($names, $assigned);
        echo '<h2>Übersicht</h2><div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:12px;max-width:1200px;margin-bottom:24px">';
        foreach ($depts as $d) {
            $id = (int)$d['id']; $list = $by[$id] ?? []; sort($list, SORT_NATURAL | SORT_FLAG_CASE);
            $hn = array_filter(array_map(function ($u) { $x = get_userdata($u); return $x ? $x->display_name : ''; }, $heads[$id] ?? []));
            echo '<div class="card" style="margin:0;max-width:none' . ($d['active'] ? '' : ';opacity:.6') . '"><h3 style="margin:.2em 0">' . esc_html($d['name']) . ($d['active'] ? '' : ' <small>(inaktiv)</small>') . '</h3>';
            echo '<p style="margin:.2em 0"><strong>Abteilungsleitung:</strong> ' . ($hn ? esc_html(implode(', ', $hn)) : '<em>niemand</em>') . '</p>';
            $cn = array_filter(array_map(function ($u) { $x = get_userdata($u); return $x ? $x->display_name : ''; }, EVG_Roles::co_heads_of($id)));
            if ($cn) echo '<p style="margin:.2em 0"><strong>Co-Leitung:</strong> ' . esc_html(implode(', ', $cn)) . '</p>';
            echo '<details><summary>' . count($list) . ' Gruppen</summary><ul style="margin:.4em 0 0 1.2em;list-style:disc">';
            foreach ($list as $n) echo '<li>' . esc_html($n) . '</li>';
            echo '</ul></details><p style="margin:.4em 0 0"><a href="#evg-dg" data-evg-show-dept="' . $id . '">Zuordnung bearbeiten</a></p></div>';
        }
        echo '<div class="card" style="margin:0;max-width:none"><h3 style="margin:.2em 0">Ohne Abteilung</h3><p style="margin:.2em 0">Beitrags-, Verwaltungs- und Passivgruppen gehören meist hierher.</p>';
        echo '<details><summary>' . count($none) . ' Gruppen</summary><ul style="margin:.4em 0 0 1.2em;list-style:disc">';
        $n2 = array_values($none); sort($n2, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($n2 as $n) echo '<li>' . esc_html($n) . '</li>';
        echo '</ul></details><p style="margin:.4em 0 0"><a href="#evg-dg" data-evg-show-dept="0">Zuordnung bearbeiten</a></p></div></div>';
    }

    public function departments_save() {
        global $wpdb;
        check_admin_referer('evg_departments_save');
        if (!current_user_can('manage_options')) wp_die('Kein Zugriff.');
        $valid_users = array_map('intval', get_users(['fields' => 'ID']));
        foreach ((array)($_POST['dept'] ?? []) as $id => $d) {
            $id = absint($id);
            $name = sanitize_text_field(wp_unslash($d['name'] ?? ''));
            if (!$id || $name === '') continue;
            $wpdb->update(EVG_Trainings::t('departments'), ['name' => mb_substr($name, 0, 100), 'active' => empty($d['active']) ? 0 : 1], ['id' => $id]);
            $wpdb->delete(EVG_Trainings::t('department_heads'), ['department_id' => $id]);
            foreach (array_unique(array_map('absint', (array)($d['heads'] ?? []))) as $u) {
                if (in_array($u, $valid_users, true)) $wpdb->insert(EVG_Trainings::t('department_heads'), ['department_id' => $id, 'wp_user_id' => $u]);
            }
            $want = array_values(array_intersect(array_unique(array_map('absint', (array)($d['co_heads'] ?? []))), $valid_users));
            $have = EVG_Roles::co_heads_of($id);
            if ($add = array_diff($want, $have)) foreach ($add as $u) EVG_Roles::change_co_head(get_current_user_id(), $u, [$id], true);
            if ($del = array_diff($have, $want)) foreach ($del as $u) EVG_Roles::change_co_head(get_current_user_id(), $u, [$id], false);
        }
        $new = sanitize_text_field(wp_unslash($_POST['new_department'] ?? ''));
        if ($new !== '') $wpdb->insert(EVG_Trainings::t('departments'), ['name' => mb_substr($new, 0, 100), 'active' => 1]);
        $dept_ids = array_keys(EVG_Trainings::departments());
        $group_ids = array_map('strval', (array)$wpdb->get_col("SELECT group_id FROM {$wpdb->prefix}evg_groups"));
        foreach ((array)($_POST['group'] ?? []) as $gid => $dept) {
            $gid = (string)wp_unslash($gid);
            $dept = absint($dept);
            if (!in_array($gid, $group_ids, true)) continue;
            if ($dept && in_array($dept, $dept_ids, true)) {
                $wpdb->replace(EVG_Trainings::t('department_groups'), ['group_ev_id' => $gid, 'department_id' => $dept]);
            } else {
                $wpdb->delete(EVG_Trainings::t('department_groups'), ['group_ev_id' => $gid]);
            }
        }
        self::back('evg-departments', 'Abteilungen gespeichert.');
    }

    public function departments_migrate() {
        check_admin_referer('evg_departments_migrate');
        if (!current_user_can('manage_options')) wp_die('Kein Zugriff.');
        $r = EVG_Trainings::migrate_legacy();
        self::back('evg-departments', sprintf('%d Alt-Einheiten übernommen. Ohne Abteilung: %d, Quartal bereits gesperrt: %d.', $r['migrated'], $r['skipped_no_department'], $r['skipped_locked']));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Stundensätze
    // ─────────────────────────────────────────────────────────────────────────

    public function rates_page() {
        if (!current_user_can('manage_options')) wp_die('Kein Zugriff.');
        echo '<div class="wrap"><h1>Stundensätze</h1>';
        self::notice();
        echo '<p>Maßgeblich ist der Satz, der am Trainingsdatum gilt. Eingereichte Abrechnungen behalten ihren Satz.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('evg_rates_save');
        echo '<input type="hidden" name="action" value="evg_rates_save"><table class="widefat striped" style="max-width:700px"><thead><tr><th>Stufe</th><th>Stundensatz</th><th>Gültig ab</th><th></th></tr></thead><tbody>';
        foreach (EVG_Trainings::rates() as $r) {
            echo '<tr><td>' . esc_html($r['label']) . '</td><td>' . self::money($r['hourly_rate']) . '</td><td>' . self::date_de($r['valid_from']) . '</td><td><button class="button-link-delete" name="delete" value="' . (int)$r['id'] . '" onclick="return confirm(\'Satz löschen?\')">Löschen</button></td></tr>';
        }
        echo '<tr><td><select name="key">';
        foreach (EVG_Trainings::LEVELS as $k => $l) echo '<option value="' . esc_attr($k) . '">' . esc_html($l) . '</option>';
        echo '</select></td><td><input type="number" step="0.01" min="0" name="rate" style="width:100px"> €</td><td><input type="date" name="valid_from"></td><td><button class="button button-primary" name="add" value="1">Hinzufügen</button></td></tr></tbody></table></form></div>';
    }

    public function rates_save() {
        global $wpdb;
        check_admin_referer('evg_rates_save');
        if (!current_user_can('manage_options')) wp_die('Kein Zugriff.');
        if (!empty($_POST['delete'])) {
            $wpdb->delete(EVG_Trainings::t('trainer_rates'), ['id' => absint($_POST['delete'])]);
            self::back('evg-trainer-rates', 'Satz gelöscht.');
        }
        $key = sanitize_key($_POST['key'] ?? '');
        $rate = (float)str_replace(',', '.', (string)($_POST['rate'] ?? ''));
        $from = sanitize_text_field($_POST['valid_from'] ?? '');
        if (!isset(EVG_Trainings::LEVELS[$key]) || $rate <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            self::back('evg-trainer-rates', 'Bitte Stufe, Satz und Datum angeben.', true);
        }
        $wpdb->replace(EVG_Trainings::t('trainer_rates'), ['qualification_key' => $key, 'hourly_rate' => round($rate, 2), 'valid_from' => $from]);
        self::back('evg-trainer-rates', 'Satz gespeichert.');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Einstellungen
    // ─────────────────────────────────────────────────────────────────────────

    public function settings_page() {
        if (!current_user_can('manage_options')) wp_die('Kein Zugriff.');
        echo '<div class="wrap"><h1>Übungsleiter – Einstellungen</h1>';
        self::notice();
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('evg_trainings_settings_save');
        echo '<input type="hidden" name="action" value="evg_trainings_settings_save"><table class="form-table">';
        echo '<tr><th>Steuerhinweis</th><td><textarea name="tax_notice" rows="4" class="large-text">' . esc_textarea(get_option('evg_tax_notice_text', EVG_Trainings::DEFAULT_TAX_NOTICE)) . '</textarea><p class="description">Bestätigt der Übungsleiter beim Einreichen; der Wortlaut wird mit der Abrechnung gespeichert.</p></td></tr>';
        echo '<tr><th>Freibetrag pro Jahr</th><td><input type="number" step="1" min="0" name="allowance" value="' . esc_attr(get_option('evg_tax_allowance', 3300)) . '"> €</td></tr>';
        echo '<tr><th>Löschfrist Anwesenheit</th><td><input type="number" min="1" max="120" name="retention" value="' . esc_attr(get_option('evg_attendance_retention_months', 24)) . '"> Monate nach Trainingsdatum <p class="description">Danach bleiben nur die Teilnehmerzahlen.</p></td></tr>';
        echo '<tr><th>E-Mail Kassier</th><td><input type="text" class="regular-text" name="cashier_email" value="' . esc_attr(get_option('evg_cashier_email', '')) . '"><p class="description">Bekommt eine E-Mail bei jeder Genehmigung. Mehrere Adressen mit Komma trennen. Die Berechtigung „Kassier“ wird am Benutzerprofil vergeben.</p></td></tr>';
        echo '</table>';
        submit_button();
        echo '</form></div>';
    }

    public function trainings_settings_save() {
        check_admin_referer('evg_trainings_settings_save');
        if (!current_user_can('manage_options')) wp_die('Kein Zugriff.');
        update_option('evg_tax_notice_text', sanitize_textarea_field(wp_unslash($_POST['tax_notice'] ?? '')) ?: EVG_Trainings::DEFAULT_TAX_NOTICE, false);
        update_option('evg_tax_allowance', max(0, (int)($_POST['allowance'] ?? 3300)), false);
        update_option('evg_attendance_retention_months', min(120, max(1, (int)($_POST['retention'] ?? 24))), false);
        $mails = array_filter(array_map('trim', explode(',', (string)wp_unslash($_POST['cashier_email'] ?? ''))), 'is_email');
        update_option('evg_cashier_email', implode(', ', $mails), false);
        self::back('evg-trainings-settings', 'Einstellungen gespeichert.');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Profilfelder
    // ─────────────────────────────────────────────────────────────────────────

    public function profile_fields($user) {
        if (!current_user_can('manage_options')) return;
        $p = EVG_Trainings::trainer_profile($user->ID);
        wp_nonce_field('evg_trainer_profile', 'evg_trainer_profile_nonce');
        $this->roles_fields($user);
        echo '<h3>Easyverein Go – Übungsleiter</h3><table class="form-table">';
        echo '<tr><th>Höchstqualifikation</th><td><select name="evg_qualification">';
        foreach (EVG_Trainings::LEVELS as $k => $l) echo '<option value="' . esc_attr($k) . '"' . selected($p['qualification'], $k, false) . '>' . esc_html($l) . '</option>';
        echo '</select></td></tr>';
        echo '<tr><th>Lizenz-Nr.</th><td><input type="text" name="evg_license_no" value="' . esc_attr($p['license_no']) . '"></td></tr>';
        echo '<tr><th>Lizenz gültig bis</th><td><input type="date" name="evg_license_valid_until" value="' . esc_attr((string)$p['license_valid_until']) . '"><p class="description">Nach diesem Tag ist für Trainings höchstens „Assistent/in“ wählbar.</p></td></tr>';
        echo '</table>';
    }

    /** Abschnitt „Rollen“ (Rollen.md): Vorstand, Kassier, Abteilungsleiter (Anzeige), Co-AL und ÜL je Gruppe. */
    private function roles_fields($user) {
        global $wpdb;
        $groups = (array)$wpdb->get_results(
            "SELECT dg.group_ev_id AS id, d.name AS dept, COALESCE(NULLIF(g.name,''), g.group_id) AS label
             FROM {$wpdb->prefix}evg_department_groups dg
             JOIN {$wpdb->prefix}evg_departments d ON d.id = dg.department_id AND d.active = 1
             JOIN {$wpdb->prefix}evg_groups g ON g.group_id = dg.group_ev_id
             ORDER BY d.name, label", ARRAY_A);
        $heads = array_map(fn($d) => EVG_Trainings::department_name($d), EVG_Roles::head_departments($user->ID));
        echo '<h3>Easyverein Go – Rollen</h3><table class="form-table">';
        echo '<tr><th>Vorstand</th><td><label><input type="checkbox" name="evg_board" value="1"' . checked(user_can($user, 'evg_board'), true, false) . '> Sieht alle Mitglieder, genehmigt alle Abrechnungen, vergibt alle Rollen</label></td></tr>';
        echo '<tr><th>Kassier</th><td><label><input type="checkbox" name="evg_cashier" value="1"' . checked(user_can($user, 'evg_cashier'), true, false) . '> Sieht genehmigte Abrechnungen mit IBAN, markiert Auszahlungen, CSV-Export</label></td></tr>';
        $co = array_map(fn($d) => EVG_Trainings::department_name($d), EVG_Roles::co_head_departments($user->ID));
        echo '<tr><th>Abteilungsleiter</th><td>' . esc_html($heads ? implode(', ', $heads) : '–') . '<p class="description">Wird unter Übungsleiter → Abteilungen vergeben.</p></td></tr>';
        echo '<tr><th>Co-Abteilungsleiter</th><td>' . esc_html($co ? implode(', ', $co) : '–') . '<p class="description">Wird unter Übungsleiter → Abteilungen oder in der App vergeben.</p></td></tr>';
        foreach (['trainer' => 'Übungsleiter für'] as $role => $label) {
            $sel = EVG_Roles::assigned($user->ID, $role);
            echo '<tr><th>' . esc_html($label) . '</th><td><select name="evg_role_' . $role . '[]" multiple size="8" style="min-width:320px">';
            foreach ($groups as $g) echo '<option value="' . esc_attr($g['id']) . '"' . selected(in_array((string)$g['id'], $sel, true), true, false) . '>' . esc_html($g['dept'] . ' – ' . $g['label']) . '</option>';
            echo '</select><p class="description">Strg/Cmd gedrückt halten für Mehrfachauswahl. Nur Gruppen, die einer Abteilung zugeordnet sind.</p></td></tr>';
        }
        echo '</table>';
    }

    public function save_profile_fields($user_id) {
        if (!current_user_can('manage_options') || !isset($_POST['evg_trainer_profile_nonce']) || !wp_verify_nonce($_POST['evg_trainer_profile_nonce'], 'evg_trainer_profile')) return;
        $q = sanitize_key($_POST['evg_qualification'] ?? 'none');
        $q = isset(EVG_Trainings::LEVELS[$q]) ? $q : 'none';
        $no = mb_substr(sanitize_text_field(wp_unslash($_POST['evg_license_no'] ?? '')), 0, 50);
        $until = sanitize_text_field($_POST['evg_license_valid_until'] ?? '');
        $until = preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) ? $until : '';
        // Admin darf eine Lizenz auch ohne Datum hinterlegen; die Pflicht gilt nur in der App.
        update_user_meta($user_id, 'evg_qualification', $q);
        update_user_meta($user_id, 'evg_license_no', $no);
        update_user_meta($user_id, 'evg_license_valid_until', $until);
        EVG_Trainings::apply_profile_to_open_trainings($user_id);
        $user = get_userdata($user_id);
        if ($user) {
            if (isset($_POST['evg_cashier'])) $user->add_cap('evg_cashier');
            else $user->remove_cap('evg_cashier');
            if (isset($_POST['evg_board'])) $user->add_cap('evg_board');
            else $user->remove_cap('evg_board');
        }
        $by = get_current_user_id();
        foreach (['trainer'] as $role) {
            $want = array_map('strval', array_map('sanitize_text_field', (array)wp_unslash($_POST['evg_role_' . $role] ?? [])));
            $have = EVG_Roles::assigned($user_id, $role);
            if ($add = array_values(array_diff($want, $have))) EVG_Roles::grant($by, $user_id, $role, $add);
            if ($del = array_values(array_diff($have, $want))) EVG_Roles::revoke($by, $user_id, $role, $del);
        }
    }
}
