<?php
/**
 * EVG_Trainings_Api – REST-Endpunkte für Trainings, Anwesenheit und Abrechnungen.
 * Namespace easyverein-go/v1. Fachlogik: EVG_Trainings.
 */
if (!defined('ABSPATH')) { exit; }

class EVG_Trainings_Api {

    const NS = 'easyverein-go/v1';

    public function __construct() {
        add_action('rest_api_init', [$this, 'routes']);
    }

    public function routes() {
        $trainer = fn() => EVG_Trainings::is_trainer(get_current_user_id());
        $reviewer = fn() => EVG_Trainings::can_review(get_current_user_id());
        $logged_in = fn() => is_user_logged_in();
        $id = ['id' => ['type' => 'integer', 'minimum' => 1, 'required' => true]];

        register_rest_route(self::NS, '/trainings', [
            ['methods' => 'GET', 'callback' => [$this, 'list_trainings'], 'permission_callback' => $trainer, 'args' => [
                'year' => ['type' => 'integer', 'minimum' => 2000, 'maximum' => 2100],
                'quarter' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4],
            ]],
            ['methods' => 'POST', 'callback' => [$this, 'create_training'], 'permission_callback' => $trainer],
        ]);
        register_rest_route(self::NS, '/trainings/(?P<id>\d+)', [
            ['methods' => 'PUT', 'callback' => [$this, 'update_training'], 'permission_callback' => $trainer, 'args' => $id],
            ['methods' => 'DELETE', 'callback' => [$this, 'delete_training'], 'permission_callback' => $trainer, 'args' => $id],
        ]);
        register_rest_route(self::NS, '/training-groups', [
            'methods' => 'GET', 'callback' => [$this, 'groups'], 'permission_callback' => $trainer,
        ]);
        register_rest_route(self::NS, '/training-groups/(?P<group>[^/]+)/participants', [
            'methods' => 'GET', 'callback' => [$this, 'participants'], 'permission_callback' => $trainer,
        ]);
        register_rest_route(self::NS, '/training-guests', [
            'methods' => 'GET', 'callback' => [$this, 'guests'], 'permission_callback' => $trainer,
        ]);
        register_rest_route(self::NS, '/trainer-profile', [
            ['methods' => 'GET', 'callback' => [$this, 'profile'], 'permission_callback' => $trainer],
            ['methods' => 'PUT', 'callback' => [$this, 'save_profile'], 'permission_callback' => $trainer, 'args' => [
                'qualification' => ['type' => 'string', 'required' => true, 'enum' => array_keys(EVG_Trainings::LEVELS)],
                'license_no' => ['type' => ['string', 'null']],
                'license_valid_until' => ['type' => ['string', 'null']],
            ]],
        ]);
        register_rest_route(self::NS, '/trainer-rates', [
            'methods' => 'GET', 'callback' => fn() => new WP_REST_Response(EVG_Trainings::rates(), 200), 'permission_callback' => $trainer,
        ]);
        register_rest_route(self::NS, '/settlements', [
            'methods' => 'GET', 'callback' => [$this, 'my_settlements'], 'permission_callback' => $trainer,
            'args' => ['year' => ['type' => 'integer', 'minimum' => 2000, 'maximum' => 2100]],
        ]);
        register_rest_route(self::NS, '/settlements/review', [
            'methods' => 'GET', 'callback' => [$this, 'review_list'], 'permission_callback' => $reviewer,
        ]);
        register_rest_route(self::NS, '/settlements/bulk-action', [
            'methods' => 'POST', 'callback' => [$this, 'bulk'], 'permission_callback' => $reviewer,
        ]);
        register_rest_route(self::NS, '/settlements/(?P<id>\d+)', [
            'methods' => 'GET', 'callback' => [$this, 'settlement_detail'], 'permission_callback' => $logged_in, 'args' => $id,
        ]);
        register_rest_route(self::NS, '/settlements/(?P<id>\d+)/submit', [
            'methods' => 'POST', 'callback' => [$this, 'submit'], 'permission_callback' => $trainer, 'args' => $id,
        ]);
        register_rest_route(self::NS, '/settlements/(?P<id>\d+)/approve', [
            'methods' => 'POST', 'callback' => fn($r) => $this->review_one($r, 'approve'), 'permission_callback' => $reviewer, 'args' => $id,
        ]);
        register_rest_route(self::NS, '/settlements/(?P<id>\d+)/reject', [
            'methods' => 'POST', 'callback' => fn($r) => $this->review_one($r, 'reject'), 'permission_callback' => $reviewer, 'args' => $id,
        ]);
    }

    private static function err($code, $msg, $status, array $extra = []) {
        return new WP_Error($code, $msg, array_merge(['status' => $status], $extra));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Ausgabe
    // ─────────────────────────────────────────────────────────────────────────

    private static function hm($time) {
        return $time ? substr($time, 0, 5) : null;
    }

    /** @param array<int,array> $rows Trainings-Zeilen */
    public static function format_trainings(array $rows, $with_names = true) {
        global $wpdb;
        if (!$rows) return [];
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        $attendance = [];
        if ($with_names) {
            $phs = implode(',', array_fill(0, count($ids), '%d'));
            foreach ((array)$wpdb->get_results($wpdb->prepare(
                "SELECT training_id, member_ev_id, guest_name, display_name, is_group_member FROM " . EVG_Trainings::t('training_attendance') . " WHERE training_id IN ($phs) ORDER BY display_name", ...$ids
            ), ARRAY_A) as $a) {
                $attendance[(int)$a['training_id']][] = [
                    'member_ev_id' => $a['member_ev_id'],
                    'guest_name' => $a['guest_name'],
                    'display_name' => $a['display_name'],
                    'is_group_member' => (bool)$a['is_group_member'],
                ];
            }
        }
        $settlements = [];
        $canceled = [];
        $event_ids = array_values(array_filter(array_map(fn($r) => (string)$r['event_id'], $rows), fn($e) => ctype_digit($e)));
        if ($event_ids) {
            $phs = implode(',', array_fill(0, count($event_ids), '%d'));
            foreach ((array)$wpdb->get_results($wpdb->prepare("SELECT id, canceled FROM {$wpdb->prefix}evg_events WHERE id IN ($phs)", ...$event_ids), ARRAY_A) as $e) {
                $canceled[(string)$e['id']] = (bool)$e['canceled'];
            }
        }
        $depts = EVG_Trainings::departments();
        $out = [];
        foreach ($rows as $r) {
            $sid = (int)$r['settlement_id'];
            if (!isset($settlements[$sid])) $settlements[$sid] = EVG_Trainings::settlement($sid);
            $status = $settlements[$sid]['status'] ?? 'draft';
            $snap = $r['snap_hourly_rate'] !== null;
            $rate = $snap ? (float)$r['snap_hourly_rate'] : EVG_Trainings::rate_on($r['qualification_key'], $r['training_date']);
            $missing = [];
            if ((float)$r['hours'] <= 0) $missing[] = 'time';
            $bonus_rate = class_exists('EVG_Bonus') ? EVG_Bonus::training_rate($r, $status) : null;
            $out[] = [
                'id' => (int)$r['id'],
                'client_uuid' => $r['client_uuid'],
                'group_ev_id' => $r['group_ev_id'],
                'group_name' => $r['group_name'],
                'department_id' => (int)$r['department_id'],
                'department_name' => $depts[(int)$r['department_id']] ?? '',
                'settlement_id' => $sid,
                'settlement_status' => $status,
            'settlement_year' => isset($settlements[$sid]['year']) ? (int)$settlements[$sid]['year'] : null,
            'settlement_quarter' => isset($settlements[$sid]['quarter']) ? (int)$settlements[$sid]['quarter'] : null,
                'editable' => in_array($status, EVG_Trainings::EDITABLE, true),
                'event_id' => $r['event_id'],
                'event_name' => $r['event_name'],
                'event_canceled' => $canceled[(string)$r['event_id']] ?? false,
                'training_date' => $r['training_date'],
                'start_time' => self::hm($r['start_time']),
                'end_time' => self::hm($r['end_time']),
                'hours' => (float)$r['hours'],
                'qualification_key' => $r['qualification_key'],
                'hourly_rate' => $rate,
                'amount' => $snap ? (float)$r['snap_amount'] : ($rate === null ? null : EVG_Trainings::amount($r['hours'], $rate)),
                'bonus_rate' => $bonus_rate,
                'bonus_amount' => $bonus_rate === null ? null : EVG_Trainings::amount($r['hours'], $bonus_rate),
                'attendance_count' => $r['attendance_count'] === null ? null : (int)$r['attendance_count'],
                'without_attendance' => $r['attendance_count'] === null,
                'attendance' => $with_names ? ($attendance[(int)$r['id']] ?? []) : null,
                'note' => $r['note'],
                'is_legacy' => $r['legacy_id'] !== null,
                'missing' => $missing,
                'updated_at' => $r['updated_at'],
            ];
        }
        return $out;
    }

    public static function format_settlement(array $s, $viewer) {
        $user = get_userdata((int)$s['wp_user_id']);
        $reviewer = $s['reviewed_by'] ? get_userdata((int)$s['reviewed_by']) : null;
        return [
            'id' => (int)$s['id'],
            'wp_user_id' => (int)$s['wp_user_id'],
            'trainer_name' => $s['snap_name'] ?: ($user ? $user->display_name : ''),
            'year' => (int)$s['year'],
            'quarter' => (int)$s['quarter'],
            'department_id' => (int)$s['department_id'],
            'department_name' => EVG_Trainings::department_name($s['department_id']),
            'status' => $s['status'],
            'status_label' => EVG_Trainings::STATUS_LABELS[$s['status']] ?? $s['status'],
            'is_legacy' => (bool)$s['is_legacy'],
            'carryover' => EVG_Trainings::carryover($s),
            'total_trainings' => (int)$s['total_trainings'],
            'total_hours' => (float)$s['total_hours'],
            'total_amount' => (float)$s['total_amount'],
            'bonus' => class_exists('EVG_Bonus') ? EVG_Bonus::settlement_bonus($s) : null,
            'iban_masked' => EVG_Trainings::mask_iban_last4($s['snap_iban_last4']),
            'bic' => $s['snap_bic'],
            'bank' => $s['snap_bank'],
            'qualification' => $s['snap_qualification'],
            'license_no' => $s['snap_license_no'],
            'license_valid_until' => $s['snap_license_valid_until'],
            'review_note' => $s['review_note'],
            'reviewed_by_name' => $reviewer ? $reviewer->display_name : null,
            'submitted_at' => $s['submitted_at'],
            'reviewed_at' => $s['reviewed_at'],
            'paid_at' => $s['paid_at'],
            'is_own' => (int)$s['wp_user_id'] === (int)$viewer,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Trainings
    // ─────────────────────────────────────────────────────────────────────────

    public function list_trainings(WP_REST_Request $req) {
        global $wpdb;
        $uid = get_current_user_id();
        $where = $wpdb->prepare('wp_user_id = %d', $uid);
        $year = (int)$req->get_param('year');
        $quarter = (int)$req->get_param('quarter');
        if ($year && $quarter) {
            [$from, $to] = EVG_Trainings::quarter_range($year, $quarter);
            $where .= $wpdb->prepare(' AND training_date BETWEEN %s AND %s', $from, $to);
        } elseif ($year) {
            $where .= $wpdb->prepare(' AND training_date BETWEEN %s AND %s', "$year-01-01", "$year-12-31");
        }
        $rows = $wpdb->get_results("SELECT * FROM " . EVG_Trainings::t('trainings') . " WHERE {$where} ORDER BY training_date DESC, start_time DESC, id DESC", ARRAY_A);
        return new WP_REST_Response(self::format_trainings((array)$rows), 200);
    }

    private static function training_row($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . EVG_Trainings::t('trainings') . " WHERE id = %d", $id), ARRAY_A);
    }

    private static function with_lock($uid, callable $fn) {
        global $wpdb;
        $lock = 'evg_trainings_' . md5($wpdb->prefix . '|' . $uid);
        if ((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lock)) !== 1) {
            return self::err('evg_busy', 'Gerade wird schon gespeichert. Bitte gleich noch einmal versuchen.', 503);
        }
        try { return $fn(); } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock)); }
    }

    public function create_training(WP_REST_Request $req) {
        $uid = get_current_user_id();
        $p = (array)$req->get_json_params();
        $uuid = isset($p['client_uuid']) ? strtolower((string)$p['client_uuid']) : '';
        if ($uuid !== '' && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) {
            return self::err('evg_uuid', 'Ungültige client_uuid.', 400);
        }
        return self::with_lock($uid, function () use ($uid, $p, $uuid) {
            global $wpdb;
            if ($uuid !== '') {
                $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . EVG_Trainings::t('trainings') . " WHERE client_uuid = %s", $uuid), ARRAY_A);
                if ($existing) {
                    if ((int)$existing['wp_user_id'] !== $uid) return self::err('evg_uuid_taken', 'Diese client_uuid ist bereits vergeben.', 409);
                    return new WP_REST_Response(self::format_trainings([$existing])[0], 200);
                }
            }
            $data = self::validate($uid, $p, null);
            if (is_wp_error($data)) return $data;
            $now = current_time('mysql');
            $attendance = $data['_attendance'];
            unset($data['_attendance']);
            $data += ['client_uuid' => $uuid !== '' ? $uuid : null, 'wp_user_id' => $uid,
                'member_ev_id' => (string)get_user_meta($uid, 'evg_member_id', true), 'created_at' => $now, 'updated_at' => $now];
            if (!$wpdb->insert(EVG_Trainings::t('trainings'), $data)) return self::err('evg_db', 'Training konnte nicht gespeichert werden.', 500);
            $id = (int)$wpdb->insert_id;
            if ($attendance !== false) self::save_attendance($id, $attendance, $data['group_ev_id']);
            EVG_Trainings::refresh_totals($data['settlement_id']);
            return new WP_REST_Response(self::format_trainings([self::training_row($id)])[0], 201);
        });
    }

    public function update_training(WP_REST_Request $req) {
        $uid = get_current_user_id();
        $id = (int)$req['id'];
        $p = (array)$req->get_json_params();
        return self::with_lock($uid, function () use ($uid, $id, $p) {
            global $wpdb;
            $row = self::training_row($id);
            if (!$row || (int)$row['wp_user_id'] !== $uid) return self::err('evg_training_missing', 'Training nicht gefunden.', 404);
            $old = EVG_Trainings::settlement($row['settlement_id']);
            if ($old && !in_array($old['status'], EVG_Trainings::EDITABLE, true)) {
                return self::locked_error($old);
            }
            $data = self::validate($uid, $p, $row);
            if (is_wp_error($data)) return $data;
            $attendance = $data['_attendance'];
            unset($data['_attendance']);
            $data['updated_at'] = current_time('mysql');
            if ($wpdb->update(EVG_Trainings::t('trainings'), $data, ['id' => $id]) === false) return self::err('evg_db', 'Training konnte nicht gespeichert werden.', 500);
            if ($attendance !== false) self::save_attendance($id, $attendance, $data['group_ev_id']);
            EVG_Trainings::refresh_totals($data['settlement_id']);
            if ((int)$row['settlement_id'] !== (int)$data['settlement_id']) {
                EVG_Trainings::refresh_totals($row['settlement_id']);
                EVG_Trainings::drop_if_empty($row['settlement_id']);
            }
            return new WP_REST_Response(self::format_trainings([self::training_row($id)])[0], 200);
        });
    }

    public function delete_training(WP_REST_Request $req) {
        $uid = get_current_user_id();
        $id = (int)$req['id'];
        return self::with_lock($uid, function () use ($uid, $id) {
            global $wpdb;
            $row = self::training_row($id);
            if (!$row || (int)$row['wp_user_id'] !== $uid) return self::err('evg_training_missing', 'Training nicht gefunden.', 404);
            $s = EVG_Trainings::settlement($row['settlement_id']);
            if ($s && !in_array($s['status'], EVG_Trainings::EDITABLE, true)) return self::locked_error($s);
            $wpdb->delete(EVG_Trainings::t('training_attendance'), ['training_id' => $id]);
            $wpdb->delete(EVG_Trainings::t('trainings'), ['id' => $id]);
            EVG_Trainings::refresh_totals($row['settlement_id']);
            EVG_Trainings::drop_if_empty($row['settlement_id']);
            return new WP_REST_Response(['deleted' => true, 'id' => $id], 200);
        });
    }

    private static function locked_error(array $s) {
        $label = sprintf('Q%d %d', $s['quarter'], $s['year']);
        $msg = $s['status'] === 'submitted'
            ? "{$label} ist bereits eingereicht – Abteilungsleiter um Zurückweisung bitten."
            : "{$label} ist bereits " . strtolower(EVG_Trainings::STATUS_LABELS[$s['status']] ?? $s['status']) . ' und kann nicht mehr geändert werden.';
        return self::err('evg_period_locked', $msg, 409, ['settlement_id' => (int)$s['id'], 'settlement_status' => $s['status']]);
    }

    /**
     * Prüft und ergänzt die Eingaben. Bei $row (Bearbeiten) gelten fehlende Felder als unverändert.
     * @return array|WP_Error Spalten für evg_trainings plus '_attendance' (false = unverändert, null = ohne Anwesenheit)
     */
    private static function validate($uid, array $p, $row) {
        global $wpdb;
        $has = fn($k) => array_key_exists($k, $p);
        $val = fn($k, $default = null) => $has($k) ? $p[$k] : ($row[$k] ?? $default);

        $group = (string)$val('group_ev_id', '');
        if ($group === '' || !in_array($group, EVG_Trainings::trainer_group_ids($uid), true)) {
            return self::err('evg_group', 'Du bist dieser Gruppe nicht zugeordnet.', 403);
        }
        $dept = EVG_Trainings::group_department($group);
        if (!$dept) return self::err('evg_group_department', 'Gruppe ist keiner Abteilung zugeordnet. Bitte den Verein ansprechen.', 422);

        $date = (string)$val('training_date', '');
        $dt = DateTime::createFromFormat('Y-m-d', $date);
        if (!$dt || $dt->format('Y-m-d') !== $date) return self::err('evg_date', 'Ungültiges Datum (JJJJ-MM-TT erwartet).', 400);
        if ($date > current_time('Y-m-d')) return self::err('evg_future', 'Das Datum darf nicht in der Zukunft liegen.', 400);

        $start = $has('start_time') ? $p['start_time'] : self::hm($row['start_time'] ?? null);
        $end = $has('end_time') ? $p['end_time'] : self::hm($row['end_time'] ?? null);
        $start = $start === '' ? null : $start;
        $end = $end === '' ? null : $end;
        if ($start !== null || $end !== null) {
            if ($start === null || $end === null) return self::err('evg_time', 'Bitte Beginn und Ende angeben.', 400);
            $hours = EVG_Trainings::hours_between($start, $end);
            if ($hours <= 0) return self::err('evg_time', 'Das Ende muss nach dem Beginn liegen.', 400);
            $start = substr($start, 0, 5) . ':00';
            $end = substr($end, 0, 5) . ':00';
        } elseif ($row && $row['legacy_id'] !== null) {
            $hours = (float)$row['hours']; // Alt-Einheit: nur Dauer
        } else {
            $hours = 0.0; // „Zeit fehlt“ – blockiert das Einreichen
        }

        $allowed = EVG_Trainings::allowed_levels_on($uid, $date);
        $key = $has('qualification_key') && $p['qualification_key'] !== null ? (string)$p['qualification_key'] : ($row['qualification_key'] ?? end($allowed));
        if (!in_array($key, $allowed, true)) {
            if (!$has('qualification_key') && $row) {
                $key = end($allowed); // Datum nach Lizenzablauf verschoben: auf höchste zulässige Stufe senken
            } else {
                return self::err('evg_qualification', 'Diese Qualifikation ist für dich am Trainingsdatum nicht zulässig.', 422, ['allowed' => $allowed]);
            }
        }

        // Ist das Quartal schon eingereicht oder abgeschlossen, kommt das Training in die nächste offene
        // Abrechnung. Ein schon verschobenes Training bleibt dort, solange sie offen ist.
        $s = null;
        if ($row) {
            $cur = EVG_Trainings::settlement($row['settlement_id']);
            if ($cur && !$cur['is_legacy'] && (int)$cur['department_id'] === (int)$dept
                && in_array($cur['status'], EVG_Trainings::EDITABLE, true)
                && EVG_Trainings::period_index($cur['year'], $cur['quarter']) >= EVG_Trainings::period_index(...EVG_Trainings::quarter_of($date))) {
                $s = $cur;
            }
        }
        if (!$s) $s = EVG_Trainings::open_settlement_for($uid, $date, $dept);
        if (!$s) return self::err('evg_db', 'Abrechnung konnte nicht angelegt werden.', 500);

        $event_id = $val('event_id');
        $event_id = $event_id === null || $event_id === '' ? null : (string)$event_id;
        $event_name = $row['event_name'] ?? null;
        if ($has('event_id')) {
            $event_name = $event_id !== null && ctype_digit($event_id)
                ? $wpdb->get_var($wpdb->prepare("SELECT name FROM {$wpdb->prefix}evg_events WHERE id = %d", $event_id))
                : null;
        }

        $attendance = false;
        if ($has('attendance')) {
            $attendance = $p['attendance'] === null ? null : self::parse_attendance($p['attendance']);
            if (is_wp_error($attendance)) return $attendance;
        } elseif (!$row) {
            $attendance = null;
        }

        $group_name = (string)$wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(NULLIF(name,''), group_id) FROM {$wpdb->prefix}evg_groups WHERE group_id = %s", $group
        ));
        $note = $val('note');
        return [
            'group_ev_id' => $group,
            'group_name' => $group_name,
            'department_id' => $dept,
            'settlement_id' => (int)$s['id'],
            'event_id' => $event_id,
            'event_name' => $event_name,
            'training_date' => $date,
            'start_time' => $start,
            'end_time' => $end,
            'hours' => $hours,
            'qualification_key' => $key,
            'note' => $note === null ? null : sanitize_textarea_field((string)$note),
            '_attendance' => $attendance,
        ];
    }

    /** @return array|WP_Error Liste aus ['member_ev_id'=>…] oder ['guest_name'=>…] */
    private static function parse_attendance($list) {
        global $wpdb;
        if (!is_array($list)) return self::err('evg_attendance', 'Anwesenheit muss eine Liste sein.', 400);
        $out = []; $seen = [];
        foreach ($list as $item) {
            if (!is_array($item)) return self::err('evg_attendance', 'Ungültiger Eintrag in der Anwesenheit.', 400);
            $member = isset($item['member_ev_id']) && $item['member_ev_id'] !== '' ? (string)$item['member_ev_id'] : null;
            $guest = isset($item['guest_name']) ? trim(preg_replace('/\s+/u', ' ', sanitize_text_field((string)$item['guest_name']))) : '';
            if ($member !== null) {
                $m = $wpdb->get_row($wpdb->prepare("SELECT member_id, first_name, family_name FROM {$wpdb->prefix}evg_members WHERE member_id = %s", $member), ARRAY_A);
                if (!$m) return self::err('evg_attendance_member', 'Unbekanntes Mitglied in der Anwesenheit.', 400);
                if (isset($seen['m' . $member])) continue;
                $seen['m' . $member] = true;
                $out[] = ['member_ev_id' => $member, 'display_name' => trim($m['first_name'] . ' ' . $m['family_name'])];
            } elseif ($guest !== '') {
                $k = 'g' . mb_strtolower($guest);
                if (isset($seen[$k])) continue;
                $seen[$k] = true;
                $out[] = ['guest_name' => mb_substr($guest, 0, 200), 'display_name' => mb_substr($guest, 0, 200)];
            } else {
                return self::err('evg_attendance', 'Jeder Eintrag braucht member_ev_id oder guest_name.', 400);
            }
        }
        if (count($out) > 500) return self::err('evg_attendance', 'Zu viele Einträge in der Anwesenheit.', 400);
        return $out;
    }

    /** @param array|null $list null = ohne Anwesenheit */
    private static function save_attendance($training_id, $list, $group) {
        global $wpdb;
        $wpdb->delete(EVG_Trainings::t('training_attendance'), ['training_id' => $training_id]);
        if ($list === null) {
            $wpdb->query($wpdb->prepare("UPDATE " . EVG_Trainings::t('trainings') . " SET attendance_count = NULL WHERE id = %d", $training_id));
            return;
        }
        $members = array_flip(array_map('strval', (array)$wpdb->get_col($wpdb->prepare(
            "SELECT member_id FROM {$wpdb->prefix}evg_member_groups WHERE group_id = %s", $group
        ))));
        $now = current_time('mysql');
        foreach ($list as $a) {
            $wpdb->insert(EVG_Trainings::t('training_attendance'), [
                'training_id' => $training_id,
                'member_ev_id' => $a['member_ev_id'] ?? null,
                'guest_name' => $a['guest_name'] ?? null,
                'display_name' => $a['display_name'],
                'is_group_member' => isset($a['member_ev_id']) && isset($members[$a['member_ev_id']]) ? 1 : 0,
                'created_at' => $now,
            ]);
        }
        $wpdb->update(EVG_Trainings::t('trainings'), ['attendance_count' => count($list)], ['id' => $training_id]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Gruppen, Teilnehmer, Gäste, Profil
    // ─────────────────────────────────────────────────────────────────────────

    public function groups() {
        global $wpdb;
        $ids = EVG_Trainings::trainer_group_ids(get_current_user_id());
        if (!$ids) return new WP_REST_Response([], 200);
        $phs = implode(',', array_fill(0, count($ids), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT g.group_id, COALESCE(NULLIF(g.name,''), g.group_id) AS label, d.id AS department_id, d.name AS department_name
             FROM {$wpdb->prefix}evg_groups g
             LEFT JOIN " . EVG_Trainings::t('department_groups') . " dg ON dg.group_ev_id = g.group_id
             LEFT JOIN " . EVG_Trainings::t('departments') . " d ON d.id = dg.department_id AND d.active = 1
             WHERE g.group_id IN ($phs) ORDER BY label", ...$ids
        ), ARRAY_A);
        $map = class_exists('EVG_Training_Calendars') ? EVG_Training_Calendars::effective() : [];
        return new WP_REST_Response(array_map(fn($r) => [
            'group_ev_id' => (string)$r['group_id'],
            'label' => (string)$r['label'],
            'department_id' => $r['department_id'] ? (int)$r['department_id'] : null,
            'department_name' => $r['department_name'],
            'calendar_ids' => array_map('intval', $map[(string)$r['group_id']] ?? []),
        ], (array)$rows), 200);
    }

    /** Sparsame Teilnehmerliste: nur Name, Mitglieds-ID, Jahrgang. */
    public function participants(WP_REST_Request $req) {
        global $wpdb;
        $group = (string)urldecode($req['group']);
        if (!in_array($group, EVG_Trainings::trainer_group_ids(get_current_user_id()), true)) {
            return self::err('evg_group', 'Du bist dieser Gruppe nicht zugeordnet.', 403);
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT m.member_id, m.first_name, m.family_name, m.birth_year
             FROM {$wpdb->prefix}evg_member_groups mg JOIN {$wpdb->prefix}evg_members m ON m.member_id = mg.member_id
             WHERE mg.group_id = %s ORDER BY m.family_name, m.first_name", $group
        ), ARRAY_A);
        return new WP_REST_Response(array_map(fn($r) => [
            'member_ev_id' => (string)$r['member_id'],
            'name' => trim($r['first_name'] . ' ' . $r['family_name']),
            'first_name' => (string)$r['first_name'],
            'family_name' => (string)$r['family_name'],
            'birth_year' => $r['birth_year'] !== null ? (int)$r['birth_year'] : null,
        ], (array)$rows), 200);
    }

    /** Eigene bisherige Gastnamen mit Anzahl im Quartal des Datums (Standard: heute). */
    public function guests(WP_REST_Request $req) {
        global $wpdb;
        $uid = get_current_user_id();
        $date = (string)$req->get_param('date');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = current_time('Y-m-d');
        [$from, $to] = EVG_Trainings::quarter_range(...EVG_Trainings::quarter_of($date));
        $q = trim((string)$req->get_param('q'));
        $like = $q !== '' ? $wpdb->prepare(' AND a.guest_name LIKE %s', '%' . $wpdb->esc_like($q) . '%') : '';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT MIN(a.guest_name) AS name, SUM(t.training_date BETWEEN %s AND %s) AS quarter_count, MAX(t.training_date) AS last_date
             FROM " . EVG_Trainings::t('training_attendance') . " a JOIN " . EVG_Trainings::t('trainings') . " t ON t.id = a.training_id
             WHERE t.wp_user_id = %d AND a.guest_name IS NOT NULL{$like}
             GROUP BY LOWER(TRIM(a.guest_name)) ORDER BY last_date DESC LIMIT 50",
            $from, $to, $uid
        ), ARRAY_A);
        return new WP_REST_Response(array_map(fn($r) => [
            'name' => $r['name'], 'quarter_count' => (int)$r['quarter_count'], 'last_date' => $r['last_date'],
        ], (array)$rows), 200);
    }

    /** Qualifikation selbst angeben; passt offene Abrechnungen an. */
    public function save_profile(WP_REST_Request $req) {
        $r = EVG_Trainings::save_trainer_profile(get_current_user_id(), $req['qualification'], $req['license_no'] ?? '', $req['license_valid_until'] ?? '');
        if (is_wp_error($r)) return $r;
        return $this->profile();
    }

    public function profile() {
        $uid = get_current_user_id();
        $p = EVG_Trainings::trainer_profile($uid);
        $today = current_time('Y-m-d');
        $user = wp_get_current_user();
        $expires_soon = $p['qualification'] === 'license' && $p['license_valid_until']
            && $p['license_valid_until'] >= $today && $p['license_valid_until'] <= date('Y-m-d', strtotime($today . ' +28 days'));
        return new WP_REST_Response([
            'name' => $user->display_name,
            'qualification' => $p['qualification'],
            'qualification_label' => EVG_Trainings::LEVELS[$p['qualification']],
            'license_no' => $p['license_no'],
            'license_valid_until' => $p['license_valid_until'],
            'license_expires_soon' => $expires_soon,
            'levels' => array_map(fn($k, $l) => ['key' => $k, 'label' => $l], array_keys(EVG_Trainings::LEVELS), EVG_Trainings::LEVELS),
            'allowed_levels_today' => EVG_Trainings::allowed_levels_on($uid, $today),
            'tax_allowance' => (float)get_option('evg_tax_allowance', 3300),
            'tax_notice_text' => (string)get_option('evg_tax_notice_text', EVG_Trainings::DEFAULT_TAX_NOTICE),
            'accuracy_notice_text' => 'Ich bestätige die Richtigkeit der aufgeführten Tätigkeiten.',
        ], 200);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Abrechnungen
    // ─────────────────────────────────────────────────────────────────────────

    public function my_settlements(WP_REST_Request $req) {
        global $wpdb;
        $uid = get_current_user_id();
        $year = (int)$req->get_param('year') ?: (int)current_time('Y');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . EVG_Trainings::t('settlements') . " WHERE wp_user_id = %d AND year = %d ORDER BY quarter DESC, department_id", $uid, $year
        ), ARRAY_A);
        $items = array_map(fn($s) => self::format_settlement($s, $uid), (array)$rows);
        $sum = fn(array $st) => round(array_sum(array_map(fn($s) => in_array($s['status'], $st, true) ? $s['total_amount'] + ($s['bonus']['amount'] ?? 0) : 0, $items)), 2);
        return new WP_REST_Response([
            'year' => $year,
            'items' => $items,
            'tax_allowance' => (float)get_option('evg_tax_allowance', 3300),
            'total_confirmed' => $sum(['submitted', 'approved', 'paid']),
            'total_expected' => $sum(['draft', 'rejected']),
        ], 200);
    }

    public function settlement_detail(WP_REST_Request $req) {
        global $wpdb;
        $uid = get_current_user_id();
        $s = EVG_Trainings::settlement((int)$req['id']);
        if (!$s) return self::err('evg_settlement_missing', 'Abrechnung nicht gefunden.', 404);
        $own = (int)$s['wp_user_id'] === $uid;
        $head = !$own && EVG_Roles::can_review_settlement($uid, $s);
        if (!$own && !($head && $s['status'] !== 'draft')) return self::err('evg_settlement_missing', 'Abrechnung nicht gefunden.', 404);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . EVG_Trainings::t('trainings') . " WHERE settlement_id = %d ORDER BY training_date, start_time, id", $s['id']
        ), ARRAY_A);
        $out = self::format_settlement($s, $uid);
        $out['trainings'] = self::format_trainings((array)$rows);
        return new WP_REST_Response($out, 200);
    }

    public function submit(WP_REST_Request $req) {
        $uid = get_current_user_id();
        $id = (int)$req['id'];
        $p = (array)$req->get_json_params();
        return self::with_lock($uid, function () use ($uid, $id, $p) {
            global $wpdb;
            $s = EVG_Trainings::settlement($id);
            if (!$s || (int)$s['wp_user_id'] !== $uid) return self::err('evg_settlement_missing', 'Abrechnung nicht gefunden.', 404);
            if (!in_array($s['status'], EVG_Trainings::EDITABLE, true)) return self::err('evg_settlement_state', 'Die Abrechnung ist bereits eingereicht.', 409);
            if (empty($p['confirmed_tax_notice']) || empty($p['confirmed_accuracy'])) {
                return self::err('evg_confirm', 'Bitte beide Bestätigungen anhaken.', 422);
            }
            $profile = (array)($p['profile'] ?? []);
            $name = trim(sanitize_text_field((string)($profile['name'] ?? '')));
            $iban = EVG_Trainings::normalize_iban($profile['iban'] ?? '');
            $bic = strtoupper(preg_replace('/\s+/', '', sanitize_text_field((string)($profile['bic'] ?? ''))));
            $bank = mb_substr(trim(sanitize_text_field((string)($profile['bank'] ?? ''))), 0, 100);
            if ($name === '') return self::err('evg_profile', 'Bitte deinen Namen im Profil eintragen.', 422, ['field' => 'name']);
            if (!EVG_Trainings::iban_valid($iban)) return self::err('evg_iban', 'Die IBAN ist ungültig. Bitte im Profil prüfen.', 422, ['field' => 'iban']);
            if ($bic !== '' && !preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic)) return self::err('evg_bic', 'Die BIC ist ungültig.', 422, ['field' => 'bic']);

            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM " . EVG_Trainings::t('trainings') . " WHERE settlement_id = %d", $id), ARRAY_A);
            if (!$rows) return self::err('evg_empty', 'Die Abrechnung enthält keine Trainings.', 422);
            $incomplete = array_values(array_map(fn($r) => (int)$r['id'], array_filter($rows, fn($r) => (float)$r['hours'] <= 0)));
            if ($incomplete) return self::err('evg_incomplete', 'Bei einigen Trainings fehlt die Zeit.', 422, ['training_ids' => $incomplete]);

            $snaps = [];
            foreach ($rows as $r) {
                $rate = EVG_Trainings::rate_on($r['qualification_key'], $r['training_date']);
                if ($rate === null) return self::err('evg_rate', 'Für ' . date('d.m.Y', strtotime($r['training_date'])) . ' ist kein Stundensatz hinterlegt. Bitte den Verein ansprechen.', 422);
                $bonus = class_exists('EVG_Bonus') ? EVG_Bonus::rate_for($uid, $r['group_ev_id'], $r['training_date'], (int)$r['department_id']) : null;
                $snaps[(int)$r['id']] = [$rate, EVG_Trainings::amount($r['hours'], $rate), $bonus];
            }
            foreach ($snaps as $tid => [$rate, $amount, $bonus]) {
                $wpdb->update(EVG_Trainings::t('trainings'), ['snap_hourly_rate' => $rate, 'snap_amount' => $amount, 'snap_bonus_rate' => $bonus], ['id' => $tid]);
            }
            $tp = EVG_Trainings::trainer_profile($uid);
            $now = current_time('mysql');
            $updated = $wpdb->update(EVG_Trainings::t('settlements'), [
                'status' => 'submitted',
                'snap_name' => $name,
                'snap_iban_enc' => EVG_Trainings::encrypt($iban),
                'snap_iban_last4' => substr($iban, -4),
                'snap_bic' => $bic !== '' ? $bic : null,
                'snap_bank' => $bank !== '' ? $bank : null,
                'snap_qualification' => $tp['qualification'],
                'snap_license_no' => $tp['license_no'] !== '' ? $tp['license_no'] : null,
                'snap_license_valid_until' => $tp['license_valid_until'],
                'snap_tax_notice' => (string)get_option('evg_tax_notice_text', EVG_Trainings::DEFAULT_TAX_NOTICE),
                'confirmed_at' => $now,
                'submitted_at' => $now,
                'reviewed_by' => null,
                'reviewed_at' => null,
                'review_note' => null,
                'updated_at' => $now,
            ], ['id' => $id, 'status' => $s['status']]);
            if ($updated !== 1) return self::err('evg_settlement_state', 'Die Abrechnung wurde gerade geändert. Bitte neu laden.', 409);
            EVG_Trainings::refresh_totals($id);
            $s = EVG_Trainings::settlement($id);
            EVG_Trainings::notify_submitted($s);
            return new WP_REST_Response(self::format_settlement($s, $uid), 200);
        });
    }

    public function review_list(WP_REST_Request $req) {
        global $wpdb;
        $uid = get_current_user_id();
        if (!EVG_Roles::can_review_any($uid)) return new WP_REST_Response(['items' => []], 200);
        $status = (string)$req->get_param('status') ?: 'submitted';
        $statuses = $status === 'all' ? ['submitted', 'rejected', 'approved', 'paid'] : [$status];
        if (array_diff($statuses, ['submitted', 'rejected', 'approved', 'paid'])) return self::err('evg_status', 'Ungültiger Status.', 400);
        $sph = implode(',', array_fill(0, count($statuses), '%s'));
        $where = EVG_Roles::review_sql($uid) . $wpdb->prepare(" AND status IN ($sph) AND wp_user_id <> %d", ...array_merge($statuses, [$uid]));
        if ($year = (int)$req->get_param('year')) $where .= $wpdb->prepare(' AND year = %d', $year);
        if ($dept = (int)$req->get_param('department_id')) $where .= $wpdb->prepare(' AND department_id = %d', $dept);
        $rows = $wpdb->get_results("SELECT * FROM " . EVG_Trainings::t('settlements') . " WHERE {$where} ORDER BY submitted_at ASC, id ASC LIMIT 500", ARRAY_A);
        return new WP_REST_Response(['items' => array_map(fn($s) => self::format_settlement($s, $uid), (array)$rows)], 200);
    }

    private function review_one(WP_REST_Request $req, $action) {
        $p = (array)$req->get_json_params();
        $s = EVG_Trainings::review((int)$req['id'], get_current_user_id(), $action, (string)($p['note'] ?? ''));
        if (is_wp_error($s)) return $s;
        return new WP_REST_Response(self::format_settlement($s, get_current_user_id()), 200);
    }

    public function bulk(WP_REST_Request $req) {
        $p = (array)$req->get_json_params();
        $action = (string)($p['action'] ?? '');
        if ($action !== 'approve') return self::err('evg_action', 'Sammelaktion nur zum Genehmigen.', 400);
        $ids = array_values(array_unique(array_filter(array_map('absint', (array)($p['ids'] ?? [])))));
        if (!$ids) return self::err('evg_ids', 'Keine Abrechnungen ausgewählt.', 400);
        $done = []; $failed = [];
        foreach ($ids as $id) {
            $r = EVG_Trainings::review($id, get_current_user_id(), 'approve');
            if (is_wp_error($r)) $failed[] = ['id' => $id, 'message' => $r->get_error_message()];
            else $done[] = $id;
        }
        return new WP_REST_Response(['updated' => count($done), 'ids' => $done, 'failed' => $failed], 200);
    }
}
