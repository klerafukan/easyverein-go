<?php
/**
 * Einzeltermine aus der App bearbeiten, absagen und löschen. EasyVerein bleibt führend:
 * vor jeder Änderung wird der Termin frisch gelesen, danach kanonisch zurückgelesen.
 * Rechte wie bei der Terminanlage (EVG_Event_Writes::calendar_ids). Serientermine und
 * gesperrte Termine sind ausgenommen.
 */
if (!defined('ABSPATH')) exit;
class EVG_Event_Edits {
    public function __construct() {
        add_action('init',[__CLASS__,'ensure_table']);
        add_action('rest_api_init',[$this,'routes']);
    }
    /** Protokoll: wer hat wann welchen Termin geändert, abgesagt oder gelöscht. */
    public static function ensure_table() {
        global $wpdb;
        if ((int)get_option('evg_event_changes_schema')===1 && $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}evg_event_changes'")) return;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}evg_event_changes (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            event_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            action varchar(10) NOT NULL,
            payload longtext NOT NULL,
            status varchar(12) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY event_id (event_id),
            KEY user_id (user_id)
        ) {$wpdb->get_charset_collate()};");
        update_option('evg_event_changes_schema',1,false);
    }
    public function routes() {
        $auth=function(){return is_user_logged_in();};
        $base='/events/(?P<id>\d+)/edit';
        register_rest_route('easyverein-go/v1',$base,[
            ['methods'=>'GET','permission_callback'=>$auth,'callback'=>[$this,'options']],
            ['methods'=>'PUT','permission_callback'=>$auth,'callback'=>[$this,'update']],
            ['methods'=>'DELETE','permission_callback'=>$auth,'callback'=>[$this,'delete']],
        ]);
        register_rest_route('easyverein-go/v1','/events/(?P<id>\d+)/cancel',['methods'=>'POST','permission_callback'=>$auth,'callback'=>[$this,'cancel']]);
    }
    private static function error($code,$message,$status=400) {return new WP_Error($code,$message,['status'=>$status]);}
    private static function log($event_id,$action,$payload,$status) {
        global $wpdb;
        $wpdb->insert($wpdb->prefix.'evg_event_changes',['event_id'=>(int)$event_id,'user_id'=>get_current_user_id(),'action'=>$action,'payload'=>wp_json_encode($payload),'status'=>$status,'created_at'=>current_time('mysql',true)]);
    }

    /** Frisch gelesener EasyVerein-Termin plus Prüfung; liefert [event, cached] oder WP_Error. */
    private static function load($event_id,$uid) {
        global $wpdb;
        $cached=$wpdb->get_row($wpdb->prepare("SELECT id,name,calendar_id FROM {$wpdb->prefix}evg_events WHERE id=%d",(int)$event_id),ARRAY_A);
        if (!$cached) return self::error('evg_edit_event','Termin nicht gefunden.',404);
        $allowed=EVG_Event_Writes::calendar_ids($uid);
        if (!$allowed) return self::error('evg_edit_forbidden','Dir fehlt die Berechtigung, Termine zu bearbeiten.',403);
        $remote=EVG_Event_Writes::data(EVG_Event_Writes::request('GET','event/'.(int)$event_id));
        if (!$remote || empty($remote['id'])) return self::error('evg_edit_upstream','Der Termin konnte in EasyVerein nicht gelesen werden. Bitte später erneut versuchen.',503);
        // Serientermine tragen den Kalender teils nur an der Serie; dann gilt der Cache-Wert.
        $calendar=(string)(EVG_Event_Writes::ref_id($remote['calendar']??0) ?: (int)$cached['calendar_id']);
        if (!in_array($calendar,$allowed,true)) return self::error('evg_edit_forbidden','Für den Kalender dieses Termins fehlt die Berechtigung zur Bearbeitung.',403);
        return [$remote,$cached];
    }
    private static function blocked(array $remote) {
        if (!empty($remote['interval'])) return 'Serientermine können noch nicht in der App bearbeitet werden. Bitte in EasyVerein ändern.';
        if (!empty($remote['is_locked'])) return 'Der Termin ist in EasyVerein gesperrt.';
        if (!empty($remote['is_reservation'])) return 'Raumreservierungen werden in EasyVerein bearbeitet.';
        if (!empty($remote['canceled'])) return 'Der Termin ist bereits abgesagt.';
        $end=strtotime((string)($remote['end'] ?: $remote['start']));
        if ($end && $end<time()) return 'Vergangene Termine können nicht mehr geändert werden.';
        return null;
    }
    private static function input_of(array $remote) {
        $tz=wp_timezone();
        $start=(new DateTimeImmutable($remote['start']))->setTimezone($tz);
        $end=!empty($remote['end']) ? (new DateTimeImmutable($remote['end']))->setTimezone($tz) : $start->modify('+1 hour');
        return ['name'=>(string)$remote['name'],'calendar_id'=>(string)EVG_Event_Writes::ref_id($remote['calendar']??0),
            'start'=>$start->format('Y-m-d\TH:i:s'),'end'=>$end->format('Y-m-d\TH:i:s'),'all_day'=>!empty($remote['all_day']),
            'description'=>wp_strip_all_tags((string)($remote['description']??'')),'location_name'=>(string)($remote['location_name']??''),
            'participation'=>(int)($remote['access']??0)>=1];
    }
    /** Nach dem Schreiben kanonisch lesen und in den Cache übernehmen. */
    private static function reread($event_id) {
        $data=EVG_Event_Writes::data(EVG_Event_Writes::request('GET','event/'.(int)$event_id));
        if (!$data || empty($data['id'])) return null;
        (new EVG_Events_Sync())->store_event($data);
        return $data;
    }
    private static function notify($event_id,$name,$text) {
        if (!class_exists('EVG_Event_Chat') || !class_exists('EVG_App_Push')) return;
        $uid=get_current_user_id();
        $users=array_values(array_filter(EVG_Event_Chat::followers($event_id),function($u)use($uid,$event_id){return $u!==$uid && EVG_Event_Chat::can_access($u,$event_id);}));
        if ($users) EVG_App_Push::enqueue($users,'event-change|'.$event_id.'|'.microtime(true),['title'=>mb_substr($name,0,80),'body'=>$text,'channelId'=>'event-chat','data'=>['feature'=>'event-change','eventId'=>(string)$event_id]]);
    }
    public static function can_receive_push($user_id,array $payload) {
        $id=(int)($payload['data']['eventId']??0);
        return $id>0 && class_exists('EVG_Event_Chat') && EVG_Event_Chat::can_access($user_id,$id);
    }
    private function locked($callback) {
        if (!EVG_Events_Sync::acquire_write_lock()) return self::error('evg_edit_busy','Der Terminabgleich läuft gerade. Bitte gleich erneut versuchen.',503);
        try {return $callback();} finally {EVG_Events_Sync::release_write_lock();}
    }

    public function options(WP_REST_Request $request) {
        $loaded=self::load((int)$request['id'],get_current_user_id());
        if (is_wp_error($loaded)) return $loaded;
        [$remote]=$loaded;
        $reason=self::blocked($remote);
        return new WP_REST_Response(['editable'=>$reason===null,'reason'=>$reason,
            'can_delete'=>empty($remote['is_locked']) && empty($remote['interval']),
            'cancel_reversible'=>!empty($remote['cancellation_reversible']),
            'input'=>self::input_of($remote)],200);
    }
    public function update(WP_REST_Request $request) {
        $id=(int)$request['id']; $uid=get_current_user_id();
        return $this->locked(function()use($id,$uid,$request){
            $loaded=self::load($id,$uid);
            if (is_wp_error($loaded)) return $loaded;
            [$remote,$cached]=$loaded;
            if ($reason=self::blocked($remote)) return self::error('evg_edit_blocked',$reason,409);
            $input=$request->get_json_params();
            if (!is_array($input)) return self::error('evg_event_input','Ungültiger Termin.');
            // Der Kalender bleibt unverändert; Verschieben zwischen Kalendern geht nur in EasyVerein.
            $input['calendar_id']=(string)EVG_Event_Writes::ref_id($remote['calendar']??0);
            $valid=EVG_Event_Writes::validate($input,$uid);
            if (is_wp_error($valid)) return $valid;
            $patch=array_intersect_key($valid,array_flip(['name','description','start','end','all_day','location_name','access']));
            $response=EVG_Event_Writes::request('PATCH','event/'.$id,$patch);
            $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
            if (in_array($code,[400,401,403,404,422],true)) {self::log($id,'update',$patch,'rejected');return self::error('evg_edit_rejected','EasyVerein hat die Änderung nicht angenommen (HTTP '.$code.').',502);}
            // PATCH ist idempotent; das Ergebnis zählt erst nach dem Rücklesen.
            $data=self::reread($id);
            $ok=$data && $data['name']===$patch['name'] && strtotime($data['start'])===strtotime($patch['start']) && (int)($data['access']??0)===$patch['access'];
            self::log($id,'update',$patch,$ok?'confirmed':'uncertain');
            if (!$ok) return self::error('evg_edit_uncertain','Die Änderung konnte nicht bestätigt werden. Bitte den Termin erneut öffnen und prüfen.',503);
            $moved=strtotime($remote['start'])!==strtotime($data['start']) || strtotime((string)$remote['end'])!==strtotime((string)$data['end']);
            self::notify($id,$data['name'],$moved ? 'Termin verschoben: '.wp_date('d.m. H:i',strtotime($data['start'])) : 'Termin wurde geändert.');
            return new WP_REST_Response(['event_id'=>(string)$id,'status'=>'confirmed'],200);
        });
    }
    public function cancel(WP_REST_Request $request) {
        $id=(int)$request['id']; $uid=get_current_user_id();
        return $this->locked(function()use($id,$uid){
            $loaded=self::load($id,$uid);
            if (is_wp_error($loaded)) return $loaded;
            [$remote]=$loaded;
            if ($reason=self::blocked($remote)) return self::error('evg_edit_blocked',$reason,409);
            $response=EVG_Event_Writes::request('PATCH','event/'.$id,['canceled'=>true]);
            $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
            if (in_array($code,[400,401,403,404,422],true)) {self::log($id,'cancel',[],'rejected');return self::error('evg_edit_rejected','EasyVerein hat die Absage nicht angenommen (HTTP '.$code.').',502);}
            $data=self::reread($id);
            $ok=$data && !empty($data['canceled']);
            self::log($id,'cancel',[],$ok?'confirmed':'uncertain');
            if (!$ok) return self::error('evg_edit_uncertain','Die Absage konnte nicht bestätigt werden. Bitte den Termin erneut prüfen.',503);
            self::notify($id,$data['name'],'Der Termin wurde abgesagt.');
            return new WP_REST_Response(['event_id'=>(string)$id,'status'=>'canceled'],200);
        });
    }
    public function delete(WP_REST_Request $request) {
        global $wpdb;
        $id=(int)$request['id']; $uid=get_current_user_id();
        return $this->locked(function()use($id,$uid,$wpdb){
            $loaded=self::load($id,$uid);
            if (is_wp_error($loaded)) return $loaded;
            [$remote]=$loaded;
            if (!empty($remote['interval'])) return self::error('evg_edit_blocked','Serientermine können noch nicht in der App gelöscht werden.',409);
            if (!empty($remote['is_locked'])) return self::error('evg_edit_blocked','Der Termin ist in EasyVerein gesperrt.',409);
            // Empfänger vor dem Löschen bestimmen; danach besteht der Termin im Cache nicht mehr.
            $name=(string)$remote['name'];
            $recipients=class_exists('EVG_Event_Chat') ? array_values(array_filter(EVG_Event_Chat::followers($id),function($u)use($uid,$id){return $u!==$uid && EVG_Event_Chat::can_access($u,$id);})) : [];
            $response=EVG_Event_Writes::request('DELETE','event/'.$id);
            $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
            if (in_array($code,[400,401,403,422],true)) {self::log($id,'delete',[],'rejected');return self::error('evg_edit_rejected','EasyVerein hat das Löschen nicht angenommen (HTTP '.$code.').',502);}
            $check=EVG_Event_Writes::request('GET','event/'.$id);
            $gone=!is_wp_error($check) && (int)wp_remote_retrieve_response_code($check)===404;
            self::log($id,'delete',['name'=>$name],$gone?'confirmed':'uncertain');
            if (!$gone) return self::error('evg_edit_uncertain','Das Löschen konnte nicht bestätigt werden. Bitte den Termin erneut prüfen.',503);
            $wpdb->delete($wpdb->prefix.'evg_events',['id'=>$id]);
            // Push ohne Zielansicht: der Termin existiert nicht mehr.
            if ($recipients && class_exists('EVG_App_Push')) EVG_App_Push::enqueue($recipients,'event-delete|'.$id,['title'=>mb_substr($name,0,80),'body'=>'Der Termin wurde gelöscht.','channelId'=>'event-chat','data'=>['feature'=>'event-deleted','eventId'=>(string)$id]]);
            return new WP_REST_Response(['event_id'=>(string)$id,'status'=>'deleted'],200);
        });
    }
}
