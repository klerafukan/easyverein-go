<?php
/**
 * Einzeltermine aus der App bearbeiten, absagen und löschen. EasyVerein bleibt führend:
 * vor jeder Änderung wird der Termin frisch gelesen, danach kanonisch zurückgelesen.
 * Rechte wie bei der Terminanlage (EVG_Event_Writes::calendar_ids). Serientermine und
 * gesperrte Termine sind ausgenommen. Raumreservierungen (EVG_Event_Reservations) ziehen mit:
 * Verschieben verschiebt sie, Absagen und Löschen geben den Raum frei, Zurücknehmen reserviert neu. Serientermine: einzeln, „dieser und alle folgenden“
 * (Termin für Termin, in Teilschritten), Serie ab hier beenden oder ganz löschen.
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
        if ((int)get_option('evg_event_changes_schema')===2 && $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}evg_event_changes'")) return;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}evg_event_changes (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            event_id bigint unsigned NOT NULL,
            user_id bigint unsigned NOT NULL,
            action varchar(20) NOT NULL,
            payload longtext NOT NULL,
            status varchar(12) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY event_id (event_id),
            KEY user_id (user_id)
        ) {$wpdb->get_charset_collate()};");
        update_option('evg_event_changes_schema',2,false);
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
        register_rest_route('easyverein-go/v1','/events/(?P<id>\d+)/uncancel',['methods'=>'POST','permission_callback'=>$auth,'callback'=>[$this,'uncancel']]);
        register_rest_route('easyverein-go/v1','/events/(?P<id>\d+)/series',[
            ['methods'=>'POST','permission_callback'=>$auth,'callback'=>[$this,'end_series']],
            ['methods'=>'DELETE','permission_callback'=>$auth,'callback'=>[$this,'delete_series']],
        ]);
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
        // Termine ohne Kalender (in EasyVerein häufig bei Serien) kann nur die Administration ändern.
        if ($calendar==='0' && !user_can($uid,'manage_options')) return self::error('evg_edit_forbidden','Dieser Termin hat in EasyVerein keinen Kalender und kann nur von der Vereinsverwaltung geändert werden.',403);
        if ($calendar!=='0' && !in_array($calendar,$allowed,true)) return self::error('evg_edit_forbidden','Für den Kalender dieses Termins fehlt die Berechtigung zur Bearbeitung.',403);
        return [$remote,$cached];
    }
    private static function blocked(array $remote) {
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

    private static function series_info(array $remote) {
        $id=EVG_Event_Writes::ref_id($remote['interval']??0);
        if (!$id) return null;
        $interval=EVG_Event_Writes::data(EVG_Event_Writes::request('GET','interval/'.$id));
        if (!$interval) return ['interval_id'=>$id,'end_date'=>null,'weekdays'=>[],'cycle'=>null,'count'=>null];
        return ['interval_id'=>$id,'end_date'=>(string)$interval['end_date'],'cycle'=>(int)$interval['repeat_cycle'],'unit'=>(string)$interval['repeat_unit'],
            'weekdays'=>array_values(array_filter(EVG_Event_Writes::WEEKDAYS,function($d)use($interval){return !empty($interval[$d]);})),
            'count'=>count((array)($interval['events']??[]))];
    }
    public function options(WP_REST_Request $request) {
        $loaded=self::load((int)$request['id'],get_current_user_id());
        if (is_wp_error($loaded)) return $loaded;
        [$remote]=$loaded;
        $reason=self::blocked($remote);
        $past=strtotime((string)($remote['end'] ?: $remote['start']))<time();
        $rooms=empty($remote['is_reservation']) ? EVG_Event_Reservations::of_event((int)$remote['id']) : [];
        $room=$rooms ? EVG_Event_Writes::ref_id($rooms[0]['location_object']??0) : 0;
        $input=self::input_of($remote); $input['reservation_location_id']=$room ? (string)$room : null;
        return new WP_REST_Response(['editable'=>$reason===null,'reason'=>$reason,
            'can_delete'=>empty($remote['is_locked']) && empty($remote['interval']),
            'can_uncancel'=>!empty($remote['canceled']) && !empty($remote['cancellation_reversible']) && !$past && empty($remote['is_locked']),
            'series'=>self::series_info($remote),
            'reservation'=>$room ? ['location_id'=>(string)$room,'name'=>EVG_Event_Reservations::location_name($room) ?: (string)($rooms[0]['location_name']??'Raum')] : null,
            // null: Reservierung konnte nicht gelesen werden; die App ändert sie dann nicht.
            'reservation_known'=>$rooms!==null,
            'locations'=>EVG_Event_Reservations::locations(),
            'input'=>$input],200);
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
            // Ohne Kalender (nur Administratoren) mit einem erlaubten Kalender validieren; gesendet wird er nicht.
            $input['calendar_id']=(string)(self::calendar_of($remote,$id) ?: (EVG_Event_Writes::calendar_ids($uid)[0]??0));
            $scope=$input['scope']??'one';
            // Ältere Apps senden kein Raumfeld: Reservierung bleibt dann, wie sie ist, und zieht nur mit.
            $room_given=array_key_exists('reservation_location_id',$input);
            $want_room=$room_given ? (string)($input['reservation_location_id']??'') : null;
            if (!$room_given) unset($input['reservation_location_id']);
            $valid=EVG_Event_Writes::validate($input,$uid);
            if (is_wp_error($valid)) return $valid;
            $patch=array_intersect_key($valid,array_flip(['name','description','start','end','all_day','location_name','access','location_object']));
            if ($scope==='following') return self::update_following($id,$remote,$patch,$input,$want_room);
            if ($scope!=='one') return self::error('evg_event_input','Ungültiger Umfang der Änderung.');
            $rooms=EVG_Event_Reservations::of_event($id);
            if ($rooms===null) return self::error('evg_edit_upstream','Die Raumreservierung konnte nicht gelesen werden. Bitte später erneut versuchen.',503);
            $plan=self::room_plan($id,$rooms,$want_room,$patch);
            if (is_wp_error($plan)) return $plan;
            $response=EVG_Event_Writes::request('PATCH','event/'.$id,$patch);
            $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
            if (in_array($code,[400,401,403,404,422],true)) {
                self::room_undo($plan,$remote);
                self::log($id,'update',$patch,'rejected');return self::error('evg_edit_rejected','EasyVerein hat die Änderung nicht angenommen (HTTP '.$code.').',502);
            }
            foreach ($plan['remove'] as $old) EVG_Event_Reservations::delete((int)$old['id']);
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
    /**
     * Reservierung vor dem Termin-PATCH anpassen, damit ein belegter Raum nichts verändert:
     * passende Reservierung verschieben, neuen Raum anlegen; nicht mehr gewünschte erst nach Erfolg löschen.
     * $want: null = unverändert (bestehende ziehen mit), '' = keine, sonst Ort-ID.
     */
    private static function room_plan($id,array $rooms,$want,array $patch) {
        $plan=['moved'=>[],'created'=>[],'remove'=>[]];
        $keep=$want===null ? array_map(function($r){return EVG_Event_Writes::ref_id($r['location_object']??0);},$rooms) : ($want==='' ? [] : [(int)$want]);
        $have=[];
        foreach ($rooms as $r) {
            $loc=EVG_Event_Writes::ref_id($r['location_object']??0);
            if (!in_array($loc,$keep,true) || isset($have[$loc])) {$plan['remove'][]=$r;continue;}
            $have[$loc]=true;
            if (strtotime($r['start'])===strtotime($patch['start']) && strtotime((string)$r['end'])===strtotime($patch['end']) && (bool)$r['all_day']===$patch['all_day']) continue;
            [$code,$response]=EVG_Event_Reservations::move($r,$patch['start'],$patch['end'],$patch['all_day']);
            if ($code<200 || $code>=300) {
                self::room_undo($plan,null);
                $name=EVG_Event_Reservations::location_name($loc);
                if ($code===400) return self::error('evg_edit_reservation',($name ?: 'Der Raum').' ist zur neuen Zeit bereits reserviert. Der Termin wurde nicht geändert.',409);
                return self::error('evg_edit_rejected','EasyVerein hat die Raumreservierung nicht verschoben (HTTP '.$code.'). Der Termin wurde nicht geändert.',502);
            }
            $plan['moved'][]=$r;
        }
        foreach ($keep as $loc) {
            if (isset($have[$loc])) continue;
            $name=EVG_Event_Reservations::location_name($loc);
            $busy=EVG_Event_Reservations::occupancy($loc,strtotime($patch['start']),strtotime($patch['end']),$id);
            if ($busy===null) {self::room_undo($plan,null);return self::error('evg_edit_upstream','Die Raumbelegung konnte nicht geprüft werden.',503);}
            if ($busy) {self::room_undo($plan,null);return self::error('evg_edit_reservation',EVG_Event_Reservations::conflict_text($name,$busy),409);}
            [$code,$response]=EVG_Event_Reservations::create(array_merge($patch,['id'=>$id]),$loc);
            $data=EVG_Event_Writes::data($response);
            if ($code===400) {self::room_undo($plan,null);return self::error('evg_edit_reservation',($name ?: 'Der Raum').' ist zu dieser Zeit bereits reserviert. Der Termin wurde nicht geändert.',409);}
            if (!$data || empty($data['id'])) {self::room_undo($plan,null);return self::error('evg_edit_rejected','Die Raumreservierung konnte nicht angelegt werden. Der Termin wurde nicht geändert.',502);}
            $plan['created'][]=$data;
        }
        return $plan;
    }
    /** Vorbereitete Raumänderungen zurücknehmen (bei Fehlschlag des Termin-PATCH). */
    private static function room_undo(array $plan,$remote) {
        foreach ($plan['created'] as $r) EVG_Event_Reservations::delete((int)$r['id']);
        foreach ($plan['moved'] as $r) EVG_Event_Reservations::move($r,$r['start'],$r['end'],!empty($r['all_day']));
    }
    const BATCH=40;
    private static function calendar_of(array $remote,$id) {
        global $wpdb;
        return EVG_Event_Writes::ref_id($remote['calendar']??0) ?: (int)$wpdb->get_var($wpdb->prepare("SELECT calendar_id FROM {$wpdb->prefix}evg_events WHERE id=%d",(int)$id));
    }
    /** Termine einer Serie ab diesem Termin (inklusive), nach Beginn sortiert. */
    private static function following(array $remote) {
        $interval=EVG_Event_Writes::data(EVG_Event_Writes::request('GET','interval/'.EVG_Event_Writes::ref_id($remote['interval'])));
        if (!$interval) return null;
        $items=EVG_Event_Writes::series_events((int)$interval['id'],self::calendar_of($remote,$remote['id']),strtotime($remote['start']),(string)$interval['end_date']);
        return $items===null ? null : [$interval,$items];
    }
    /**
     * „Dieser und alle folgenden“: EasyVerein kennt keine Sammeländerung, also Termin für Termin.
     * Datum bleibt je Termin, übernommen werden Uhrzeit/Dauer und Inhalte. Höchstens BATCH Termine je
     * Aufruf; bereits passende Termine werden übersprungen, Wiederholen ist deshalb unschädlich.
     * Räume: $want_room null = bestehende Reservierungen ziehen mit; '' = alle freigeben; sonst Ort-ID für
     * jeden folgenden (nicht abgesagten) Termin. Vor dem ersten Schreiben wird die Belegung aller
     * betroffenen Termine geprüft; ist einer belegt, ändert sich nichts und die Termine werden genannt.
     */
    private static function update_following($id,array $remote,array $patch,array $input,$want_room=null) {
        if (empty($remote['interval'])) return self::error('evg_event_input','Dieser Termin gehört zu keiner Serie.');
        $tz=wp_timezone();
        $old=(new DateTimeImmutable($remote['start']))->setTimezone($tz);
        $new_start=(new DateTimeImmutable($patch['start']))->setTimezone($tz);
        if ($old->format('Y-m-d')!==$new_start->format('Y-m-d')) return self::error('evg_event_input','Für alle folgenden Termine lässt sich nur die Uhrzeit ändern, nicht das Datum.');
        $length=strtotime($patch['end'])-strtotime($patch['start']);
        $loaded=self::following($remote);
        if (!$loaded) return self::error('evg_edit_upstream','Die Serie konnte in EasyVerein nicht gelesen werden.',503);
        [$interval,$items]=$loaded;
        if (!$want_room) unset($patch['location_object']);
        // Neues Serienende vorab prüfen: gekürzt → entfallende Termine nicht mehr anfassen, ihre Räume freigeben.
        $new_end=null;
        if (isset($input['series_end_date'])) {
            $end=$input['series_end_date'];
            $max=(new DateTimeImmutable('today',$tz))->modify('+12 months');
            $date=is_string($end) ? DateTimeImmutable::createFromFormat('!Y-m-d',$end,$tz) : false;
            if (!$date || $date->format('Y-m-d')!==$end || $date<$old->setTime(0,0) || $date>$max) return self::error('evg_event_repeat','Das Serienende muss zwischen diesem Termin und zwölf Monaten in der Zukunft liegen.');
            if ($end!==(string)$interval['end_date']) $new_end=$end;
        }
        $cut=$new_end!==null && $new_end<(string)$interval['end_date'] ? $new_end : null;
        $day_of=function($e)use($tz){return (new DateTimeImmutable($e['start']))->setTimezone($tz)->format('Y-m-d');};
        $series_ids=array_map('intval',array_column($items,'id'));
        $rooms=$items ? EVG_Event_Reservations::by_parent(strtotime($items[0]['start']),strtotime(end($items)['start'])) : [];
        if ($rooms===null) return self::error('evg_edit_upstream','Die Raumreservierungen der Serie konnten nicht gelesen werden.',503);
        $done=0; $plans=[]; $check=[];
        foreach ($items as $event) {
            if (strtotime((string)($event['end'] ?: $event['start']))<time() || ($cut && $day_of($event)>$cut)) {$done++;continue;}
            $start=new DateTimeImmutable($day_of($event).' '.$new_start->format('H:i:s'),$tz);
            $want=array_merge($patch,['start'=>$start->format(DATE_ATOM),'end'=>$start->modify('+'.$length.' seconds')->format(DATE_ATOM)]);
            $same=$event['name']===$want['name'] && (string)$event['location_name']===$want['location_name'] && wp_strip_all_tags((string)$event['description'])===$want['description']
                && (int)$event['access']===$want['access'] && (bool)$event['all_day']===$want['all_day'] && strtotime($event['start'])===$start->getTimestamp() && strtotime((string)$event['end'])===strtotime($want['end'])
                && (!isset($want['location_object']) || EVG_Event_Writes::ref_id($event['location_object']??0)===$want['location_object']);
            $own=$rooms[(int)$event['id']]??[];
            $keep=$want_room===null ? array_map(function($r){return EVG_Event_Writes::ref_id($r['location_object']??0);},$own) : ($want_room==='' ? [] : [(int)$want_room]);
            $stale=[]; $drop=[]; $has=[]; $create=[];
            if (empty($event['canceled'])) {
                foreach ($own as $r) {
                    $loc=EVG_Event_Writes::ref_id($r['location_object']??0);
                    if (!in_array($loc,$keep,true) || isset($has[$loc])) {$drop[]=$r;continue;}
                    $has[$loc]=true;
                    if (strtotime($r['start'])!==strtotime($want['start']) || strtotime((string)$r['end'])!==strtotime($want['end'])) $stale[]=$r;
                }
                $create=array_values(array_diff($keep,array_keys($has)));
            }
            if ($same && !$stale && !$drop && !$create) {$done++;continue;}
            $slot=['start'=>strtotime($want['start']),'end'=>strtotime($want['end'])];
            foreach ($stale as $r) $check[EVG_Event_Writes::ref_id($r['location_object']??0)][]=$slot;
            foreach ($create as $loc) $check[$loc][]=$slot;
            $plans[]=compact('event','want','same','stale','drop','create');
        }
        // Verlängerte Serie mit Raum: auch die neuen Termine vorab prüfen.
        $added=[];
        if ($new_end!==null && !$cut && $want_room) {
            $first=(string)($interval['start_date']??'') ?: $old->format('Y-m-d');
            $s=new DateTimeImmutable($first.' '.$new_start->format('H:i:s'),$tz);
            $added=EVG_Event_Reservations::expand_series($s,$s->modify('+'.$length.' seconds'),['end_date'=>$new_end,'cycle'=>(int)$interval['repeat_cycle'],
                'weekdays'=>array_values(array_filter(EVG_Event_Writes::WEEKDAYS,function($d)use($interval){return !empty($interval[$d]);}))],
                (new DateTimeImmutable((string)$interval['end_date'],$tz))->modify('+1 day')->format('Y-m-d'));
            foreach ($added as $slot) $check[(int)$want_room][]=$slot;
        }
        $texts=[];
        foreach ($check as $loc=>$slots) {
            $busy=EVG_Event_Reservations::conflicts($loc,$slots,$series_ids);
            if ($busy===null) return self::error('evg_edit_upstream','Die Raumbelegung der Serie konnte nicht geprüft werden. Bitte später erneut versuchen.',503);
            if ($busy) $texts[]=EVG_Event_Reservations::series_conflict_text(EVG_Event_Reservations::location_name($loc),$busy);
        }
        if ($texts) {
            self::log($id,'update_all',array_merge($patch,['room'=>$want_room]),'rejected');
            return self::error('evg_edit_reservation',implode(' ',$texts),409);
        }
        $sent=0; $failed=0; $busy=[];
        foreach ($plans as $plan) {
            if ($sent>=self::BATCH) continue;
            $sent++;
            $event=$plan['event']; $want=$plan['want'];
            $slot=['start'=>strtotime($want['start']),'end'=>strtotime($want['end'])];
            // Raum zuerst: ist er (im letzten Moment) belegt, bleibt dieser Termin unverändert.
            $moved=[]; $made=[];
            $undo=function()use(&$moved,&$made){
                foreach ($made as $r) EVG_Event_Reservations::delete((int)$r['id']);
                foreach ($moved as $r) EVG_Event_Reservations::move($r,$r['start'],$r['end'],!empty($r['all_day']));
            };
            foreach ($plan['stale'] as $r) {
                [$rc]=EVG_Event_Reservations::move($r,$want['start'],$want['end'],$want['all_day']);
                if ($rc<200 || $rc>=300) {$undo(); $failed++; if ($rc===400) $busy[]=$slot; continue 2;}
                $moved[]=$r;
            }
            foreach ($plan['create'] as $loc) {
                [$rc,$response]=EVG_Event_Reservations::create(array_merge($want,['id'=>(int)$event['id']]),$loc);
                $data=EVG_Event_Writes::data($response);
                if ($rc<200 || $rc>=300 || !$data || empty($data['id'])) {$undo(); $failed++; if ($rc===400) $busy[]=$slot; continue 2;}
                $made[]=$data;
            }
            if (!$plan['same']) {
                $response=EVG_Event_Writes::request('PATCH','event/'.(int)$event['id'],$want);
                $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
                if ($code<200 || $code>=300) {$undo(); $failed++; continue;}
            }
            foreach ($plan['drop'] as $r) EVG_Event_Reservations::delete((int)$r['id']);
            $done++;
        }
        $remaining=count($items)-$done-$failed;
        if ($new_end!==null && !$remaining && !$failed) {
            if ($cut) {
                foreach ($items as $e) if ($day_of($e)>$cut) foreach ($rooms[(int)$e['id']]??[] as $r)
                    if (!EVG_Event_Reservations::delete((int)$r['id'])) return self::error('evg_edit_upstream','Die Raumreservierungen der entfallenden Termine konnten nicht freigegeben werden. Das Serienende wurde nicht geändert; bitte erneut versuchen.',503);
            }
            $r=EVG_Event_Writes::request('PATCH','interval/'.(int)$interval['id'],['end_date'=>$new_end]);
            if (is_wp_error($r) || wp_remote_retrieve_response_code($r)>=300) $failed++;
            // Neue Termine der verlängerten Serie bekommen ihren Raum im nächsten Schritt.
            elseif ($added) $remaining=count($added);
        }
        $count=EVG_Event_Writes::sync_series((int)$interval['id'],self::calendar_of($remote,$id));
        $status=$failed ? 'failed' : ($remaining>0 ? 'partial' : 'confirmed');
        self::log($id,'update_all',array_merge($patch,['room'=>$want_room,'done'=>$done,'remaining'=>$remaining,'failed'=>$failed]),$status);
        if ($status==='confirmed') self::notify($id,$patch['name'],'Die Terminserie wurde geändert.');
        if ($busy) return self::error('evg_edit_reservation','Der Raum wurde inzwischen an '.(count($busy)===1?'einem Termin':count($busy).' Terminen').' anderweitig reserviert: '.EVG_Event_Reservations::slot_list($busy).'. Diese Termine bleiben unverändert, die übrigen wurden geändert.',409);
        if ($failed) return self::error('evg_edit_partial','EasyVerein hat '.$failed.' Termine der Serie nicht geändert. Bereits geänderte bleiben erhalten; bitte erneut versuchen.',502);
        return new WP_REST_Response(['event_id'=>(string)$id,'status'=>$status,'done'=>$done,'remaining'=>$remaining,'series_count'=>$count],200);
    }
    public function uncancel(WP_REST_Request $request) {
        $id=(int)$request['id']; $uid=get_current_user_id();
        return $this->locked(function()use($id,$uid){
            $loaded=self::load($id,$uid);
            if (is_wp_error($loaded)) return $loaded;
            [$remote]=$loaded;
            if (empty($remote['canceled'])) return self::error('evg_edit_blocked','Der Termin ist nicht abgesagt.',409);
            if (empty($remote['cancellation_reversible']) || !empty($remote['is_locked'])) return self::error('evg_edit_blocked','EasyVerein erlaubt für diesen Termin kein Zurücknehmen der Absage.',409);
            $response=EVG_Event_Writes::request('PATCH','event/'.$id,['canceled'=>false]);
            $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
            if (in_array($code,[400,401,403,404,422],true)) {self::log($id,'uncancel',[],'rejected');return self::error('evg_edit_rejected','EasyVerein hat die Änderung nicht angenommen (HTTP '.$code.').',502);}
            $data=self::reread($id);
            $ok=$data && empty($data['canceled']);
            self::log($id,'uncancel',[],$ok?'confirmed':'uncertain');
            if (!$ok) return self::error('evg_edit_uncertain','Die Rücknahme konnte nicht bestätigt werden. Bitte den Termin erneut prüfen.',503);
            self::notify($id,$data['name'],'Der Termin findet doch statt.');
            $message=self::rebook($id,$data);
            return new WP_REST_Response(['event_id'=>(string)$id,'status'=>'confirmed']+($message?['message'=>$message]:[]),200);
        });
    }
    /** Beim Absagen freigegebenen Raum wieder reservieren; liefert einen Hinweis, wenn das nicht ging. */
    private static function rebook($id,array $event) {
        global $wpdb;
        $payload=$wpdb->get_var($wpdb->prepare("SELECT payload FROM {$wpdb->prefix}evg_event_changes WHERE event_id=%d AND action='cancel' AND status='confirmed' ORDER BY id DESC LIMIT 1",(int)$id));
        $rooms=array_filter(array_map('intval',(array)(json_decode((string)$payload,true)['rooms']??[])));
        if (!$rooms) return null;
        $existing=EVG_Event_Reservations::of_event($id);
        $names=[];
        foreach ($rooms as $loc) {
            foreach ((array)$existing as $r) if (EVG_Event_Writes::ref_id($r['location_object']??0)===$loc) continue 2;
            [$code]=EVG_Event_Reservations::create($event,$loc);
            if ($code<200 || $code>=300) $names[]=EVG_Event_Reservations::location_name($loc) ?: 'Raum';
        }
        self::log($id,'rebook',['rooms'=>array_values($rooms),'failed'=>$names],$names?'rejected':'confirmed');
        return $names ? implode(', ',$names).' ist inzwischen belegt oder konnte nicht wieder reserviert werden. Bitte in EasyVerein prüfen.' : null;
    }
    /** Reservierungen bestimmter Serientermine löschen (vor Serienende/-löschung). */
    private static function free_series_rooms(array $event_ids,$from_ts,$to_ts) {
        if (!$event_ids) return true;
        $map=EVG_Event_Reservations::by_parent($from_ts,$to_ts);
        if ($map===null) return false;
        foreach ($event_ids as $eid) foreach ($map[(int)$eid]??[] as $r) if (!EVG_Event_Reservations::delete((int)$r['id'])) return false;
        return true;
    }
    /** Serie ab diesem Termin beenden: Enddatum auf den Vortag; EasyVerein entfernt die Folgetermine. */
    public function end_series(WP_REST_Request $request) {
        $id=(int)$request['id']; $uid=get_current_user_id();
        return $this->locked(function()use($id,$uid){
            $loaded=self::load($id,$uid);
            if (is_wp_error($loaded)) return $loaded;
            [$remote]=$loaded;
            $interval_id=EVG_Event_Writes::ref_id($remote['interval']??0);
            if (!$interval_id) return self::error('evg_edit_blocked','Dieser Termin gehört zu keiner Serie.',409);
            if (!empty($remote['is_locked'])) return self::error('evg_edit_blocked','Der Termin ist in EasyVerein gesperrt.',409);
            $interval=EVG_Event_Writes::data(EVG_Event_Writes::request('GET','interval/'.$interval_id));
            if (!$interval) return self::error('evg_edit_upstream','Die Serie konnte nicht gelesen werden.',503);
            $tz=wp_timezone();
            $day=(new DateTimeImmutable($remote['start']))->setTimezone($tz);
            $first=DateTimeImmutable::createFromFormat('!Y-m-d',(string)$interval['start_date'],$tz);
            if ($first && $day->setTime(0,0)<=$first) return self::error('evg_edit_first','Das ist der erste Termin der Serie. Bitte stattdessen die ganze Serie löschen.',409);
            $end=$day->modify('-1 day')->format('Y-m-d');
            $name=(string)$remote['name'];
            $loaded_series=self::following($remote);
            if (!$loaded_series) return self::error('evg_edit_upstream','Die Serie konnte nicht gelesen werden.',503);
            $ids=array_column($loaded_series[1],'id');
            if (!self::free_series_rooms($ids,strtotime($remote['start']),strtotime((string)$interval['end_date'].' 23:59:59'))) return self::error('evg_edit_upstream','Die Raumreservierungen der Serie konnten nicht freigegeben werden. Bitte erneut versuchen.',503);
            $recipients=self::recipients($id);
            $response=EVG_Event_Writes::request('PATCH','interval/'.$interval_id,['end_date'=>$end]);
            $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
            if (in_array($code,[400,401,403,404,422],true)) {self::log($id,'end_series',['end_date'=>$end],'rejected');return self::error('evg_edit_rejected','EasyVerein hat die Änderung nicht angenommen (HTTP '.$code.').',502);}
            $gone=EVG_Event_Writes::request('GET','event/'.$id);
            $ok=!is_wp_error($gone) && (int)wp_remote_retrieve_response_code($gone)===404;
            $count=EVG_Event_Writes::sync_series($interval_id,self::calendar_of($remote,$id));
            self::log($id,'end_series',['end_date'=>$end,'name'=>$name],$ok?'confirmed':'uncertain');
            if (!$ok) return self::error('evg_edit_uncertain','Das Serienende konnte nicht bestätigt werden. Bitte die Serie prüfen.',503);
            self::push_removed($recipients,$id,$name,'Die Terminserie endet vor diesem Termin.');
            return new WP_REST_Response(['event_id'=>(string)$id,'status'=>'ended','series_count'=>$count],200);
        });
    }
    public function delete_series(WP_REST_Request $request) {
        global $wpdb;
        $id=(int)$request['id']; $uid=get_current_user_id();
        return $this->locked(function()use($id,$uid,$wpdb){
            $loaded=self::load($id,$uid);
            if (is_wp_error($loaded)) return $loaded;
            [$remote]=$loaded;
            $interval_id=EVG_Event_Writes::ref_id($remote['interval']??0);
            if (!$interval_id) return self::error('evg_edit_blocked','Dieser Termin gehört zu keiner Serie.',409);
            if (!empty($remote['is_locked'])) return self::error('evg_edit_blocked','Der Termin ist in EasyVerein gesperrt.',409);
            $name=(string)$remote['name']; $recipients=self::recipients($id);
            // Termine aus EasyVerein (Serie) und Cache: der Cache allein kann unvollständig sein. Löscht EasyVerein den
            // Haupttermin, bleibt dessen Reservierung ohne Verweis stehen – daher vorher freigeben.
            $interval=EVG_Event_Writes::data(EVG_Event_Writes::request('GET','interval/'.$interval_id));
            if (!$interval) return self::error('evg_edit_upstream','Die Serie konnte nicht gelesen werden. Bitte später erneut versuchen.',503);
            $ids=array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT id FROM {$wpdb->prefix}evg_events WHERE series_id=%d",$interval_id)));
            foreach ((array)($interval['events']??[]) as $ref) $ids[]=EVG_Event_Writes::ref_id($ref);
            $ids=array_values(array_unique(array_filter($ids)));
            if (!self::free_series_rooms($ids,strtotime('-30 days'),strtotime('+13 months'))) return self::error('evg_edit_upstream','Die Raumreservierungen der Serie konnten nicht freigegeben werden. Bitte erneut versuchen.',503);
            $response=EVG_Event_Writes::request('DELETE','interval/'.$interval_id);
            $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
            if (in_array($code,[400,401,403,422],true)) {self::log($id,'delete_series',[],'rejected');return self::error('evg_edit_rejected','EasyVerein hat das Löschen nicht angenommen (HTTP '.$code.').',502);}
            $check=EVG_Event_Writes::request('GET','interval/'.$interval_id);
            $gone=!is_wp_error($check) && (int)wp_remote_retrieve_response_code($check)===404;
            self::log($id,'delete_series',['interval'=>$interval_id,'name'=>$name],$gone?'confirmed':'uncertain');
            if (!$gone) return self::error('evg_edit_uncertain','Das Löschen der Serie konnte nicht bestätigt werden. Bitte in EasyVerein prüfen.',503);
            $wpdb->delete($wpdb->prefix.'evg_events',['series_id'=>$interval_id]);
            self::push_removed($recipients,$id,$name,'Die Terminserie wurde gelöscht.');
            return new WP_REST_Response(['event_id'=>(string)$id,'status'=>'deleted'],200);
        });
    }
    private static function recipients($id) {
        $uid=get_current_user_id();
        return class_exists('EVG_Event_Chat') ? array_values(array_filter(EVG_Event_Chat::followers($id),function($u)use($uid,$id){return $u!==$uid && EVG_Event_Chat::can_access($u,$id);})) : [];
    }
    private static function push_removed($recipients,$id,$name,$text) {
        if ($recipients && class_exists('EVG_App_Push')) EVG_App_Push::enqueue($recipients,'event-delete|'.$id.'|'.microtime(true),['title'=>mb_substr($name,0,80),'body'=>$text,'channelId'=>'event-chat','data'=>['feature'=>'event-deleted','eventId'=>(string)$id]]);
    }
    public function cancel(WP_REST_Request $request) {
        $id=(int)$request['id']; $uid=get_current_user_id();
        return $this->locked(function()use($id,$uid){
            $loaded=self::load($id,$uid);
            if (is_wp_error($loaded)) return $loaded;
            [$remote]=$loaded;
            if ($reason=self::blocked($remote)) return self::error('evg_edit_blocked',$reason,409);
            $rooms=EVG_Event_Reservations::of_event($id);
            if ($rooms===null) return self::error('evg_edit_upstream','Die Raumreservierung konnte nicht gelesen werden. Bitte später erneut versuchen.',503);
            $response=EVG_Event_Writes::request('PATCH','event/'.$id,['canceled'=>true]);
            $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
            if (in_array($code,[400,401,403,404,422],true)) {self::log($id,'cancel',[],'rejected');return self::error('evg_edit_rejected','EasyVerein hat die Absage nicht angenommen (HTTP '.$code.').',502);}
            $data=self::reread($id);
            $ok=$data && !empty($data['canceled']);
            // Abgesagt gibt den Raum frei; die Orte merken wir uns für ein Zurücknehmen.
            $freed=$ok ? EVG_Event_Reservations::delete_all($id,$rooms) : [];
            self::log($id,'cancel',['rooms'=>(array)$freed],$ok?'confirmed':'uncertain');
            if (!$ok) return self::error('evg_edit_uncertain','Die Absage konnte nicht bestätigt werden. Bitte den Termin erneut prüfen.',503);
            if ($freed===null) return new WP_REST_Response(['event_id'=>(string)$id,'status'=>'canceled','message'=>'Der Termin ist abgesagt, die Raumreservierung konnte aber nicht freigegeben werden. Bitte in EasyVerein prüfen.'],200);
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
            if (!empty($remote['interval'])) return self::error('evg_edit_blocked','Einzelne Serientermine bitte absagen; die Serie lässt sich ab hier beenden oder ganz löschen.',409);
            if (!empty($remote['is_locked'])) return self::error('evg_edit_blocked','Der Termin ist in EasyVerein gesperrt.',409);
            // Empfänger vor dem Löschen bestimmen; danach besteht der Termin im Cache nicht mehr.
            $name=(string)$remote['name'];
            $recipients=class_exists('EVG_Event_Chat') ? array_values(array_filter(EVG_Event_Chat::followers($id),function($u)use($uid,$id){return $u!==$uid && EVG_Event_Chat::can_access($u,$id);})) : [];
            // Raum zuerst freigeben; bleibt das aus, wird der Termin nicht gelöscht (keine verwaisten Reservierungen).
            if (EVG_Event_Reservations::delete_all($id)===null) return self::error('evg_edit_upstream','Die Raumreservierung konnte nicht freigegeben werden. Der Termin wurde nicht gelöscht.',503);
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
