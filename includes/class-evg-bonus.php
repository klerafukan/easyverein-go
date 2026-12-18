<?php
/**
 * Zusatzvergütung der Abteilung (z. B. Choreografiebonus Turnen/Tanzen).
 *
 * - Je Abteilung eine Einstellung: Bezeichnung, Betrag pro Stunde, E-Mail der Abteilungskasse, gültig ab.
 * - Berechtigt sind einzelne Personen für ausgewählte Gruppen der Abteilung (pflegt AL/Co-AL in der App
 *   oder der Admin in WordPress).
 * - Beim Einreichen wird je Training der Bonus-Satz eingefroren. Das Honorar (total_amount) zahlt weiter
 *   der Hauptverein; der Bonus steht getrennt in bonus_amount und geht nach der Genehmigung als eigene
 *   Zusatzabrechnung per E-Mail an die Abteilung.
 */
if (!defined('ABSPATH')) exit;

class EVG_Bonus {
    const SCHEMA_OPTION  = 'evg_bonus_schema';
    const SCHEMA_VERSION = 1;
    const PAGE           = 'evg-bonus';

    public function __construct() {
        add_action('init', [__CLASS__, 'ensure_tables']);
        add_action('rest_api_init', [$this, 'routes']);
        add_action('admin_menu', [$this, 'menu'], 40);
        add_action('admin_post_evg_bonus_save', [$this, 'admin_save']);
    }

    public static function t_cfg() { global $wpdb; return $wpdb->prefix . 'evg_department_bonus'; }
    public static function t_el()  { global $wpdb; return $wpdb->prefix . 'evg_bonus_eligibility'; }

    public static function ensure_tables($force = false) {
        if (!$force && (int)get_option(self::SCHEMA_OPTION, 0) >= self::SCHEMA_VERSION) return;
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE " . self::t_cfg() . " (
            department_id INT UNSIGNED  NOT NULL,
            label         VARCHAR(100)  NOT NULL,
            hourly_rate   DECIMAL(6,2)  NOT NULL DEFAULT 0,
            email         VARCHAR(200)  NOT NULL DEFAULT '',
            valid_from    DATE          NOT NULL,
            active        TINYINT(1)    NOT NULL DEFAULT 1,
            updated_at    DATETIME      NOT NULL,
            PRIMARY KEY  (department_id)
        ) {$c};");
        dbDelta("CREATE TABLE " . self::t_el() . " (
            department_id INT UNSIGNED    NOT NULL,
            wp_user_id    BIGINT UNSIGNED NOT NULL,
            group_ev_id   VARCHAR(191)    NOT NULL,
            granted_by    BIGINT UNSIGNED NOT NULL DEFAULT 0,
            granted_at    DATETIME        NOT NULL,
            PRIMARY KEY  (department_id,wp_user_id,group_ev_id),
            KEY user (wp_user_id)
        ) {$c};");
        if (!$force) update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
    }

    private static function err($code, $msg, $status = 400) { return new WP_Error($code, $msg, ['status' => $status]); }

    // ─────────────────────────────────────────────────────────────────────────
    // Einstellung und Berechnung
    // ─────────────────────────────────────────────────────────────────────────

