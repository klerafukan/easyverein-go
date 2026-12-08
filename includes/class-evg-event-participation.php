<?php
/**
 * Zu- und Absagen zu Terminen. EasyVerein bleibt führend (participation); das Plugin hält
 * nur einen kurzlebigen Lese-Cache. Antworten dürfen dieselben Personen wie im Termin-Chat
 * geben, und nur wenn der Termin in EasyVerein Teilnahmen erlaubt (access >= 1).
 * Optionaler Grund („krank“) landet im EasyVerein-Feld description der Teilnahme. Er kann
 * Gesundheitsangaben enthalten und ist deshalb nur für die Person selbst, Übungsleiter mit
 * Schreibrecht auf den Kalender des Termins und Administratoren sichtbar.
 */
if (!defined('ABSPATH')) exit;
class EVG_Event_Participation {
    const TTL = 120;
    const STATES = [0=>'Kommt nicht',1=>'Kommt',2=>'Kommt vielleicht'];
    const COMMENT_MAX = 300;

    public function __construct() {
        add_action('init',[__CLASS__,'ensure_table']);
        add_action('rest_api_init',[$this,'routes']);
    }
    public static function ensure_table() {
        global $wpdb;
        if ((int)get_option('evg_event_participation_schema')===2 && $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}evg_event_participations'")) return;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}evg_event_participations (
            participation_id bigint unsigned NOT NULL,
            event_id bigint unsigned NOT NULL,
            contact_id bigint unsigned NOT NULL,
            state tinyint unsigned NOT NULL,
            show_name tinyint(1) NOT NULL DEFAULT 0,
            is_companion tinyint(1) NOT NULL DEFAULT 0,
            companion_name varchar(200) NOT NULL DEFAULT '',
            comment varchar(800) NOT NULL DEFAULT '',
            fetched_at datetime NOT NULL,
            PRIMARY KEY  (participation_id),
            KEY event_contact (event_id,contact_id)
        ) {$wpdb->get_charset_collate()};");
        update_option('evg_event_participation_schema',2,false);
    }

    // ── Regeln ───────────────────────────────────────────────────────────────

    private static function event($event_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT id,name,calendar_id,start_dt,end_dt,canceled,access_level,max_participants,participation_start,participation_end FROM {$wpdb->prefix}evg_events WHERE id=%d",(int)$event_id),ARRAY_A);
    }
    /** Kontaktdaten-ID des verknüpften Mitglieds; Grundlage jeder Teilnahme in EasyVerein. */
    public static function contact_id($uid) {
        global $wpdb;
        $member=(string)get_user_meta($uid,'evg_member_id',true);
        if ($member==='') return 0;
        $url=(string)$wpdb->get_var($wpdb->prepare("SELECT contact_details FROM {$wpdb->prefix}".EVG_Plugin::live_table_prefix()."_members WHERE member_id=%s",$member));
        return preg_match('~/contact-details?/(\d+)~',$url,$m) ? (int)$m[1] : 0;
    }
    /** Gründe sehen nur Administratoren und Übungsleiter mit Schreibrecht auf den Kalender des Termins. */
    public static function can_see_comments($uid,array $event) {
        if (user_can($uid,'manage_options')) return true;
        $calendar=(string)(int)($event['calendar_id']??0);
        return $calendar!=='0' && in_array($calendar,EVG_Event_Writes::calendar_ids($uid),true);
    }
    /** Warum (nicht) geantwortet werden kann; null bedeutet erlaubt. */
    public static function closed_reason(array $event) {
        $now=current_time('mysql');
        if ((int)$event['access_level']<1) return 'Für diesen Termin sind in EasyVerein keine Zu- oder Absagen freigeschaltet.';
        if ((int)$event['canceled']) return 'Der Termin ist abgesagt.';
        if (($event['end_dt'] ?: $event['start_dt'])<$now) return 'Der Termin liegt in der Vergangenheit.';
        if (!empty($event['participation_start']) && $now<$event['participation_start']) return 'Die Anmeldung beginnt am '.mysql2date('d.m.Y H:i',$event['participation_start']).'.';
        if (!empty($event['participation_end']) && $now>$event['participation_end']) return 'Der Anmeldezeitraum ist beendet.';
        return null;
    }

    // ── EasyVerein lesen ─────────────────────────────────────────────────────

    private static function remote_list($query) {
        $items=[];
        for ($offset=0;$offset<2000;$offset+=100) {
            $data=EVG_Event_Writes::data(EVG_Event_Writes::request('GET','participation?limit=100&offset='.$offset.'&'.$query));
            if (!$data || !isset($data['results']) || !is_array($data['results'])) return null;
            $items=array_merge($items,$data['results']);
            if (empty($data['next'])) break;
        }
        return $items;
    }
    private static function store($event_id,array $items) {
        global $wpdb;
        $table=$wpdb->prefix.'evg_event_participations'; $now=current_time('mysql',true);
        $wpdb->delete($table,['event_id'=>(int)$event_id]);
        foreach ($items as $p) {
            if ((int)EVG_Event_Writes::ref_id($p['participation_event']??0)!==(int)$event_id || empty($p['id'])) continue;
            $wpdb->replace($table,['participation_id'=>(int)$p['id'],'event_id'=>(int)$event_id,'contact_id'=>EVG_Event_Writes::ref_id($p['participation_address']??0),
                'state'=>(int)($p['state']??3),'show_name'=>!empty($p['show_name'])?1:0,'is_companion'=>!empty($p['is_companion'])?1:0,
                'companion_name'=>mb_substr((string)($p['companion_name']??''),0,200),'comment'=>mb_substr((string)($p['description']??''),0,800),'fetched_at'=>$now]);
        }
        set_transient('evg_participation_'.(int)$event_id,time(),self::TTL);
    }
    /** Liefert true bei frischem Stand, false wenn nur der (ggf. leere) Cache verfügbar ist. */
    public static function refresh($event_id,$force=false) {
        if (!$force && get_transient('evg_participation_'.(int)$event_id)) return true;
        $items=self::remote_list('participation_event='.(int)$event_id);
        if ($items===null) return false;
        self::store($event_id,$items);
        return true;
    }

    // ── REST ─────────────────────────────────────────────────────────────────

    public function routes() {
        $auth=function(){return is_user_logged_in();};
        register_rest_route('easyverein-go/v1','/events/(?P<id>\d+)/participation',[
            ['methods'=>'GET','permission_callback'=>$auth,'callback'=>[$this,'get']],
            ['methods'=>'PUT','permission_callback'=>$auth,'callback'=>[$this,'put']],
        ]);
    }
    private static function error($code,$message,$status=400) {return new WP_Error($code,$message,['status'=>$status]);}
    private static function guard($event_id) {
        $event=self::event($event_id);
        if (!$event) return self::error('evg_rsvp_event','Termin nicht gefunden.',404);
        if (!EVG_Event_Chat::can_access(get_current_user_id(),$event_id)) return self::error('evg_rsvp_forbidden','Zu- und Absagen stehen nur Mitgliedern der Gruppen dieses Kalenders offen.',403);
        return $event;
    }
    private static function names(array $contact_ids) {
        global $wpdb;
        if (!$contact_ids) return [];
        $names=[];
        $rows=$wpdb->get_results("SELECT contact_details,first_name,family_name FROM {$wpdb->prefix}".EVG_Plugin::live_table_prefix()."_members WHERE contact_details<>''",ARRAY_A);
        foreach ((array)$rows as $r) {
            if (preg_match('~/contact-details?/(\d+)~',(string)$r['contact_details'],$m) && in_array((int)$m[1],$contact_ids,true)) $names[(int)$m[1]]=trim($r['first_name'].' '.$r['family_name']);
        }
        return $names;
    }
    private static function summary($event,$fresh) {
        global $wpdb;
        $uid=get_current_user_id(); $own=self::contact_id($uid);
        $rows=(array)$wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}evg_event_participations WHERE event_id=%d ORDER BY participation_id",(int)$event['id']),ARRAY_A);
        $names=self::names(array_values(array_unique(array_map(function($r){return (int)$r['contact_id'];},$rows))));
        $counts=['yes'=>0,'maybe'=>0,'no'=>0]; $people=[]; $mine=null; $my_comment='';
        $see=self::can_see_comments($uid,$event);
        foreach ($rows as $r) {
            $state=(int)$r['state'];
            if (!isset(self::STATES[$state])) continue; // eingeladen/teilgenommen sind keine Antworten
            $counts[$state===1?'yes':($state===2?'maybe':'no')]++;
            $is_own=$own && (int)$r['contact_id']===$own && !(int)$r['is_companion'];
            if ($is_own) {$mine=$state; $my_comment=(string)$r['comment'];}
            $name=(int)$r['is_companion'] ? 'Begleitung' : (($is_own || (int)$r['show_name']) ? ($names[(int)$r['contact_id']] ?? 'Mitglied') : 'Name verborgen');
            $person=['name'=>$is_own?'Ich':$name,'state'=>$state,'own'=>$is_own];
            // Nur Berechtigte bekommen den Grund überhaupt geliefert, nicht bloß ausgeblendet.
            if (($see || $is_own) && (string)$r['comment']!=='') $person['comment']=(string)$r['comment'];
            $people[]=$person;
        }
        $reason=self::closed_reason($event);
        if (!$reason && !$own) $reason='Deinem Konto ist kein Vereinsmitglied mit Kontaktdaten zugeordnet.';
        return ['available'=>(int)$event['access_level']>=1,'can_respond'=>$reason===null,'reason'=>$reason,'my_state'=>$mine,'my_comment'=>$my_comment,'can_see_comments'=>$see,
            'counts'=>$counts,'max'=>$event['max_participants']!==null && (int)$event['max_participants']>0 ? (int)$event['max_participants'] : null,
            'people'=>$people,'stale'=>!$fresh];
    }
    public function get(WP_REST_Request $request) {
        $event=self::guard((int)$request['id']);
        if (is_wp_error($event)) return $event;
        $fresh=(int)$event['access_level']>=1 ? self::refresh($event['id']) : true;
        return new WP_REST_Response(self::summary($event,$fresh),200);
    }
    public function put(WP_REST_Request $request) {
        $event=self::guard((int)$request['id']);
        if (is_wp_error($event)) return $event;
        $state=$request->get_param('state');
        if (!is_int($state) || !isset(self::STATES[$state])) return self::error('evg_rsvp_input','Ungültige Antwort.');
        // Ältere Apps senden keinen Grund: dann bleibt ein vorhandener unverändert.
        $comment=$request->get_param('comment');
        if ($comment!==null) {
            if (!is_string($comment)) return self::error('evg_rsvp_input','Ungültiger Grund.');
            $comment=trim(sanitize_textarea_field($comment));
            if (mb_strlen($comment)>self::COMMENT_MAX) return self::error('evg_rsvp_input','Der Grund darf höchstens '.self::COMMENT_MAX.' Zeichen lang sein.');
        }
        if ($reason=self::closed_reason($event)) return self::error('evg_rsvp_closed',$reason,409);
        $uid=get_current_user_id(); $contact=self::contact_id($uid);
        if (!$contact) return self::error('evg_rsvp_member','Deinem Konto ist kein Vereinsmitglied mit Kontaktdaten zugeordnet.',409);
        global $wpdb;
        $lock='evg_rsvp_'.md5($wpdb->prefix.'|'.$event['id']);
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,10)',$lock))!=='1') return self::error('evg_rsvp_busy','Gerade wird eine andere Antwort gespeichert. Bitte erneut versuchen.',503);
        try {
            // Vor jedem Schreiben frisch lesen: verhindert Dubletten auch nach verlorener Antwort.
            $all=self::remote_list('participation_event='.(int)$event['id']);
            if ($all===null) return self::error('evg_rsvp_upstream','EasyVerein ist gerade nicht erreichbar. Bitte später erneut versuchen.',503);
            $existing=null; $yes=0;
            foreach ($all as $p) {
                $own=EVG_Event_Writes::ref_id($p['participation_address']??0)===$contact && empty($p['is_companion']);
                if ($own && !$existing) $existing=$p;
                elseif ((int)($p['state']??-1)===1) $yes++;
            }
            if ($state===1 && $event['max_participants']!==null && (int)$event['max_participants']>0 && $yes>=(int)$event['max_participants'] && (int)($existing['state']??-1)!==1) {
                self::store($event['id'],$all);
                return self::error('evg_rsvp_full','Der Termin ist bereits ausgebucht.',409);
            }
            $state_changed=!$existing || (int)$existing['state']!==$state;
            $comment_changed=$comment!==null && trim((string)($existing['description']??''))!==$comment;
            $changed=$state_changed || $comment_changed;
            $body=['state'=>$state]+($comment!==null?['description'=>$comment]:[]);
            if ($existing && $changed) $response=EVG_Event_Writes::request('PATCH','participation/'.(int)$existing['id'],$body);
            elseif (!$existing) $response=EVG_Event_Writes::request('POST','participation',['participation_address'=>$contact,'participation_event'=>(int)$event['id'],'show_name'=>true]+$body);
            $code=isset($response) && !is_wp_error($response) ? (int)wp_remote_retrieve_response_code($response) : 0;
            if ($changed && in_array($code,[400,401,403,404,422],true)) {
                error_log('[EVG RSVP] EasyVerein lehnte Antwort ab: HTTP '.$code);
                return self::error('evg_rsvp_rejected','EasyVerein hat die Antwort nicht angenommen (HTTP '.$code.').',502);
            }
            // Ergebnis immer kanonisch zurücklesen, auch nach Zeitüberschreitung.
            $after=self::remote_list('participation_event='.(int)$event['id']);
            if ($after!==null) self::store($event['id'],$after);
            $confirmed=false;
            foreach ((array)$after as $p) if (EVG_Event_Writes::ref_id($p['participation_address']??0)===$contact && empty($p['is_companion']) && (int)($p['state']??-1)===$state
                && ($comment===null || trim((string)($p['description']??''))===$comment)) $confirmed=true;
            if (!$confirmed) return self::error('evg_rsvp_uncertain','Die Antwort konnte nicht bestätigt werden. Bitte gleich erneut prüfen.',503);
            if ($changed) self::notify($event,$uid,$state,(string)($comment ?? ''));
            if ($state===1 && class_exists('EVG_Event_Chat')) EVG_Event_Chat::follow_by_default($event['id'],$uid);
            return new WP_REST_Response(self::summary(self::event($event['id']),true),200);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
        }
    }

    // ── Push an Ersteller ────────────────────────────────────────────────────

    private static function creators($event_id) {
        global $wpdb;
        if (!$wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}evg_event_writes'")) return [];
        return array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT DISTINCT user_id FROM {$wpdb->prefix}evg_event_writes WHERE event_id=%d AND status='confirmed'",(int)$event_id)));
    }
    private static function notify($event,$uid,$state,$comment='') {
        if (!class_exists('EVG_App_Push')) return;
        $recipients=array_values(array_filter(self::creators($event['id']),function($user)use($uid,$event){return $user!==(int)$uid && EVG_Event_Chat::can_access($user,$event['id']);}));
        if (!$recipients) return;
        $user=get_userdata($uid); $name=$user ? $user->display_name : 'Ein Mitglied';
        global $wpdb;
        $member=(string)get_user_meta($uid,'evg_member_id',true);
        if ($member!=='') {
            $p=$wpdb->get_row($wpdb->prepare("SELECT first_name,family_name FROM {$wpdb->prefix}".EVG_Plugin::live_table_prefix()."_members WHERE member_id=%s",$member),ARRAY_A);
            if ($p && trim($p['first_name'].' '.$p['family_name'])!=='') $name=trim($p['first_name'].' '.$p['family_name']);
        }
        $comment=trim((string)$comment);
        // Grund nur an Berechtigte; alle anderen Empfänger bekommen die Antwort ohne Grund.
        $groups=['with'=>[],'without'=>[]];
        foreach ($recipients as $user) $groups[$comment!=='' && self::can_see_comments($user,$event) ? 'with' : 'without'][]=$user;
        foreach ($groups as $kind=>$users) {
            if (!$users) continue;
            EVG_App_Push::enqueue($users,'event-rsvp|'.$event['id'].'|'.$uid.'|'.$state.'|'.$kind.'|'.microtime(true),[
                'title'=>mb_substr($event['name'],0,80),
                'body'=>$name.': '.self::STATES[$state].($kind==='with' ? ' – '.mb_substr($comment,0,120) : ''),
                'channelId'=>'event-chat',
                'data'=>['feature'=>'event-rsvp','eventId'=>(string)$event['id']],
            ]);
        }
    }
    public static function can_receive_push($user_id,array $payload) {
        $event_id=(int)($payload['data']['eventId']??0);
        return $event_id>0 && in_array((int)$user_id,self::creators($event_id),true) && EVG_Event_Chat::can_access($user_id,$event_id);
    }
}
