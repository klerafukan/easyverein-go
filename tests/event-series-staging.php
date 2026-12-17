<?php
/** Isolierter Serientest. EasyVerein-Serien werden nach dem Live-Verhalten vom 8.12.2026 nachgebildet. */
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
$events=[]; $intervals=[]; $next=900000; $log=[]; $lose_interval=false; $reject_interval=false; $patch_fail_after=null;
$U='https://easyverein.com/api/v3.0/';
$tz=wp_timezone();
// Serie erzeugen bzw. auf ein Enddatum anpassen (wie EasyVerein: Vorlage = erster Termin)
$regen=function($iid)use(&$events,&$intervals,&$next,$U,$tz){
    $i=&$intervals[$iid]; $base=$events[$i['base']]; $start=new DateTimeImmutable($base['start']); $len=strtotime($base['end'])-strtotime($base['start']);
    $end=new DateTimeImmutable($i['end_date'].' 23:59:59',$tz); $have=[];
    foreach($i['events'] as $id) if(isset($events[$id])) $have[(new DateTimeImmutable($events[$id]['start']))->setTimezone($tz)->format('Y-m-d')]=$id;
    $keep=[]; $week0=(int)$start->setTimezone($tz)->modify('monday this week')->format('U');
    for($d=$start->setTimezone($tz)->setTime(0,0);$d<=$end;$d=$d->modify('+1 day')){
        $wd=strtolower($d->format('l')); if(empty($i[$wd])) continue;
        $weeks=intdiv((int)$d->modify('monday this week')->format('U')-$week0,7*86400); if($weeks%$i['repeat_cycle']) continue;
        $key=$d->format('Y-m-d'); if($key<$start->setTimezone($tz)->format('Y-m-d')) continue;
        if(isset($have[$key])){$keep[]=$have[$key];continue;}
        $s=new DateTimeImmutable($key.' '.$start->setTimezone($tz)->format('H:i:s'),$tz); $id=$next++;
        $events[$id]=array_merge($base,['id'=>$id,'start'=>$s->format(DATE_ATOM),'end'=>$s->modify('+'.$len.' seconds')->format(DATE_ATOM),'canceled'=>false]); $keep[]=$id;
    }
    foreach($i['events'] as $id) if(!in_array($id,$keep,true)) unset($events[$id]);
    $i['events']=$keep; foreach($keep as $id) $events[$id]['interval']=$U.'interval/'.$iid;
};
add_filter('pre_http_request',function($pre,$opts,$url)use(&$events,&$intervals,&$next,&$log,&$lose_interval,&$reject_interval,&$patch_fail_after,$regen,$U){
    $res=function($b,$c=200){return ['body'=>wp_json_encode($b),'response'=>['code'=>$c],'headers'=>[],'cookies'=>[]];};
    if (!str_contains($url,'/api/v3.0/')) return new WP_Error('blocked','Alle externen Aufrufe im Test blockiert.');
    $path=parse_url($url,PHP_URL_PATH); parse_str(parse_url($url,PHP_URL_QUERY)??'',$q); $m=$opts['method']??'GET'; $body=json_decode($opts['body']??'null',true);
    if ($m!=='GET') $log[]=[$m,$path];
    if (str_ends_with($path,'/calendar')) return $res(['results'=>[['id'=>11,'name'=>'Jugend','allowed_groups'=>[101]]],'next'=>null]);
    if (str_ends_with($path,'/location')) return $res(['results'=>[],'next'=>null]);
    if (preg_match('#/interval/(\d+)$#',$path,$x)) { $iid=(int)$x[1];
        if (!isset($intervals[$iid])) return $res([],404);
        if ($m==='DELETE') { foreach($intervals[$iid]['events'] as $id) unset($events[$id]); unset($intervals[$iid]); return $res(null,204); }
        if ($m==='PATCH') { $intervals[$iid]=array_merge($intervals[$iid],$body); if(isset($body['end_date'])) $regen($iid); }
        $i=$intervals[$iid]; $i['events']=array_map(function($id)use($U){return $U.'event/'.$id;},$i['events']); return $res($i);
    }
    if (str_ends_with($path,'/interval') && $m==='POST') {
        if ($reject_interval) return $res(['error'=>'x'],400);
        $iid=$next++; $intervals[$iid]=array_merge(['id'=>$iid,'repeat_cycle'=>1,'repeat_unit'=>'week','start_date'=>(new DateTimeImmutable($events[$body['events'][0]]['start']))->setTimezone(wp_timezone())->format('Y-m-d')],$body,['base'=>(int)$body['events'][0],'events'=>[(int)$body['events'][0]]]);
        $regen($iid); return $lose_interval ? new WP_Error('timeout','Antwort verloren') : $res(['id'=>$iid],201);
    }
    if (preg_match('#/event/(\d+)$#',$path,$x)) { $id=(int)$x[1];
        if (!isset($events[$id])) return $res([],404);
        if ($m==='PATCH') { if($patch_fail_after!==null && $patch_fail_after--<=0) return $res(['error'=>'x'],400); $events[$id]=array_merge($events[$id],$body); }
        if ($m==='DELETE') { unset($events[$id]); return $res(null,204); }
        return $res($events[$id]);
    }
    if (str_ends_with($path,'/event') && $m==='POST') { $id=$next++; $events[$id]=array_merge($body,['id'=>$id,'calendar'=>$U.'calendar/'.$body['calendar'],'interval'=>null,'canceled'=>false,'cancellation_reversible'=>false,'is_locked'=>false]); return $res($events[$id],201); }
    $items=array_values(array_filter($events,function($e)use($q){
        if(isset($q['calendar']) && !str_ends_with((string)$e['calendar'],'/'.$q['calendar'])) return false;
        if(isset($q['start__gte']) && strtotime($e['start'])<strtotime($q['start__gte'])) return false;
        if(isset($q['start__lte']) && strtotime($e['start'])>strtotime($q['start__lte'])) return false;
        if(isset($q['start']) && $e['start']!==$q['start']) return false; return true;}));
    usort($items,function($a,$b){return strtotime($a['start'])<=>strtotime($b['start']);});
    $lim=(int)($q['limit']??100); $off=(max(1,(int)($q['page']??1))-1)*$lim; // wie EasyVerein: page=N, offset wird ignoriert
    return $res(['results'=>array_slice($items,$off,$lim),'next'=>$off+$lim<count($items)?'more':null]);
},999,3);
add_filter('wp_redirect','__return_false');
global $wpdb; $original=$wpdb->prefix; $prefix=$original.'sertest_'.substr(md5(wp_generate_uuid4()),0,8).'_';
$tables=['evg_role_assignments','evg_departments','evg_department_groups','evg_department_heads','evg_calendars','evg_locations','evg_events','evg_event_writes','evg_member_groups','evg_groups','evg_members','evg_event_messages','evg_event_chat_subs','evg_event_changes','evg_app_devices','evg_app_push_jobs'];
$options=['evg_events_schema','evg_event_writes_schema','evg_event_chat_schema','evg_event_changes_schema','evg_app_push_schema'];$old=[];foreach($options as $key)$old[$key]=get_option($key,null);
$users=[];$checks=0;$fails=0;
$check=function($yes,$label)use(&$checks,&$fails){$checks++;if(!$yes)$fails++;WP_CLI::line(($yes?'ok ':'not ok ').$checks.' - '.$label);};
$api=function($uid,$method,$path,$body=null){wp_set_current_user($uid);$r=new WP_REST_Request($method,'/easyverein-go/v1'.$path);if($body!==null){$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));}$res=rest_do_request($r);return [$res->get_status(),$res->get_data()];};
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
        $id=wp_insert_user(['user_login'=>'sertest_'.$role.'_'.substr(md5($prefix),0,8),'user_pass'=>wp_generate_password(40),'role'=>'subscriber']);
        if(is_wp_error($id))throw new Exception('Testkonto fehlt.');$users[$role]=(int)$id;update_user_meta($id,'evg_member_id',(string)$id);
        $wpdb->insert($prefix.'evg_member_groups',['member_id'=>(string)$id,'group_id'=>'101']);
    }
    $wpdb->insert(EVG_Roles::t(),['wp_user_id'=>$users['trainer'],'role'=>'trainer','group_ev_id'=>'101','granted_at'=>current_time('mysql')]);
    $wpdb->insert($prefix.'evg_calendars',['id'=>11,'name'=>'Jugend','allowed_groups'=>'101','synced_at'=>current_time('mysql')]);
    (new EVG_Event_Writes())->routes();(new EVG_Event_Edits())->routes();(new EVG_App_Push())->routes();(new EVG_Event_Chat())->routes();
    $tue=new DateTimeImmutable('tuesday next week',$tz); $day=$tue->format('Y-m-d');
    $input=['request_id'=>wp_generate_uuid4(),'name'=>'Training','calendar_id'=>'11','start'=>$day.'T18:00:00','end'=>$day.'T19:30:00','all_day'=>false,'description'=>'','location_name'=>'Halle','participation'=>true,
        'repeat'=>['weekdays'=>['thursday','tuesday'],'cycle'=>1,'end_date'=>$tue->modify('+20 days')->format('Y-m-d')]];
    foreach([
        [['weekdays'=>[],'cycle'=>1,'end_date'=>$input['repeat']['end_date']],'Wochentag'],
        [['weekdays'=>['tuesday','funday'],'cycle'=>1,'end_date'=>$input['repeat']['end_date']],'Wochentag'],
        [['weekdays'=>['tuesday'],'cycle'=>5,'end_date'=>$input['repeat']['end_date']],'vier Wochen'],
        [['weekdays'=>['tuesday'],'cycle'=>1,'end_date'=>$tue->modify('+14 months')->format('Y-m-d')],'zwölf Monaten'],
        [['weekdays'=>['tuesday'],'cycle'=>1,'end_date'=>$day],'nach dem ersten'],
        [['weekdays'=>['monday'],'cycle'=>1,'end_date'=>$input['repeat']['end_date']],'erste Termin muss'],
    ] as [$bad,$text]) { $b=$input; $b['request_id']=wp_generate_uuid4(); $b['repeat']=$bad; [$c,$r]=$api($users['trainer'],'POST','/event-creations',$b); $check($c===400 && str_contains($r['message'],$text),'Ungültige Wiederholung abgewiesen: '.$text); }
    $check($posts()===0,'Ungültige Serien erzeugen keinen Schreibzugriff');

    $lose_interval=true;
    [$c,$r]=$api($users['trainer'],'POST','/event-creations',$input);
    $check($c===200 && $r['status']==='confirmed' && $posts()===2,'Verlorene Serienantwort: Rücklesen findet die Serie, kein zweites Anlegen');
    $lose_interval=false;
    [$c,$r]=$api($users['trainer'],'GET','/event-creations/'.$input['request_id']);
    $check($r['status']==='confirmed' && $posts()===2 && str_contains($r['message'],'6 Terminen'),'Statusprüfung erkennt bestehende Serie ohne zweite Serie (Di+Do, drei Wochen = 6)');
    $sent=null;foreach($log as $l)if($l[0]==='POST'&&str_ends_with($l[1],'/event'))$sent=$l;
    $base=(int)$r['event_id']; $check(!isset($events[$base]['repeat']),'Wiederholung wird nicht als Terminfeld an EasyVerein gesendet');
    $iid=array_key_first($intervals);
    $check(!empty($intervals[$iid]['tuesday']) && !empty($intervals[$iid]['thursday']) && $intervals[$iid]['repeat_unit']==='week','Serie mit gewählten Wochentagen angelegt');
    $cached=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$prefix}evg_events WHERE series_id=%d",$iid));
    $check($cached===6,'Alle Serientermine sofort im Cache');
    $hist=$api($users['trainer'],'GET','/event-creations')[1]['items'][0]['input'];
    $check(($hist['repeat']['weekdays']??null)===['tuesday','thursday'],'Verlauf liefert die normalisierte Wiederholung zurück');
    $api($users['trainer'],'POST','/event-creations',$input); $check($posts()===2,'Erneutes Absenden derselben Kennung legt nichts doppelt an');

    $occ=$intervals[$iid]['events']; sort($occ);
    [$c,$o]=$api($users['trainer'],'GET','/events/'.$occ[1].'/edit');
    $check($c===200 && $o['editable'] && $o['series']['weekdays']===['tuesday','thursday'] && $o['series']['count']===6 && $o['can_delete']===false,'Serientermin ist bearbeitbar und meldet Serie');
    $one=$o['input']; $one['name']='Nur heute'; $one['start']=substr($one['start'],0,11).'17:00:00'; $one['end']=substr($one['end'],0,11).'18:00:00'; $one['scope']='one';
    [$c]=$api($users['trainer'],'PUT','/events/'.$occ[1].'/edit',$one);
    $check($c===200 && $events[$occ[1]]['name']==='Nur heute' && $events[$occ[2]]['name']==='Training','Einzelner Serientermin ändert nur sich');

    $all=$o['input']; $all['name']='Training neu'; $all['location_name']='Halle 2'; $all['start']=substr($events[$occ[2]]['start'],0,10).'T18:30:00';
    [$c,$o2]=$api($users['trainer'],'GET','/events/'.$occ[2].'/edit'); $all=$o2['input']; $all['name']='Training neu'; $all['location_name']='Halle 2';
    $all['start']=substr($all['start'],0,11).'18:30:00'; $all['end']=substr($all['end'],0,11).'20:30:00'; $all['scope']='following';
    $moved=$all; $moved['start']=$tue->modify('+30 days')->format('Y-m-d').'T18:30:00';
    $check($api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$moved)[0]===400,'Bei allen folgenden lässt sich das Datum nicht verschieben');
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$all);
    $tzs=function($id)use(&$events,$tz){return (new DateTimeImmutable($events[$id]['start']))->setTimezone($tz)->format('H:i');};
    $check($c===200 && $r['status']==='confirmed' && $events[$occ[0]]['name']==='Training' && $events[$occ[1]]['name']==='Nur heute','Frühere Termine bleiben unverändert');
    $ok=true;foreach(array_slice($occ,2) as $id)$ok=$ok&&$events[$id]['name']==='Training neu'&&$events[$id]['location_name']==='Halle 2'&&$tzs($id)==='18:30'&&strtotime($events[$id]['end'])-strtotime($events[$id]['start'])===7200;
    $check($ok,'Alle folgenden erhalten Inhalt, neue Uhrzeit und Dauer an ihrem eigenen Datum');
    $n=count($log);$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$all);
    $check(count(array_filter(array_slice($log,$n),function($l){return $l[0]==='PATCH';}))===0,'Wiederholen überspringt bereits geänderte Termine');
    $check($wpdb->get_var("SELECT name FROM {$prefix}evg_events WHERE id=".(int)$occ[5])==='Training neu','Cache enthält die geänderte Serie');

    $patch_fail_after=1; $all['name']='Fehler';
    [$c,$r]=$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$all);
    $check($c===502 && $r['code']==='evg_edit_partial','Teilweise abgelehnte Serienänderung wird gemeldet');
    $patch_fail_after=null; $all['name']='Training neu';$api($users['trainer'],'PUT','/events/'.$occ[2].'/edit',$all);

    $ref=new ReflectionClassConstant('EVG_Event_Edits','BATCH');
    $long=$input; $long['request_id']=wp_generate_uuid4(); $long['name']='Lang'; $long['repeat']=['weekdays'=>['tuesday','wednesday','thursday','friday','saturday','sunday','monday'],'cycle'=>1,'end_date'=>$tue->modify('+60 days')->format('Y-m-d')];
    [$c,$r]=$api($users['trainer'],'POST','/event-creations',$long);
    $lid=null;foreach($intervals as $k=>$v)if($v['base']===(int)$r['event_id'])$lid=$k;
    $check($r['status']==='confirmed' && count($intervals[$lid]['events'])===61,'Tägliche Serie über 61 Tage');
    [$c,$lo]=$api($users['trainer'],'GET','/events/'.$r['event_id'].'/edit'); $le=$lo['input']; $le['name']='Lang neu'; $le['scope']='following';
    [$c,$p1]=$api($users['trainer'],'PUT','/events/'.$r['event_id'].'/edit',$le);
    $check($c===200 && $p1['status']==='partial' && $p1['remaining']===61-$ref->getValue(),'Große Serien werden in Teilschritten geändert');
    [$c,$p2]=$api($users['trainer'],'PUT','/events/'.$r['event_id'].'/edit',$le);
    $check($p2['status']==='confirmed' && $p2['remaining']===0,'Zweiter Schritt vervollständigt die Serie');
    $le['series_end_date']=$tue->modify('+9 days')->format('Y-m-d');
    [$c,$p3]=$api($users['trainer'],'PUT','/events/'.$r['event_id'].'/edit',$le);
    $check($c===200 && count($intervals[$lid]['events'])===10 && $p3['series_count']===10,'Serienende kürzen entfernt Folgetermine auch im Cache');
    $check((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$prefix}evg_events WHERE series_id=%d",$lid))===10,'Cache stimmt nach Kürzen');

    [$c]=$api($users['trainer'],'POST','/events/'.$occ[3].'/cancel');
    $events[$occ[3]]['cancellation_reversible']=true; // EasyVerein meldet das erst nach der Absage
    [$c,$o3]=$api($users['trainer'],'GET','/events/'.$occ[3].'/edit');
    $check($events[$occ[3]]['canceled']===true && $events[$occ[4]]['canceled']===false && $o3['can_uncancel']===true,'Einzelner Serientermin absagbar, Rücknahme angeboten');
    [$c]=$api($users['trainer'],'POST','/events/'.$occ[3].'/uncancel');
    $check($c===200 && $events[$occ[3]]['canceled']===false && (int)$wpdb->get_var("SELECT canceled FROM {$prefix}evg_events WHERE id=".(int)$occ[3])===0,'Absage zurückgenommen, auch im Cache');
    $check($api($users['trainer'],'DELETE','/events/'.$occ[3].'/edit')[0]===409,'Einzelne Serientermine werden nicht gelöscht');
    $check($api($users['member'],'POST','/events/'.$occ[3].'/series')[0]===403,'Mitglied kann Serie nicht beenden');
    $check($api($users['trainer'],'POST','/events/'.$occ[0].'/series')[1]['code']==='evg_edit_first','Am ersten Termin wird Löschen statt Beenden verlangt');
    [$c,$r]=$api($users['trainer'],'POST','/events/'.$occ[4].'/series');
    $check($c===200 && !isset($events[$occ[4]]) && !isset($events[$occ[5]]) && isset($events[$occ[3]]) && $r['series_count']===4,'Serie ab hier beendet: dieser und folgende entfernt');
    $check(!$wpdb->get_var("SELECT id FROM {$prefix}evg_events WHERE id=".(int)$occ[4]),'Beendete Termine auch aus dem Cache entfernt');
    [$c]=$api($users['trainer'],'DELETE','/events/'.$occ[1].'/series');
    $check($c===200 && !isset($intervals[$iid]) && !isset($events[$occ[0]]) && (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$prefix}evg_events WHERE series_id=%d",$iid))===0,'Ganze Serie gelöscht, in EasyVerein und Cache');
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_event_changes WHERE action IN ('update_all','end_series','delete_series','uncancel')")>=4,'Serienaktionen werden protokolliert');

    $single=$input; $single['request_id']=wp_generate_uuid4(); unset($single['repeat']); $single['name']='Einzeln';
    [$c,$r]=$api($users['trainer'],'POST','/event-creations',$single);
    $check($r['status']==='confirmed' && empty($events[(int)$r['event_id']]['interval']),'Einzeltermine funktionieren unverändert');
    $reject_interval=true; $rej=$input; $rej['request_id']=wp_generate_uuid4(); $rej['name']='Abgelehnt';
    [$c,$r]=$api($users['trainer'],'POST','/event-creations',$rej);
    $check($r['status']==='confirmed' && str_contains($r['message'],'Wiederholung hat EasyVerein aber nicht angenommen'),'Abgelehnte Serie meldet gespeicherten Einzeltermin klar');
} catch(Throwable $e){$fails++;WP_CLI::warning($e->getMessage().' @'.$e->getLine());}
finally {
    foreach($tables as $table)$wpdb->query("DROP TABLE IF EXISTS {$prefix}{$table}");
    $wpdb->prefix=$original;foreach($old as $key=>$value){if($value===null)delete_option($key);else update_option($key,$value,false);}
    require_once ABSPATH.'wp-admin/includes/user.php';foreach($users as $uid)wp_delete_user($uid);
}
if($fails)WP_CLI::error("{$fails} Fehler, {$checks} Prüfungen.");WP_CLI::success("{$checks} Prüfungen bestanden; Testtabellen/Konten entfernt.");