    /** Einstellung der Abteilung (auch inaktiv) oder null. */
    public static function config($department_id) {
        global $wpdb;
        $r = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::t_cfg() . " WHERE department_id = %d", $department_id), ARRAY_A);
        return $r ?: null;
    }

    public static function save_config($department_id, $label, $rate, $email, $valid_from, $active) {
        global $wpdb;
        $label = mb_substr(trim(sanitize_text_field((string)$label)), 0, 100);
        $rate = round(max(0, (float)str_replace(',', '.', (string)$rate)), 2);
        $emails = array_filter(array_map('trim', explode(',', (string)$email)), 'is_email');
        if ($label === '') return self::err('evg_bonus_label', 'Bitte eine Bezeichnung angeben.');
        if ($rate <= 0) return self::err('evg_bonus_rate', 'Bitte einen Betrag pro Stunde angeben.');
        if (!$emails) return self::err('evg_bonus_email', 'Bitte eine gültige E-Mail-Adresse der Abteilung angeben.');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$valid_from)) return self::err('evg_bonus_from', 'Bitte ein Startdatum angeben.');
        $wpdb->replace(self::t_cfg(), [
            'department_id' => (int)$department_id, 'label' => $label, 'hourly_rate' => $rate,
            'email' => implode(', ', $emails), 'valid_from' => $valid_from, 'active' => $active ? 1 : 0,
            'updated_at' => current_time('mysql'),
        ]);
        return self::config($department_id);
    }

    /** Bonus-Satz für ein Training oder null (nicht berechtigt, vor dem Start, inaktiv). */
    public static function rate_for($uid, $group_ev_id, $date, $department_id) {
        global $wpdb;
        $c = self::config($department_id);
        if (!$c || !(int)$c['active'] || (string)$date < (string)$c['valid_from']) return null;
        $ok = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM " . self::t_el() . " WHERE department_id = %d AND wp_user_id = %d AND group_ev_id = %s",
            $department_id, $uid, (string)$group_ev_id
        ));
        return $ok ? (float)$c['hourly_rate'] : null;
    }

    /** Bonus-Satz eines Trainings: eingefroren nach dem Einreichen, sonst aktuell. */
    public static function training_rate(array $t, $settlement_status) {
        if (!in_array($settlement_status, EVG_Trainings::EDITABLE, true)) {
            return $t['snap_bonus_rate'] !== null ? (float)$t['snap_bonus_rate'] : null;
        }
        return self::rate_for((int)$t['wp_user_id'], $t['group_ev_id'], $t['training_date'], (int)$t['department_id']);
    }

    /** Für die App/Backend: null, wenn kein Bonus anfällt. */
    public static function settlement_bonus(array $s) {
        if ((float)($s['bonus_amount'] ?? 0) <= 0) return null;
        return [
            'label' => $s['bonus_label'] ?: 'Zusatzvergütung',
            'hours' => (float)$s['bonus_hours'],
            'amount' => (float)$s['bonus_amount'],
            'paid_by' => 'Abteilung',
        ];
    }

    /** E-Mail an die Abteilungskasse nach der Genehmigung. */
    public static function mail_department(array $s) {
        if ((float)($s['bonus_amount'] ?? 0) <= 0) return false;
        $c = self::config((int)$s['department_id']);
        $to = $c ? array_filter(array_map('trim', explode(',', (string)$c['email'])), 'is_email') : [];
        if (!$to) return false;
        global $wpdb;
        $label = $s['bonus_label'] ?: $c['label'];
        $lines = [];
        foreach ((array)$wpdb->get_results($wpdb->prepare(
            "SELECT training_date, group_name, hours, snap_bonus_rate FROM " . EVG_Trainings::t('trainings') . " WHERE settlement_id = %d AND snap_bonus_rate IS NOT NULL ORDER BY training_date, start_time, id", $s['id']
        ), ARRAY_A) as $t) {
            $lines[] = sprintf('%s  %s  %s h × %s € = %s €', date('d.m.Y', strtotime($t['training_date'])), $t['group_name'],
                number_format((float)$t['hours'], 2, ',', '.'), number_format((float)$t['snap_bonus_rate'], 2, ',', '.'),
                number_format(round((float)$t['hours'] * (float)$t['snap_bonus_rate'], 2), 2, ',', '.'));
        }
        $reviewer = get_userdata((int)$s['reviewed_by']);
        $iban = $s['snap_iban_enc'] ? EVG_Trainings::decrypt($s['snap_iban_enc']) : '';
        $body = sprintf(
            "Zusatzabrechnung %s\n\nDiese Zusatzvergütung zahlt die Abteilung %s (nicht der Hauptverein). Das normale Übungsleiter-Honorar wurde getrennt an den Hauptverein gemeldet.\n\nÜbungsleiter/in: %s\nZeitraum: Q%d %d\nStunden mit %s: %s\nBetrag: %s €\nIBAN: %s%s\nGenehmigt von: %s\n\nEinzelaufstellung:\n%s\n",
            $label, EVG_Trainings::department_name($s['department_id']), $s['snap_name'], $s['quarter'], $s['year'], $label,
            number_format((float)$s['bonus_hours'], 2, ',', '.'), number_format((float)$s['bonus_amount'], 2, ',', '.'),
            $iban !== '' ? trim(chunk_split($iban, 4, ' ')) : '–', $s['snap_bic'] ? ' (' . $s['snap_bic'] . ')' : '',
            $reviewer ? $reviewer->display_name : '–', implode("\n", $lines)
        );
        return wp_mail($to, sprintf('Zusatzabrechnung %s: %s, Q%d %d', $label, $s['snap_name'], $s['quarter'], $s['year']), $body);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Berechtigte Personen
    // ─────────────────────────────────────────────────────────────────────────

    /** @return array<int,string[]> wp_user_id => group_ev_ids */
    public static function eligible($department_id) {
        global $wpdb;
        $out = [];
        foreach ((array)$wpdb->get_results($wpdb->prepare(
            "SELECT wp_user_id, group_ev_id FROM " . self::t_el() . " WHERE department_id = %d ORDER BY wp_user_id", $department_id
        ), ARRAY_A) as $r) $out[(int)$r['wp_user_id']][] = (string)$r['group_ev_id'];
        return $out;
    }

    public static function can_edit($by, $department_id) {
        return EVG_Roles::is_board($by) || in_array((int)$department_id, EVG_Roles::lead_departments($by), true);
    }

    /** Gruppen einer Person für den Bonus setzen (leer = entfernen). */
    public static function set_person($by, $department_id, $target, array $group_ids) {
        global $wpdb;
        $department_id = (int)$department_id; $target = (int)$target;
        $c = self::config($department_id);
        if (!$c) return self::err('evg_bonus_none', 'Für diese Abteilung ist keine Zusatzvergütung eingerichtet.', 404);
        if (!self::can_edit($by, $department_id)) return self::err('evg_bonus_forbidden', 'Das darf nur die Abteilungsleitung (oder der Vorstand).', 403);
        if (!get_userdata($target)) return self::err('evg_role_user', 'Person nicht gefunden.', 404);
        if ($target === (int)$by && !EVG_Roles::is_board($by)) return self::err('evg_bonus_self', 'Deinen eigenen Bonus trägt der Vorstand ein.', 403);
        $allowed = EVG_Roles::department_groups([$department_id]);
        $group_ids = array_values(array_unique(array_map('strval', $group_ids)));
        if (array_diff($group_ids, $allowed)) return self::err('evg_bonus_groups', 'Nur Gruppen dieser Abteilung sind möglich.');
        $before = self::eligible($department_id)[$target] ?? [];
        $wpdb->delete(self::t_el(), ['department_id' => $department_id, 'wp_user_id' => $target]);
        foreach ($group_ids as $g) {
            $wpdb->insert(self::t_el(), ['department_id' => $department_id, 'wp_user_id' => $target, 'group_ev_id' => $g, 'granted_by' => (int)$by, 'granted_at' => current_time('mysql')]);
        }
        // Offene Entwürfe sofort neu rechnen, damit die App den Bonus gleich zeigt.
        foreach ((array)$wpdb->get_col($wpdb->prepare(
            "SELECT id FROM " . EVG_Trainings::t('settlements') . " WHERE wp_user_id = %d AND department_id = %d AND status IN ('draft','rejected')", $target, $department_id
        )) as $sid) EVG_Trainings::refresh_totals((int)$sid);
        $added = array_diff($group_ids, $before);
        if ($added && $target !== (int)$by && class_exists('EVG_App_Push')) {
            EVG_App_Push::enqueue([$target], 'bonus-' . $department_id . '-' . md5(implode(',', $group_ids) . microtime()), [
                'title' => $c['label'],
                'body' => sprintf('Du bekommst %s € pro Stunde %s für %s.', number_format((float)$c['hourly_rate'], 2, ',', '.'), $c['label'], implode(', ', EVG_Roles::group_names($added))),
                'data' => ['feature' => 'roles', 'view' => 'my-roles'],
            ]);
        }
        return $group_ids;
    }

    /** Für /roles/manage: null, wenn die Abteilung keine Zusatzvergütung hat. */
    public static function manage_info($department_id, $viewer) {
        $c = self::config($department_id);
        if (!$c || !(int)$c['active']) return null;
        $persons = [];
        foreach (self::eligible($department_id) as $uid => $groups) {
            $p = EVG_Roles::person($uid);
            if ($p) $persons[] = ['user_id' => $uid, 'name' => $p['name'], 'group_ids' => $groups];
        }
        usort($persons, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return [
            'label' => $c['label'], 'hourly_rate' => (float)$c['hourly_rate'], 'valid_from' => $c['valid_from'],
            'can_edit' => self::can_edit($viewer, $department_id), 'persons' => $persons,
        ];
    }

    public function routes() {
        register_rest_route('easyverein-go/v1', '/roles/bonus', [
            'methods' => 'POST',
            'permission_callback' => function () { return is_user_logged_in() && EVG_Roles::can_manage(get_current_user_id()); },
            'callback' => function (WP_REST_Request $r) {
                $res = self::set_person(get_current_user_id(), (int)$r->get_param('department_id'), (int)$r->get_param('user_id'), (array)($r->get_param('group_ids') ?? []));
                if (is_wp_error($res)) return $res;
                return new WP_REST_Response(EVG_Roles::manage_overview(get_current_user_id()), 200);
            },
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // WordPress: Übungsleiter → Zusatzvergütung
    // ─────────────────────────────────────────────────────────────────────────

    public function menu() {
        add_submenu_page('evg-settlements', 'Zusatzvergütung', 'Zusatzvergütung', 'manage_options', self::PAGE, [$this, 'page']);
    }

    public function page() {
        if (!current_user_can('manage_options')) wp_die('Kein Zugriff.');
        $depts = EVG_Trainings::departments(true);
        $d = absint($_GET['department'] ?? 0);
        if (!isset($depts[$d])) {
            $d = 0;
            foreach (array_keys($depts) as $id) if (self::config($id)) { $d = (int)$id; break; }
            if (!$d) $d = (int)array_key_first($depts);
        }
        $c = self::config($d);
        echo '<div class="wrap"><h1>Zusatzvergütung der Abteilung</h1>';
        if (!empty($_GET['msg'])) echo '<div class="notice notice-' . (!empty($_GET['err']) ? 'error' : 'success') . '"><p>' . esc_html(wp_unslash($_GET['msg'])) . '</p></div>';
        echo '<p>Zusätzlicher Betrag pro abgerechneter Stunde, den die Abteilung selbst zahlt (z. B. Choreografiebonus). Das normale Honorar geht weiter an den Hauptverein; der Bonus geht nach der Genehmigung als eigene Zusatzabrechnung an die E-Mail der Abteilung.</p>';
        echo '<form method="get"><input type="hidden" name="page" value="' . self::PAGE . '"><select name="department" onchange="this.form.submit()">';
        foreach ($depts as $id => $n) echo '<option value="' . (int)$id . '"' . selected($d, $id, false) . '>' . esc_html($n) . (self::config($id) ? ' ✓' : '') . '</option>';
        echo '</select></form>';
        if (!$d) { echo '</div>'; return; }

        $url = esc_url(admin_url('admin-post.php'));
        echo '<h2>Einstellung</h2><form method="post" action="' . $url . '">';
        wp_nonce_field('evg_bonus_save');
        echo '<input type="hidden" name="action" value="evg_bonus_save"><input type="hidden" name="do" value="config"><input type="hidden" name="department" value="' . $d . '">';
        echo '<table class="form-table">';
        echo '<tr><th>Bezeichnung</th><td><input name="label" class="regular-text" value="' . esc_attr($c['label'] ?? '') . '" placeholder="Choreografiebonus"></td></tr>';
        echo '<tr><th>Betrag pro Stunde (€)</th><td><input name="rate" type="text" inputmode="decimal" style="width:100px" value="' . esc_attr($c ? number_format((float)$c['hourly_rate'], 2, ',', '') : '') . '"></td></tr>';
        echo '<tr><th>E-Mail der Abteilung</th><td><input name="email" class="regular-text" value="' . esc_attr($c['email'] ?? '') . '" placeholder="finanzenturnen@tv-miesbach.de"></td></tr>';
        echo '<tr><th>Gilt für Trainings ab</th><td><input name="valid_from" type="date" value="' . esc_attr($c['valid_from'] ?? '') . '"></td></tr>';
        echo '<tr><th>Aktiv</th><td><label><input type="checkbox" name="active" value="1"' . checked(!$c || (int)$c['active'], true, false) . '> Bonus berechnen</label></td></tr>';
        echo '</table>';
        submit_button('Einstellung speichern');
        echo '</form>';
        if (!$c) { echo '</div>'; return; }

        $groups = EVG_Roles::group_names(EVG_Roles::department_groups([$d]));
        asort($groups, SORT_NATURAL | SORT_FLAG_CASE);
        echo '<h2>Berechtigte Personen</h2><p>Die Abteilungsleitung kann das auch in der App unter „Rechte verwalten“ pflegen. Gruppen ohne Haken bekommen keinen Bonus.</p>';
        $people = self::eligible($d);
        $render = function ($uid, array $sel) use ($d, $groups, $url) {
            echo '<form method="post" action="' . $url . '" style="border:1px solid #dcdcde;background:#fff;padding:10px 14px;margin:0 0 10px;max-width:900px">';
            wp_nonce_field('evg_bonus_save');
            echo '<input type="hidden" name="action" value="evg_bonus_save"><input type="hidden" name="do" value="person"><input type="hidden" name="department" value="' . $d . '">';
            if ($uid) {
                $p = EVG_Roles::person($uid);
                echo '<input type="hidden" name="user" value="' . (int)$uid . '"><strong>' . esc_html($p['name'] ?? '#' . $uid) . '</strong><br>';
            } else {
                echo '<strong>Person hinzufügen:</strong> <input name="user_search" list="evg-bonus-people" class="regular-text" placeholder="Name eintippen"><br>';
            }
            echo '<div style="columns:3;margin:6px 0">';
            foreach ($groups as $gid => $gn) echo '<label style="display:block"><input type="checkbox" name="groups[]" value="' . esc_attr($gid) . '"' . checked(in_array((string)$gid, $sel, true), true, false) . '> ' . esc_html($gn) . '</label>';
            echo '</div>';
            submit_button($uid ? 'Speichern' : 'Hinzufügen', 'secondary small', '', false);
            if ($uid) echo ' <button class="button-link-delete" name="groups[]" value="" onclick="this.form.querySelectorAll(\'input[type=checkbox]\').forEach(function(c){c.checked=false})">Entfernen</button>';
            echo '</form>';
        };
        if (!$people) echo '<p><em>Noch niemand eingetragen.</em></p>';
        foreach ($people as $uid => $sel) $render($uid, $sel);
        $render(0, []);
        global $wpdb;
        echo '<datalist id="evg-bonus-people">';
        foreach ((array)$wpdb->get_results("SELECT u.ID, u.display_name FROM {$wpdb->users} u JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = 'evg_member_id' AND m.meta_value <> '' ORDER BY u.display_name", ARRAY_A) as $u) {
            echo '<option value="' . esc_attr($u['display_name'] . ' (#' . $u['ID'] . ')') . '">';
        }
        echo '</datalist></div>';
    }

    public function admin_save() {
        if (!current_user_can('manage_options')) wp_die('Kein Zugriff.');
        check_admin_referer('evg_bonus_save');
        $d = absint($_POST['department'] ?? 0);
        $back = function ($msg, $err = false) use ($d) {
            wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'department' => $d, 'msg' => rawurlencode($msg), 'err' => $err ? 1 : 0], admin_url('admin.php')));
            exit;
        };
        if (($_POST['do'] ?? '') === 'config') {
            $r = self::save_config($d, wp_unslash($_POST['label'] ?? ''), wp_unslash($_POST['rate'] ?? ''), wp_unslash($_POST['email'] ?? ''), sanitize_text_field($_POST['valid_from'] ?? ''), !empty($_POST['active']));
            is_wp_error($r) ? $back($r->get_error_message(), true) : $back('Einstellung gespeichert.');
        }
        $uid = absint($_POST['user'] ?? 0);
        if (!$uid && preg_match('/#(\d+)\)\s*$/', (string)wp_unslash($_POST['user_search'] ?? ''), $m)) $uid = (int)$m[1];
        if (!$uid) $back('Bitte eine Person aus der Liste wählen.', true);
        $groups = array_values(array_filter(array_map('strval', (array)wp_unslash($_POST['groups'] ?? []))));
        $r = self::set_person(get_current_user_id(), $d, $uid, $groups);
        is_wp_error($r) ? $back($r->get_error_message(), true) : $back($groups ? 'Gespeichert.' : 'Entfernt.');
    }
}
