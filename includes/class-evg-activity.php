<?php
/**
 * App-Aktivität: wer hat wann was in der App gemacht (nur zur Information, z. B. „wer hat was getestet“).
 *
 * Quelle sind die REST-Aufrufe der App (Namespace easyverein-go/v1) angemeldeter Personen.
 * Gespeichert wird nur die Aktion als Text, nie Inhalte oder geänderte Daten.
 * Wiederholte gleiche Aktionen derselben Person innerhalb von DEDUPE Sekunden zählen einmal
 * (Hintergrund-Abrufe). Einträge älter als RETENTION_DAYS werden täglich gelöscht.
 */
if (!defined('ABSPATH')) exit;

class EVG_Activity {
    const SCHEMA_OPTION  = 'evg_activity_schema';
    const SCHEMA_VERSION = 1;
    const RETENTION_DAYS = 90;
    const DEDUPE         = 120;
    const CRON_HOOK      = 'evg_activity_cleanup';
    const PAGE           = 'evg-activity';
    const PER_PAGE       = 100;
    /** Recht „App-Aktivität sehen“ (WordPress-Profil, vergibt der Admin). */
    const CAP            = 'evg_activity';

    /** Reihenfolge zählt: erste passende Regel gewinnt. [Methode(n), Pfad-Regex, Text] */
    const ACTIONS = [
        ['GET',    '#^/me$#',                                      'App geöffnet'],
        ['GET',    '#^/me/roles$#',                                'Meine Rechte geöffnet'],
        ['PUT',    '#^/me/contact$#',                              'Telefon für Rückfragen gespeichert'],
        ['GET',    '#^/roles/manage$#',                            'Rechte verwalten geöffnet'],
        ['GET',    '#^/roles/people$#',                            'Person für Rechte gesucht'],
        ['POST',   '#^/roles$#',                                   'Rolle vergeben'],
        ['POST',   '#^/roles/revoke$#',                            'Rolle entzogen'],
        ['GET',    '#^/activity$#',                                'App-Aktivität angesehen'],
        ['POST',   '#^/roles/bonus$#',                             'Zusatzvergütung geändert'],
        ['GET',    '#^/tasks$#',                                   'Aufgaben geöffnet'],
        ['POST',   '#^/tasks$#',                                   'Aufgabe angelegt'],
        ['POST',   '#^/tasks/\d+/complete$#',                      'Aufgabe erledigt'],
        ['GET',    '#^/task-recipients$#',                         'Aufgaben-Empfänger geladen'],
        ['GET',    '#^/members$#',                                 'Mitglieder geladen'],
        ['GET',    '#^/groups$#',                                  'Gruppen geladen'],
        ['GET',    '#^/events$#',                                  'Termine geladen'],
        ['GET',    '#^/calendars$#',                               'Kalender geladen'],
        ['GET',    '#^/events/\d+$#',                              'Termin angesehen'],
        ['GET',    '#^/events/\d+/chat$#',                         'Termin-Chat geöffnet'],
        ['POST',   '#^/events/\d+/chat$#',                         'Chat-Nachricht geschrieben'],
        ['DELETE', '#^/events/\d+/chat/\d+$#',                     'Chat-Nachricht gelöscht'],
        ['POST',   '#^/events/\d+/chat/\d+/report$#',             'Chat-Nachricht gemeldet'],
        ['PUT',    '#^/events/\d+/chat/subscription$#',            'Chat-Benachrichtigung umgestellt'],
        ['GET',    '#^/events/\d+/participation$#',                'Zu-/Absagen angesehen'],
        ['PUT',    '#^/events/\d+/participation$#',                'Zu-/Absage abgegeben'],
        ['GET',    '#^/events/\d+/edit$#',                         'Termin bearbeiten geöffnet'],
        ['PUT',    '#^/events/\d+/edit$#',                         'Termin bearbeitet'],
        ['DELETE', '#^/events/\d+/edit$#',                         'Termin gelöscht'],
        ['POST',   '#^/events/\d+/cancel$#',                       'Termin abgesagt'],
        ['POST',   '#^/events/\d+/uncancel$#',                     'Terminabsage zurückgenommen'],
        ['POST',   '#^/events/\d+/series$#',                       'Terminserie geändert'],
        ['DELETE', '#^/events/\d+/series$#',                       'Terminserie gelöscht'],
        ['GET',    '#^/event-creation-options$#',                  'Neuer Termin geöffnet'],
        ['POST',   '#^/event-creations$#',                         'Termin angelegt'],
        ['GET',    '#^/locations/\d+/occupancy$#',                 'Raumbelegung angesehen'],
        ['GET',    '#^/change-requests$#',                         'Änderungsanträge angesehen'],
        ['POST',   '#^/change-requests$#',                         'Änderung eingereicht'],
        ['POST',   '#^/push-devices$#',                            'Push eingerichtet'],
        ['DELETE', '#^/push-devices/#',                            'Push abgemeldet'],
        ['GET',    '#^/membership/groups$#',                       'Gruppen geöffnet'],
        ['GET',    '#^/membership/requests$#',                     'Gruppenanträge angesehen'],
        ['POST',   '#^/membership/requests$#',                     'Gruppenantrag gestellt'],
        ['POST',   '#^/membership/requests/\d+/decision$#',        'Gruppenantrag entschieden'],
        ['DELETE', '#^/membership/requests/\d+$#',                 'Gruppenantrag zurückgezogen'],
        ['GET',    '#^/trainings$#',                               'Trainings geöffnet'],
        ['POST',   '#^/trainings$#',                               'Training erfasst'],
        ['PUT',    '#^/trainings/\d+$#',                           'Training geändert'],
        ['DELETE', '#^/trainings/\d+$#',                           'Training gelöscht'],
        ['GET',    '#^/training-groups$#',                         'Trainingsgruppen geladen'],
        ['GET',    '#^/training-groups/[^/]+/participants$#',      'Anwesenheit geöffnet'],
        ['GET',    '#^/training-guests$#',                         'Gäste gesucht'],
        ['GET',    '#^/trainer-profile$#',                         'ÜL-Profil geöffnet'],
        ['PUT',    '#^/trainer-profile$#',                         'ÜL-Profil gespeichert'],
        ['GET',    '#^/trainer-rates$#',                           'Stundensätze geladen'],
        ['GET',    '#^/settlements$#',                             'Abrechnungen geöffnet'],
        ['GET',    '#^/settlements/review$#',                      'Abrechnungen prüfen geöffnet'],
        ['GET',    '#^/settlements/\d+$#',                         'Abrechnung angesehen'],
        ['POST',   '#^/settlements/\d+/submit$#',                  'Abrechnung eingereicht'],
        ['POST',   '#^/settlements/\d+/approve$#',                 'Abrechnung genehmigt'],
        ['POST',   '#^/settlements/\d+/reject$#',                  'Abrechnung zurückgewiesen'],
        ['POST',   '#^/settlements/bulk-action$#',                 'Abrechnungen gesammelt bearbeitet'],
    ];

