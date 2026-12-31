<?php
/**
 * Rollen & Rechte (Konzept: TV_Miesbach_APP/Rollen.md).
 *
 * IT-Admin        – Capability evg_board (Administratoren zählen mit)
 * Abteilungsleiter – Tabelle evg_department_heads (alle Gruppen seiner Abteilungen, live berechnet)
 * Co-Abteilungsleiter – Tabelle evg_department_co_heads (je Abteilung; kann alles wie der AL,
 *                       außer AL absetzen und Co-AL ernennen/entziehen)
 * Übungsleiter – Tabelle evg_role_assignments (je Gruppe)
 *
 * Sicht auf Mitglieder kommt nur aus Rollen. Alle Endpunkte fragen diese Klasse.
 */
if (!defined('ABSPATH')) exit;

class EVG_Roles {
    const SCHEMA_OPTION  = 'evg_roles_schema';
    const SCHEMA_VERSION = 2;
    /** Über POST /roles vergebbar (head: IT-Admin, co_head: je Abteilung, trainer: je Gruppe). */
    const ROLES          = ['co_head', 'trainer'];
    const LABELS = [
        'board' => 'IT-Admin', 'cashier' => 'Kassier', 'head' => 'Abteilungsleiter',
        'co_head' => 'Co-Abteilungsleiter', 'trainer' => 'Übungsleiter', 'member' => 'Mitglied',
    ];
    const PERMISSIONS = [
        'board'   => ['Alle Mitglieder sehen', 'Alle Abrechnungen genehmigen', 'Alle Rollen vergeben', 'Termine in allen Kalendern verwalten', 'Gruppenanträge genehmigen'],
        'cashier' => ['Genehmigte Abrechnungen auszahlen (im Backend)'],
        'head'    => ['Mitglieder aller Gruppen der Abteilung sehen', 'Trainings für alle Gruppen der Abteilung erfassen und abrechnen', 'Abrechnungen der Abteilung genehmigen', 'Co-Abteilungsleiter und Übungsleiter ernennen', 'Termine der Gruppen verwalten', 'Gruppenanträge genehmigen', 'Aufgaben zuweisen'],
        'co_head' => ['Mitglieder aller Gruppen der Abteilung sehen', 'Trainings für alle Gruppen der Abteilung erfassen und abrechnen', 'Abrechnungen der Abteilung genehmigen', 'Übungsleiter ernennen', 'Termine der Gruppen verwalten', 'Gruppenanträge genehmigen', 'Aufgaben zuweisen'],
        'trainer' => ['Mitglieder deiner Gruppen sehen', 'Anwesenheit erfassen', 'Stunden abrechnen', 'Termine deiner Gruppen verwalten', 'Gruppenanträge ansehen', 'Aufgaben zuweisen'],
        'member'  => ['Deine eigenen Daten sehen', 'Termine deiner Gruppen sehen', 'Gruppen beitreten'],
    ];

    public static function t() { global $wpdb; return $wpdb->prefix . 'evg_role_assignments'; }
    public static function t_co() { global $wpdb; return $wpdb->prefix . 'evg_department_co_heads'; }

    public static function ensure_table($force = false) {
        $have = (int)get_option(self::SCHEMA_OPTION, 0);
        if (!$force && $have >= self::SCHEMA_VERSION) return;
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE " . self::t_co() . " (
            department_id INT UNSIGNED    NOT NULL,
            wp_user_id    BIGINT UNSIGNED NOT NULL,
            granted_by    BIGINT UNSIGNED NOT NULL DEFAULT 0,
            granted_at    DATETIME        NOT NULL,
            PRIMARY KEY  (department_id,wp_user_id),
            KEY user (wp_user_id)
        ) {$wpdb->get_charset_collate()};");
        if ($have === 1) self::migrate_co_heads();
        dbDelta("CREATE TABLE " . self::t() . " (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            wp_user_id  BIGINT UNSIGNED NOT NULL,
            role        VARCHAR(20)     NOT NULL,
            group_ev_id VARCHAR(191)    NOT NULL,
            granted_by  BIGINT UNSIGNED NOT NULL DEFAULT 0,
            granted_at  DATETIME        NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY user_role_group (wp_user_id,role,group_ev_id),
            KEY role_group (role,group_ev_id)
        ) {$wpdb->get_charset_collate()};");
        if (!$force) update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Grundbausteine
    // ─────────────────────────────────────────────────────────────────────────

    public static function is_board($uid) {
        return $uid > 0 && (user_can($uid, 'manage_options') || user_can($uid, 'evg_board'));
    }

    public static function is_cashier($uid) {
        return $uid > 0 && (user_can($uid, 'manage_options') || user_can($uid, 'evg_cashier'));
    }

    /** Abteilungen, die jemand selbst leitet (ohne IT-Admin-Erweiterung). @return int[] */
    public static function head_departments($uid) {
        global $wpdb;
        if (!$uid) return [];
        return array_map('intval', (array)$wpdb->get_col($wpdb->prepare(
            "SELECT h.department_id FROM {$wpdb->prefix}evg_department_heads h
             JOIN {$wpdb->prefix}evg_departments d ON d.id = h.department_id AND d.active = 1
             WHERE h.wp_user_id = %d", $uid
        )));
    }

    /** Gruppen aktiver Abteilungen (optional eingeschränkt). @return string[] */
    public static function department_groups(?array $departments = null) {
        global $wpdb;
        if ($departments !== null && !$departments) return [];
        $where = '';
        if ($departments !== null) {
            $where = $wpdb->prepare(' AND dg.department_id IN (' . implode(',', array_fill(0, count($departments), '%d')) . ')', ...array_map('intval', $departments));
        }
        return array_map('strval', (array)$wpdb->get_col(
            "SELECT dg.group_ev_id FROM {$wpdb->prefix}evg_department_groups dg
             JOIN {$wpdb->prefix}evg_departments d ON d.id = dg.department_id AND d.active = 1
             JOIN {$wpdb->prefix}evg_groups g ON g.group_id = dg.group_ev_id
             WHERE 1=1{$where}"
        ));
    }

    /** Abteilung einer Gruppe (nur aktive) oder 0. */
    public static function group_department($group_id) {
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare(
            "SELECT dg.department_id FROM {$wpdb->prefix}evg_department_groups dg
             JOIN {$wpdb->prefix}evg_departments d ON d.id = dg.department_id AND d.active = 1
             WHERE dg.group_ev_id = %s", (string)$group_id
        ));
    }

