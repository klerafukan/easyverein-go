<?php
/**
 * Isolierter Reservierungstest. EasyVerein wird nach dem Live-Verhalten vom 8.12.2026 nachgebildet:
 * Reservierung = Termin mit is_reservation, location_object, reservation_parent_event; Überschneidung
 * am selben Ort → HTTP 400; Haupttermin-Änderungen ziehen die Reservierung nicht selbst mit.
 */
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type()!=='staging') WP_CLI::error('Nur auf Staging ausführen.');
if (class_exists('EVG_Event_Edits')) WP_CLI::error('Mit --skip-plugins ausführen, damit exakt die Testquelle geladen wird.');
foreach (['class-evg-roles.php','class-evg-training-calendars.php','class-evg-events-sync.php','class-evg-event-writes.php','class-evg-event-reservations.php','class-evg-app-push.php','class-evg-event-chat.php','class-evg-event-edits.php'] as $file) require $args[0].'/'.$file;
class EVG_Plugin { public static function live_table_prefix(){ return 'evg'; } }
class EVG_Group_Requests { public static function can_receive_push(){ return false; } }
function evg_api_throttle() {}
function evg_http_get($url,$headers){ return wp_remote_get($url,['headers'=>$headers]); }
function evg_debug_dir(){ return sys_get_temp_dir(); }
$mapping=['101'=>['11']];
add_filter('pre_option_'.EVG_Training_Calendars::OPTION,function()use(&$mapping){return $mapping;});
add_filter('pre_option_evg_api_key',function(){return 'isolated-test-key';});
add_filter('pre_option_evg_events_calendar_filter',function(){return '';});
add_filter('pre_wp_mail','__return_true');
add_filter('pre_schedule_event',function($pre,$event){return $event->hook===EVG_App_Push::HOOK ? false : $pre;},10,2);
$events=[]; $intervals=[]; $next=900000; $log=[]; $race=null; $lose_reservation=false;
$U='https://easyverein.com/api/v3.0/';
$ref=function($v){return is_numeric($v)?(int)$v:(preg_match('#/(\d+)/?$#',(string)$v,$m)?(int)$m[1]:0);};
// Überschneidung wie EasyVerein: gleicher Ort, nicht abgesagt, Zeiträume überlappen
$clash=function($loc,$start,$end,$self=0)use(&$events,$ref){
    foreach($events as $e) if(!empty($e['is_reservation']) && empty($e['canceled']) && $e['id']!==$self && $ref($e['location_object']??0)===$ref($loc)
        && strtotime($e['start'])<strtotime($end) && strtotime($e['end'])>strtotime($start)) return true;
    return false;
};
add_filter('pre_http_request',function($pre,$opts,$url)use(&$events,&$intervals,&$next,&$log,&$race,&$lose_reservation,$clash,$ref,$U){
    $res=function($b,$c=200){return ['body'=>wp_json_encode($b),'response'=>['code'=>$c],'headers'=>[],'cookies'=>[]];};
    $taken=['detail'=>['Zeitraum nicht verfügbar.<br>Der angegebene Zeitraum überschneidet sich mit einer Reservierung für den gleichen Ort.']];
    if (!str_contains($url,'/api/v3.0/')) return new WP_Error('blocked','Alle externen Aufrufe im Test blockiert.');
    $path=parse_url($url,PHP_URL_PATH); parse_str(parse_url($url,PHP_URL_QUERY)??'',$q); $m=$opts['method']??'GET'; $body=json_decode($opts['body']??'null',true);
    if ($m!=='GET') $log[]=[$m,$path,$body];
    if (preg_match('#/interval/(\d+)$#',$path,$x)) { $iid=(int)$x[1];
        if (!isset($intervals[$iid])) return $res([],404);
        if ($m==='DELETE') { foreach($events as $id=>$e) if($ref($e['interval']??0)===$iid) unset($events[$id]); unset($intervals[$iid]); return $res(null,204); }
        if ($m==='PATCH') { $intervals[$iid]=array_merge($intervals[$iid],$body);
            if(isset($body['end_date'])) foreach($events as $id=>$e) if($ref($e['interval']??0)===$iid && substr($e['start'],0,10)>$body['end_date']) unset($events[$id]); }
        return $res($intervals[$iid]);
    }
    if (preg_match('#/event/(\d+)$#',$path,$x)) { $id=(int)$x[1];
        if (!isset($events[$id])) return $res([],404);
        if ($m==='PATCH') {
            $n=array_merge($events[$id],$body);
            if (!empty($n['is_reservation']) && $clash($n['location_object'],$n['start'],$n['end'],$id)) return $res($taken,400);
            $events[$id]=$n;
        }
        if ($m==='DELETE') { unset($events[$id]); return $res(null,204); }
        return $res($events[$id]);
    }
    if (str_ends_with($path,'/event') && $m==='POST') {
        if (!empty($body['is_reservation'])) {
            if ($race) { $events[$next]=['id'=>$next,'is_reservation'=>true,'location_object'=>$U.'location/'.$race,'reservation_parent_event'=>null,'start'=>$body['start'],'end'=>$body['end'],'canceled'=>false,'all_day'=>false,'name'=>'Fremd']; $next++; $race=null; }
            if ($clash($body['location_object'],$body['start'],$body['end'])) return $res($taken,400);
        }
        $id=$next++;
        $events[$id]=array_merge(['description'=>'','access'=>0,'all_day'=>false,'location_name'=>'','note'=>''],$body,['id'=>$id,'calendar'=>isset($body['calendar'])?$U.'calendar/'.$body['calendar']:null,'interval'=>null,'canceled'=>false,'cancellation_reversible'=>false,'is_locked'=>false,
            'location_object'=>isset($body['location_object'])?$U.'location/'.$body['location_object']:null,'reservation_parent_event'=>!empty($body['reservation_parent_event'])?$U.'event/'.$body['reservation_parent_event']:null]);
        if (!empty($body['is_reservation']) && $lose_reservation) { $lose_reservation=false; return new WP_Error('timeout','Antwort verloren'); }
        return $res($events[$id],201);
    }
    $items=array_values(array_filter($events,function($e)use($q,$ref){
        if(isset($q['is_reservation']) && (bool)($e['is_reservation']??false)!==($q['is_reservation']==='true')) return false;
        if(isset($q['reservation_parent_event']) && $ref($e['reservation_parent_event']??0)!==(int)$q['reservation_parent_event']) return false;
        if(isset($q['location_object']) && $ref($e['location_object']??0)!==(int)$q['location_object']) return false;
        if(isset($q['calendar']) && $ref($e['calendar']??0)!==(int)$q['calendar']) return false;
        if(isset($q['start__gte']) && strtotime($e['start'])<strtotime($q['start__gte'])) return false;
        if(isset($q['start__lte']) && strtotime($e['start'])>strtotime($q['start__lte'])) return false;
        if(isset($q['start']) && $e['start']!==$q['start']) return false; return true;}));
    usort($items,function($a,$b){return strtotime($a['start'])<=>strtotime($b['start']);});
    $lim=(int)($q['limit']??100); $off=(max(1,(int)($q['page']??1))-1)*$lim; // wie EasyVerein: page=N, offset wird ignoriert
    return $res(['results'=>array_slice($items,$off,$lim),'next'=>$off+$lim<count($items)?'more':null]);
},999,3);
global $wpdb; $original=$wpdb->prefix; $prefix=$original.'restest_'.substr(md5(wp_generate_uuid4()),0,8).'_';
$tables=['evg_role_assignments','evg_departments','evg_department_groups','evg_department_heads','evg_calendars','evg_locations','evg_events','evg_event_writes','evg_member_groups','evg_groups','evg_members','evg_event_messages','evg_event_chat_subs','evg_event_changes','evg_app_devices','evg_app_push_jobs'];
$options=['evg_events_schema','evg_event_writes_schema','evg_event_chat_schema','evg_event_changes_schema','evg_app_push_schema'];$old=[];foreach($options as $key)$old[$key]=get_option($key,null);
$users=[];$checks=0;$fails=0;
$check=function($yes,$label)use(&$checks,&$fails){$checks++;if(!$yes)$fails++;WP_CLI::line(($yes?'ok ':'not ok ').$checks.' - '.$label);};
$api=function($uid,$method,$path,$body=null){wp_set_current_user($uid);$qs='';if(str_contains($path,'?'))[$path,$qs]=explode('?',$path,2);$r=new WP_REST_Request($method,'/easyverein-go/v1'.$path);if($qs!==''){parse_str($qs,$qp);$r->set_query_params($qp);}if($body!==null){$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));}$res=rest_do_request($r);return [$res->get_status(),$res->get_data()];};
$rooms_of=function($parent)use(&$events,$ref){return array_values(array_filter($events,function($e)use($parent,$ref){return !empty($e['is_reservation']) && $ref($e['reservation_parent_event']??0)===(int)$parent;}));};
$posts=function()use(&$log){return count(array_filter($log,function($l){return $l[0]==='POST';}));};
try {
    $wpdb->prefix=$prefix;
    $wpdb->query("CREATE TABLE {$prefix}evg_role_assignments (id bigint unsigned AUTO_INCREMENT PRIMARY KEY,wp_user_id bigint unsigned,role varchar(20),group_ev_id varchar(191),granted_by bigint unsigned DEFAULT 0,granted_at datetime,UNIQUE KEY urg(wp_user_id,role,group_ev_id))"); foreach(['departments'=>'id int unsigned AUTO_INCREMENT PRIMARY KEY,name varchar(100),active tinyint(1) DEFAULT 1','department_groups'=>'group_ev_id varchar(191) PRIMARY KEY,department_id int unsigned','department_heads'=>'department_id int unsigned,wp_user_id bigint unsigned,PRIMARY KEY(department_id,wp_user_id)'] as $rt=>$rd) $wpdb->query("CREATE TABLE {$prefix}evg_{$rt} ($rd)"); // Rollen (Rollen.md)

    $wpdb->query("CREATE TABLE {$prefix}evg_groups (group_id varchar(50) PRIMARY KEY,name varchar(255))");
    $wpdb->insert($prefix.'evg_groups',['group_id'=>'101','name'=>'[testsuite] 101']);
    $wpdb->query("CREATE TABLE {$prefix}evg_member_groups (member_id varchar(50),group_id varchar(50))");
    $wpdb->query("CREATE TABLE {$prefix}evg_members (member_id varchar(50) PRIMARY KEY,first_name varchar(100),family_name varchar(100))");
    EVG_Events_Sync::ensure_tables(); EVG_Event_Writes::ensure_table(); EVG_App_Push::ensure_tables(true);
    foreach(['evg_event_chat_schema','evg_event_changes_schema'] as $o)delete_option($o);
    EVG_Event_Chat::ensure_tables(); EVG_Event_Edits::ensure_table();
    foreach(['trainer','member'] as $role){
        $id=wp_insert_user(['user_login'=>'restest_'.$role.'_'.substr(md5($prefix),0,8),'user_pass'=>wp_generate_password(40),'role'=>'subscriber']);
        if(is_wp_error($id))throw new Exception('Testkonto fehlt.');$users[$role]=(int)$id;update_user_meta($id,'evg_member_id',(string)$id);
        $wpdb->insert($prefix.'evg_member_groups',['member_id'=>(string)$id,'group_id'=>'101']);
    }
    $wpdb->insert(EVG_Roles::t(),['wp_user_id'=>$users['trainer'],'role'=>'trainer','group_ev_id'=>'101','granted_at'=>current_time('mysql')]);
    $wpdb->insert($prefix.'evg_calendars',['id'=>11,'name'=>'Jugend','allowed_groups'=>'101','synced_at'=>current_time('mysql')]);
    foreach([[501,'Turnhalle',1],[502,'Gymnastikraum',1],[503,'Schulhalle',0]] as [$lid,$lname,$lres]) $wpdb->insert($prefix.'evg_locations',['id'=>$lid,'name'=>$lname,'is_reservable'=>$lres,'synced_at'=>current_time('mysql')]);
    (new EVG_Event_Writes())->routes();(new EVG_Event_Edits())->routes();(new EVG_App_Push())->routes();(new EVG_Event_Chat())->routes();(new EVG_Event_Reservations())->routes();
    $tz=wp_timezone(); $day=(new DateTimeImmutable('tuesday next week',$tz))->format('Y-m-d');
    $at=function($t)use($day,$tz){return (new DateTimeImmutable($day.' '.$t,$tz))->format(DATE_ATOM);};
    // Fremde Reservierung der Turnhalle 14–16 Uhr (ohne Haupttermin, mit Personennamen)
    $events[800]=['id'=>800,'name'=>'Max Mustermann','is_reservation'=>true,'location_object'=>$U.'location/501','reservation_parent_event'=>null,'start'=>$at('14:00'),'end'=>$at('16:00'),'canceled'=>false,'all_day'=>false];

    [$c,$o]=$api($users['trainer'],'GET','/event-creation-options');
    $check(array_column($o['locations'],'name')===['Gymnastikraum','Turnhalle'],'Optionen nennen nur reservierbare Orte');
    $base=['name'=>'Training','calendar_id'=>'11','start'=>$day.'T18:00:00','end'=>$day.'T19:30:00','all_day'=>false,'description'=>'','location_name'=>'','participation'=>false];
    [$c,$r]=$api($users['trainer'],'POST','/event-creations',$base+['request_id'=>wp_generate_uuid4(),'reservation_location_id'=>'503']);
    $check($c===400 && str_contains($r['message'],'nicht reservierbar'),'Nicht reservierbarer Ort wird abgewiesen');
    $check($posts()===0,'Abgewiesene Eingaben schreiben nichts');

    [$c,$r]=$api($users['trainer'],'POST','/event-creations',array_merge($base,['request_id'=>wp_generate_uuid4(),'start'=>$day.'T15:00:00','end'=>$day.'T17:00:00','reservation_location_id'=>'501']));
    $check($r['status']==='rejected' && str_contains($r['message'],'bereits reserviert') && $posts()===0,'Belegter Raum: Termin wird gar nicht angelegt');
    $check(!str_contains($r['message'],'Mustermann'),'Konfliktmeldung nennt keine Namen');

    $ok_id=wp_generate_uuid4();
    [$c,$r]=$api($users['trainer'],'POST','/event-creations',$base+['request_id'=>$ok_id,'reservation_location_id'=>'501']);
    $eid=(int)$r['event_id']; $rooms=$rooms_of($eid);
    $check($c===200 && $r['status']==='confirmed' && str_contains($r['message'],'Turnhalle reserviert'),'Termin mit Raum bestätigt');
    $check(count($rooms)===1 && $rooms[0]['start']===$events[$eid]['start'] && $rooms[0]['end']===$events[$eid]['end'] && empty($rooms[0]['calendar']),'Reservierung mit gleicher Zeit, ohne Kalender, verknüpft');
    $check($ref($events[$eid]['location_object'])===501 && $events[$eid]['location_name']==='Turnhalle' && !isset($events[$eid]['reservation']),'Termin trägt den Raum als Ort; internes Feld nicht gesendet');
    [$c,$h]=$api($users['trainer'],'GET','/event-creations');
    $check(($h['items'][0]['input']['reservation_location_id']??null)==='501','Verlauf liefert den Raum für hashgleiche Wiederaufnahme');
    $before=$posts(); [$c,$r]=$api($users['trainer'],'POST','/event-creations',$base+['request_id'=>$ok_id,'reservation_location_id'=>'501']);
    $check($r['status']==='confirmed' && $posts()===$before,'Wiederholte Anfrage legt nichts doppelt an');

    // Wettlauf: zwischen Vorabprüfung und Reservierung bucht jemand anderes den Raum
    $race=502; [$c,$r]=$api($users['trainer'],'POST','/event-creations',array_merge($base,['request_id'=>wp_generate_uuid4(),'start'=>$day.'T08:00:00','end'=>$day.'T09:00:00','reservation_location_id'=>'502']));
    $check($r['status']==='rejected' && str_contains($r['message'],'nicht angelegt') && !isset($events[(int)$r['event_id']]),'Wettlauf verloren: Termin wird wieder gelöscht');
    $check(!$wpdb->get_var($wpdb->prepare("SELECT id FROM {$prefix}evg_events WHERE id=%d",(int)$r['event_id'])),'… und aus dem Cache entfernt');

    $lose_reservation=true; $rid=wp_generate_uuid4();
    [$c,$r]=$api($users['trainer'],'POST','/event-creations',array_merge($base,['request_id'=>$rid,'start'=>$day.'T10:00:00','end'=>$day.'T11:00:00','reservation_location_id'=>'502']));
    $lost=(int)$r['event_id'];
    $check($r['status']==='confirmed' && count($rooms_of($lost))===1,'Verlorene Reservierungsantwort: Rücklesen bestätigt ohne Doppelbuchung');

    [$c,$occ]=$api($users['trainer'],'GET','/locations/501/occupancy?date='.$day);
    $check($c===200 && count($occ['items'])===2 && !isset($occ['items'][0]['name']) && array_keys($occ['items'][0])===['start','end'],'Belegung nennt nur Zeiten');
    [$c,$occ]=$api($users['trainer'],'GET','/locations/501/occupancy?date='.$day.'&exclude_event='.$eid);
    $check(count($occ['items'])===1,'Belegung ohne die eigene Reservierung');
    $check($api($users['member'],'GET','/locations/501/occupancy?date='.$day)[0]===403 && $api($users['trainer'],'GET','/locations/503/occupancy?date='.$day)[0]===404,'Belegung nur für Berechtigte und reservierbare Orte');

    [$c,$opt]=$api($users['trainer'],'GET','/events/'.$eid.'/edit');
    $check($opt['reservation']['name']==='Turnhalle' && $opt['input']['reservation_location_id']==='501' && $opt['reservation_known']===true,'Bearbeiten kennt die Reservierung');
    $in=$opt['input'];
    $in['start']=$day.'T19:00:00'; $in['end']=$day.'T20:30:00';
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$eid.'/edit',$in);
    $rooms=$rooms_of($eid);
    $check($c===200 && count($rooms)===1 && $rooms[0]['start']===$at('19:00') && $events[$eid]['start']===$at('19:00'),'Verschieben verschiebt die Reservierung mit');
    $in['start']=$day.'T15:30:00'; $in['end']=$day.'T16:30:00';
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$eid.'/edit',$in);
    $check($c===409 && str_contains($r['message'],'Turnhalle') && $events[$eid]['start']===$at('19:00') && $rooms_of($eid)[0]['start']===$at('19:00'),'Belegte neue Zeit: weder Termin noch Reservierung ändern sich');
    $in['start']=$day.'T19:00:00'; $in['end']=$day.'T20:30:00'; $in['reservation_location_id']='502';
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$eid.'/edit',$in);
    $rooms=$rooms_of($eid);
    $check($c===200 && count($rooms)===1 && $ref($rooms[0]['location_object'])===502 && $ref($events[$eid]['location_object'])===502,'Raumwechsel: neuer Raum reserviert, alter freigegeben');
    $in['reservation_location_id']='';
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$eid.'/edit',$in);
    $check($c===200 && !$rooms_of($eid),'Raum abwählen gibt die Reservierung frei');
    $in['reservation_location_id']='501';
    $api($users['trainer'],'PUT','/events/'.$eid.'/edit',$in);
    $legacy=$in; unset($legacy['reservation_location_id']); $legacy['start']=$day.'T18:00:00'; $legacy['end']=$day.'T19:00:00';
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$eid.'/edit',$legacy);
    $check($c===200 && count($rooms_of($eid))===1 && $rooms_of($eid)[0]['start']===$at('18:00'),'Ältere App ohne Raumfeld: Reservierung bleibt und zieht mit');

    [$c,$r]=$api($users['trainer'],'POST','/events/'.$eid.'/cancel');
    $check($c===200 && !$rooms_of($eid),'Absagen gibt den Raum frei');
    $events[$eid]['cancellation_reversible']=true;
    [$c,$r]=$api($users['trainer'],'POST','/events/'.$eid.'/uncancel');
    $check($c===200 && count($rooms_of($eid))===1 && !isset($r['message']),'Zurücknehmen reserviert den Raum wieder');
    $api($users['trainer'],'POST','/events/'.$eid.'/cancel'); $events[$eid]['cancellation_reversible']=true;
    $events[801]=['id'=>801,'name'=>'Fremd','is_reservation'=>true,'location_object'=>$U.'location/501','reservation_parent_event'=>null,'start'=>$at('17:30'),'end'=>$at('18:30'),'canceled'=>false,'all_day'=>false];
    [$c,$r]=$api($users['trainer'],'POST','/events/'.$eid.'/uncancel');
    $check($c===200 && empty($events[$eid]['canceled']) && !$rooms_of($eid) && str_contains($r['message']??'','Turnhalle'),'Raum inzwischen belegt: Termin findet statt, Hinweis statt Fehler');
    unset($events[801]); $in['reservation_location_id']='501'; $api($users['trainer'],'PUT','/events/'.$eid.'/edit',$in);
    $res_id=$rooms_of($eid)[0]['id'];
    [$c,$r]=$api($users['trainer'],'DELETE','/events/'.$eid.'/edit');
    $check($c===200 && !isset($events[$eid]) && !isset($events[$res_id]),'Löschen entfernt Termin und Reservierung');

    // Serie mit Reservierungen je Termin (wie aus EasyVerein): „dieser und folgende“ zieht mit
    $intervals[77]=['id'=>77,'start_date'=>$day,'end_date'=>(new DateTimeImmutable($day))->modify('+14 days')->format('Y-m-d'),'repeat_cycle'=>1,'repeat_unit'=>'week','tuesday'=>true,'events'=>[]];
    $series=[];
    foreach([0,7,14] as $k=>$plus){ $d=(new DateTimeImmutable($day,$tz))->modify("+$plus days")->format('Y-m-d'); $sid=950+$k; $series[]=$sid;
        $events[$sid]=['id'=>$sid,'name'=>'Serie','description'=>'','access'=>0,'all_day'=>false,'location_name'=>'Turnhalle','note'=>'','calendar'=>$U.'calendar/11','interval'=>$U.'interval/77','canceled'=>false,'cancellation_reversible'=>false,'is_locked'=>false,'location_object'=>$U.'location/501','start'=>(new DateTimeImmutable($d.' 20:00',$tz))->format(DATE_ATOM),'end'=>(new DateTimeImmutable($d.' 21:00',$tz))->format(DATE_ATOM)];
        $events[960+$k]=['id'=>960+$k,'name'=>'Reservierung für Turnhalle','is_reservation'=>true,'location_object'=>$U.'location/501','reservation_parent_event'=>$U.'event/'.$sid,'start'=>$events[$sid]['start'],'end'=>$events[$sid]['end'],'canceled'=>false,'all_day'=>false];
        (new EVG_Events_Sync())->store_event($events[$sid]); }
    $d2=(new DateTimeImmutable($day,$tz))->modify('+14 days')->format('Y-m-d');
    $events[802]=['id'=>802,'name'=>'Fremd','is_reservation'=>true,'location_object'=>$U.'location/501','reservation_parent_event'=>null,'start'=>(new DateTimeImmutable($d2.' 21:00',$tz))->format(DATE_ATOM),'end'=>(new DateTimeImmutable($d2.' 22:00',$tz))->format(DATE_ATOM),'canceled'=>false,'all_day'=>false];
    [$c,$o]=$api($users['trainer'],'GET','/events/950/edit');
    $in=$o['input']; $in['scope']='following'; $in['start']=$day.'T20:30:00'; $in['end']=$day.'T21:30:00'; unset($in['reservation_location_id']);
    [$c,$r]=$api($users['trainer'],'PUT','/events/950/edit',$in);
    $check($c===409 && str_contains($r['message'],'einem Termin') && str_contains($r['message'],(new DateTimeImmutable($d2))->format('d.m.').' 20:30'),'Folgetermine: belegter Raum wird vorab mit Datum gemeldet');
    $check(str_contains($events[951]['start'],'T20:00') && str_contains($events[961]['start'],'T20:00') && str_contains($events[952]['start'],'T20:00') && str_contains($events[962]['start'],'T20:00'),'… und keine Serientermine oder Reservierungen geändert');
    unset($events[802]);
    [$c,$r]=$api($users['trainer'],'POST','/events/951/series');
    $check($c===200 && !isset($events[951]) && !isset($events[961]) && !isset($events[962]) && isset($events[960]),'Serie ab hier beenden gibt die Räume der entfallenden Termine frei');
    [$c,$r]=$api($users['trainer'],'DELETE','/events/950/series');
    $check($c===200 && !isset($events[960]),'Ganze Serie löschen gibt alle Räume frei');
    $check(isset($events[800]),'Fremde Reservierungen bleiben unberührt');
}
finally {
    foreach($tables as $table)$wpdb->query("DROP TABLE IF EXISTS {$prefix}{$table}");
    $wpdb->prefix=$original;foreach($old as $key=>$value){if($value===null)delete_option($key);else update_option($key,$value,false);}
    require_once ABSPATH.'wp-admin/includes/user.php';foreach($users as $uid)wp_delete_user($uid);
}
if($fails)WP_CLI::error("{$fails} Fehler, {$checks} Prüfungen.");WP_CLI::success("{$checks} Prüfungen bestanden; Testtabellen/Konten entfernt.");