    /** Nicht protokolliert: öffentlich, Teil der Anmeldung im Browser oder privat (wer wen blockiert). */
    const SKIP = ['#^/?$#', '#^/app-version$#', '#^/oidc/#', '#^/oauth/#', '#^/events/\d+/chat/\d+/block$#', '#^/chat/blocks#'];

    public function __construct() {
        add_action('init', [__CLASS__, 'ensure_table']);
        add_filter('rest_post_dispatch', [$this, 'record'], 20, 3);
        add_action('admin_menu', [$this, 'menu'], 30);
        add_action('rest_api_init', [$this, 'routes']);
        add_action('show_user_profile', [$this, 'profile_field']);
        add_action('edit_user_profile', [$this, 'profile_field']);
        add_action('personal_options_update', [$this, 'save_profile_field']);
        add_action('edit_user_profile_update', [$this, 'save_profile_field']);
        add_action(self::CRON_HOOK, [__CLASS__, 'cleanup']);
        if (!wp_next_scheduled(self::CRON_HOOK)) wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
    }

    public static function t() { global $wpdb; return $wpdb->prefix . 'evg_app_activity'; }

    public static function ensure_table($force = false) {
        if (!$force && (int)get_option(self::SCHEMA_OPTION, 0) >= self::SCHEMA_VERSION) return;
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE " . self::t() . " (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            wp_user_id  BIGINT UNSIGNED NOT NULL,
            created_at  DATETIME        NOT NULL,
            action      VARCHAR(80)     NOT NULL,
            method      VARCHAR(8)      NOT NULL,
            route       VARCHAR(191)    NOT NULL,
            status      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            app_version VARCHAR(20)     NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY user_time (wp_user_id,created_at),
            KEY created (created_at)
        ) {$wpdb->get_charset_collate()};");
        if (!$force) update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
    }

