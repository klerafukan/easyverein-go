<?php
/** Isolierter Test für Bearbeiten, Absagen und Löschen. EasyVerein wird nachgebildet. */
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type()!=='staging') WP_CLI::error('Nur auf Staging ausführen.');
if (class_exists('EVG_Event_Edits')) WP_CLI::error('Mit --skip-plugins ausführen, damit exakt die Testquelle geladen wird.');
foreach (['class-evg-roles.php','class-evg-training-calendars.php','class-evg-events-sync.php','class-evg-event-writes.php','class-evg-event-reservations.php','class-evg-app-push.php','class-evg-event-chat.php','class-evg-event-edits.php'] as $file) require $args[0].'/'.$file;
class EVG_Plugin { public static function live_table_prefix(){ return 'evg'; } }
class EVG_Group_Requests { public static function can_receive_push(){ return false; } }
function evg_api_throttle() {}
function evg_debug_dir(){ return sys_get_temp_dir(); }
$mapping=[];
add_filter('pre_option_'.EVG_Training_Calendars::OPTION,function()use(&$mapping){return $mapping;});
add_filter('pre_option_evg_api_key',function(){return 'isolated-test-key';});
add_filter('pre_option_evg_events_calendar_filter',function(){return '';});
add_filter('pre_schedule_event',function($pre,$event){return $event->hook===EVG_App_Push::HOOK ? false : $pre;},10,2);
$remote=[]; $writes=[]; $ignore=false; $reject=false; $offline=false;
add_filter('pre_http_request',function($pre,$opts,$url)use(&$remote,&$writes,&$ignore,&$reject,&$offline){
    $res=function($b,$c=200){return ['body'=>wp_json_encode($b),'response'=>['code'=>$c],'headers'=>[],'cookies'=>[]];};
    // Reservierungsabfragen: in diesem Test gibt es keine (eigener Test: event-reservations-staging.php).
    if (str_ends_with(parse_url($url,PHP_URL_PATH),'/api/v3.0/event') && ($opts['method']??'GET')==='GET') { if ($offline) return new WP_Error('offline','offline'); return $res(['results'=>[],'next'=>null]); }
    if (!preg_match('#/api/v3\.0/event/(\d+)$#',parse_url($url,PHP_URL_PATH),$m)) return new WP_Error('blocked','Alle externen Aufrufe im Test blockiert.');
    $id=(int)$m[1]; $method=$opts['method']??'GET';
    if ($method==='GET') { if ($offline) return new WP_Error('offline','offline'); return isset($remote[$id]) ? $res($remote[$id]) : $res(['detail'=>'not found'],404); }
    $writes[]=[$method,$id,json_decode($opts['body']??'null',true)];
    if ($reject) return $res(['error'=>'x'],400);
    if (!$ignore) { if ($method==='DELETE') unset($remote[$id]); else $remote[$id]=array_merge($remote[$id],json_decode($opts['body'],true)); }
    return $res($method==='DELETE'?null:$remote[$id]??[],$method==='DELETE'?204:200);
},999,3);
global $wpdb; $original=$wpdb->prefix; $prefix=$original.'edtest_'.substr(md5(wp_generate_uuid4()),0,8).'_';
$tables=['evg_role_assignments','evg_departments','evg_department_groups','evg_department_heads','evg_calendars','evg_locations','evg_events','evg_event_writes','evg_member_groups','evg_groups','evg_members','evg_event_messages','evg_event_chat_subs','evg_event_changes','evg_app_devices','evg_app_push_jobs'];
$options=['evg_events_schema','evg_event_writes_schema','evg_event_chat_schema','evg_event_changes_schema','evg_app_push_schema'];$old=[];foreach($options as $key)$old[$key]=get_option($key,null);
$users=[];$checks=0;$fails=0;
$check=function($yes,$label)use(&$checks,&$fails){$checks++;if(!$yes)$fails++;WP_CLI::line(($yes?'ok ':'not ok ').$checks.' - '.$label);};
$api=function($uid,$method,$path,$body=null){wp_set_current_user($uid);$r=new WP_REST_Request($method,'/easyverein-go/v1'.$path);if($body!==null){$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));}$res=rest_do_request($r);return [$res->get_status(),$res->get_data()];};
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
    foreach(['trainer','member','admin'] as $role){
        $id=wp_insert_user(['user_login'=>'edtest_'.$role.'_'.substr(md5($prefix),0,8),'user_pass'=>wp_generate_password(40),'role'=>$role==='admin'?'administrator':'subscriber']);
        if(is_wp_error($id))throw new Exception('Testkonto fehlt.');$users[$role]=(int)$id;update_user_meta($id,'evg_member_id',(string)$id);
        $wpdb->insert($prefix.'evg_member_groups',['member_id'=>(string)$id,'group_id'=>'101']);
    }
    $wpdb->insert(EVG_Roles::t(),['wp_user_id'=>$users['trainer'],'role'=>'trainer','group_ev_id'=>'101','granted_at'=>current_time('mysql')]);
    foreach([11=>'101',12=>'101'] as $cal=>$g)$wpdb->insert($prefix.'evg_calendars',['id'=>$cal,'name'=>'Kal '.$cal,'allowed_groups'=>$g,'synced_at'=>current_time('mysql')]);
    $mapping=['101'=>['11']];
    $day=wp_date('Y-m-d',strtotime('+3 days')); $past=wp_date('Y-m-d',strtotime('-3 days'));
    $tz=wp_timezone();$iso=function($d,$t)use($tz){return (new DateTimeImmutable($d.' '.$t,$tz))->format(DateTimeInterface::ATOM);};
    $mk=function($id,$cal,$extra=[])use(&$remote,$iso,$day){$remote[$id]=array_merge(['id'=>$id,'name'=>'Termin '.$id,'calendar'=>$cal?'https://easyverein.com/api/v3.0/calendar/'.$cal:null,'start'=>$iso($day,'18:00'),'end'=>$iso($day,'19:30'),'all_day'=>false,'description'=>'<p>Alt</p>','location_name'=>'Halle','access'=>0,'is_public'=>false,'canceled'=>false,'cancellation_reversible'=>false,'is_locked'=>false,'is_reservation'=>false,'interval'=>null],$extra);(new EVG_Events_Sync())->store_event($remote[$id]);};
    $mk(701,11);$mk(702,12);$mk(703,11,['interval'=>'https://easyverein.com/api/v3.0/interval/5']);$mk(708,0,['interval'=>'https://easyverein.com/api/v3.0/interval/6']);
    $mk(704,11,['is_locked'=>true]);$mk(705,11,['start'=>$iso($past,'18:00'),'end'=>$iso($past,'19:00')]);$mk(706,11);$mk(707,11);
    $edits=new EVG_Event_Edits();$edits->routes();(new EVG_App_Push())->routes();(new EVG_Event_Chat())->routes();
    $api($users['member'],'POST','/push-devices',['installation_id'=>wp_generate_uuid4(),'secret'=>str_repeat('f',64),'token'=>'ExponentPushToken[edtest_member]','platform'=>'android','project_id'=>EVG_App_Push::PROJECT_ID]);
    $api($users['member'],'PUT','/events/701/chat/subscription',['subscribed'=>true]);

    [$code,$r]=$api($users['trainer'],'GET','/events/701/edit');
    $check($code===200 && $r['editable'] && $r['input']['name']==='Termin 701' && $r['input']['start']===$day.'T18:00:00' && $r['input']['description']==='Alt' && $r['input']['participation']===false,'Trainer erhält aktuelle Werte zum Bearbeiten in Ortszeit');
    $check($api($users['member'],'GET','/events/701/edit')[0]===403,'Mitglied ohne Schreibrecht darf nicht bearbeiten');
    $check($api($users['trainer'],'GET','/events/702/edit')[0]===403,'Kalender ohne Trainer-Zuordnung ist gesperrt');
    $check($api($users['admin'],'GET','/events/702/edit')[0]===200,'Administratoren dürfen alle Kalender bearbeiten');
    [$c,$so]=$api($users['trainer'],'GET','/events/703/edit');
    $check($so['editable']===true && $so['series']['interval_id']===5 && $so['can_delete']===false,'Serientermine sind bearbeitbar, aber nicht einzeln löschbar');
    $check($api($users['trainer'],'GET','/events/708/edit')[0]===403 && $api($users['admin'],'GET','/events/708/edit')[1]['editable']===true,'Termine ohne Kalender nur durch Administratoren');
    $check($api($users['trainer'],'GET','/events/704/edit')[1]['editable']===false,'Gesperrte Termine sind gesperrt');
    $check(str_contains((string)$api($users['trainer'],'GET','/events/705/edit')[1]['reason'],'Vergangene'),'Vergangene Termine sind gesperrt');

    $input=$r['input'];$input['name']='Training neu';$input['start']=$day.'T18:30:00';$input['end']=$day.'T20:00:00';$input['participation']=true;$input['calendar_id']='12';
    [$code,$res]=$api($users['trainer'],'PUT','/events/701/edit',$input);
    $patch=end($writes)[2];
    $check($code===200 && $patch['name']==='Training neu' && $patch['access']===1 && !isset($patch['calendar']) && !isset($patch['is_public']),'Änderung sendet nur erlaubte Felder, Kalender bleibt');
    $row=$wpdb->get_row("SELECT * FROM {$prefix}evg_events WHERE id=701",ARRAY_A);
    $check($row['name']==='Training neu' && $row['start_dt']===$day.' 18:30:00' && (int)$row['calendar_id']===11 && (int)$row['access_level']===1,'Cache übernimmt den zurückgelesenen Stand');
    $job=$wpdb->get_row("SELECT * FROM {$prefix}evg_app_push_jobs",ARRAY_A);$p=json_decode($job['payload']??'{}',true);
    $check($job && (int)$job['user_id']===$users['member'] && str_starts_with($p['body'],'Termin verschoben') && $p['data']['feature']==='event-change','Folgende erhalten Push zur Verschiebung, der Bearbeiter nicht');
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_event_changes WHERE event_id=701 AND action='update' AND status='confirmed'")===1,'Änderung wird protokolliert');
    $bad=$input;$bad['end']=$day.'T17:00:00';$n=count($writes);
    $check($api($users['trainer'],'PUT','/events/701/edit',$bad)[0]===400 && count($writes)===$n,'Ungültige Zeiten werden vor EasyVerein abgewiesen');
    $check($api($users['trainer'],'PUT','/events/703/edit',array_merge($input,['scope'=>'one']))[0]===200 && $remote[703]['name']==='Training neu' && $remote[706]['name']==='Termin 706','Einzelner Serientermin wird nur für sich geändert');
    $check($api($users['trainer'],'PUT','/events/703/edit',array_merge($input,['scope'=>'alle']))[0]===400,'Unbekannter Umfang wird abgewiesen');$n=count($writes);
    $ignore=true;[$code]=$api($users['trainer'],'PUT','/events/706/edit',array_merge($input,['name'=>'Ignoriert']));
    $check($code===503 && $wpdb->get_var("SELECT status FROM {$prefix}evg_event_changes WHERE event_id=706")==='uncertain','Nicht übernommene Änderung wird nicht als Erfolg gemeldet');
    $ignore=false;$reject=true;
    $check($api($users['trainer'],'PUT','/events/706/edit',$input)[0]===502,'EasyVerein-Ablehnung wird gemeldet');
    $reject=false;$offline=true;$n=count($writes);
    $check($api($users['trainer'],'PUT','/events/706/edit',$input)[0]===503 && count($writes)===$n,'Ohne frisches Lesen wird nicht geschrieben');
    $offline=false;

    $wpdb->query("DELETE FROM {$prefix}evg_app_push_jobs");
    [$code,$res]=$api($users['trainer'],'POST','/events/701/cancel');
    $check($code===200 && $remote[701]['canceled']===true && (int)$wpdb->get_var("SELECT canceled FROM {$prefix}evg_events WHERE id=701")===1,'Absage wird gesetzt und in den Cache übernommen');
    $check(str_contains(json_decode($wpdb->get_var("SELECT payload FROM {$prefix}evg_app_push_jobs"),true)['body'],'abgesagt'),'Folgende erhalten Push zur Absage');
    $check($api($users['trainer'],'POST','/events/701/cancel')[0]===409,'Bereits abgesagt wird erkannt');
    $check($api($users['member'],'DELETE','/events/707/edit')[0]===403 && isset($remote[707]),'Mitglied kann nicht löschen');
    $check($api($users['trainer'],'DELETE','/events/703/edit')[0]===409,'Serientermin kann nicht gelöscht werden');
    $wpdb->query("DELETE FROM {$prefix}evg_app_push_jobs");
    $api($users['member'],'PUT','/events/707/chat/subscription',['subscribed'=>true]);
    [$code]=$api($users['trainer'],'DELETE','/events/707/edit');
    $check($code===200 && !isset($remote[707]) && !$wpdb->get_var("SELECT id FROM {$prefix}evg_events WHERE id=707"),'Löschen entfernt Termin in EasyVerein und Cache');
    $job=$wpdb->get_row("SELECT * FROM {$prefix}evg_app_push_jobs",ARRAY_A);
    $check($job && json_decode($job['payload'],true)['data']['feature']==='event-deleted','Folgende erhalten Push zur Löschung');
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_event_changes WHERE event_id=707 AND action='delete' AND status='confirmed'")===1,'Löschung wird mit Titel protokolliert');
    $ignore=true;
    $check($api($users['trainer'],'DELETE','/events/706/edit')[0]===503 && $wpdb->get_var("SELECT id FROM {$prefix}evg_events WHERE id=706"),'Nicht bestätigtes Löschen lässt den Cache unverändert');
    $ignore=false;
    $mapping=[];
    $check($api($users['trainer'],'GET','/events/706/edit')[0]===403,'Entzogene Zuordnung sperrt sofort');
} catch(Throwable $e){$fails++;WP_CLI::warning($e->getMessage().' @'.$e->getLine());}
finally {
    foreach($tables as $table)$wpdb->query("DROP TABLE IF EXISTS {$prefix}{$table}");
    $wpdb->prefix=$original;foreach($old as $key=>$value){if($value===null)delete_option($key);else update_option($key,$value,false);}
    require_once ABSPATH.'wp-admin/includes/user.php';foreach($users as $uid)wp_delete_user($uid);
}
if($fails)WP_CLI::error("{$fails} Fehler, {$checks} Prüfungen.");WP_CLI::success("{$checks} Prüfungen bestanden; Testtabellen/Konten entfernt.");
