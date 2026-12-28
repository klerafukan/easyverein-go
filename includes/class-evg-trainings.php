<?php
/**
 * EVG_Trainings – Trainings, Anwesenheit und Übungsleiter-Quartalsabrechnung (Fachlogik).
 *
 * Konzept: Gruppenleiter.md im App-Repository. Diese Klasse enthält Tabellen, Stammdaten,
 * Rechte, Berechnung, Benachrichtigungen, Löschfrist und die Übernahme der Alt-Einheiten.
 * REST: EVG_Trainings_Api, Backend: EVG_Trainings_Admin.
 */
if (!defined('ABSPATH')) { exit; }

class EVG_Trainings {

    const SCHEMA_VERSION = 2; // 2: Zusatzvergütung (snap_bonus_rate, bonus_*)
    const SCHEMA_OPTION  = 'evg_trainings_schema';
    const CRON_HOOK      = 'evg_trainings_daily';

    /** Qualifikationsstufen in aufsteigender Reihenfolge. */
    const LEVELS = [
        'none'      => 'ÜL – ohne Lizenz',
        'assistant' => 'ÜL-Assistent/in (mit Lehrgang)',
        'license'   => 'Gültige ÜL-Lizenz',
    ];

    /** Startbestand der Stundensätze (Excel-Vorlage 09/2023). */
    const DEFAULT_RATES = ['none' => 6.50, 'assistant' => 9.50, 'license' => 13.00];
    const DEFAULT_RATES_FROM = '2023-09-01';

    const DEFAULT_DEPARTMENTS = [
        'Basketball', 'Coronarsport', 'Damenriege', 'Handball', 'Herrenriege', 'Judo',
        'Radsport OL', 'Tischtennis', 'Turnen/Tanzen/Leichtathletik',
    ];

    /** Kürzel am Anfang des Gruppennamens → Abteilung (Vorschlag, Admin bestätigt). */
    const DEPARTMENT_RULES = [
        'Basketball' => 'Basketball', 'HB' => 'Handball', 'TU' => 'Turnen/Tanzen/Leichtathletik',
        'LA' => 'Turnen/Tanzen/Leichtathletik', 'TT' => 'Tischtennis', 'RSO' => 'Radsport OL',
        'JU' => 'Judo', 'HR' => 'Herrenriege', 'DR' => 'Damenriege', 'Koronar' => 'Coronarsport',
    ];

    const DEFAULT_TAX_NOTICE = 'Ich wurde durch den TV Miesbach darauf hingewiesen, dass ich diesen Gesamtbetrag selbstständig zu versteuern habe. Mir ist bekannt, dass gemäß § 3 Nr. 26 EStG für nebenberufliche Übungsleiter-Tätigkeiten € 3.300 jährlich steuerfrei sind.';

    const STATUS_LABELS = [
        'draft' => 'Entwurf', 'submitted' => 'Eingereicht', 'rejected' => 'Zurückgewiesen',
        'approved' => 'Genehmigt', 'paid' => 'Ausgezahlt',
    ];

    /** Status, in denen Trainings einer Abrechnung änderbar sind. */
    const EDITABLE = ['draft', 'rejected'];