    /** Lesbarer Text zu einem App-Aufruf, null = nicht protokollieren. */
    public static function label($method, $path) {
        foreach (self::SKIP as $re) if (preg_match($re, $path)) return null;
        foreach (self::ACTIONS as [$m, $re, $text]) {
            if ($m === $method && preg_match($re, $path)) return $text;
        }
        return $method . ' ' . $path;
    }

    /** Neues easyVerein-Token gesehen = Anmeldung bzw. neue App-Sitzung (aus EVG_Api). */
    public static function session_started($uid) {
        self::insert((int)$uid, 'Angemeldet / neue Sitzung', 'AUTH', '', 200, '');
    }

    public function record($response, $server, $request) {
        $route = (string)$request->get_route();
        if (strpos($route, '/easyverein-go/v1') !== 0) return $response;
        $uid = get_current_user_id();
        if (!$uid) return $response;
        $path = substr($route, strlen('/easyverein-go/v1'));
        $method = strtoupper((string)$request->get_method());
        $label = self::label($method, $path);
        if ($label === null) return $response;
        $status = $response instanceof WP_HTTP_Response ? (int)$response->get_status() : 200;
        $version = trim((string)$request->get_header('x_app_version'));
        if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $version)) $version = '';
        self::insert($uid, $label, $method, mb_substr($path, 0, 191), $status, $version);
        return $response;
    }

    private static function insert($uid, $label, $method, $path, $status, $version) {
        global $wpdb;
        if ($uid <= 0) return;
        $now = current_time('mysql', true);
        // Gleiche Aktion kurz hintereinander (Hintergrund-Abrufe, Doppeltipps) nur einmal.
        $recent = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM " . self::t() . " WHERE wp_user_id = %d AND action = %s AND created_at >= %s LIMIT 1",
            $uid, $label, gmdate('Y-m-d H:i:s', time() - self::DEDUPE)
        ));
        if ($recent) return;
        $wpdb->insert(self::t(), [
            'wp_user_id' => $uid, 'created_at' => $now, 'action' => mb_substr($label, 0, 80),
            'method' => $method, 'route' => $path, 'status' => $status, 'app_version' => $version,
        ]);
    }

    public static function cleanup() {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM " . self::t() . " WHERE created_at < %s", gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS)));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // WordPress: Easyverein Go → App-Aktivität
    // ─────────────────────────────────────────────────────────────────────────

    public function menu() {
        $cap = current_user_can('manage_options') ? 'manage_options' : self::CAP;
        if (current_user_can('manage_options')) {
            add_submenu_page(EVG_SLUG, 'App-Aktivität', 'App-Aktivität', $cap, self::PAGE, [$this, 'page']);
        } elseif (self::can_view(get_current_user_id())) {
            // Ohne Admin-Rechte ist „Easyverein Go“ nicht sichtbar: eigener Menüpunkt.
            add_menu_page('App-Aktivität', 'App-Aktivität', $cap, self::PAGE, [$this, 'page'], 'dashicons-list-view', 60);
        }
    }

    public static function can_view($uid) {
        return $uid && (user_can($uid, 'manage_options') || user_can($uid, self::CAP));
    }

    // Recht im WordPress-Profil (nur Administratoren dürfen es vergeben)
    public function profile_field($user) {
        if (!current_user_can('manage_options')) return;
        echo '<h2>App-Aktivität</h2><table class="form-table"><tr><th>Recht</th><td><label><input type="checkbox" name="evg_activity" value="1"'
            . checked(user_can($user, self::CAP) || user_can($user, 'manage_options'), true, false) . (user_can($user, 'manage_options') ? ' disabled' : '')
            . '> Darf sehen, wer wann was in der App gemacht hat (WordPress und App)</label>'
            . (user_can($user, 'manage_options') ? '<p class="description">Administratoren haben das Recht immer.</p>' : '') . '</td></tr></table>';
        wp_nonce_field('evg_activity_cap', 'evg_activity_nonce');
    }

    public function save_profile_field($user_id) {
        if (!current_user_can('manage_options') || !isset($_POST['evg_activity_nonce']) || !wp_verify_nonce($_POST['evg_activity_nonce'], 'evg_activity_cap')) return;
        $u = get_userdata($user_id);
        if (!$u || user_can($u, 'manage_options')) return;
        !empty($_POST['evg_activity']) ? $u->add_cap(self::CAP) : $u->remove_cap(self::CAP);
    }

    /** Personen mit dem Recht (ohne Administratoren). */
    public static function viewers() {
        return array_map('intval', (array)get_users(['capability' => self::CAP, 'fields' => 'ID']));
    }

    /** Gefilterte Übersicht und Verlauf (WordPress-Seite und App). */
    public static function data($days, $user, $q, $paged, $per_page = self::PER_PAGE) {
        global $wpdb;
        $t = self::t();
        $days = in_array((int)$days, [1, 7, 30, 90], true) ? (int)$days : 7;
        $where = $wpdb->prepare('created_at >= %s', gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS));
        if ($user) $where .= $wpdb->prepare(' AND wp_user_id = %d', $user);
        if ($q !== '') $where .= $wpdb->prepare(' AND action LIKE %s', '%' . $wpdb->esc_like($q) . '%');
        $summary = (array)$wpdb->get_results("SELECT wp_user_id, COUNT(*) n, MAX(created_at) last, SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(app_version,'') ORDER BY created_at DESC), ',', 1) version
            FROM {$t} WHERE {$where} GROUP BY wp_user_id ORDER BY last DESC", ARRAY_A);
        $total = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE {$where}");
        $rows = (array)$wpdb->get_results($wpdb->prepare("SELECT * FROM {$t} WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $per_page, (max(1, $paged) - 1) * $per_page), ARRAY_A);
        return ['days' => $days, 'summary' => $summary, 'total' => $total, 'rows' => $rows, 'pages' => (int)ceil($total / $per_page)];
    }

    public function routes() {
        register_rest_route('easyverein-go/v1', '/activity', [
            'methods' => 'GET',
            'permission_callback' => function () { return self::can_view(get_current_user_id()); },
            'callback' => function (WP_REST_Request $r) {
                $d = self::data((int)($r->get_param('days') ?? 7), absint($r->get_param('user') ?? 0), sanitize_text_field((string)($r->get_param('q') ?? '')), absint($r->get_param('page') ?? 1) ?: 1, 50);
                $iso = fn($utc) => $utc ? gmdate('c', strtotime($utc . ' UTC')) : null;
                return new WP_REST_Response([
                    'days' => $d['days'], 'total' => $d['total'], 'pages' => $d['pages'],
                    'people' => array_map(fn($s) => ['user_id' => (int)$s['wp_user_id'], 'name' => self::name((int)$s['wp_user_id']), 'last_at' => $iso($s['last']), 'count' => (int)$s['n'], 'app_version' => $s['version'] ?: null], $d['summary']),
                    'items' => array_map(fn($x) => ['id' => (int)$x['id'], 'at' => $iso($x['created_at']), 'user_id' => (int)$x['wp_user_id'], 'name' => self::name((int)$x['wp_user_id']), 'action' => $x['action'], 'error' => (int)$x['status'] >= 400 ? (int)$x['status'] : null, 'app_version' => $x['app_version'] ?: null], $d['rows']),
                ], 200);
            },
        ]);
    }

    private static function local($utc) {
        return $utc ? get_date_from_gmt($utc, 'd.m.Y H:i') : '–';
    }

    private static function name($uid) {
        $p = class_exists('EVG_Roles') ? EVG_Roles::person($uid) : null;
        if ($p) return $p['name'];
        $u = get_userdata($uid);
        return $u ? $u->display_name : '#' . $uid;
    }

    public function page() {
        global $wpdb;
        if (!self::can_view(get_current_user_id())) wp_die('Kein Zugriff.');
        $t = self::t();
        $user = absint($_GET['user'] ?? 0);
        $days = in_array((int)($_GET['days'] ?? 7), [1, 7, 30, 90], true) ? (int)($_GET['days'] ?? 7) : 7;
        $q = sanitize_text_field(wp_unslash($_GET['q'] ?? ''));
        $paged = max(1, absint($_GET['paged'] ?? 1));
        $since = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);

        $where = $wpdb->prepare('created_at >= %s', $since);
        if ($user) $where .= $wpdb->prepare(' AND wp_user_id = %d', $user);
        if ($q !== '') $where .= $wpdb->prepare(' AND action LIKE %s', '%' . $wpdb->esc_like($q) . '%');

        echo '<div class="wrap"><h1>App-Aktivität</h1>';
        echo '<p>Wer hat wann was in der App gemacht – nur zur Information. Gespeichert wird nur die Aktion, keine Inhalte. Gleiche Aktionen innerhalb von 2 Minuten zählen einmal; Einträge werden nach ' . self::RETENTION_DAYS . ' Tagen gelöscht.</p>';

        // Filter
        $people = (array)$wpdb->get_col("SELECT DISTINCT wp_user_id FROM {$t}");
        $names = [];
        foreach ($people as $id) $names[(int)$id] = self::name((int)$id);
        asort($names, SORT_NATURAL | SORT_FLAG_CASE);
        echo '<form method="get" style="margin:12px 0;display:flex;gap:8px;flex-wrap:wrap;align-items:center"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '">';
        echo '<select name="user"><option value="0">Alle Personen</option>';
        foreach ($names as $id => $n) echo '<option value="' . (int)$id . '"' . selected($user, $id, false) . '>' . esc_html($n) . '</option>';
        echo '</select><select name="days">';
        foreach ([1 => 'Letzte 24 Stunden', 7 => 'Letzte 7 Tage', 30 => 'Letzte 30 Tage', 90 => 'Letzte 90 Tage'] as $d => $l) echo '<option value="' . $d . '"' . selected($days, $d, false) . '>' . esc_html($l) . '</option>';
        echo '</select><input type="search" name="q" value="' . esc_attr($q) . '" placeholder="Aktion, z. B. Training">';
        submit_button('Anzeigen', 'secondary', '', false);
        echo '</form>';

        // Übersicht je Person
        $summary = (array)$wpdb->get_results("SELECT wp_user_id, COUNT(*) n, MAX(created_at) last, SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(app_version,'') ORDER BY created_at DESC), ',', 1) version
            FROM {$t} WHERE {$where} GROUP BY wp_user_id ORDER BY last DESC", ARRAY_A);
        echo '<h2>Personen (' . count($summary) . ')</h2><table class="widefat striped" style="max-width:900px"><thead><tr><th>Person</th><th>Zuletzt aktiv</th><th>Aktionen</th><th>App-Version</th></tr></thead><tbody>';
        if (!$summary) echo '<tr><td colspan="4"><em>Keine Aktivität im gewählten Zeitraum.</em></td></tr>';
        foreach ($summary as $s) {
            $link = add_query_arg(['page' => self::PAGE, 'user' => (int)$s['wp_user_id'], 'days' => $days, 'q' => $q], admin_url('admin.php'));
            echo '<tr><td><a href="' . esc_url($link) . '">' . esc_html(self::name((int)$s['wp_user_id'])) . '</a></td><td>' . esc_html(self::local($s['last'])) . '</td><td>' . (int)$s['n'] . '</td><td>' . esc_html($s['version'] ?: '–') . '</td></tr>';
        }
        echo '</tbody></table>';

        // Verlauf
        $total = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE {$where}");
        $rows = (array)$wpdb->get_results($wpdb->prepare("SELECT * FROM {$t} WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", self::PER_PAGE, ($paged - 1) * self::PER_PAGE), ARRAY_A);
        echo '<h2 style="margin-top:24px">Verlauf (' . $total . ')</h2><table class="widefat striped" style="max-width:900px"><thead><tr><th style="width:140px">Zeit</th><th>Person</th><th>Aktion</th><th style="width:70px">Version</th></tr></thead><tbody>';
        if (!$rows) echo '<tr><td colspan="4"><em>Keine Einträge.</em></td></tr>';
        foreach ($rows as $r) {
            $err = (int)$r['status'] >= 400 ? ' <span style="color:#b32d2e">(Fehler ' . (int)$r['status'] . ')</span>' : '';
            echo '<tr><td>' . esc_html(self::local($r['created_at'])) . '</td><td>' . esc_html(self::name((int)$r['wp_user_id'])) . '</td><td>' . esc_html($r['action']) . $err . '</td><td>' . esc_html($r['app_version'] ?: '–') . '</td></tr>';
        }
        echo '</tbody></table>';
        $pages = (int)ceil($total / self::PER_PAGE);
        if ($pages > 1) {
            echo '<p>';
            for ($i = 1; $i <= $pages; $i++) {
                $link = add_query_arg(['page' => self::PAGE, 'user' => $user, 'days' => $days, 'q' => $q, 'paged' => $i], admin_url('admin.php'));
                echo $i === $paged ? '<strong style="margin-right:8px">' . $i . '</strong>' : '<a style="margin-right:8px" href="' . esc_url($link) . '">' . $i . '</a>';
            }
            echo '</p>';
        }
        echo '</div>';
    }
}