    /** Gruppen, die jemandem in einer Rolle zugewiesen sind (nur existierende Gruppen). @return string[] */
    public static function assigned($uid, $role) {
        global $wpdb;
        if (!$uid) return [];
        return array_map('strval', (array)$wpdb->get_col($wpdb->prepare(
            "SELECT a.group_ev_id FROM " . self::t() . " a JOIN {$wpdb->prefix}evg_groups g ON g.group_id = a.group_ev_id
             WHERE a.wp_user_id = %d AND a.role = %s ORDER BY a.group_ev_id", $uid, $role
        )));
    }

    /** Abteilungen, in denen jemand Co-Abteilungsleiter ist (nur aktive). @return int[] */
    public static function co_head_departments($uid) {
        global $wpdb;
        if (!$uid) return [];
        return array_map('intval', (array)$wpdb->get_col($wpdb->prepare(
            "SELECT c.department_id FROM " . self::t_co() . " c
             JOIN {$wpdb->prefix}evg_departments d ON d.id = c.department_id AND d.active = 1
             WHERE c.wp_user_id = %d", $uid
        )));
    }

    /** Abteilungen, die jemand leitet oder mitleitet. @return int[] */
    public static function lead_departments($uid) {
        return array_values(array_unique(array_merge(self::head_departments($uid), self::co_head_departments($uid))));
    }

    /** Co-Abteilungsleiter einer Abteilung. @return int[] */
    public static function co_heads_of($department_id) {
        global $wpdb;
        return array_map('intval', (array)$wpdb->get_col($wpdb->prepare("SELECT wp_user_id FROM " . self::t_co() . " WHERE department_id = %d", $department_id)));
    }

    /** Abteilungsleiter einer Abteilung. @return int[] */
    public static function heads_of($department_id) {
        global $wpdb;
        return array_map('intval', (array)$wpdb->get_col($wpdb->prepare("SELECT wp_user_id FROM {$wpdb->prefix}evg_department_heads WHERE department_id = %d", $department_id)));
    }

    public static function trainer_groups($uid) { return self::assigned($uid, 'trainer'); }
    public static function co_head_groups($uid) { return self::department_groups(self::co_head_departments($uid) ?: []); }
    public static function head_groups($uid)    { return self::department_groups(self::head_departments($uid) ?: []); }

    /** Alle Gruppen, die jemand leitet (ÜL, Co-AL, AL). @return string[] */
    public static function led_groups($uid) {
        return array_values(array_unique(array_merge(self::trainer_groups($uid), self::co_head_groups($uid), self::head_groups($uid))));
    }

    /** Gruppen, deren Abrechnungen und Anträge jemand genehmigen darf (ohne IT-Admin). @return string[] */
    public static function review_groups($uid) {
        return array_values(array_unique(array_merge(self::co_head_groups($uid), self::head_groups($uid))));
    }

    /** Sicht auf Mitglieder: [alle?, Gruppen]. */
    public static function member_scope($uid) {
        if (self::is_board($uid)) return [true, []];
        return [false, self::led_groups($uid)];
    }