    public function __construct() {
        add_action(self::CRON_HOOK, [__CLASS__, 'daily']);
        add_action('init', [__CLASS__, 'schedule_cron']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Tabellen
    // ─────────────────────────────────────────────────────────────────────────

    public static function t($name) {
        global $wpdb;
        return $wpdb->prefix . 'evg_' . $name;
    }

    public static function ensure_tables($force = false) {
        if (!$force && (int)get_option(self::SCHEMA_OPTION, 0) >= self::SCHEMA_VERSION) return;
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE " . self::t('trainings') . " (
            id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            client_uuid       CHAR(36)        NULL,
            wp_user_id        BIGINT UNSIGNED NOT NULL,
            member_ev_id      VARCHAR(50)     NOT NULL DEFAULT '',
            group_ev_id       VARCHAR(191)    NOT NULL DEFAULT '',
            group_name        VARCHAR(200)    NOT NULL DEFAULT '',
            department_id     INT UNSIGNED    NOT NULL,
            settlement_id     BIGINT UNSIGNED NOT NULL,
            event_id          VARCHAR(50)     NULL,
            event_name        VARCHAR(500)    NULL,
            training_date     DATE            NOT NULL,
            start_time        TIME            NULL,
            end_time          TIME            NULL,
            hours             DECIMAL(4,2)    NOT NULL DEFAULT 0,
            qualification_key VARCHAR(30)     NOT NULL DEFAULT 'none',
            attendance_count  SMALLINT UNSIGNED NULL,
            note              TEXT            NULL,
            snap_hourly_rate  DECIMAL(6,2)    NULL,
            snap_amount       DECIMAL(8,2)    NULL,
            snap_bonus_rate   DECIMAL(6,2)    NULL,
            legacy_id         BIGINT UNSIGNED NULL,
            created_at        DATETIME        NOT NULL,
            updated_at        DATETIME        NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY client_uuid (client_uuid),
            UNIQUE KEY legacy_id (legacy_id),
            KEY user_date (wp_user_id,training_date),
            KEY settlement (settlement_id),
            KEY training_date (training_date)
        ) {$c};");
        dbDelta("CREATE TABLE " . self::t('training_attendance') . " (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            training_id     BIGINT UNSIGNED NOT NULL,
            member_ev_id    VARCHAR(50)     NULL,
            guest_name      VARCHAR(200)    NULL,
            display_name    VARCHAR(200)    NOT NULL DEFAULT '',
            is_group_member TINYINT(1)      NOT NULL DEFAULT 0,
            created_at      DATETIME        NOT NULL,
            PRIMARY KEY  (id),
            KEY training (training_id),
            KEY member (member_ev_id)
        ) {$c};");
        dbDelta("CREATE TABLE " . self::t('departments') . " (
            id     INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name   VARCHAR(100) NOT NULL,
            active TINYINT(1)   NOT NULL DEFAULT 1,
            PRIMARY KEY  (id)
        ) {$c};");
        dbDelta("CREATE TABLE " . self::t('department_groups') . " (
            group_ev_id   VARCHAR(191) NOT NULL,
            department_id INT UNSIGNED NOT NULL,
            PRIMARY KEY  (group_ev_id),
            KEY department (department_id)
        ) {$c};");
        dbDelta("CREATE TABLE " . self::t('department_heads') . " (
            department_id INT UNSIGNED    NOT NULL,
            wp_user_id    BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (department_id,wp_user_id),
            KEY user (wp_user_id)
        ) {$c};");
        dbDelta("CREATE TABLE " . self::t('trainer_rates') . " (
            id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
            qualification_key VARCHAR(30)  NOT NULL,
            hourly_rate       DECIMAL(6,2) NOT NULL,
            valid_from        DATE         NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY key_from (qualification_key,valid_from)
        ) {$c};");
        dbDelta("CREATE TABLE " . self::t('settlements') . " (
            id                       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            wp_user_id               BIGINT UNSIGNED NOT NULL,
            member_ev_id             VARCHAR(50)     NOT NULL DEFAULT '',
            year                     SMALLINT UNSIGNED NOT NULL,
            quarter                  TINYINT UNSIGNED NOT NULL,
            department_id            INT UNSIGNED    NOT NULL,
            status                   VARCHAR(16)     NOT NULL DEFAULT 'draft',
            snap_name                VARCHAR(200)    NULL,
            snap_iban_enc            TEXT            NULL,
            snap_iban_last4          CHAR(4)         NULL,
            snap_bic                 VARCHAR(11)     NULL,
            snap_bank                VARCHAR(100)    NULL,
            snap_qualification       VARCHAR(30)     NULL,
            snap_license_no          VARCHAR(50)     NULL,
            snap_license_valid_until DATE            NULL,
            snap_tax_notice          TEXT            NULL,
            total_trainings          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            total_hours              DECIMAL(6,2)    NOT NULL DEFAULT 0,
            total_amount             DECIMAL(8,2)    NOT NULL DEFAULT 0,
            bonus_hours              DECIMAL(6,2)    NOT NULL DEFAULT 0,
            bonus_amount             DECIMAL(8,2)    NOT NULL DEFAULT 0,
            bonus_label              VARCHAR(100)    NULL,
            is_legacy                TINYINT(1)      NOT NULL DEFAULT 0,
            confirmed_at             DATETIME        NULL,
            submitted_at             DATETIME        NULL,
            reviewed_by              BIGINT UNSIGNED NULL,
            reviewed_at              DATETIME        NULL,
            review_note              TEXT            NULL,
            paid_by                  BIGINT UNSIGNED NULL,
            paid_at                  DATETIME        NULL,
            created_at               DATETIME        NOT NULL,
            updated_at               DATETIME        NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY period (wp_user_id,year,quarter,department_id,is_legacy),
            KEY status (status),
            KEY department (department_id)
        ) {$c};");
        self::seed();
        if (!$force) update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
    }

    /** Startbestand: Abteilungen, Stundensätze, Einstellungen – nur wenn noch leer. */
    private static function seed() {
        global $wpdb;
        if (!(int)$wpdb->get_var("SELECT COUNT(*) FROM " . self::t('departments'))) {
            foreach (self::DEFAULT_DEPARTMENTS as $name) {
                $wpdb->insert(self::t('departments'), ['name' => $name, 'active' => 1]);
            }
        }
        if (!(int)$wpdb->get_var("SELECT COUNT(*) FROM " . self::t('trainer_rates'))) {
            foreach (self::DEFAULT_RATES as $key => $rate) {
                $wpdb->insert(self::t('trainer_rates'), ['qualification_key' => $key, 'hourly_rate' => $rate, 'valid_from' => self::DEFAULT_RATES_FROM]);
            }
        }
        add_option('evg_tax_notice_text', self::DEFAULT_TAX_NOTICE, '', false);
        add_option('evg_tax_allowance', 3300, '', false);
        add_option('evg_attendance_retention_months', 24, '', false);
        add_option('evg_cashier_email', '', '', false);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Rollen
    // ─────────────────────────────────────────────────────────────────────────

    public static function is_admin($uid) {
        return user_can($uid, 'manage_options');
    }

    /** Darf Trainings erfassen: ÜL, Co-AL oder AL mindestens einer Gruppe (EVG_Roles). */
    public static function is_trainer($uid) {
        return EVG_Roles::can_train($uid);
    }

    public static function is_cashier($uid) {
        return EVG_Roles::is_cashier($uid);
    }

    /** Abteilungen für Backend-Ansichten: Vorstand alle, sonst selbst geleitete. @return int[] */
    public static function head_departments($uid) {
        global $wpdb;
        if (!$uid) return [];
        if (EVG_Roles::is_board($uid)) {
            return array_map('intval', (array)$wpdb->get_col("SELECT id FROM " . self::t('departments')));
        }
        return EVG_Roles::lead_departments($uid);
    }

    public static function is_department_head($uid) {
        return EVG_Roles::is_head($uid);
    }

    public static function can_review($uid) {
        return EVG_Roles::can_review_any($uid);
    }

    /** Trainingsgruppen: als ÜL zugewiesen oder als Co-AL/AL geleitet. @return string[] */
    public static function trainer_group_ids($uid) {
        return EVG_Roles::training_groups($uid);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Abteilungen
    // ─────────────────────────────────────────────────────────────────────────

    /** @return array<int,string> id → Name */
    public static function departments($only_active = false) {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT id, name, active FROM " . self::t('departments') . ($only_active ? " WHERE active = 1" : "") . " ORDER BY name", ARRAY_A);
        $out = [];
        foreach ((array)$rows as $r) $out[(int)$r['id']] = (string)$r['name'];
        return $out;
    }

    public static function department_name($id) {
        global $wpdb;
        return (string)$wpdb->get_var($wpdb->prepare("SELECT name FROM " . self::t('departments') . " WHERE id = %d", $id));
    }

    /** Abteilung einer Gruppe (nur bestätigte Zuordnung, nur aktive Abteilung) oder 0. */
    public static function group_department($group_ev_id) {
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare(
            "SELECT g.department_id FROM " . self::t('department_groups') . " g
             JOIN " . self::t('departments') . " d ON d.id = g.department_id AND d.active = 1
             WHERE g.group_ev_id = %s", (string)$group_ev_id
        ));
    }

    /** Vorschlag Gruppe → Abteilung aus den Kürzel-Regeln. @return array<string,int> */
    public static function suggested_department_groups() {
        global $wpdb;
        $by_name = array_flip(array_map('mb_strtolower', self::departments()));
        $map = [];
        foreach ((array)$wpdb->get_results("SELECT group_id, name FROM {$wpdb->prefix}evg_groups", ARRAY_A) as $row) {
            $name = trim((string)$row['name']);
            if ($name === '' || preg_match('/nicht\s+aktiv|inaktiv|passiv/iu', $name)) continue;
            foreach ((array)apply_filters('evg_department_rules', self::DEPARTMENT_RULES) as $prefix => $dept) {
                $dept_id = $by_name[mb_strtolower($dept)] ?? null;
                if ($dept_id === null) continue;
                if (strcasecmp($name, $prefix) === 0 || stripos($name, $prefix . ' ') === 0) {
                    $map[(string)$row['group_id']] = (int)$dept_id;
                    break;
                }
            }
        }
        return $map;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Qualifikation und Sätze
    // ─────────────────────────────────────────────────────────────────────────

    public static function level_rank($key) {
        $i = array_search($key, array_keys(self::LEVELS), true);
        return $i === false ? -1 : $i;
    }

    /** Hinterlegte Höchstqualifikation eines ÜL. */
    public static function trainer_profile($uid) {
        $q = (string)get_user_meta($uid, 'evg_qualification', true);
        if (!isset(self::LEVELS[$q])) $q = 'none';
        $until = (string)get_user_meta($uid, 'evg_license_valid_until', true);
        return [
            'qualification'       => $q,
            'license_no'          => (string)get_user_meta($uid, 'evg_license_no', true),
            'license_valid_until' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) ? $until : null,
        ];
    }

    /**
     * Qualifikation speichern (App: der ÜL selbst, WP-Profil: Admin; die letzte Änderung gilt).
     * Bei „license“ ist das Ablaufdatum Pflicht. Trainings in offenen Abrechnungen (Entwurf,
     * zurückgewiesen) bekommen danach die höchste am Trainingstag zulässige Stufe.
     * @return array|WP_Error neues Profil
     */
    public static function save_trainer_profile($uid, $qualification, $license_no, $license_valid_until) {
        $q = (string)$qualification;
        if (!isset(self::LEVELS[$q])) return new WP_Error('evg_qualification', 'Unbekannte Qualifikation.', ['status' => 400]);
        $no = mb_substr(trim(sanitize_text_field((string)$license_no)), 0, 50);
        $until = trim((string)$license_valid_until);
        if ($until !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
            return new WP_Error('evg_license_date', 'Ungültiges Datum für „Lizenz gültig bis“.', ['status' => 400]);
        }
        if ($q === 'license' && $until === '') {
            return new WP_Error('evg_license_date', 'Bitte angeben, bis wann die Lizenz gültig ist.', ['status' => 422]);
        }
        if ($q !== 'license') { $no = ''; $until = ''; }
        update_user_meta($uid, 'evg_qualification', $q);
        update_user_meta($uid, 'evg_license_no', $no);
        update_user_meta($uid, 'evg_license_valid_until', $until);
        self::apply_profile_to_open_trainings($uid);
        return self::trainer_profile($uid);
    }

    /** Trainings offener Abrechnungen auf die höchste am Trainingstag zulässige Stufe setzen. @return int geänderte Trainings */
    public static function apply_profile_to_open_trainings($uid) {
        global $wpdb;
        $phs = implode(',', array_fill(0, count(self::EDITABLE), '%s'));
        $rows = (array)$wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.training_date, t.qualification_key, t.settlement_id FROM " . self::t('trainings') . " t
             JOIN " . self::t('settlements') . " s ON s.id = t.settlement_id
             WHERE t.wp_user_id = %d AND s.is_legacy = 0 AND s.status IN ($phs)",
            $uid, ...self::EDITABLE
        ), ARRAY_A);
        $changed = 0; $touched = [];
        foreach ($rows as $r) {
            $max = self::max_level_on($uid, $r['training_date']);
            if ($r['qualification_key'] === $max) continue;
            $wpdb->update(self::t('trainings'), ['qualification_key' => $max, 'updated_at' => current_time('mysql')], ['id' => (int)$r['id']]);
            $touched[(int)$r['settlement_id']] = true;
            $changed++;
        }
        foreach (array_keys($touched) as $sid) self::refresh_totals($sid);
        return $changed;
    }

    /** Höchste am Datum zulässige Stufe: nach Ablauf der Lizenz nur noch „Assistent/in“ (taggenau). */
    public static function max_level_on($uid, $date) {
        $p = self::trainer_profile($uid);
        if ($p['qualification'] === 'license' && $p['license_valid_until'] && $date > $p['license_valid_until']) {
            return 'assistant';
        }
        return $p['qualification'];
    }

    /** @return string[] am Datum wählbare Stufen */
    public static function allowed_levels_on($uid, $date) {
        $max = self::level_rank(self::max_level_on($uid, $date));
        return array_values(array_filter(array_keys(self::LEVELS), fn($k) => self::level_rank($k) <= $max));
    }

    /** Am Datum gültiger Stundensatz oder null. */
    public static function rate_on($key, $date) {
        global $wpdb;
        $rate = $wpdb->get_var($wpdb->prepare(
            "SELECT hourly_rate FROM " . self::t('trainer_rates') . " WHERE qualification_key = %s AND valid_from <= %s ORDER BY valid_from DESC LIMIT 1",
            $key, $date
        ));
        return $rate === null ? null : (float)$rate;
    }

    public static function rates() {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT id, qualification_key, hourly_rate, valid_from FROM " . self::t('trainer_rates') . " ORDER BY qualification_key, valid_from", ARRAY_A);
        return array_map(fn($r) => [
            'id' => (int)$r['id'],
            'qualification_key' => $r['qualification_key'],
            'label' => self::LEVELS[$r['qualification_key']] ?? $r['qualification_key'],
            'hourly_rate' => (float)$r['hourly_rate'],
            'valid_from' => $r['valid_from'],
        ], (array)$rows);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Berechnung
    // ─────────────────────────────────────────────────────────────────────────

    public static function quarter_of($date) {
        return [(int)substr($date, 0, 4), intdiv((int)substr($date, 5, 2) - 1, 3) + 1];
    }

    public static function quarter_range($year, $quarter) {
        $start = sprintf('%04d-%02d-01', $year, ($quarter - 1) * 3 + 1);
        $end = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $quarter * 3)));
        return [$start, $end];
    }

    /** Dauer in Stunden, auf Viertelstunden gerundet; 0 bei ungültigen Zeiten. */
    public static function hours_between($start, $end) {
        $s = self::minutes($start);
        $e = self::minutes($end);
        if ($s === null || $e === null || $e <= $s) return 0.0;
        return round(($e - $s) / 15) * 0.25;
    }

    private static function minutes($time) {
        if (!is_string($time) || !preg_match('/^(\d{2}):(\d{2})(?::\d{2})?$/', $time, $m)) return null;
        if ((int)$m[1] > 23 || (int)$m[2] > 59) return null;
        return (int)$m[1] * 60 + (int)$m[2];
    }

    public static function amount($hours, $rate) {
        return round((float)$hours * (float)$rate, 2);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Abrechnungen
    // ─────────────────────────────────────────────────────────────────────────

    public static function settlement($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::t('settlements') . " WHERE id = %d", $id), ARRAY_A);
    }

    /** Abrechnung eines Zeitraums. $legacy = 1: Archiv-Abrechnung aus der Übernahme der Alt-Einheiten. */
    public static function find_settlement($uid, $year, $quarter, $dept, $legacy = 0) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . self::t('settlements') . " WHERE wp_user_id = %d AND year = %d AND quarter = %d AND department_id = %d AND is_legacy = %d",
            $uid, $year, $quarter, $dept, $legacy ? 1 : 0
        ), ARRAY_A);
    }

    /** Abrechnung des Zeitraums holen oder (als Entwurf bzw. mit $status) anlegen. */
    public static function settlement_for($uid, $date, $dept, $status = 'draft', $legacy = 0) {
        [$year, $quarter] = self::quarter_of($date);
        return self::settlement_for_period($uid, $year, $quarter, $dept, $status, $legacy);
    }

    public static function next_quarter($year, $quarter) {
        return (int)$quarter === 4 ? [(int)$year + 1, 1] : [(int)$year, (int)$quarter + 1];
    }

    /** Laufende Nummer eines Quartals zum Vergleichen (Q1 2027 > Q4 2026). */
    public static function period_index($year, $quarter) {
        return (int)$year * 4 + (int)$quarter - 1;
    }

    /**
     * Offene Abrechnung für ein neues Training: die seines Quartals – oder, wenn diese schon
     * eingereicht, genehmigt oder ausgezahlt ist, die nächste offene (Nachtrag). Das Datum bleibt echt.
     */
    public static function open_settlement_for($uid, $date, $dept) {
        [$year, $quarter] = self::quarter_of($date);
        for ($i = 0; $i < 12; $i++) {
            $s = self::find_settlement($uid, $year, $quarter, $dept);
            if (!$s || in_array($s['status'], self::EDITABLE, true)) break;
            [$year, $quarter] = self::next_quarter($year, $quarter);
        }
        return self::settlement_for_period($uid, $year, $quarter, $dept);
    }

    /** Trainings einer Abrechnung, die aus früheren Quartalen nachgetragen wurden. */
    public static function carryover($settlement) {
        global $wpdb;
        $s = is_array($settlement) ? $settlement : self::settlement($settlement);
        if (!$s || $s['is_legacy']) return null;
        [$from] = self::quarter_range((int)$s['year'], (int)$s['quarter']);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT training_date, hours, qualification_key, snap_amount FROM " . self::t('trainings') . " WHERE settlement_id = %d AND training_date < %s", $s['id'], $from
        ), ARRAY_A);
        if (!$rows) return null;
        $dates = array_column($rows, 'training_date');
        $hours = 0.0; $amount = 0.0;
        $editable = in_array($s['status'], self::EDITABLE, true);
        foreach ($rows as $r) {
            $hours += (float)$r['hours'];
            $amount += !$editable && $r['snap_amount'] !== null
                ? (float)$r['snap_amount']
                : self::amount($r['hours'], (float)self::rate_on($r['qualification_key'], $r['training_date']));
        }
        return ['count' => count($rows), 'hours' => round($hours, 2), 'amount' => round($amount, 2), 'from' => min($dates), 'to' => max($dates)];
    }

    public static function settlement_for_period($uid, $year, $quarter, $dept, $status = 'draft', $legacy = 0) {
        global $wpdb;
        $row = self::find_settlement($uid, $year, $quarter, $dept, $legacy);
        if ($row) return $row;
        $now = current_time('mysql');
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO " . self::t('settlements') . " (wp_user_id, member_ev_id, year, quarter, department_id, status, is_legacy, created_at, updated_at) VALUES (%d, %s, %d, %d, %d, %s, %d, %s, %s)",
            $uid, (string)get_user_meta($uid, 'evg_member_id', true), $year, $quarter, $dept, $status, $legacy ? 1 : 0, $now, $now
        ));
        return self::find_settlement($uid, $year, $quarter, $dept, $legacy);
    }

    /** Summen aus den Trainings neu berechnen. Vor dem Einreichen mit aktuellen Sätzen, danach aus dem Snapshot. */
    public static function refresh_totals($settlement_id) {
        global $wpdb;
        $s = self::settlement($settlement_id);
        if (!$s) return;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT wp_user_id, group_ev_id, department_id, training_date, hours, qualification_key, snap_amount, snap_bonus_rate FROM " . self::t('trainings') . " WHERE settlement_id = %d", $settlement_id
        ), ARRAY_A);
        $hours = 0.0; $amount = 0.0; $bonus_hours = 0.0; $bonus = 0.0;
        $has_bonus = class_exists('EVG_Bonus');
        foreach ((array)$rows as $r) {
            $hours += (float)$r['hours'];
            $br = $has_bonus ? EVG_Bonus::training_rate($r, $s['status']) : null;
            if ($br !== null) { $bonus_hours += (float)$r['hours']; $bonus += self::amount($r['hours'], $br); }
            if (in_array($s['status'], self::EDITABLE, true) || $r['snap_amount'] === null) {
                $amount += self::amount($r['hours'], (float)self::rate_on($r['qualification_key'], $r['training_date']));
            } else {
                $amount += (float)$r['snap_amount'];
            }
        }
        $wpdb->update(self::t('settlements'), [
            'total_trainings' => count((array)$rows),
            'total_hours' => round($hours, 2),
            'total_amount' => round($amount, 2),
            'bonus_hours' => round($bonus_hours, 2),
            'bonus_amount' => round($bonus, 2),
            'bonus_label' => $bonus > 0 && ($c = EVG_Bonus::config((int)$s['department_id'])) ? $c['label'] : null,
            'updated_at' => current_time('mysql'),
        ], ['id' => $settlement_id]);
    }

    /** Leere Entwürfe entfernen (nach Verschieben oder Löschen eines Trainings). */
    public static function drop_if_empty($settlement_id) {
        global $wpdb;
        $s = self::settlement($settlement_id);
        if (!$s || $s['status'] !== 'draft') return;
        $count = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::t('trainings') . " WHERE settlement_id = %d", $settlement_id));
        if ($count === 0) $wpdb->delete(self::t('settlements'), ['id' => $settlement_id]);
    }

    public static function mask_iban_last4($last4) {
        return $last4 ? '•••• ' . $last4 : '';
    }

    // ─────────────────────────────────────────────────────────────────────────
    // IBAN
    // ─────────────────────────────────────────────────────────────────────────

    public static function normalize_iban($iban) {
        return strtoupper(preg_replace('/\s+/', '', (string)$iban));
    }

    /** Prüfziffer nach ISO 13616 (Modulo 97). */
    public static function iban_valid($iban) {
        $iban = self::normalize_iban($iban);
        if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) return false;
        if (substr($iban, 0, 2) === 'DE' && strlen($iban) !== 22) return false;
        $moved = substr($iban, 4) . substr($iban, 0, 4);
        $digits = '';
        foreach (str_split($moved) as $ch) $digits .= ctype_alpha($ch) ? (string)(ord($ch) - 55) : $ch;
        $rest = 0;
        foreach (str_split($digits, 7) as $chunk) $rest = (int)(($rest . $chunk) % 97);
        return $rest === 1;
    }

    /** Schlüssel: EVG_SETTLEMENT_KEY aus wp-config.php, sonst aus den WordPress-Salts abgeleitet. */
    private static function key() {
        $secret = defined('EVG_SETTLEMENT_KEY') ? EVG_SETTLEMENT_KEY : wp_salt('auth') . '|evg-settlement';
        return hash('sha256', $secret, true);
    }

    public static function encrypt($plain) {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt($stored) {
        $raw = base64_decode((string)$stored, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return '';
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::key());
        return $plain === false ? '' : $plain;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Statuswechsel (gemeinsam für App und Backend)
    // ─────────────────────────────────────────────────────────────────────────

    /** Genehmigen oder zurückweisen. Prüft Rechte; eigene Abrechnungen nie. */
    public static function review($id, $uid, $action, $note = '') {
        global $wpdb;
        $s = self::settlement($id);
        if (!$s) return new WP_Error('evg_settlement_missing', 'Abrechnung nicht gefunden.', ['status' => 404]);
        if ((int)$s['wp_user_id'] === (int)$uid) return new WP_Error('evg_settlement_own', 'Eigene Abrechnungen kann jemand anderes prüfen.', ['status' => 403]);
        if (!EVG_Roles::can_review_settlement($uid, $s)) return new WP_Error('evg_settlement_forbidden', 'Diese Abrechnung darfst du nicht prüfen.', ['status' => 403]);
        if ($s['status'] !== 'submitted') return new WP_Error('evg_settlement_state', 'Die Abrechnung ist nicht (mehr) eingereicht.', ['status' => 409]);
        $note = trim((string)$note);
        if ($action === 'reject' && $note === '') return new WP_Error('evg_note_required', 'Bitte einen Grund für die Zurückweisung angeben.', ['status' => 400]);
        if (!in_array($action, ['approve', 'reject'], true)) return new WP_Error('evg_action', 'Ungültige Aktion.', ['status' => 400]);
        $status = $action === 'approve' ? 'approved' : 'rejected';
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE " . self::t('settlements') . " SET status = %s, reviewed_by = %d, reviewed_at = %s, review_note = %s, updated_at = %s WHERE id = %d AND status = 'submitted'",
            $status, $uid, current_time('mysql'), $note !== '' ? $note : null, current_time('mysql'), $id
        ));
        if ($updated !== 1) return new WP_Error('evg_settlement_state', 'Die Abrechnung wurde gerade geändert. Bitte neu laden.', ['status' => 409]);
        if ($status === 'rejected') {
            // Snapshot verwerfen: nach der Korrektur rechnet das neue Einreichen neu.
            $wpdb->query($wpdb->prepare("UPDATE " . self::t('trainings') . " SET snap_hourly_rate = NULL, snap_amount = NULL, snap_bonus_rate = NULL WHERE settlement_id = %d", $id));
            self::refresh_totals($id);
        }
        $s = self::settlement($id);
        self::notify_review($s);
        return $s;
    }

    /** Als ausgezahlt markieren (nur Backend, Kassier/Administrator). */
    public static function mark_paid($id, $uid) {
        global $wpdb;
        if (!self::is_cashier($uid)) return new WP_Error('evg_cashier', 'Nur Kassier oder Administrator.', ['status' => 403]);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE " . self::t('settlements') . " SET status = 'paid', paid_by = %d, paid_at = %s, updated_at = %s WHERE id = %d AND status = 'approved'",
            $uid, current_time('mysql'), current_time('mysql'), $id
        ));
        if ($updated !== 1) return new WP_Error('evg_settlement_state', 'Nur genehmigte Abrechnungen können ausgezahlt werden.', ['status' => 409]);
        $s = self::settlement($id);
        self::push([(int)$s['wp_user_id']], 'settlement-paid-' . $id, 'Abrechnung ausgezahlt',
            sprintf('Deine Abrechnung Q%d %d (%s) wurde ausgezahlt.', $s['quarter'], $s['year'], self::department_name($s['department_id'])), $s, 'mine');
        return $s;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Benachrichtigungen
    // ─────────────────────────────────────────────────────────────────────────

    private static function push(array $users, $key, $title, $body, array $s, $view) {
        if (!class_exists('EVG_App_Push') || !$users) return;
        EVG_App_Push::enqueue($users, $key, [
            'title' => $title, 'body' => $body,
            'data' => ['feature' => 'training-settlement', 'settlementId' => (int)$s['id'], 'view' => $view],
        ]);
    }

    public static function notify_submitted(array $s) {
        global $wpdb;
        $heads = EVG_Roles::settlement_responsible($s);
        self::push($heads, 'settlement-submitted-' . $s['id'] . '-' . strtotime((string)$s['submitted_at']), 'Neue Abrechnung',
            sprintf('Eine Abrechnung für Q%d %d (%s) wartet auf deine Prüfung.', $s['quarter'], $s['year'], self::department_name($s['department_id'])), $s, 'review');
    }

    private static function notify_review(array $s) {
        $dept = self::department_name($s['department_id']);
        if ($s['status'] === 'approved') {
            self::push([(int)$s['wp_user_id']], 'settlement-approved-' . $s['id'], 'Abrechnung genehmigt',
                sprintf('Deine Abrechnung Q%d %d (%s) wurde genehmigt.', $s['quarter'], $s['year'], $dept), $s, 'mine');
            self::mail_cashier($s);
            if (class_exists('EVG_Bonus')) EVG_Bonus::mail_department($s);
            $cashiers = array_values(array_diff(EVG_Roles::cashiers(), [(int)$s['wp_user_id']]));
            self::push($cashiers, 'settlement-payout-' . $s['id'], 'Abrechnung auszahlen',
                sprintf('Eine genehmigte Abrechnung für Q%d %d (%s) wartet auf die Auszahlung.', $s['quarter'], $s['year'], $dept), $s, 'payout');
        } else {
            self::push([(int)$s['wp_user_id']], 'settlement-rejected-' . $s['id'] . '-' . strtotime((string)$s['reviewed_at']), 'Abrechnung zurückgewiesen',
                sprintf('Deine Abrechnung Q%d %d (%s) wurde zurückgewiesen. Den Grund siehst du in der App.', $s['quarter'], $s['year'], $dept), $s, 'mine');
        }
    }

    private static function mail_cashier(array $s) {
        $to = array_filter(array_map('trim', explode(',', (string)get_option('evg_cashier_email', ''))), 'is_email');
        if (!$to) return;
        $reviewer = get_userdata((int)$s['reviewed_by']);
        $body = sprintf(
            "Eine Übungsleiter-Abrechnung wurde genehmigt und kann ausgezahlt werden.\n\nÜbungsleiter: %s\nAbteilung: %s\nZeitraum: Q%d %d\nTrainings: %d\nStunden: %s\nBetrag: %s €\nGenehmigt von: %s\n\nAbrechnung im Backend: %s\n%s",
            $s['snap_name'], self::department_name($s['department_id']), $s['quarter'], $s['year'], $s['total_trainings'],
            number_format((float)$s['total_hours'], 2, ',', '.'), number_format((float)$s['total_amount'], 2, ',', '.'),
            $reviewer ? $reviewer->display_name : '–',
            admin_url('admin.php?page=evg-settlements&id=' . (int)$s['id']),
            (float)($s['bonus_amount'] ?? 0) > 0 ? sprintf("\nHinweis: Die %s über %s € ist im Betrag nicht enthalten. Sie zahlt die Abteilung und wurde getrennt an deren Kasse gemeldet.\n", $s['bonus_label'] ?: 'Zusatzvergütung', number_format((float)$s['bonus_amount'], 2, ',', '.')) : ''
        );
        wp_mail($to, sprintf('Abrechnung genehmigt: %s, Q%d %d', $s['snap_name'], $s['quarter'], $s['year']), $body);
    }

    /** Empfänger und Zustand werden vor dem Versand erneut geprüft (EVG_App_Push). */
    public static function can_receive_push($uid, array $payload) {
        $s = self::settlement((int)($payload['data']['settlementId'] ?? 0));
        if (!$s) return false;
        if (($payload['data']['view'] ?? '') === 'review') {
            return $s['status'] === 'submitted' && EVG_Roles::can_review_settlement($uid, $s);
        }
        if (($payload['data']['view'] ?? '') === 'payout') return $s['status'] === 'approved' && in_array((int)$uid, EVG_Roles::cashiers(), true);
        if (($payload['data']['view'] ?? '') === 'reminder') return (int)$s['wp_user_id'] === (int)$uid && in_array($s['status'], self::EDITABLE, true);
        return (int)$s['wp_user_id'] === (int)$uid;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Täglicher Lauf: Löschfrist, Quartals-Erinnerung
    // ─────────────────────────────────────────────────────────────────────────

    public static function schedule_cron() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(strtotime('tomorrow 04:15', current_time('timestamp')) - (int)(get_option('gmt_offset') * HOUR_IN_SECONDS), 'daily', self::CRON_HOOK);
        }
    }

    public static function daily() {
        self::purge_attendance();
        self::quarter_reminder();
    }

    /** Anwesenheitsnamen nach der Löschfrist entfernen; die Anzahl am Training bleibt. */
    public static function purge_attendance($today = null) {
        global $wpdb;
        $months = max(1, (int)get_option('evg_attendance_retention_months', 24));
        $cutoff = date('Y-m-d', strtotime(($today ?: current_time('Y-m-d')) . " -{$months} months"));
        return (int)$wpdb->query($wpdb->prepare(
            "DELETE a FROM " . self::t('training_attendance') . " a JOIN " . self::t('trainings') . " t ON t.id = a.training_id WHERE t.training_date < %s",
            $cutoff
        ));
    }

    /** In der letzten Quartalswoche einmal an alle mit Entwurf im laufenden Quartal. */
    public static function quarter_reminder($today = null) {
        global $wpdb;
        $today = $today ?: current_time('Y-m-d');
        [$year, $quarter] = self::quarter_of($today);
        [, $end] = self::quarter_range($year, $quarter);
        if ((strtotime($end) - strtotime($today)) / DAY_IN_SECONDS > 6) return 0;
        $flag = "{$year}-Q{$quarter}";
        if (get_option('evg_trainings_reminder_sent') === $flag) return 0;
        update_option('evg_trainings_reminder_sent', $flag, false);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . self::t('settlements') . " WHERE year = %d AND quarter = %d AND status IN ('draft','rejected') AND total_trainings > 0",
            $year, $quarter
        ), ARRAY_A);
        foreach ((array)$rows as $s) {
            self::push([(int)$s['wp_user_id']], 'settlement-reminder-' . $s['id'], "Abrechnung Q{$quarter} einreichen",
                sprintf('Das Quartal endet am %s. Denk an deine Abrechnung (%s).', date('d.m.', strtotime($end)), self::department_name($s['department_id'])), $s, 'reminder');
        }
        return count((array)$rows);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Übernahme der Alt-Einheiten (evg_training_hours)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * pending → Training ohne Uhrzeit im Entwurf; approved/paid → Archiv-Abrechnung mit diesem
     * Status; rejected → nicht übernommen. Nur Einheiten, deren Gruppe einer Abteilung zugeordnet
     * ist; legacy_id verhindert doppelte Übernahme. Kann mehrfach laufen.
     * @return array{migrated:int,skipped_no_department:int,skipped_locked:int}
     */
    public static function migrate_legacy() {
        global $wpdb;
        $old = $wpdb->prefix . 'evg_training_hours';
        $result = ['migrated' => 0, 'skipped_no_department' => 0, 'skipped_locked' => 0];
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $old)) !== $old) return $result;
        $rows = $wpdb->get_results(
            "SELECT h.* FROM {$old} h LEFT JOIN " . self::t('trainings') . " t ON t.legacy_id = h.id
             WHERE t.id IS NULL AND h.status IN ('pending','approved','paid') ORDER BY h.training_date, h.id", ARRAY_A
        );
        $touched = [];
        foreach ((array)$rows as $h) {
            $dept = self::group_department($h['group_ev_id']);
            if (!$dept) { $result['skipped_no_department']++; continue; }
            $uid = (int)$h['wp_user_id'];
            $archived = $h['status'] !== 'pending';
            // Freigegebene/ausgezahlte Einheiten in eine eigene Archiv-Abrechnung, damit sie nie
            // zusammen mit offenen Trainings ein zweites Mal eingereicht werden.
            $s = self::settlement_for($uid, $h['training_date'], $dept, $archived ? $h['status'] : 'draft', $archived ? 1 : 0);
            if (!$s) continue;
            if (!$archived && !in_array($s['status'], self::EDITABLE, true)) { $result['skipped_locked']++; continue; }
            if ($archived && $h['status'] === 'approved' && $s['status'] === 'paid') {
                $wpdb->update(self::t('settlements'), ['status' => 'approved'], ['id' => (int)$s['id']]); // noch nicht alles ausgezahlt
            }
            $key = self::max_level_on($uid, $h['training_date']);
            $hours = round((float)$h['hours'] * 4) / 4;
            $rate = self::rate_on($key, $h['training_date']);
            $now = current_time('mysql');
            $wpdb->insert(self::t('trainings'), [
                'wp_user_id' => $uid,
                'member_ev_id' => (string)get_user_meta($uid, 'evg_member_id', true),
                'group_ev_id' => $h['group_ev_id'],
                'group_name' => $h['group_name'],
                'department_id' => $dept,
                'settlement_id' => (int)$s['id'],
                'training_date' => $h['training_date'],
                'hours' => $hours,
                'qualification_key' => $key,
                'note' => $h['note'],
                'snap_hourly_rate' => $archived ? $rate : null,
                'snap_amount' => $archived && $rate !== null ? self::amount($hours, $rate) : null,
                'legacy_id' => (int)$h['id'],
                'created_at' => $h['created_at'] ?: $now,
                'updated_at' => $now,
            ]);
            if ($wpdb->insert_id) {
                $result['migrated']++;
                $touched[(int)$s['id']] = true;
                if ($archived && empty($s['snap_name'])) {
                    $user = get_userdata($uid);
                    $p = self::trainer_profile($uid);
                    $wpdb->update(self::t('settlements'), [
                        'snap_name' => $user ? $user->display_name : $h['member_name'],
                        'snap_qualification' => $p['qualification'],
                        'snap_license_no' => $p['license_no'],
                        'snap_license_valid_until' => $p['license_valid_until'],
                        'submitted_at' => $h['created_at'],
                        'reviewed_by' => $h['approved_by'] ?: null,
                        'reviewed_at' => $h['approved_at'] ?: null,
                        'paid_at' => $h['paid_at'] ?: null,
                    ], ['id' => (int)$s['id']]);
                    $s['snap_name'] = 'x';
                }
            }
        }
        foreach (array_keys($touched) as $sid) self::refresh_totals($sid);
        return $result;
    }
}
