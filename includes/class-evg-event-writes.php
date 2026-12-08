<?php
/** Terminanlage über den Server. EasyVerein bleibt führend; kein automatisches POST-Retry. */
if (!defined('ABSPATH')) exit;
class EVG_Event_Writes {
    public function __construct() {
        add_action('init',[__CLASS__,'ensure_table']);
        add_action('rest_api_init',[$this,'routes']);
    }
    public static function ensure_table() {
        global $wpdb;
        if ((int)get_option('evg_event_writes_schema')===1 && $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}evg_event_writes'")) return;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$wpdb->prefix}evg_event_writes (
            request_id varchar(36) NOT NULL,
            user_id bigint unsigned NOT NULL,
            payload_hash varchar(64) NOT NULL,
            payload longtext NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'prepared',
            event_id bigint unsigned DEFAULT NULL,
            message text NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (request_id),
            KEY owner_status (user_id,status)
        ) {$wpdb->get_charset_collate()};");
        update_option('evg_event_writes_schema',1,false);
    }
    public static function calendar_ids($uid) {
        global $wpdb;
        if (!$uid) return [];
        $rows=(array)$wpdb->get_results("SELECT id,allowed_groups FROM {$wpdb->prefix}evg_calendars",ARRAY_A);
        $admin=user_can($uid,'manage_options');
        if (!$admin && !(bool)(int)get_user_meta($uid,'evg_is_uebungsleiter',true)) return [];
        if (!$admin && !(string)get_user_meta($uid,'evg_member_id',true)) return [];
        $groups=$admin ? [] : EVG_Events_Sync::member_group_ids($uid,(string)get_user_meta($uid,'evg_member_id',true));
        $map=EVG_Training_Calendars::effective();
        $assigned=[];
        foreach ($groups as $group) $assigned=array_merge($assigned,$map[$group]??[]);
        $filter=array_filter(array_map('trim',explode(',',(string)get_option('evg_events_calendar_filter',''))));
        $ids=[];
        foreach ($rows as $row) {
            $id=(string)$row['id'];
            if ($filter && !in_array($id,$filter,true)) continue;
            // Sichtbarkeit ist nur eine zusätzliche Leseschranke, niemals die Quelle des Schreibrechts.
            $visible=$row['allowed_groups']==='' || array_intersect($groups,explode(',',(string)$row['allowed_groups']));
            if ($admin || (in_array($id,$assigned,true) && $visible)) $ids[]=$id;
        }
        return $ids;
    }
    public function routes() {
        $auth=function(){return is_user_logged_in();};
        register_rest_route('easyverein-go/v1','/event-creation-options',['methods'=>'GET','permission_callback'=>$auth,'callback'=>[$this,'options']]);
        register_rest_route('easyverein-go/v1','/event-creations',[[ 'methods'=>'POST','permission_callback'=>$auth,'callback'=>[$this,'create'] ],[ 'methods'=>'GET','permission_callback'=>$auth,'callback'=>[$this,'history'] ]]);
        register_rest_route('easyverein-go/v1','/event-creations/(?P<id>[a-fA-F0-9-]{36})',['methods'=>'GET','permission_callback'=>$auth,'callback'=>[$this,'status']]);
    }
    public function options() {
        global $wpdb;
        $ids=self::calendar_ids(get_current_user_id());
        $calendars=[];
        foreach ((array)$wpdb->get_results("SELECT id,name FROM {$wpdb->prefix}evg_calendars ORDER BY name",ARRAY_A) as $r) {
            if (in_array((string)$r['id'],$ids,true)) $calendars[]=['calendar_id'=>(string)$r['id'],'name'=>$r['name']];
        }
        return new WP_REST_Response(['calendars'=>$calendars,'locations'=>EVG_Event_Reservations::locations(),'timezone'=>wp_timezone_string(),'min_date'=>wp_date('Y-m-d'),'max_date'=>wp_date('Y-m-d',strtotime('+12 months'))],200);
    }
    private static function error($code,$message,$status=400) {return new WP_Error($code,$message,['status'=>$status]);}
    private static function date($value) {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:00$/D',$value)) return false;
        $d=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s',$value,wp_timezone());
        // Rundlauf erkennt ungültige Daten und die übersprungene Stunde beim Sommerzeitwechsel.
        return $d && $d->format('Y-m-d\TH:i:s')===$value ? $d : false;
    }
    public static function validate($input,$uid) {
        if (!is_array($input)) return self::error('evg_event_input','Ungültiger Termin.');
        foreach (['name'=>500,'description'=>10000,'location_name'=>500,'calendar_id'=>20,'start'=>19,'end'=>19] as $key=>$limit) {
            if (!isset($input[$key]) || !is_string($input[$key]) || mb_strlen($input[$key])>$limit) return self::error('evg_event_input','Bitte Titel, Kalender, Datum und Uhrzeit vollständig und gültig angeben.');
        }
        if (!is_bool($input['all_day']??null)) return self::error('evg_event_input','Ungültige Ganztagsangabe.');
        // Ältere Apps senden kein Feld: dann wie bisher ohne Teilnahmeverwaltung.
        $participation=$input['participation']??false;
        if (!is_bool($participation)) return self::error('evg_event_input','Ungültige Angabe zu Zu- und Absagen.');
        if (!in_array($input['calendar_id'],self::calendar_ids($uid),true)) return self::error('evg_event_calendar','Für diesen Kalender fehlt die Berechtigung zur Terminanlage.',403);
        $name=trim(sanitize_text_field($input['name']));
        $start=self::date($input['start']); $end=self::date($input['end']);
        if (!$name || !$start || !$end || $end<=$start) return self::error('evg_event_dates','Bitte einen Titel und ein Ende nach dem Beginn angeben.');
        $min=new DateTimeImmutable('today',wp_timezone()); $max=$min->modify('+12 months')->setTime(23,59,59);
        if ($start<$min || $start>$max || $end>$max->modify('+1 day')) return self::error('evg_event_range','Neue Termine müssen zwischen heute und zwölf Monaten in der Zukunft liegen.');
        if ($input['all_day'] && ($start->format('H:i:s')!=='00:00:00' || $end->format('H:i:s')!=='00:00:00')) return self::error('evg_event_dates','Ganztagstermine müssen an Tagesgrenzen beginnen und enden.');
        $series=self::repeat($input['repeat']??null,$start,$max);
        if (is_wp_error($series)) return $series;
        $room=$input['reservation_location_id']??null;
        if ($room!==null && $room!=='') {
            if (!is_string($room) || EVG_Event_Reservations::location_name($room)===null) return self::error('evg_event_reservation','Dieser Ort ist nicht reservierbar.');
        } else $room=null;
        $payload=['name'=>$name,'description'=>sanitize_textarea_field($input['description']),'calendar'=>(int)$input['calendar_id'],
            'start'=>$start->format(DateTimeInterface::ATOM),'end'=>$end->format(DateTimeInterface::ATOM),'all_day'=>$input['all_day'],
            'location_name'=>sanitize_text_field($input['location_name']),'is_public'=>false,'is_reservation'=>false,'access'=>$participation?1:0,'show_memberarea'=>true,'send_mail_check'=>false];
        // Nur bei Serien ergänzen: bestehende Vorgangs-Hashes einzelner Termine bleiben gleich.
        if ($series) $payload['repeat']=$series;
        // Ebenso nur mit Raum: Ort des Termins = reservierter Raum.
        if ($room) {
            $payload['location_object']=(int)$room; $payload['reservation']=(int)$room;
            if ($payload['location_name']==='') $payload['location_name']=EVG_Event_Reservations::location_name($room);
        }
        return $payload;
    }
    const WEEKDAYS=['monday','tuesday','wednesday','thursday','friday','saturday','sunday'];
    /** Wöchentliche Wiederholung: Wochentage, alle 1–4 Wochen, Enddatum innerhalb von zwölf Monaten. */
    public static function repeat($repeat,$start,$max) {
        if ($repeat===null) return null;
        if (!is_array($repeat)) return self::error('evg_event_repeat','Ungültige Wiederholung.');
        $days=$repeat['weekdays']??null; $cycle=$repeat['cycle']??null; $end=$repeat['end_date']??null;
        if (!is_array($days) || !$days || array_diff($days,self::WEEKDAYS) || count(array_unique($days))!==count($days)) return self::error('evg_event_repeat','Bitte mindestens einen Wochentag für die Wiederholung wählen.');
        if (!is_int($cycle) || $cycle<1 || $cycle>4) return self::error('evg_event_repeat','Die Wiederholung ist jede bis alle vier Wochen möglich.');
        $end_date=is_string($end) ? DateTimeImmutable::createFromFormat('!Y-m-d',$end,wp_timezone()) : false;
        if (!$end_date || $end_date->format('Y-m-d')!==$end) return self::error('evg_event_repeat','Bitte ein gültiges Enddatum für die Serie angeben.');
        if ($end_date<=$start->setTime(0,0) || $end_date>$max) return self::error('evg_event_repeat','Die Serie muss nach dem ersten Termin und innerhalb von zwölf Monaten enden.');
        if (!in_array(self::WEEKDAYS[(int)$start->format('N')-1],$days,true)) return self::error('evg_event_repeat','Der erste Termin muss auf einem der gewählten Wochentage liegen.');
        return ['weekdays'=>array_values(array_intersect(self::WEEKDAYS,$days)),'cycle'=>$cycle,'end_date'=>$end];
    }
    /**
     * Termine einer Serie ab einem Zeitpunkt. EasyVerein filtert nicht nach Serie, daher seitenweise
     * über Kalender und Zeitraum lesen und nach `interval` auswählen. Liefert null bei Lesefehler.
     */
    public static function series_events($interval_id,$calendar_id,$from_ts,$until_date) {
        $query='event?limit=100&ordering=start&start__gte='.rawurlencode(gmdate('Y-m-d\TH:i:s\Z',$from_ts))
            .'&start__lte='.rawurlencode(gmdate('Y-m-d\TH:i:s\Z',strtotime($until_date.' 23:59:59')+86400))
            .((int)$calendar_id ? '&calendar='.(int)$calendar_id : '');
        $items=[];
        $ok=self::each_page($query,function($event)use(&$items,$interval_id){if (self::ref_id($event['interval']??0)===(int)$interval_id) $items[]=$event;});
        if (!$ok) return null;
        usort($items,function($a,$b){return strtotime($a['start'])<=>strtotime($b['start']);});
        return $items;
    }
    /** Cache für die Termine einer Serie im Abgleichszeitraum erneuern. Liefert die Anzahl oder null. */
    public static function sync_series($interval_id,$calendar_id) {
        global $wpdb;
        $events=self::series_events($interval_id,$calendar_id,strtotime('-30 days') /* wie EVG_Events_Sync::DAYS_BACK */,wp_date('Y-m-d',strtotime('+12 months')));
        if ($events===null) return null;
        $sync=new EVG_Events_Sync();
        foreach ($events as $event) $sync->store_event($event);
        $keep=array_map('intval',array_column($events,'id'));
        $cached=array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT id FROM {$wpdb->prefix}evg_events WHERE series_id=%d",(int)$interval_id)));
        foreach (array_diff($cached,$keep) as $gone) $wpdb->delete($wpdb->prefix.'evg_events',['id'=>$gone]);
        return count($keep);
    }
    /** Nach bestätigtem Basistermin die Serie anlegen; prüft zuerst, ob sie schon besteht (keine Dubletten). */
    private static function ensure_series($row) {
        $payload=json_decode($row['payload'],true); $event_id=(int)$row['event_id'];
        $event=self::data(self::request('GET','event/'.$event_id));
        if (!$event) return;
        $interval=self::ref_id($event['interval']??0);
        if (!$interval) {
            $body=['events'=>[$event_id],'repeat_cycle'=>$payload['repeat']['cycle'],'repeat_unit'=>'week','end_date'=>$payload['repeat']['end_date']];
            foreach ($payload['repeat']['weekdays'] as $day) $body[$day]=true;
            $response=self::request('POST','interval',$body);
            $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
            if (in_array($code,[400,401,403,404,422],true)) {
                self::update($row['request_id'],['status'=>'confirmed','message'=>'Der erste Termin wurde gespeichert, die Wiederholung hat EasyVerein aber nicht angenommen (HTTP '.$code.'). Bitte die Serie in EasyVerein ergänzen.'
                    .(!empty($payload['reservation']) ? ' Der Raum wurde nicht reserviert.' : '')]);
                return;
            }
            $event=self::data(self::request('GET','event/'.$event_id));
            $interval=$event ? self::ref_id($event['interval']??0) : 0;
            if (!$interval) return; // offen lassen; nächste Prüfung liest erneut, statt blind zu posten
        }
        $count=self::sync_series($interval,(int)$payload['calendar']);
        if ($count===null) return;
        if (!empty($payload['reservation'])) {
            self::update($row['request_id'],['status'=>'reservation','message'=>'Serie mit '.$count.' Terminen gespeichert, die Räume werden reserviert. Bitte Status prüfen.']);
            self::ensure_series_reservations(self::row($row['request_id']));
            return;
        }
        self::update($row['request_id'],['status'=>'confirmed','message'=>'Serie mit '.$count.' Terminen in EasyVerein gespeichert.']);
    }
    /** Höchstens so viele Reservierungen je Aufruf (EasyVerein-Drosselung); der Rest beim nächsten Statusabruf. */
    const ROOM_BATCH=30;
    /**
     * Nach angelegter Serie jeden Termin reservieren. Liest jedes Mal frisch, welche Termine schon
     * einen Raum haben (keine Doppelbuchung nach verlorener Antwort). Wird ein Termin inzwischen
     * belegt (EasyVerein: 400), wird wie beim Einzeltermin nichts behalten: Reservierungen und Serie
     * werden wieder gelöscht und die belegten Termine genannt.
     */
    private static function ensure_series_reservations($row) {
        $payload=json_decode($row['payload'],true); $event_id=(int)$row['event_id']; $room=(int)$payload['reservation'];
        $name=EVG_Event_Reservations::location_name($room) ?: 'Der Raum';
        $base=self::data(self::request('GET','event/'.$event_id));
        $interval=$base ? self::ref_id($base['interval']??0) : 0;
        if (!$interval) return;
        $all=self::series_events($interval,(int)$payload['calendar'],strtotime($base['start'])-1,(string)$payload['repeat']['end_date']);
        if ($all===null) return;
        $events=array_values(array_filter($all,function($e){return empty($e['canceled']);}));
        if (!$events) {self::update($row['request_id'],['status'=>'confirmed','message'=>'Serie gespeichert; es gibt keine Termine zum Reservieren.']);return;}
        $map=EVG_Event_Reservations::by_parent(strtotime($events[0]['start']),strtotime(end($events)['start']));
        if ($map===null) return;
        $missing=array_values(array_filter($events,function($e)use($map,$room){
            foreach ($map[(int)$e['id']]??[] as $r) if (self::ref_id($r['location_object']??0)===$room) return false;
            return true;
        }));
        $busy=[]; $failed=0; $ok=0; $sent=0;
        foreach ($missing as $e) {
            if ($sent>=self::ROOM_BATCH) break;
            $sent++;
            [$code]=EVG_Event_Reservations::create($e,$room);
            if ($code===400) $busy[]=['start'=>strtotime($e['start']),'end'=>strtotime((string)($e['end'] ?: $e['start']))];
            elseif (in_array($code,[401,403,404,422],true)) $failed++;
            elseif ($code>=200 && $code<300) $ok++;
        }
        $total=count($events);
        if ($busy) {
            $ids=array_map('intval',array_column($all,'id'));
            $map=EVG_Event_Reservations::by_parent(strtotime($events[0]['start']),strtotime(end($events)['start']));
            $clean=$map!==null;
            if ($clean) foreach ($ids as $eid) foreach ($map[$eid]??[] as $r) $clean=EVG_Event_Reservations::delete((int)$r['id']) && $clean;
            if ($clean) {
                self::request('DELETE','interval/'.$interval);
                $check=self::request('GET','interval/'.$interval);
                $clean=!is_wp_error($check) && (int)wp_remote_retrieve_response_code($check)===404;
            }
            // Den Basistermin ausdrücklich entfernen, falls EasyVerein ihn beim Löschen der Serie stehen lässt.
            if ($clean) $clean=EVG_Event_Reservations::delete($event_id);
            if ($clean) {
                global $wpdb;
                $wpdb->delete($wpdb->prefix.'evg_events',['series_id'=>$interval]);
                $wpdb->delete($wpdb->prefix.'evg_events',['id'=>$event_id]);
                self::update($row['request_id'],['status'=>'rejected','message'=>$name.' wurde während des Speicherns an '.(count($busy)===1?'einem Termin':count($busy).' Terminen').' der Serie anderweitig reserviert: '.EVG_Event_Reservations::slot_list($busy).'. Die Serie wurde deshalb nicht angelegt.']);
            } else {
                self::update($row['request_id'],['status'=>'confirmed','message'=>'Die Serie wurde gespeichert, aber '.$name.' ist an '.count($busy).' Terminen belegt und dort nicht reserviert: '.EVG_Event_Reservations::slot_list($busy).'. Bitte diese Termine anpassen oder die Serie löschen.']);
            }
            return;
        }
        $have=$total-count($missing)+$ok;
        if ($failed) {
            self::update($row['request_id'],['status'=>'confirmed','message'=>'Serie mit '.$total.' Terminen gespeichert. '.$name.' ist für '.$have.' Termine reserviert; '.$failed.' Reservierungen hat EasyVerein nicht angenommen. Bitte in EasyVerein prüfen.']);
            return;
        }
        if ($have<$total) {
            self::update($row['request_id'],['message'=>'Serie mit '.$total.' Terminen gespeichert, '.$name.' für '.$have.' davon reserviert. Weitere Reservierungen folgen beim nächsten Statusabruf.']);
            return;
        }
        self::update($row['request_id'],['status'=>'confirmed','message'=>'Serie mit '.$total.' Terminen gespeichert und '.$name.' für alle Termine reserviert.']);
    }
    /**
     * Nach bestätigtem Termin den Raum reservieren; vorher prüfen, ob die Reservierung schon besteht.
     * Ist der Raum inzwischen belegt (EasyVerein: 400), wird der Termin wieder gelöscht, damit kein
     * Termin ohne den gewünschten Raum stehen bleibt.
     */
    private static function ensure_reservation($row,$event=null) {
        $payload=json_decode($row['payload'],true); $event_id=(int)$row['event_id']; $room=(int)$payload['reservation'];
        $existing=EVG_Event_Reservations::of_event($event_id);
        if ($existing===null) return;
        foreach ($existing as $r) if (self::ref_id($r['location_object']??0)===$room) {
            self::update($row['request_id'],['status'=>'confirmed','message'=>'Termin gespeichert und '.EVG_Event_Reservations::location_name($room).' reserviert.']);
            return;
        }
        $event=$event ?: self::data(self::request('GET','event/'.$event_id));
        if (!$event) return;
        [$code,$response]=EVG_Event_Reservations::create($event,$room);
        if ($code===400) {
            $why=EVG_Event_Reservations::upstream_message($response);
            $gone=EVG_Event_Reservations::delete($event_id);
            if ($gone) {
                global $wpdb; $wpdb->delete($wpdb->prefix.'evg_events',['id'=>$event_id]);
                self::update($row['request_id'],['status'=>'rejected','message'=>'Der Raum ist in diesem Zeitraum bereits reserviert. Der Termin wurde deshalb nicht angelegt.'.($why?' EasyVerein: '.$why:'')]);
            } else {
                self::update($row['request_id'],['status'=>'confirmed','message'=>'Der Termin wurde gespeichert, der Raum ist aber belegt und nicht reserviert. Bitte den Termin anpassen oder löschen.']);
            }
            return;
        }
        if (in_array($code,[401,403,404,422],true)) {
            self::update($row['request_id'],['status'=>'confirmed','message'=>'Der Termin wurde gespeichert, die Raumreservierung hat EasyVerein aber nicht angenommen (HTTP '.$code.'). Bitte in EasyVerein reservieren.']);
            return;
        }
        // Erfolg oder verlorene Antwort: erst nach dem Rücklesen bestätigen, nie blind erneut anlegen.
        $existing=EVG_Event_Reservations::of_event($event_id);
        foreach ((array)$existing as $r) if (self::ref_id($r['location_object']??0)===$room) {
            self::update($row['request_id'],['status'=>'confirmed','message'=>'Termin gespeichert und '.EVG_Event_Reservations::location_name($room).' reserviert.']);
            return;
        }
    }
    public static function request($method,$path,$body=null) {
        $key=(string)get_option('evg_api_key','');
        if (!$key) return self::error('evg_event_upstream','EasyVerein ist nicht eingerichtet.',503);
        $headers=['Accept'=>'application/json','Content-Type'=>'application/json'];
        if (get_option('evg_auth_header','Authorization Bearer')==='Authorization Bearer') $headers['Authorization']='Bearer '.$key;
        else $headers['X-API-Key']=$key;
        $args=['method'=>$method,'headers'=>$headers,'timeout'=>25,'redirection'=>0];
        if ($body!==null) $args['body']=wp_json_encode($body);
        evg_api_throttle();
        return wp_remote_request(rtrim(get_option('evg_api_base','https://easyverein.com'),'/').'/api/v3.0/'.$path,$args);
    }
    /**
     * Alle Seiten einer EasyVerein-Liste lesen. EasyVerein blättert mit page=N; offset wird ignoriert
     * (auf Live am 8.12.2026 festgestellt: offset lieferte immer die erste Seite).
     * $each($item) darf true liefern, um abzubrechen. false bei Lesefehler, sonst true.
     */
    public static function each_page($query,callable $each,$max_pages=50) {
        for ($page=1;$page<=$max_pages;$page++) {
            $data=self::data(self::request('GET',$query.'&page='.$page));
            if (!$data || !isset($data['results']) || !is_array($data['results'])) return false;
            foreach ($data['results'] as $item) if ($each($item)===true) return true;
            if (empty($data['next'])) return true;
        }
        return true;
    }
    public static function data($response) {
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response)<200 || wp_remote_retrieve_response_code($response)>=300) return null;
        $data=json_decode(wp_remote_retrieve_body($response),true);
        return is_array($data) ? $data : null;
    }
    private static function row($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}evg_event_writes WHERE request_id=%s",$id),ARRAY_A);
    }
    private static function update($id,$fields) {
        global $wpdb; $fields['updated_at']=current_time('mysql');
        return $wpdb->update($wpdb->prefix.'evg_event_writes',$fields,['request_id'=>$id]);
    }
    public static function ref_id($value) {
        if (is_array($value)) $value=$value['id']??0;
        if (is_numeric($value)) return (int)$value;
        return preg_match('#/(\d+)/?$#',(string)$value,$m) ? (int)$m[1] : 0;
    }
    /** Nur durch Marker und Kalender bestätigte Datensätze übernehmen. */
    private static function confirm($row,$event) {
        $payload=json_decode($row['payload'],true);
        if (empty($event['id']) || !isset($event['note']) || strpos($event['note'],'EVG-App:'.$row['request_id'])===false || self::ref_id($event['calendar']??0)!==(int)$payload['calendar']) return false;
        self::update($row['request_id'],['event_id'=>(int)$event['id']]);
        if (!(new EVG_Events_Sync())->store_event($event)) return false;
        if (!empty($payload['repeat'])) {
            self::update($row['request_id'],['status'=>'series','message'=>'Erster Termin gespeichert, die Serie wird angelegt. Bitte Status prüfen.']);
            self::ensure_series(self::row($row['request_id']));
            return true;
        }
        if (!empty($payload['reservation'])) {
            self::update($row['request_id'],['status'=>'reservation','message'=>'Termin gespeichert, der Raum wird reserviert. Bitte Status prüfen.']);
            self::ensure_reservation(self::row($row['request_id']),$event);
            return true;
        }
        return self::update($row['request_id'],['status'=>'confirmed','message'=>'Termin in EasyVerein gespeichert.'])!==false;
    }
    public static function observe_event($event) {
        if (!preg_match('/EVG-App:([a-f0-9-]{36})/',(string)($event['note']??''),$m)) return;
        $row=self::row($m[1]);
        if ($row && in_array($row['status'],['sending','uncertain'],true)) self::confirm($row,$event);
    }
    private static function reconcile($row) {
        if ($row['status']==='series') {self::ensure_series($row);return;}
        if ($row['status']==='reservation') {
            if (!empty(json_decode($row['payload'],true)['repeat'])) self::ensure_series_reservations($row); else self::ensure_reservation($row);
            return;
        }
        if (!in_array($row['status'],['sending','uncertain'],true)) return;
        if (!empty($row['event_id'])) {
            $data=self::data(self::request('GET','event/'.(int)$row['event_id']));
            if ($data) self::confirm($row,$data);
            return;
        }
        $payload=json_decode($row['payload'],true);
        // Auch nach verlorener POST-Antwort: exakte interne Kennung suchen, niemals erneut anlegen.
        self::each_page('event?limit=100&calendar='.(int)$payload['calendar'].'&start='.rawurlencode($payload['start']),function($event)use($row){return self::confirm($row,$event);},10);
    }
    private static function response($row) {
        return new WP_REST_Response(['request_id'=>$row['request_id'],'status'=>$row['status'],'event_id'=>$row['event_id'] ? (string)$row['event_id'] : null,'message'=>$row['message'] ?: 'Die Speicherung wird geprüft. Bitte keinen zweiten Termin anlegen.'],in_array($row['status'],['prepared','sending','uncertain','series','reservation'],true)?202:200);
    }
    public function create(WP_REST_Request $request) {
        global $wpdb;
        $input=$request->get_json_params(); $id=is_array($input)?($input['request_id']??''):''; $uid=get_current_user_id();
        if (!is_string($id) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$id)) return self::error('evg_event_id','Ungültige Vorgangskennung.');
        if (!EVG_Events_Sync::acquire_write_lock()) return self::error('evg_event_busy','Der Terminabgleich läuft gerade. Bitte gleich erneut versuchen.',503);
        try {
            $row=self::row($id);
            if ($row) {
                if ((int)$row['user_id']!==$uid) return self::error('evg_event_owner','Vorgang nicht gefunden.',404);
                if ($row['status']!=='prepared') {self::reconcile($row);return self::response(self::row($id));}
            }
            $payload=self::validate($input,$uid);
            if (is_wp_error($payload)) return $payload;
            $hash=hash('sha256',wp_json_encode($payload));
            if ($row && $hash!==$row['payload_hash']) return self::error('evg_event_conflict','Die Vorgangskennung gehört zu einem anderen Termin.',409);
            if (!$row) {
                $open=$wpdb->get_var($wpdb->prepare("SELECT request_id FROM {$wpdb->prefix}evg_event_writes WHERE user_id=%d AND status IN ('prepared','sending','uncertain','series','reservation') LIMIT 1",$uid));
                if ($open) return self::error('evg_event_pending','Eine frühere Speicherung ist noch offen. Bitte diesen Vorgang zuerst prüfen.',409);
                $ok=$wpdb->insert($wpdb->prefix.'evg_event_writes',['request_id'=>$id,'user_id'=>$uid,'payload_hash'=>$hash,'payload'=>wp_json_encode($payload),'status'=>'prepared','message'=>'','created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')]);
                if (!$ok) return self::error('evg_event_storage','Vorgang konnte nicht gespeichert werden.',503);
            }
            // Raum vorab prüfen: belegt → nichts anlegen. Den letzten Wettlauf entscheidet EasyVerein (400).
            // Serien: jeden Termin der Serie prüfen und die belegten nennen.
            if (!empty($payload['reservation'])) {
                $room_name=EVG_Event_Reservations::location_name($payload['reservation']);
                if (!empty($payload['repeat'])) {
                    $slots=EVG_Event_Reservations::expand_series(new DateTimeImmutable($payload['start']),new DateTimeImmutable($payload['end']),$payload['repeat']);
                    $busy=EVG_Event_Reservations::conflicts($payload['reservation'],$slots);
                    $text=$busy ? EVG_Event_Reservations::series_conflict_text($room_name,$busy) : '';
                } else {
                    $busy=EVG_Event_Reservations::occupancy($payload['reservation'],strtotime($payload['start']),strtotime($payload['end']));
                    $text=$busy ? EVG_Event_Reservations::conflict_text($room_name,$busy) : '';
                }
                if ($busy===null) return self::error('evg_event_upstream','Die Raumbelegung konnte nicht geprüft werden. Bitte später erneut versuchen.',503);
                if ($busy) {
                    self::update($id,['status'=>'rejected','message'=>$text]);
                    return self::response(self::row($id));
                }
            }
            if (self::update($id,['status'=>'sending'])===false) return self::error('evg_event_storage','Vorgang konnte nicht gestartet werden.',503);
            $send=$payload; unset($send['repeat'],$send['reservation']);
            $send['note']='EVG-App:'.$id;
            $response=self::request('POST','event',$send);
            $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
            if (in_array($code,[400,401,403,404,422,429],true)) {
                self::update($id,['status'=>'rejected','message'=>'EasyVerein hat den Termin nicht angenommen (HTTP '.$code.'). Bitte Angaben und Kalenderberechtigung prüfen.']);
            } else {
                $data=self::data($response);
                if ($data && !empty($data['id'])) self::update($id,['event_id'=>(int)$data['id']]);
                self::update($id,['status'=>'uncertain','message'=>'Speicherung noch nicht bestätigt. Bitte Status prüfen; der Termin wird nicht erneut angelegt.']);
                self::reconcile(self::row($id));
            }
            return self::response(self::row($id));
        } finally {EVG_Events_Sync::release_write_lock();}
    }
    public function history() {
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}evg_event_writes WHERE user_id=%d ORDER BY (status IN ('prepared','sending','uncertain','series','reservation')) DESC,created_at DESC LIMIT 30",get_current_user_id()),ARRAY_A);
        $items=[];
        foreach ((array)$rows as $row) {
            $p=json_decode($row['payload'],true);
            $start=(new DateTimeImmutable($p['start']))->setTimezone(wp_timezone());
            $end=(new DateTimeImmutable($p['end']))->setTimezone(wp_timezone());
            $items[]=array_merge(self::response($row)->get_data(),['name'=>$p['name'],'input'=>[
                'request_id'=>$row['request_id'],'name'=>$p['name'],'calendar_id'=>(string)$p['calendar'],
                'start'=>$start->format('Y-m-d\TH:i:s'),'end'=>$end->format('Y-m-d\TH:i:s'),
                'all_day'=>(bool)$p['all_day'],'description'=>$p['description'],'location_name'=>$p['location_name'],'participation'=>(int)($p['access']??0)>=1]
                // Wiederholung mitliefern, damit die App einen offenen Serienvorgang hashgleich fortsetzt.
                +(!empty($p['repeat'])?['repeat'=>$p['repeat']]:[])
                +(!empty($p['reservation'])?['reservation_location_id'=>(string)$p['reservation']]:[])]);
        }
        return new WP_REST_Response(['items'=>$items],200);
    }
    public function status(WP_REST_Request $request) {
        $row=self::row($request['id']);
        if (!$row || (int)$row['user_id']!==get_current_user_id()) return self::error('evg_event_owner','Vorgang nicht gefunden.',404);
        if (EVG_Events_Sync::acquire_write_lock()) {
            try {self::reconcile($row);} finally {EVG_Events_Sync::release_write_lock();}
        }
        return self::response(self::row($row['request_id']));
    }
}