    public static function is_trainer($uid)  { return (bool)self::trainer_groups($uid); }
    /** Gruppen, für die jemand Trainings erfassen und abrechnen darf: ÜL, Co-AL und AL ihrer Gruppen. */
    public static function training_groups($uid) { return self::led_groups($uid); }
    public static function can_train($uid)   { return (bool)self::training_groups($uid); }
    public static function is_co_head($uid)  { return (bool)self::co_head_departments($uid); }
    public static function is_head($uid)     { return (bool)self::head_departments($uid); }
    public static function can_review_any($uid) { return self::is_board($uid) || self::is_head($uid) || self::is_co_head($uid); }

    // ─────────────────────────────────────────────────────────────────────────
    // Abrechnungen
    // ─────────────────────────────────────────────────────────────────────────

    /** Gruppen der Trainings einer Abrechnung. @return string[] */
    public static function settlement_groups($settlement_id) {
        global $wpdb;
        return array_map('strval', (array)$wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT group_ev_id FROM {$wpdb->prefix}evg_trainings WHERE settlement_id = %d", $settlement_id
        )));
    }

    /** Darf prüfen: IT-Admin, AL oder Co-AL der Abteilung. Nie eigene. */
    public static function can_review_settlement($uid, array $s) {
        if (!$uid || (int)$s['wp_user_id'] === (int)$uid) return false;
        if (self::is_board($uid)) return true;
        return in_array((int)$s['department_id'], self::lead_departments($uid), true);
    }

    /** SQL-Bedingung (Tabelle evg_settlements ohne Alias), welche Abrechnungen jemand prüfen darf. Eigene sind nicht ausgeschlossen. */
    public static function review_sql($uid) {
        global $wpdb;
        if (self::is_board($uid)) return '1=1';
        $depts = self::lead_departments($uid);
        if (!$depts) return '0=1';
        return $wpdb->prepare('department_id IN (' . implode(',', array_fill(0, count($depts), '%d')) . ')', ...$depts);
    }

    /** Wer über eine eingereichte Abrechnung benachrichtigt wird (AL + Co-AL der Abteilung, ohne Einreicher). @return int[] */
    public static function settlement_reviewers(array $s) {
        $ids = array_merge(self::heads_of((int)$s['department_id']), self::co_heads_of((int)$s['department_id']));
        return array_values(array_diff(array_unique($ids), [(int)$s['wp_user_id']]));
    }

    /** Wer eine Abrechnung prüfen soll: AL/Co-AL der Abteilung, sonst (keiner da außer dem Einreicher) der IT-Admin. @return int[] */
    public static function settlement_responsible(array $s) {
        return self::settlement_reviewers($s) ?: array_values(array_diff(self::board_users(), [(int)$s['wp_user_id']]));
    }

    /** Kassier ausdrücklich per Capability (Administratoren zählen hier nicht). @return int[] */
    public static function cashiers() {
        return array_map('intval', get_users(['capability' => 'evg_cashier', 'fields' => 'ID']));
    }

    /**
     * Offene Aufgaben, für die jemand zuständig ist (Badge in der App, Zahl in Push-Nachrichten).
     * Abrechnungen gehen an AL/Co-AL der Abteilung, nur ohne Leitung an den IT-Admin.
     * Offene Gruppenanträge zählen bei AL/Co-AL der Abteilung und immer auch beim IT-Admin (evg_board).
     * @return array{settlements:int,group_requests:int,payouts:int,total:int}
     */
    public static function open_tasks($uid) {
        global $wpdb;
        $uid = (int)$uid;
        $out = ['settlements' => 0, 'group_requests' => 0, 'payouts' => 0];
        if ($uid <= 0) return $out + ['total' => 0];
        $lead = self::lead_departments($uid);
        $board = self::is_board($uid);
        if ($lead || $board) {
            $rows = (array)$wpdb->get_results($wpdb->prepare(
                "SELECT id, wp_user_id, department_id FROM {$wpdb->prefix}evg_settlements WHERE status = 'submitted' AND wp_user_id <> %d", $uid
            ), ARRAY_A);
            foreach ($rows as $s) if (in_array($uid, self::settlement_responsible($s), true)) $out['settlements']++;
            if (class_exists('EVG_Group_Requests')) {
                $reqs = (array)$wpdb->get_results($wpdb->prepare(
                    "SELECT group_id FROM {$wpdb->prefix}evg_group_join_requests WHERE status IN ('pending','processing') AND requested_by <> %d", $uid
                ), ARRAY_A);
                $all = in_array($uid, self::board_users(), true);
                foreach ($reqs as $r) if ($all || in_array($uid, EVG_Group_Requests::reviewers_for($r['group_id']), true)) $out['group_requests']++;
            }
        }
        if (in_array($uid, self::cashiers(), true)) {
            $out['payouts'] = (int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}evg_settlements WHERE status = 'approved' AND wp_user_id <> %d", $uid
            ));
        }
        return $out + ['total' => array_sum($out)];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Rechte vergeben
    // ─────────────────────────────────────────────────────────────────────────

    /** Aktive Abteilungen. @return int[] */
    public static function active_departments() {
        global $wpdb;
        return array_map('intval', (array)$wpdb->get_col("SELECT id FROM {$wpdb->prefix}evg_departments WHERE active = 1"));
    }

    /**
     * Was jemand vergeben darf: co_head = Abteilungen (IT-Admin alle, AL seine), trainer = Gruppen
     * (IT-Admin alle, AL und Co-AL die Gruppen ihrer Abteilungen).
     * @return array{co_head:int[],trainer:string[]}
     */
    public static function grantable($uid) {
        if (self::is_board($uid)) return ['co_head' => self::active_departments(), 'trainer' => self::department_groups()];
        return ['co_head' => self::head_departments($uid), 'trainer' => self::department_groups(self::lead_departments($uid) ?: [])];
    }

    public static function can_manage($uid) {
        if (self::is_board($uid)) return true;
        return (bool)self::lead_departments($uid);
    }

    private static function err($code, $msg, $status = 400) { return new WP_Error($code, $msg, ['status' => $status]); }

    /** Abteilungsleiter ernennen/abberufen – nur IT-Admin. @return int[]|WP_Error geänderte Abteilungen */
    public static function change_head($by, $target, array $departments, $add) {
        global $wpdb;
        if (!self::is_board($by)) return self::err('evg_role_forbidden', 'Abteilungsleiter ernennt nur der IT-Admin.', 403);
        if (!get_userdata((int)$target)) return self::err('evg_role_user', 'Person nicht gefunden.', 404);
        $valid = array_map('intval', (array)$wpdb->get_col("SELECT id FROM {$wpdb->prefix}evg_departments WHERE active = 1"));
        $departments = array_values(array_unique(array_map('intval', $departments)));
        if (!$departments) return self::err('evg_role_groups', 'Bitte mindestens eine Abteilung wählen.');
        if (array_diff($departments, $valid)) return self::err('evg_role_forbidden', 'Unbekannte Abteilung.', 400);
        $tbl = $wpdb->prefix . 'evg_department_heads';
        $done = [];
        foreach ($departments as $d) {
            $ok = $add
                ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$tbl} (department_id, wp_user_id) VALUES (%d, %d)", $d, $target))
                : $wpdb->delete($tbl, ['department_id' => $d, 'wp_user_id' => (int)$target]);
            if ($ok) $done[] = $d;
        }
        if ($add && $done && (int)$target !== (int)$by && class_exists('EVG_App_Push')) {
            $names = array_intersect_key(EVG_Trainings::departments(), array_flip($done));
            EVG_App_Push::enqueue([(int)$target], 'role-head-' . md5(implode(',', $done) . microtime()), [
                'title' => 'Neue Rolle',
                'body'  => sprintf('Du bist jetzt Abteilungsleiter für %s.', implode(', ', $names)),
                'data'  => ['feature' => 'roles', 'view' => 'my-roles'],
            ]);
        }
        return $done;
    }

    /** Co-Abteilungsleiter ernennen/entziehen – IT-Admin oder AL der Abteilung. @return int[]|WP_Error geänderte Abteilungen */
    public static function change_co_head($by, $target, array $departments, $add) {
        global $wpdb;
        if (!get_userdata((int)$target)) return self::err('evg_role_user', 'Person nicht gefunden.', 404);
        if ((int)$target === (int)$by && !self::is_board($by)) {
            return self::err('evg_role_self', $add ? 'Du kannst dir nicht selbst eine Leitungsrolle geben.' : 'Deine eigene Leitungsrolle kann dir nur der Abteilungsleiter entziehen.', 403);
        }
        $departments = array_values(array_unique(array_map('intval', $departments)));
        if (!$departments) return self::err('evg_role_groups', 'Bitte mindestens eine Abteilung wählen.');
        if (array_diff($departments, self::grantable($by)['co_head'])) {
            return self::err('evg_role_forbidden', 'Co-Abteilungsleiter ernennt nur der Abteilungsleiter (oder der IT-Admin).', 403);
        }
        $done = [];
        foreach ($departments as $d) {
            $ok = $add
                ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO " . self::t_co() . " (department_id, wp_user_id, granted_by, granted_at) VALUES (%d, %d, %d, %s)", $d, $target, $by, current_time('mysql')))
                : $wpdb->delete(self::t_co(), ['department_id' => $d, 'wp_user_id' => (int)$target]);
            if ($ok) $done[] = $d;
        }
        if ($add && $done && (int)$target !== (int)$by && class_exists('EVG_App_Push')) {
            $names = array_intersect_key(EVG_Trainings::departments(), array_flip($done));
            EVG_App_Push::enqueue([(int)$target], 'role-co_head-' . md5(implode(',', $done) . microtime()), [
                'title' => 'Neue Rolle',
                'body'  => sprintf('Du bist jetzt Co-Abteilungsleiter für %s.', implode(', ', $names)),
                'data'  => ['feature' => 'roles', 'view' => 'my-roles'],
            ]);
        }
        return $done;
    }

    /** Altes Modell (Co-AL je Gruppe) → je Abteilung. Wer schon AL der Abteilung ist, braucht keinen Eintrag. */
    public static function migrate_co_heads() {
        global $wpdb;
        $rows = (array)$wpdb->get_results(
            "SELECT DISTINCT a.wp_user_id, dg.department_id, a.granted_by FROM " . self::t() . " a
             JOIN {$wpdb->prefix}evg_department_groups dg ON dg.group_ev_id = a.group_ev_id
             WHERE a.role = 'co_head'", ARRAY_A);
        foreach ($rows as $r) {
            if (in_array((int)$r['wp_user_id'], self::heads_of((int)$r['department_id']), true)) continue;
            $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO " . self::t_co() . " (department_id, wp_user_id, granted_by, granted_at) VALUES (%d, %d, %d, %s)",
                $r['department_id'], $r['wp_user_id'], $r['granted_by'], current_time('mysql')
            ));
        }
        $wpdb->delete(self::t(), ['role' => 'co_head']);
    }

    /** Übungsleiter für Gruppen vergeben. @return array|WP_Error neue Gruppen */
    public static function grant($by, $target, $role, array $groups) {
        global $wpdb;
        if ($role !== 'trainer') return self::err('evg_role', 'Unbekannte Rolle.');
        $user = get_userdata((int)$target);
        if (!$user) return self::err('evg_role_user', 'Person nicht gefunden.', 404);
        $groups = array_values(array_unique(array_filter(array_map('strval', $groups), 'strlen')));
        if (!$groups) return self::err('evg_role_groups', 'Bitte mindestens eine Gruppe wählen.');
        $allowed = self::grantable($by)[$role];
        if (array_diff($groups, $allowed)) return self::err('evg_role_forbidden', 'Für mindestens eine Gruppe darfst du diese Rolle nicht vergeben.', 403);
        $new = [];
        foreach ($groups as $g) {
            $ok = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO " . self::t() . " (wp_user_id, role, group_ev_id, granted_by, granted_at) VALUES (%d, %s, %s, %d, %s)",
                $target, $role, $g, $by, current_time('mysql')
            ));
            if ($ok) $new[] = $g;
        }
        if ($new && (int)$target !== (int)$by) self::notify_grant((int)$target, $role, $new);
        return $new;
    }

    /** Rolle für Gruppen entziehen. @return array|WP_Error entfernte Gruppen */
    public static function revoke($by, $target, $role, array $groups) {
        global $wpdb;
        if ($role !== 'trainer') return self::err('evg_role', 'Unbekannte Rolle.');
        $groups = array_values(array_unique(array_filter(array_map('strval', $groups), 'strlen')));
        if (!$groups) return self::err('evg_role_groups', 'Bitte mindestens eine Gruppe wählen.');
        $allowed = self::grantable($by)[$role];
        if (array_diff($groups, $allowed)) return self::err('evg_role_forbidden', 'Für mindestens eine Gruppe darfst du diese Rolle nicht entziehen.', 403);
        $done = [];
        foreach ($groups as $g) {
            if ($wpdb->delete(self::t(), ['wp_user_id' => (int)$target, 'role' => $role, 'group_ev_id' => $g])) $done[] = $g;
        }
        return $done;
    }

    private static function notify_grant($uid, $role, array $groups) {
        if (!class_exists('EVG_App_Push')) return;
        $names = self::group_names($groups);
        EVG_App_Push::enqueue([$uid], 'role-' . $role . '-' . md5(implode(',', $groups) . microtime()), [
            'title' => 'Neue Rolle',
            'body'  => sprintf('Du bist jetzt %s für %s.', self::LABELS[$role], implode(', ', $names)),
            'data'  => ['feature' => 'roles', 'view' => 'my-roles'],
        ]);
    }

    /** @return array<string,string> group_id => Name */
    public static function group_names(array $groups) {
        global $wpdb;
        if (!$groups) return [];
        $phs = implode(',', array_fill(0, count($groups), '%s'));
        $out = [];
        foreach ((array)$wpdb->get_results($wpdb->prepare(
            "SELECT group_id, COALESCE(NULLIF(name,''), group_id) AS name FROM {$wpdb->prefix}evg_groups WHERE group_id IN ($phs) ORDER BY name", ...array_values($groups)
        ), ARRAY_A) as $r) $out[(string)$r['group_id']] = (string)$r['name'];
        return $out;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Anzeige: Meine Rollen & Ansprechpartner
    // ─────────────────────────────────────────────────────────────────────────

    public static function person($uid) {
        $u = get_userdata((int)$uid);
        if (!$u) return null;
        $name = $u->display_name;
        $member = (string)get_user_meta($uid, 'evg_member_id', true);
        if ($member !== '') {
            global $wpdb;
            $n = $wpdb->get_var($wpdb->prepare("SELECT CONCAT_WS(' ', first_name, family_name) FROM {$wpdb->prefix}evg_members WHERE member_id = %s", $member));
            if ($n) $name = $n;
        }
        return ['user_id' => (int)$uid, 'name' => $name, 'email' => $u->user_email, 'phone' => (string)get_user_meta($uid, 'evg_contact_phone', true)];
    }

    private static function groups_out(array $groups) {
        $out = [];
        foreach (self::group_names($groups) as $id => $name) $out[] = ['group_id' => $id, 'label' => $name];
        return $out;
    }

    /** Rollen einer Person für die App. */
    public static function my_roles($uid) {
        global $wpdb;
        $roles = [];
        if (self::is_board($uid)) $roles[] = ['key' => 'board', 'label' => self::LABELS['board'], 'scope' => 'ganzer Verein', 'groups' => [], 'departments' => [], 'permissions' => self::PERMISSIONS['board']];
        if (user_can($uid, 'evg_cashier')) $roles[] = ['key' => 'cashier', 'label' => self::LABELS['cashier'], 'scope' => 'Abrechnungen', 'groups' => [], 'departments' => [], 'permissions' => self::PERMISSIONS['cashier']];
        foreach (['head' => self::head_departments($uid), 'co_head' => self::co_head_departments($uid)] as $r => $depts) {
            if (!$depts) continue;
            $names = array_map(fn($d) => ['id' => (int)$d, 'name' => (string)$wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->prefix}evg_departments WHERE id = %d", $d))], $depts);
            $roles[] = ['key' => $r, 'label' => self::LABELS[$r], 'scope' => implode(', ', array_column($names, 'name')),
                'groups' => self::groups_out(self::department_groups($depts)), 'departments' => $names, 'permissions' => self::PERMISSIONS[$r]];
        }
        if ($g = self::trainer_groups($uid)) {
            $out = self::groups_out($g);
            $roles[] = ['key' => 'trainer', 'label' => self::LABELS['trainer'], 'scope' => count($out) === 1 ? $out[0]['label'] : count($out) . ' Gruppen',
                'groups' => $out, 'departments' => [], 'permissions' => self::PERMISSIONS['trainer']];
        }
        if (!$roles) $roles[] = ['key' => 'member', 'label' => self::LABELS['member'], 'scope' => '', 'groups' => [], 'departments' => [], 'permissions' => self::PERMISSIONS['member']];
        return $roles;
    }

    /** IT-Admin für Rückfragen: evg_board, sonst Administratoren. @return int[] */
    public static function board_users() {
        $ids = array_map('intval', get_users(['capability' => 'evg_board', 'fields' => 'ID']));
        if (!$ids) $ids = array_map('intval', get_users(['role' => 'administrator', 'fields' => 'ID']));
        return $ids;
    }

    private static function heads_of_groups(array $groups) {
        global $wpdb;
        if (!$groups) return [];
        $phs = implode(',', array_fill(0, count($groups), '%s'));
        return array_map('intval', (array)$wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT h.wp_user_id FROM {$wpdb->prefix}evg_department_heads h
             JOIN {$wpdb->prefix}evg_department_groups dg ON dg.department_id = h.department_id
             JOIN {$wpdb->prefix}evg_departments d ON d.id = h.department_id AND d.active = 1
             WHERE dg.group_ev_id IN ($phs)", ...$groups
        )));
    }

    /** Ansprechpartner für mehr Rechte (Rollen.md, Abschnitt 3). */
    public static function contacts($uid) {
        global $wpdb;
        $ids = []; $label = '';
        if (self::is_board($uid)) return [];
        if (self::is_head($uid)) { $ids = self::board_users(); $label = 'IT-Admin'; }
        elseif ($co = self::co_head_departments($uid)) {
            foreach ($co as $d) $ids = array_merge($ids, self::heads_of($d));
            $label = 'Abteilungsleiter';
            if (!$ids) { $ids = self::board_users(); $label = 'IT-Admin'; }
        }
        elseif ($tr = self::trainer_groups($uid)) {
            foreach ($tr as $g) {
                $d = self::group_department($g);
                if ($d) $ids = array_merge($ids, self::heads_of($d), self::co_heads_of($d));
            }
            $label = 'Abteilungsleiter';
            if (!$ids) { $ids = self::board_users(); $label = 'IT-Admin'; }
        } else {
            $member = (string)get_user_meta($uid, 'evg_member_id', true);
            $own = $member !== '' ? array_map('strval', (array)$wpdb->get_col($wpdb->prepare("SELECT group_id FROM {$wpdb->prefix}evg_member_groups WHERE member_id = %s", $member))) : [];
            $ids = self::heads_of_groups($own);
            $label = 'Abteilungsleiter';
            if (!$ids) { $ids = self::board_users(); $label = 'IT-Admin'; }
        }
        $out = [];
        foreach (array_unique(array_diff($ids, [(int)$uid])) as $id) {
            if ($p = self::person($id)) { $p['role'] = self::role_label_for($id, $label); $out[] = $p; }
        }
        return $out;
    }

    private static function role_label_for($uid, $fallback) {
        if (self::is_head($uid)) return 'Abteilungsleiter';
        if (self::is_co_head($uid)) return 'Co-Abteilungsleiter';
        if (self::is_board($uid)) return 'IT-Admin';
        return $fallback;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Verwalten (App-Kachel „Rechte verwalten“)
    // ─────────────────────────────────────────────────────────────────────────

    public static function manage_overview($uid) {
        global $wpdb;
        $grant = self::grantable($uid);
        $board = self::is_board($uid);
        $ids = $board ? self::active_departments() : self::lead_departments($uid);
        if (!$ids) return ['departments' => [], 'can_grant_head' => false];
        $phd = implode(',', array_fill(0, count($ids), '%d'));
        $people = []; $person = function ($id) use (&$people) {
            if (!isset($people[$id])) { $p = self::person($id); $people[$id] = $p ? ['user_id' => $p['user_id'], 'name' => $p['name']] : null; }
            return $people[$id];
        };
        $list = fn(array $u) => array_values(array_filter(array_map($person, $u)));
        $depts = [];
        foreach ((array)$wpdb->get_results($wpdb->prepare("SELECT id, name FROM {$wpdb->prefix}evg_departments WHERE id IN ($phd) ORDER BY name", ...$ids), ARRAY_A) as $d) {
            $id = (int)$d['id'];
            $depts[$id] = ['id' => $id, 'name' => $d['name'], 'heads' => $list(self::heads_of($id)), 'co_heads' => $list(self::co_heads_of($id)),
                'can_grant_co_head' => in_array($id, $grant['co_head'], true), 'groups' => [],
                'bonus' => class_exists('EVG_Bonus') ? EVG_Bonus::manage_info($id, $uid) : null];
        }
        $rows = (array)$wpdb->get_results($wpdb->prepare(
            "SELECT dg.group_ev_id, dg.department_id, COALESCE(NULLIF(g.name,''), g.group_id) AS label
             FROM {$wpdb->prefix}evg_department_groups dg
             JOIN {$wpdb->prefix}evg_groups g ON g.group_id = dg.group_ev_id
             WHERE dg.department_id IN ($phd) ORDER BY label", ...$ids
        ), ARRAY_A);
        $assign = [];
        $groups = array_map(fn($r) => (string)$r['group_ev_id'], $rows);
        if ($groups) {
            $phs = implode(',', array_fill(0, count($groups), '%s'));
            foreach ((array)$wpdb->get_results($wpdb->prepare(
                "SELECT wp_user_id, group_ev_id FROM " . self::t() . " WHERE role = 'trainer' AND group_ev_id IN ($phs)", ...$groups
            ), ARRAY_A) as $a) $assign[(string)$a['group_ev_id']][] = (int)$a['wp_user_id'];
        }
        foreach ($rows as $r) {
            $g = (string)$r['group_ev_id'];
            $depts[(int)$r['department_id']]['groups'][] = [
                'group_id' => $g, 'label' => $r['label'],
                'can_grant' => in_array($g, $grant['trainer'], true) ? ['trainer'] : [],
                'co_heads' => [], // bis App 1.12: Co-AL hing an Gruppen
                'trainers' => $list($assign[$g] ?? []),
            ];
        }
        return ['departments' => array_values($depts), 'can_grant_head' => $board];
    }

    /**
     * Personensuche für die Vergabe: nur Name, nur Konten mit Mitgliedsnummer.
     * Mit $without_account (App ab 2.0.1) kommen auch Mitglieder ohne App-Konto mit,
     * als user_id null und has_account false: die App zeigt sie ausgegraut an.
     */
    public static function search_people($q, $without_account = false) {
        global $wpdb;
        $q = trim((string)$q);
        if (mb_strlen($q) < 3) return [];
        $like = '%' . $wpdb->esc_like($q) . '%';
        $rows = (array)$wpdb->get_results($wpdb->prepare(
            "SELECT um.user_id, CONCAT_WS(' ', m.first_name, m.family_name) AS name
             FROM {$wpdb->usermeta} um
             JOIN {$wpdb->prefix}evg_members m ON m.member_id = um.meta_value
             WHERE um.meta_key = 'evg_member_id' AND CONCAT_WS(' ', m.first_name, m.family_name) LIKE %s
             ORDER BY m.family_name, m.first_name LIMIT 20", $like
        ), ARRAY_A);
        $people = array_map(fn($r) => ['user_id' => (int)$r['user_id'], 'name' => (string)$r['name']], $rows);
        if (!$without_account) return $people;
        foreach ($people as &$p) $p['has_account'] = true;
        unset($p);
        $missing = (array)$wpdb->get_results($wpdb->prepare(
            "SELECT m.member_id, CONCAT_WS(' ', m.first_name, m.family_name) AS name
             FROM {$wpdb->prefix}evg_members m
             WHERE CONCAT_WS(' ', m.first_name, m.family_name) LIKE %s
               AND NOT EXISTS (SELECT 1 FROM {$wpdb->usermeta} um WHERE um.meta_key = 'evg_member_id' AND um.meta_value = m.member_id)
             ORDER BY m.family_name, m.first_name LIMIT 10", $like
        ), ARRAY_A);
        foreach ($missing as $r) $people[] = ['user_id' => null, 'name' => (string)$r['name'], 'has_account' => false];
        return $people;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Umstellung vom alten Modell (Rollen.md, Abschnitt 5)
    // ─────────────────────────────────────────────────────────────────────────

    /** Probelauf und Ausführung. Ohne $apply wird nichts geändert. */
    public static function migrate($apply = false) {
        global $wpdb;
        $plan = ['board' => [], 'heads' => [], 'trainers' => [], 'unled_groups' => [], 'cleanup' => []];
        $dept_groups = self::department_groups();
        foreach (get_users(['meta_key' => 'evg_groups_all', 'meta_value' => '1', 'fields' => 'ID']) as $id) {
            $plan['board'][] = ['user_id' => (int)$id, 'name' => self::person($id)['name'] ?? '', 'admin' => user_can($id, 'manage_options')];
        }
        foreach ((array)$wpdb->get_results("SELECT h.wp_user_id, d.name FROM {$wpdb->prefix}evg_department_heads h JOIN {$wpdb->prefix}evg_departments d ON d.id = h.department_id", ARRAY_A) as $h) {
            $plan['heads'][] = ['user_id' => (int)$h['wp_user_id'], 'name' => self::person($h['wp_user_id'])['name'] ?? '', 'department' => $h['name']];
        }
        foreach (get_users(['meta_key' => 'evg_is_uebungsleiter', 'meta_value' => '1', 'fields' => 'ID']) as $id) {
            $groups = array_map('strval', (array)get_user_meta($id, 'evg_groups', true));
            $member = (string)get_user_meta($id, 'evg_member_id', true);
            if ($member !== '') $groups = array_merge($groups, (array)$wpdb->get_col($wpdb->prepare("SELECT group_id FROM {$wpdb->prefix}evg_member_groups WHERE member_id = %s", $member)));
            $groups = array_values(array_intersect(array_unique(array_filter($groups, 'strlen')), $dept_groups));
            $plan['trainers'][] = ['user_id' => (int)$id, 'name' => self::person($id)['name'] ?? '', 'groups' => array_values(self::group_names($groups)), 'group_ids' => $groups];
        }
        $led = [];
        foreach ($plan['trainers'] as $t) $led = array_merge($led, $t['group_ids']);
        $led = array_merge($led, self::department_groups(array_map('intval', (array)$wpdb->get_col("SELECT department_id FROM {$wpdb->prefix}evg_department_heads"))));
        $plan['unled_groups'] = array_values(self::group_names(array_diff($dept_groups, $led)));
        foreach (['evg_groups', 'evg_groups_all', 'evg_is_uebungsleiter', 'evg_assign_tasks'] as $k) {
            $plan['cleanup'][$k] = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s", $k));
        }
        $rules = get_option('evg_group_join_rules', []);
        $plan['cleanup']['join_rule_approvers'] = is_array($rules) ? count(array_filter($rules, fn($r) => !empty($r['approvers']))) : 0;
        if (!$apply) return $plan;

        self::ensure_table(true);
        foreach ($plan['board'] as $b) { $u = get_userdata($b['user_id']); if ($u && !$b['admin']) $u->add_cap('evg_board'); }
        foreach ($plan['trainers'] as $t) foreach ($t['group_ids'] as $g) {
            $wpdb->query($wpdb->prepare("INSERT IGNORE INTO " . self::t() . " (wp_user_id, role, group_ev_id, granted_by, granted_at) VALUES (%d, 'trainer', %s, 0, %s)", $t['user_id'], $g, current_time('mysql')));
        }
        foreach (['evg_groups', 'evg_groups_all', 'evg_is_uebungsleiter', 'evg_assign_tasks'] as $k) $wpdb->delete($wpdb->usermeta, ['meta_key' => $k]);
        if (is_array($rules)) {
            foreach ($rules as $id => $r) { $rules[$id]['approvers'] = []; }
            update_option('evg_group_join_rules', $rules);
        }
        wp_cache_flush();
        $plan['applied'] = true;
        return $plan;
    }
}
