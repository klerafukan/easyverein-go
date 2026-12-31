<?php
/**
 * Terminbezogene Unterhaltungen. EasyVerein bietet keine Chat-API; Nachrichten liegen
 * deshalb ausschließlich im Plugin. Zugriff haben Administratoren und Mitglieder der
 * Gruppen des Terminkalenders (Sichtbarkeitsgruppen plus Trainingskalender-Zuordnung).
 */
if (!defined('ABSPATH')) exit;
class EVG_Event_Chat {
    const MAX_LENGTH = 2000;
    const PAGE = 50;
    const RATE_LIMIT = 10; // Nachrichten pro Minute und Konto

    public function __construct() {
        add_action('init',[__CLASS__,'ensure_tables']);
        add_action('rest_api_init',[$this,'routes']);
    }
    public static function ensure_tables() {
        global $wpdb;
        if ((int)get_option('evg_event_chat_schema')===1 && $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}evg_event_messages'")) return;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $charset=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$wpdb->prefix}evg_event_messages (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            event_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            client_id varchar(36) NOT NULL,
            author_name varchar(255) NOT NULL,
            body text NOT NULL,
            created_at datetime NOT NULL,
            deleted_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY client_id (client_id),
            KEY event_message (event_id,id),
            KEY author_time (user_id,created_at)
        ) {$charset};");
        dbDelta("CREATE TABLE {$wpdb->prefix}evg_event_chat_subs (
            event_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            subscribed tinyint(1) NOT NULL DEFAULT 1,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (event_id,user_id),
            KEY user_id (user_id)
        ) {$charset};");
        update_option('evg_event_chat_schema',1,false);
    }

    // ── Rechte ───────────────────────────────────────────────────────────────

    /** Gruppen, deren Mitglieder zu einem Kalender gehören. */
    public static function calendar_groups($calendar_id) {
        global $wpdb;
        $calendar_id=(string)(int)$calendar_id;
        $allowed=(string)$wpdb->get_var($wpdb->prepare("SELECT allowed_groups FROM {$wpdb->prefix}evg_calendars WHERE id=%d",(int)$calendar_id));
        $groups=array_filter(explode(',',$allowed),'ctype_digit');
        foreach (EVG_Training_Calendars::effective() as $group=>$calendars) {
            if (in_array($calendar_id,array_map('strval',(array)$calendars),true)) $groups[]=(string)$group;
        }
        return array_values(array_unique(array_map('strval',$groups)));
    }
    private static function event($event_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT id,name,calendar_id FROM {$wpdb->prefix}evg_events WHERE id=%d",(int)$event_id),ARRAY_A);
    }
    /** Sichtbarkeit (wie /events) und Gruppenmitgliedschaft im Terminkalender. */
    public static function can_access($uid,$event_id) {
        global $wpdb;
        $uid=(int)$uid;
        if (!$uid || !get_userdata($uid)) return false;
        $event=self::event($event_id);
        if (!$event) return false;
        if (user_can($uid,'manage_options')) return true;
        $member=(string)get_user_meta($uid,'evg_member_id',true);
        if ($member==='' || empty($event['calendar_id'])) return false;
        $visible=$wpdb->get_var($wpdb->prepare("SELECT e.id FROM {$wpdb->prefix}evg_events e LEFT JOIN {$wpdb->prefix}evg_calendars c ON c.id=e.calendar_id WHERE e.id=%d AND ".EVG_Events_Sync::visibility_sql($uid),(int)$event_id));
        if (!$visible) return false;
        return (bool)array_intersect(self::calendar_groups($event['calendar_id']),EVG_Events_Sync::member_group_ids($uid,$member));
    }
    public static function can_receive_push($user_id,array $payload) {
        global $wpdb;
        $data=$payload['data']??[];
        $message=$wpdb->get_row($wpdb->prepare("SELECT event_id,user_id,deleted_at FROM {$wpdb->prefix}evg_event_messages WHERE id=%d",(int)($data['messageId']??0)),ARRAY_A);
        if (!$message || $message['deleted_at']!==null || (int)$message['user_id']===(int)$user_id) return false;
        if (EVG_Chat_Moderation::is_blocked($user_id,$message['user_id'])) return false;
        if ((string)$message['event_id']!==(string)($data['eventId']??'')) return false;
        return self::subscribed($message['event_id'],$user_id) && self::can_access($user_id,$message['event_id']);
    }

    // ── Abonnements ──────────────────────────────────────────────────────────

    /** Ausdrückliche Wahl gewinnt; sonst folgen Verfasser und Ersteller eines Termins der Unterhaltung. */
    public static function subscribed($event_id,$uid) {
        global $wpdb;
        $state=$wpdb->get_var($wpdb->prepare("SELECT subscribed FROM {$wpdb->prefix}evg_event_chat_subs WHERE event_id=%d AND user_id=%d",(int)$event_id,(int)$uid));
        if ($state!==null) return (bool)(int)$state;
        return in_array((int)$uid,self::default_followers($event_id),true);
    }
    private static function default_followers($event_id) {
        global $wpdb;
        $users=array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT DISTINCT user_id FROM {$wpdb->prefix}evg_event_messages WHERE event_id=%d",(int)$event_id)));
        if ($wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}evg_event_writes'")) {
            $users=array_merge($users,array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT DISTINCT user_id FROM {$wpdb->prefix}evg_event_writes WHERE event_id=%d AND status='confirmed'",(int)$event_id))));
        }
        return array_values(array_unique($users));
    }
    /** Weitere Funktionen (z. B. Zusagen) können Personen ohne eigene Wahl hinzufügen. */
    public static function follow_by_default($event_id,$uid) {
        global $wpdb;
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->prefix}evg_event_chat_subs (event_id,user_id,subscribed,updated_at) VALUES (%d,%d,1,%s)",(int)$event_id,(int)$uid,current_time('mysql',true)));
    }
    public static function followers($event_id) {
        global $wpdb;
        $users=self::default_followers($event_id);
        foreach ((array)$wpdb->get_results($wpdb->prepare("SELECT user_id,subscribed FROM {$wpdb->prefix}evg_event_chat_subs WHERE event_id=%d",(int)$event_id),ARRAY_A) as $row) {
            $users=(int)$row['subscribed'] ? array_merge($users,[(int)$row['user_id']]) : array_diff($users,[(int)$row['user_id']]);
        }
        return array_values(array_unique(array_map('intval',$users)));
    }

    // ── REST ─────────────────────────────────────────────────────────────────

    public function routes() {
        $auth=function(){return is_user_logged_in();};
        $base='/events/(?P<id>\d+)/chat';
        register_rest_route('easyverein-go/v1',$base,[
            ['methods'=>'GET','permission_callback'=>$auth,'callback'=>[$this,'list']],
            ['methods'=>'POST','permission_callback'=>$auth,'callback'=>[$this,'post']],
        ]);
        register_rest_route('easyverein-go/v1',$base.'/(?P<message>\d+)',['methods'=>'DELETE','permission_callback'=>$auth,'callback'=>[$this,'delete']]);
        register_rest_route('easyverein-go/v1',$base.'/subscription',['methods'=>'PUT','permission_callback'=>$auth,'callback'=>[$this,'subscribe']]);
    }
    private static function error($code,$message,$status=400) {return new WP_Error($code,$message,['status'=>$status]);}
    private static function guard($event_id) {
        if (!self::event($event_id)) return self::error('evg_chat_event','Termin nicht gefunden.',404);
        if (!self::can_access(get_current_user_id(),$event_id)) return self::error('evg_chat_forbidden','Die Unterhaltung steht nur Mitgliedern der Gruppen dieses Kalenders offen.',403);
        return null;
    }
    private static function format($row,$uid,$admin) {
        $deleted=$row['deleted_at']!==null;
        return ['id'=>(int)$row['id'],'author'=>$row['author_name'],'own'=>(int)$row['user_id']===$uid,
            'body'=>$deleted?'':$row['body'],'deleted'=>$deleted,'created_at'=>gmdate('c',strtotime($row['created_at'].' UTC')),
            'can_delete'=>!$deleted && ((int)$row['user_id']===$uid || $admin),
            'can_report'=>!$deleted && (int)$row['user_id']!==$uid];
    }
    public function list(WP_REST_Request $request) {
        global $wpdb;
        $event_id=(int)$request['id'];
        if ($error=self::guard($event_id)) return $error;
        $uid=get_current_user_id(); $admin=user_can($uid,'manage_options');
        $after=max(0,(int)$request->get_param('after_id')); $before=max(0,(int)$request->get_param('before_id'));
        $table=$wpdb->prefix.'evg_event_messages'; $visible=EVG_Chat_Moderation::visible_sql($uid);
        if ($after) {
            $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE event_id=%d AND id>%d AND {$visible} ORDER BY id ASC LIMIT %d",$event_id,$after,self::PAGE+1),ARRAY_A);
            $more=count($rows)>self::PAGE; $rows=array_slice((array)$rows,0,self::PAGE);
            $older=false;
        } else {
            $rows=$before
                ? $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE event_id=%d AND id<%d AND {$visible} ORDER BY id DESC LIMIT %d",$event_id,$before,self::PAGE+1),ARRAY_A)
                : $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE event_id=%d AND {$visible} ORDER BY id DESC LIMIT %d",$event_id,self::PAGE+1),ARRAY_A);
            $older=count((array)$rows)>self::PAGE; $rows=array_reverse(array_slice((array)$rows,0,self::PAGE));
            $more=false;
        }
        // Gelöschte Nachrichten nach dem letzten Abruf als Änderung melden.
        $deleted=[];
        if ($after) $deleted=array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE event_id=%d AND id<=%d AND deleted_at IS NOT NULL",$event_id,$after)));
        return new WP_REST_Response([
            'messages'=>array_map(function($r)use($uid,$admin){return self::format($r,$uid,$admin);},$rows),
            'has_older'=>$older,'has_newer'=>$more,'deleted_ids'=>$deleted,
            'subscribed'=>self::subscribed($event_id,$uid),
            'can_write'=>!EVG_Chat_Moderation::is_banned($uid),
        ],200);
    }
    public static function author_name($uid) {
        global $wpdb;
        $member=(string)get_user_meta($uid,'evg_member_id',true);
        if ($member!=='') {
            $tbl=$wpdb->prefix.EVG_Plugin::live_table_prefix().'_members';
            $person=$wpdb->get_row($wpdb->prepare("SELECT first_name,family_name FROM {$tbl} WHERE member_id=%s",$member),ARRAY_A);
            $name=$person ? trim($person['first_name'].' '.$person['family_name']) : '';
            if ($name!=='') return $name;
        }
        $user=get_userdata($uid);
        return $user ? $user->display_name : 'Unbekannt';
    }
    public function post(WP_REST_Request $request) {
        global $wpdb;
        $event_id=(int)$request['id'];
        if ($error=self::guard($event_id)) return $error;
        $uid=get_current_user_id(); $table=$wpdb->prefix.'evg_event_messages';
        if (EVG_Chat_Moderation::is_banned($uid)) return self::error('evg_chat_banned','Du kannst in Unterhaltungen derzeit nicht schreiben. Bei Fragen wende dich an die Vereinsverwaltung.',403);
        $client=(string)$request->get_param('client_id'); $body=$request->get_param('body');
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$client)) return self::error('evg_chat_input','Ungültige Nachrichtenkennung.');
        if (!is_string($body)) return self::error('evg_chat_input','Bitte eine Nachricht eingeben.');
        $body=trim(sanitize_textarea_field($body));
        if ($body==='') return self::error('evg_chat_input','Bitte eine Nachricht eingeben.');
        if (mb_strlen($body)>self::MAX_LENGTH) return self::error('evg_chat_input','Nachrichten dürfen höchstens '.self::MAX_LENGTH.' Zeichen lang sein.');
        $existing=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE client_id=%s",$client),ARRAY_A);
        if ($existing) {
            // Wiederholtes Senden nach verlorener Antwort liefert dieselbe Nachricht.
            if ((int)$existing['user_id']!==$uid || (int)$existing['event_id']!==$event_id) return self::error('evg_chat_conflict','Die Nachrichtenkennung ist bereits vergeben.',409);
            return new WP_REST_Response(['message'=>self::format($existing,$uid,user_can($uid,'manage_options'))],200);
        }
        if (EVG_Chat_Moderation::is_objectionable($body)) return self::error('evg_chat_filter','Deine Nachricht enthält einen Ausdruck, der hier nicht erlaubt ist. Bitte formuliere sie anders.');
        $recent=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE user_id=%d AND created_at>%s",$uid,gmdate('Y-m-d H:i:s',time()-60)));
        if ($recent>=self::RATE_LIMIT) return self::error('evg_chat_rate','Zu viele Nachrichten in kurzer Zeit. Bitte kurz warten.',429);
        $ok=$wpdb->insert($table,['event_id'=>$event_id,'user_id'=>$uid,'client_id'=>$client,'author_name'=>self::author_name($uid),'body'=>$body,'created_at'=>current_time('mysql',true)]);
        if (!$ok) return self::error('evg_chat_storage','Nachricht konnte nicht gespeichert werden.',503);
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d",(int)$wpdb->insert_id),ARRAY_A);
        self::notify($row);
        return new WP_REST_Response(['message'=>self::format($row,$uid,user_can($uid,'manage_options'))],201);
    }
    private static function notify($row) {
        if (!class_exists('EVG_App_Push')) return;
        $event=self::event($row['event_id']);
        $recipients=array_filter(self::followers($row['event_id']),function($user)use($row){
            return $user!==(int)$row['user_id'] && !EVG_Chat_Moderation::is_blocked($user,$row['user_id']) && self::can_access($user,$row['event_id']);
        });
        if (!$recipients) return;
        EVG_App_Push::enqueue($recipients,'event-chat|'.$row['id'],[
            'title'=>'Termin-Chat: '.mb_substr($event['name'],0,80),
            'body'=>'Neue Nachricht zum Termin.',
            'channelId'=>'event-chat',
            'data'=>['feature'=>'event-chat','eventId'=>(string)$row['event_id'],'messageId'=>(int)$row['id']],
        ]);
    }
    public function delete(WP_REST_Request $request) {
        global $wpdb;
        $event_id=(int)$request['id'];
        if ($error=self::guard($event_id)) return $error;
        $uid=get_current_user_id(); $table=$wpdb->prefix.'evg_event_messages';
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d AND event_id=%d",(int)$request['message'],$event_id),ARRAY_A);
        if (!$row) return self::error('evg_chat_message','Nachricht nicht gefunden.',404);
        if ((int)$row['user_id']!==$uid && !user_can($uid,'manage_options')) return self::error('evg_chat_forbidden','Nur eigene Nachrichten können gelöscht werden.',403);
        if ($row['deleted_at']===null) {
            // Inhalt wird entfernt; der Platzhalter hält die Reihenfolge für andere Geräte stabil.
            $wpdb->update($table,['body'=>'','deleted_at'=>current_time('mysql',true)],['id'=>(int)$row['id']]);
        }
        return new WP_REST_Response(['deleted'=>true],200);
    }
    public function subscribe(WP_REST_Request $request) {
        global $wpdb;
        $event_id=(int)$request['id'];
        if ($error=self::guard($event_id)) return $error;
        $value=$request->get_param('subscribed');
        if (!is_bool($value)) return self::error('evg_chat_input','Ungültige Auswahl.');
        $wpdb->replace($wpdb->prefix.'evg_event_chat_subs',['event_id'=>$event_id,'user_id'=>get_current_user_id(),'subscribed'=>$value?1:0,'updated_at'=>current_time('mysql',true)]);
        return new WP_REST_Response(['subscribed'=>$value],200);
    }
}
