<?php
/**
 * Isolierter Test: Serien mit Raumreservierung. EasyVerein wird nach dem Live-Verhalten vom 8.12.2026
 * nachgebildet: Serie (interval) erzeugt Termine aus dem ersten Termin; Reservierung = Termin mit
 * is_reservation, location_object, reservation_parent_event; Überschneidung am selben Ort → HTTP 400;
 * Serienänderungen ziehen Reservierungen nicht selbst mit (Kürzen lässt sie verwaist stehen).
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
$events=[]; $intervals=[]; $next=900000; $log=[]; $race=null;
$U='https://easyverein.com/api/v3.0/';
$tz=wp_timezone();
$ref=function($v){return is_numeric($v)?(int)$v:(preg_match('#/(\d+)/?$#',(string)$v,$m)?(int)$m[1]:0);};
$clash=function($loc,$start,$end,$self=0)use(&$events,$ref){
    foreach($events as $e) if(!empty($e['is_reservation']) && empty($e['canceled']) && $e['id']!==$self && $ref($e['location_object']??0)===$ref($loc)
        && strtotime($e['start'])<strtotime($end) && strtotime($e['end'])>strtotime($start)) return true;
    return false;
};
$foreign=function($loc,$start,$end)use(&$events,&$next,$U){$id=$next++;$events[$id]=['id'=>$id,'name'=>'Fremd','is_reservation'=>true,'location_object'=>$U.'location/'.$loc,'reservation_parent_event'=>null,'start'=>$start,'end'=>$end,'canceled'=>false,'all_day'=>false];return $id;};
// Serie erzeugen bzw. an ein Enddatum anpassen (Vorlage = erster Termin, wie EasyVerein)
$regen=function($iid)use(&$events,&$intervals,&$next,$U,$tz){
    $i=&$intervals[$iid]; $base=$events[$i['base']]; $start=new DateTimeImmutable($base['start']); $len=strtotime($base['end'])-strtotime($base['start']);
    $end=new DateTimeImmutable($i['end_date'].' 23:59:59',$tz); $have=[];
    foreach($i['events'] as $id) if(isset($events[$id])) $have[(new DateTimeImmutable($events[$id]['start']))->setTimezone($tz)->format('Y-m-d')]=$id;
    $keep=[]; $week0=(int)$start->setTimezone($tz)->modify('monday this week')->format('U');
    for($d=$start->setTimezone($tz)->setTime(0,0);$d<=$end;$d=$d->modify('+1 day')){
        $wd=strtolower($d->format('l')); if(empty($i[$wd])) continue;
        $weeks=(int)round(((int)$d->modify('monday this week')->format('U')-$week0)/(7*86400)); if($weeks%$i['repeat_cycle']) continue;
        $key=$d->format('Y-m-d');
        if(isset($have[$key])){$keep[]=$have[$key];continue;}
        $s=new DateTimeImmutable($key.' '.$start->setTimezone($tz)->format('H:i:s'),$tz); $id=$next++;
        $events[$id]=array_merge($base,['id'=>$id,'start'=>$s->format(DATE_ATOM),'end'=>$s->modify('+'.$len.' seconds')->format(DATE_ATOM),'canceled'=>false,'note'=>'']); $keep[]=$id;
    }
    foreach($i['events'] as $id) if(!in_array($id,$keep,true)) unset($events[$id]);
    $i['events']=$keep; foreach($keep as $id) $events[$id]['interval']=$U.'interval/'.$iid;
};
add_filter('pre_http_request',function($pre,$opts,$url)use(&$events,&$intervals,&$next,&$log,&$race,$regen,$clash,$foreign,$ref,$U){
    $res=function($b,$c=200){return ['body'=>wp_json_encode($b),'response'=>['code'=>$c],'headers'=>[],'cookies'=>[]];};
    $taken=['detail'=>['Zeitraum nicht verfügbar.<br>Der angegebene Zeitraum überschneidet sich mit einer Reservierung für den gleichen Ort.']];
    if (!str_contains($url,'/api/v3.0/')) return new WP_Error('blocked','Alle externen Aufrufe im Test blockiert.');
    $path=parse_url($url,PHP_URL_PATH); parse_str(parse_url($url,PHP_URL_QUERY)??'',$q); $m=$opts['method']??'GET'; $body=json_decode($opts['body']??'null',true);
    if ($m!=='GET') $log[]=[$m,$path,$body];
    if (preg_match('#/interval/(\d+)$#',$path,$x)) { $iid=(int)$x[1];
        if (!isset($intervals[$iid])) return $res([],404);
        if ($m==='DELETE') { foreach($intervals[$iid]['events'] as $id) unset($events[$id]); unset($intervals[$iid]); return $res(null,204); }
        if ($m==='PATCH') { $intervals[$iid]=array_merge($intervals[$iid],$body); if(isset($body['end_date'])) $regen($iid); }
        $i=$intervals[$iid]; $i['events']=array_map(function($id)use($U){return $U.'event/'.$id;},$i['events']); return $res($i);
    }
    if (str_ends_with($path,'/interval') && $m==='POST') {
        $iid=$next++; $intervals[$iid]=array_merge(['id'=>$iid,'repeat_cycle'=>1,'repeat_unit'=>'week','start_date'=>(new DateTimeImmutable($events[$body['events'][0]]['start']))->setTimezone(wp_timezone())->format('Y-m-d')],$body,['base'=>(int)$body['events'][0],'events'=>[(int)$body['events'][0]]]);
        $regen($iid);
        // Wettlauf: nach der Vorabprüfung bucht jemand den Raum für den n-ten Serientermin
        if ($race) { $e=$events[$intervals[$iid]['events'][$race[1]]]; $foreign($race[0],$e['start'],$e['end']); $race=null; }
        return $res(['id'=>$iid],201);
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
        if (!empty($body['is_reservation']) && $clash($body['location_object'],$body['start'],$body['end'])) return $res($taken,400);
        $id=$next++;
        $events[$id]=array_merge(['description'=>'','access'=>0,'all_day'=>false,'location_name'=>'','note'=>''],$body,['id'=>$id,'calendar'=>isset($body['calendar'])?$U.'calendar/'.$body['calendar']:null,'interval'=>null,'canceled'=>false,'cancellation_reversible'=>false,'is_locked'=>false,
            'location_object'=>isset($body['location_object'])?$U.'location/'.$body['location_object']:null,'reservation_parent_event'=>!empty($body['reservation_parent_event'])?$U.'event/'.$body['reservation_parent_event']:null]);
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
global $wpdb; $original=$wpdb->prefix; $prefix=$original.'srtest_'.substr(md5(wp_generate_uuid4()),0,8).'_';
$tables=['evg_role_assignments','evg_departments','evg_department_groups','evg_department_heads','evg_calendars','evg_locations','evg_events','evg_event_writes','evg_member_groups','evg_groups','evg_members','evg_event_messages','evg_event_chat_subs','evg_event_changes','evg_app_devices','evg_app_push_jobs'];
$options=['evg_events_schema','evg_event_writes_schema','evg_event_chat_schema','evg_event_changes_schema','evg_app_push_schema'];$old=[];foreach($options as $key)$old[$key]=get_option($key,null);
$users=[];$checks=0;$fails=0;
$check=function($yes,$label)use(&$checks,&$fails){$checks++;if(!$yes)$fails++;WP_CLI::line(($yes?'ok ':'not ok ').$checks.' - '.$label);};
$api=function($uid,$method,$path,$body=null){wp_set_current_user($uid);$r=new WP_REST_Request($method,'/easyverein-go/v1'.$path);if($body!==null){$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));}$res=rest_do_request($r);return [$res->get_status(),$res->get_data()];};
$posts=function()use(&$log){return count(array_filter($log,function($l){return $l[0]==='POST';}));};
$rooms_of=function($parent)use(&$events,$ref){return array_values(array_filter($events,function($e)use($parent,$ref){return !empty($e['is_reservation']) && $ref($e['reservation_parent_event']??0)===(int)$parent;}));};
// Jeder Serientermin hat genau eine Reservierung am Ort $loc zur gleichen Zeit
$all_reserved=function($ids,$loc)use(&$events,$rooms_of,$ref){
    foreach($ids as $id){ $r=$rooms_of($id); if(count($r)!==1 || $ref($r[0]['location_object'])!==$loc || strtotime($r[0]['start'])!==strtotime($events[$id]['start']) || strtotime($r[0]['end'])!==strtotime($events[$id]['end'])) return false; }
    return true;
};
// Keine Reservierung, deren Haupttermin nicht mehr existiert
$orphans=function()use(&$events,$ref){return count(array_filter($events,function($e)use(&$events,$ref){$p=$ref($e['reservation_parent_event']??0);return !empty($e['is_reservation']) && $p && !isset($events[$p]);}));};
$iid_of=function($base)use(&$intervals){foreach($intervals as $k=>$v)if($v['base']===(int)$base)return $k;return null;};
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
        $id=wp_insert_user(['user_login'=>'srtest_'.$role.'_'.substr(md5($prefix),0,8),'user_pass'=>wp_generate_password(40),'role'=>'subscriber']);
        if(is_wp_error($id))throw new Exception('Testkonto fehlt.');$users[$role]=(int)$id;update_user_meta($id,'evg_member_id',(string)$id);
        $wpdb->insert($prefix.'evg_member_groups',['member_id'=>(string)$id,'group_id'=>'101']);
    }
    $wpdb->insert(EVG_Roles::t(),['wp_user_id'=>$users['trainer'],'role'=>'trainer','group_ev_id'=>'101','granted_at'=>current_time('mysql')]);
    $wpdb->insert($prefix.'evg_calendars',['id'=>11,'name'=>'Jugend','allowed_groups'=>'101','synced_at'=>current_time('mysql')]);
    foreach([[501,'Turnhalle',1],[502,'Gymnastikraum',1]] as [$lid,$lname,$lres]) $wpdb->insert($prefix.'evg_locations',['id'=>$lid,'name'=>$lname,'is_reservable'=>$lres,'synced_at'=>current_time('mysql')]);
    (new EVG_Event_Writes())->routes();(new EVG_Event_Edits())->routes();(new EVG_App_Push())->routes();(new EVG_Event_Chat())->routes();(new EVG_Event_Reservations())->routes();
    $tue=new DateTimeImmutable('tuesday next week',$tz); $day=$tue->format('Y-m-d');
    $at=function($d,$t)use($tz){return (new DateTimeImmutable($d.' '.$t,$tz))->format(DATE_ATOM);};
    $plus=function($n)use($tue){return $tue->modify("+$n days")->format('Y-m-d');};
    $wd=['So','Mo','Di','Mi','Do','Fr','Sa'];
    $label=function($d)use($wd){$x=new DateTimeImmutable($d);return $wd[(int)$x->format('w')].' '.$x->format('d.m.');};
    $series=['name'=>'Training','calendar_id'=>'11','start'=>$day.'T18:00:00','end'=>$day.'T19:30:00','all_day'=>false,'description'=>'','location_name'=>'','participation'=>true,
        'repeat'=>['weekdays'=>['tuesday','thursday'],'cycle'=>1,'end_date'=>$plus(20)],'reservation_location_id'=>'501'];

    // Belegungsprüfung je Serientermin: ein belegter Termin → nichts angelegt, Termin wird genannt
    $f1=$foreign(501,$at($plus(9),'17:00'),$at($plus(9),'18:30'));   // Do der zweiten Woche
    $f2=$foreign(501,$at($plus(14),'19:00'),$at($plus(14),'20:00'));  // Di der dritten Woche
    $foreign(501,$at($plus(2),'19:30'),$at($plus(2),'21:00'));        // berührt nur das Ende: frei
    [$c,$r]=$api($users['trainer'],'POST','/event-creations',$series+['request_id'=>wp_generate_uuid4()]);
    $check($c===200 && $r['status']==='rejected' && $posts()===0,'Belegte Serientermine: Serie wird gar nicht angelegt');
    $check(str_contains($r['message'],'2 Terminen') && str_contains($r['message'],$label($plus(9)).' 18:00') && str_contains($r['message'],$label($plus(14)).' 18:00') && !str_contains($r['message'],$label($plus(2))),'Meldung nennt genau die kollidierenden Termine');
    $check(!str_contains($r['message'],'Fremd'),'Konfliktmeldung nennt keine Namen');
    unset($events[$f1],$events[$f2]);

    // Serie mit Raum: jede Einzelreservierung entsteht
    $rid=wp_generate_uuid4();
    [$c,$r]=$api($users['trainer'],'POST','/event-creations',$series+['request_id'=>$rid]);
    $base=(int)$r['event_id']; $iid=$iid_of($base); $occ=$intervals[$iid]['events']; sort($occ);
    $check($c===200 && $r['status']==='confirmed' && count($occ)===6 && str_contains($r['message'],'für alle Termine reserviert'),'Serie mit Raum bestätigt (Di+Do, drei Wochen = 6)');
    $check($all_reserved($occ,501),'Jeder Serientermin hat seine eigene Reservierung zur gleichen Zeit');
    $check($ref($events[$occ[3]]['location_object'])===501 && $events[$base]['location_name']==='Turnhalle','Serientermine tragen den Raum als Ort');
    $n=$posts(); [$c,$r]=$api($users['trainer'],'POST','/event-creations',$series+['request_id'=>$rid]);
    $check($r['status']==='confirmed' && $posts()===$n,'Erneutes Absenden legt weder Serie noch Reservierungen doppelt an');
    [$c,$h]=$api($users['trainer'],'GET','/event-creations');
    $check(($h['items'][0]['input']['reservation_location_id']??null)==='501' && !empty($h['items'][0]['input']['repeat']),'Verlauf liefert Raum und Wiederholung für hashgleiche Wiederaufnahme');

    // Wettlauf: nach der Vorabprüfung wird ein Serientermin belegt → Serie samt Reservierungen wieder entfernt
    $race=[502,3]; $w=$series; $w['name']='Wettlauf'; $w['reservation_location_id']='502'; $w['start']=$day.'T08:00:00'; $w['end']=$day.'T09:00:00';
    [$c,$r]=$api($users['trainer'],'POST','/event-creations',$w+['request_id'=>wp_generate_uuid4()]);
    $wb=(int)$r['event_id']; $wi=$iid_of($wb);
    $check($r['status']==='rejected' && str_contains($r['message'],'nicht angelegt') && str_contains($r['message'],'08:00') && $wi===null && !isset($events[$wb]),'Wettlauf verloren: Serie wird gelöscht, belegter Termin genannt');
    $own=array_filter($events,function($e)use($ref){return !empty($e['is_reservation']) && $e['name']==='Reservierung für Gymnastikraum';});
    $check(!$own && !$orphans() && !$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_events WHERE name='Wettlauf'"),'… ohne zurückbleibende Reservierungen oder Cache-Einträge');

    // Große Serie: Reservierungen in Etappen über den Statusabruf
    $long=$series; $long['name']='Lang'; $long['reservation_location_id']='502'; $long['start']=$day.'T06:00:00'; $long['end']=$day.'T07:00:00';
    $long['repeat']=['weekdays'=>EVG_Event_Writes::WEEKDAYS,'cycle'=>1,'end_date'=>$plus(60)]; $lrid=wp_generate_uuid4();
    [$c,$r]=$api($users['trainer'],'POST','/event-creations',$long+['request_id'=>$lrid]);
    $check($c===202 && $r['status']==='reservation' && str_contains($r['message'],'30 davon reserviert'),'Große Serie: erste Etappe reserviert, Vorgang bleibt offen');
    for($i=0;$i<5 && $r['status']==='reservation';$i++) [$c,$r]=$api($users['trainer'],'GET','/event-creations/'.$lrid);
    $lid=$iid_of((int)$r['event_id']);
    $check($r['status']==='confirmed' && count($intervals[$lid]['events'])===61 && $all_reserved($intervals[$lid]['events'],502),'Statusabruf vervollständigt alle 61 Reservierungen');

    // Dieser und alle folgenden: Uhrzeit ändern zieht die Reservierungen mit
    [$c,$o]=$api($users['trainer'],'GET','/events/'.$occ[2].'/edit');
    $check($c===200 && ($o['reservation']['location_id']??null)==='501' && $o['series']['count']===6,'Bearbeiten kennt Raum und Serie');
    $f=$o['input']; $f['scope']='following'; $f['start']=substr($f['start'],0,11).'18:30:00'; $f['end']=substr($f['end'],0,11).'20:00:00';
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$f);
    $check($c===200 && $r['status']==='confirmed' && $all_reserved($occ,501) && str_contains($events[$occ[5]]['start'],'T18:30') && str_contains($events[$occ[1]]['start'],'T18:00'),'Folgetermine samt Reservierung verschoben, frühere unverändert');

    // Belegung zur neuen Zeit: nichts ändert sich, betroffene Termine werden genannt
    $f3=$foreign(501,$at($plus(14),'20:00'),$at($plus(14),'21:00'));
    $g=$f; $g['start']=substr($g['start'],0,11).'19:30:00'; $g['end']=substr($g['end'],0,11).'21:00:00'; $n=count($log);
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$g);
    $check($c===409 && $r['code']==='evg_edit_reservation' && str_contains($r['message'],$label($plus(14)).' 19:30') && str_contains($r['message'],'nichts gespeichert'),'Belegter Folgetermin: Konflikt mit Datum gemeldet');
    $check(count($log)===$n && str_contains($events[$occ[3]]['start'],'T18:30') && $all_reserved($occ,501),'… und kein einziger Termin oder Raum geändert');
    unset($events[$f3]);

    // Raum für alle folgenden wechseln und freigeben
    $f['reservation_location_id']='502';
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$f);
    $check($c===200 && $all_reserved(array_slice($occ,2),502) && $all_reserved(array_slice($occ,0,2),501) && $ref($events[$occ[4]]['location_object'])===502,'Raumwechsel gilt für alle folgenden, frühere behalten ihren Raum');
    $f['reservation_location_id']='';
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$f);
    $ok=true; foreach(array_slice($occ,2) as $id) $ok=$ok && !$rooms_of($id);
    $check($c===200 && $ok && $all_reserved(array_slice($occ,0,2),501),'Raum abwählen gibt die Folgetermine frei');
    $f['reservation_location_id']='501';
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$f);
    $check($c===200 && $all_reserved($occ,501),'Raum für alle folgenden neu reservieren');

    // Serienende kürzen: Räume entfallender Termine werden freigegeben
    $f['series_end_date']=$plus(9);
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$f);
    $check($c===200 && count($intervals[$iid]['events'])===4 && !isset($events[$occ[4]]) && !$orphans(),'Gekürzte Serie hinterlässt keine verwaisten Reservierungen');
    // Serienende verlängern: neue Termine werden geprüft und reserviert
    $f4=$foreign(501,$at($plus(16),'18:00'),$at($plus(16),'19:00'));
    $f['series_end_date']=$plus(20);
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$f);
    $check($c===409 && str_contains($r['message'],$label($plus(16))) && count($intervals[$iid]['events'])===4,'Verlängerung in belegte Zeit: nichts geändert, Termin genannt');
    unset($events[$f4]);
    for($i=0;$i<5;$i++){ [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$f); if(($r['status']??'')!=='partial') break; }
    $occ=$intervals[$iid]['events']; sort($occ);
    $check($c===200 && $r['status']==='confirmed' && count($occ)===6 && $all_reserved($occ,501) && str_contains($events[end($occ)]['start'],'T18:30'),'Verlängerte Serie: neue Termine zur neuen Zeit reserviert');

    // Nur dieser Termin: Raum wechseln, absagen, zurücknehmen
    [$c,$o]=$api($users['trainer'],'GET','/events/'.$occ[3].'/edit');
    $one=$o['input']; $one['scope']='one'; $one['reservation_location_id']='502';
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[3].'/edit',$one);
    $check($c===200 && $all_reserved([$occ[3]],502) && $all_reserved([$occ[2],$occ[4]],501),'Nur dieser Termin: eigener Raum, die anderen bleiben');
    [$c]=$api($users['trainer'],'POST','/events/'.$occ[4].'/cancel');
    $check($c===200 && !$rooms_of($occ[4]) && $all_reserved([$occ[5]],501),'Absage eines Serientermins gibt nur dessen Raum frei');
    $events[$occ[4]]['cancellation_reversible']=true;
    [$c]=$api($users['trainer'],'POST','/events/'.$occ[4].'/uncancel');
    $check($c===200 && $all_reserved([$occ[4]],501),'Zurücknehmen reserviert ihn wieder');
    $api($users['trainer'],'POST','/events/'.$occ[1].'/cancel');
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[0].'/edit',array_merge($f,['start'=>substr($events[$occ[0]]['start'],0,10).'T18:30:00','end'=>substr($events[$occ[0]]['start'],0,10).'T20:00:00','series_end_date'=>$plus(20)]));
    $check($c===200 && !$rooms_of($occ[1]),'Abgesagte Serientermine bekommen keinen Raum zurück');

    // Serie ab hier beenden / ganz löschen
    [$c]=$api($users['trainer'],'POST','/events/'.$occ[4].'/series');
    $check($c===200 && !isset($events[$occ[4]]) && !$orphans() && $all_reserved([$occ[2]],501),'Serie ab hier beenden gibt die Räume der entfallenden Termine frei');
    // Mehr als eine Seite Reservierungen vor der Serie: Freigeben muss weiterblättern
    for($k=0;$k<150;$k++) $foreign(503,$at($plus(1),'00:00'),$at($plus(1),'00:30'));
    $wpdb->query("DELETE FROM {$prefix}evg_events WHERE id<>".(int)$occ[0]); $wpdb->query("UPDATE {$prefix}evg_events SET series_id=NULL"); // Cache unvollständig (auf Live beobachtet)
    [$c]=$api($users['trainer'],'DELETE','/events/'.$occ[0].'/series');
    $check($c===200 && !isset($intervals[$iid]) && !$orphans() && !$rooms_of($occ[0]),'Ganze Serie löschen gibt alle Räume frei');
    $check(count(array_filter($events,function($e){return ($e['name']??'')==='Fremd';}))===152,'Fremde Reservierungen bleiben unberührt');
} catch(Throwable $e){$fails++;WP_CLI::warning($e->getMessage().' @'.$e->getLine());}
finally {
    foreach($tables as $table)$wpdb->query("DROP TABLE IF EXISTS {$prefix}{$table}");
    $wpdb->prefix=$original;foreach($old as $key=>$value){if($value===null)delete_option($key);else update_option($key,$value,false);}
    require_once ABSPATH.'wp-admin/includes/user.php';foreach($users as $uid)wp_delete_user($uid);
}
if($fails)WP_CLI::error("{$fails} Fehler, {$checks} Prüfungen.");WP_CLI::success("{$checks} Prüfungen bestanden; Testtabellen/Konten entfernt.");
