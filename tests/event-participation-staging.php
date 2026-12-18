<?php
/** Isolierter Test der Zu-/Absagen. EasyVerein wird nachgebildet; keine echten Teilnahmen. */
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type()!=='staging') WP_CLI::error('Nur auf Staging ausführen.');
if (class_exists('EVG_Event_Participation')) WP_CLI::error('Mit --skip-plugins ausführen, damit exakt die Testquelle geladen wird.');
foreach (['class-evg-roles.php','class-evg-training-calendars.php','class-evg-events-sync.php','class-evg-event-writes.php','class-evg-event-reservations.php','class-evg-app-push.php','class-evg-event-chat.php','class-evg-event-participation.php'] as $file) require $args[0].'/'.$file;
class EVG_Plugin { public static function live_table_prefix(){ return 'evg'; } }
class EVG_Group_Requests { public static function can_receive_push(){ return false; } }
function evg_api_throttle() {}
function evg_debug_dir(){ return sys_get_temp_dir(); }
$mapping=[];
add_filter('pre_option_'.EVG_Training_Calendars::OPTION,function()use(&$mapping){return $mapping;});
add_filter('pre_option_evg_api_key',function(){return 'isolated-test-key';});
add_filter('pre_option_evg_events_calendar_filter',function(){return '';});
add_filter('pre_schedule_event',function($pre,$event){return $event->hook===EVG_App_Push::HOOK ? false : $pre;},10,2);
$parts=[]; $writes=0; $lose=false; $offline=false; $reject=false; $next=7000;
add_filter('pre_http_request',function($pre,$opts,$url)use(&$parts,&$writes,&$lose,&$offline,&$reject,&$next){
    $res=function($b,$c=200){return ['body'=>wp_json_encode($b),'response'=>['code'=>$c],'headers'=>[],'cookies'=>[]];};
    if (!str_contains($url,'/api/v3.0/participation')) return new WP_Error('blocked','Alle externen Aufrufe im Test blockiert.');
    $method=$opts['method']??'GET';
    if ($method==='GET') {
        if ($offline) return new WP_Error('offline','offline');
        parse_str(parse_url($url,PHP_URL_QUERY)??'',$q);
        $items=array_values(array_filter($parts,function($p)use($q){return !isset($q['participation_event']) || str_ends_with($p['participation_event'],'/event/'.$q['participation_event']);}));
        // wie EasyVerein: page=N, offset wird ignoriert
        $lim=(int)($q['limit']??100); $off=(max(1,(int)($q['page']??1))-1)*$lim;
        return $res(['results'=>array_slice($items,$off,$lim),'next'=>$off+$lim<count($items)?'more':null]);
    }
    $writes++;
    if ($reject) return $res(['error'=>'x'],400);
    $body=json_decode($opts['body'],true);
    if ($method==='POST') {
        $id=$next++;
        $parts[$id]=['id'=>$id,'participation_address'=>'https://easyverein.com/api/v3.0/contact-details/'.$body['participation_address'],
            'participation_event'=>'https://easyverein.com/api/v3.0/event/'.$body['participation_event'],'state'=>$body['state'],'show_name'=>$body['show_name'],'is_companion'=>false,'companion_name'=>'','description'=>$body['description']??''];
    } elseif ($method==='PATCH' && preg_match('#/participation/(\d+)$#',$url,$m)) $parts[(int)$m[1]]=array_merge($parts[(int)$m[1]],$body);
    return $lose ? new WP_Error('timeout','Antwort verloren') : $res(['ok'=>true],$method==='POST'?201:200);
},999,3);
global $wpdb; $original=$wpdb->prefix; $prefix=$original.'rsvptest_'.substr(md5(wp_generate_uuid4()),0,8).'_';
$tables=['evg_role_assignments','evg_departments','evg_department_groups','evg_department_heads','evg_calendars','evg_locations','evg_events','evg_event_writes','evg_member_groups','evg_groups','evg_members','evg_event_messages','evg_event_chat_subs','evg_event_participations','evg_app_devices','evg_app_push_jobs'];
$options=['evg_events_schema','evg_event_writes_schema','evg_event_chat_schema','evg_event_participation_schema','evg_app_push_schema'];$old=[];foreach($options as $key)$old[$key]=get_option($key,null);
$users=[];$checks=0;$fails=0;
$check=function($yes,$label)use(&$checks,&$fails){$checks++;if(!$yes)$fails++;WP_CLI::line(($yes?'ok ':'not ok ').$checks.' - '.$label);};
$api=function($uid,$method,$path,$body=null){wp_set_current_user($uid);$r=new WP_REST_Request($method,'/easyverein-go/v1'.$path);if($body!==null){$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));}$res=rest_do_request($r);return [$res->get_status(),$res->get_data()];};
$flush=function($id){delete_transient('evg_participation_'.$id);};
try {
    $wpdb->prefix=$prefix;
    $wpdb->query("CREATE TABLE {$prefix}evg_role_assignments (id bigint unsigned AUTO_INCREMENT PRIMARY KEY,wp_user_id bigint unsigned,role varchar(20),group_ev_id varchar(191),granted_by bigint unsigned DEFAULT 0,granted_at datetime,UNIQUE KEY urg(wp_user_id,role,group_ev_id))"); foreach(['departments'=>'id int unsigned AUTO_INCREMENT PRIMARY KEY,name varchar(100),active tinyint(1) DEFAULT 1','department_groups'=>'group_ev_id varchar(191) PRIMARY KEY,department_id int unsigned','department_heads'=>'department_id int unsigned,wp_user_id bigint unsigned,PRIMARY KEY(department_id,wp_user_id)'] as $rt=>$rd) $wpdb->query("CREATE TABLE {$prefix}evg_{$rt} ($rd)"); // Rollen (Rollen.md)

    $wpdb->query("CREATE TABLE {$prefix}evg_groups (group_id varchar(50) PRIMARY KEY,name varchar(255))");
    $wpdb->query("CREATE TABLE {$prefix}evg_member_groups (member_id varchar(50),group_id varchar(50))");
    $wpdb->query("CREATE TABLE {$prefix}evg_members (member_id varchar(50) PRIMARY KEY,first_name varchar(100),family_name varchar(100),contact_details varchar(255))");
    EVG_Events_Sync::ensure_tables(); EVG_Event_Writes::ensure_table(); EVG_App_Push::ensure_tables(true);
    foreach(['evg_event_chat_schema','evg_event_participation_schema'] as $o)delete_option($o);
    EVG_Event_Chat::ensure_tables(); EVG_Event_Participation::ensure_table();
    foreach(['a'=>'Anna','b'=>'Ben','c'=>'Clara','nocontact'=>'Nina','other'=>'Otto','creator'=>'Chris'] as $role=>$first){
        $id=wp_insert_user(['user_login'=>'rsvptest_'.$role.'_'.substr(md5($prefix),0,8),'user_pass'=>wp_generate_password(40),'role'=>'subscriber']);
        if(is_wp_error($id))throw new Exception('Testkonto fehlt.');$users[$role]=(int)$id;update_user_meta($id,'evg_member_id',(string)$id);
        $wpdb->insert($prefix.'evg_members',['member_id'=>(string)$id,'first_name'=>$first,'family_name'=>'Test','contact_details'=>$role==='nocontact'?'':'https://easyverein.com/api/v3.0/contact-details/'.(500+$id)]);
        $wpdb->insert($prefix.'evg_member_groups',['member_id'=>(string)$id,'group_id'=>$role==='other'?'102':'101']);
    }
    $contact=function($role)use(&$users){return 500+$users[$role];};
    $wpdb->insert($prefix.'evg_calendars',['id'=>11,'name'=>'Jugend','allowed_groups'=>'101','synced_at'=>current_time('mysql')]);
    $day=wp_date('Y-m-d',strtotime('+2 days')); $past=wp_date('Y-m-d',strtotime('-2 days'));
    $ev=function($id,$fields=[])use($wpdb,$prefix,$day){$wpdb->insert($prefix.'evg_events',array_merge(['id'=>$id,'name'=>'Termin '.$id,'calendar_id'=>11,'start_dt'=>$day.' 18:00:00','end_dt'=>$day.' 20:00:00','is_public'=>0,'access_level'=>1,'synced_at'=>current_time('mysql')],$fields));};
    $ev(601,['max_participants'=>2]); $ev(602,['access_level'=>0]); $ev(603,['start_dt'=>$past.' 18:00:00','end_dt'=>$past.' 20:00:00']);
    $ev(604,['participation_end'=>wp_date('Y-m-d H:i:s',strtotime('-1 hour'))]); $ev(605,['canceled'=>1]); $ev(606);
    $wpdb->insert($prefix.'evg_event_writes',['request_id'=>wp_generate_uuid4(),'user_id'=>$users['creator'],'payload_hash'=>'x','payload'=>'{}','status'=>'confirmed','event_id'=>601,'message'=>'','created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')]);
    $rsvp=new EVG_Event_Participation();$rsvp->routes();$push=new EVG_App_Push();$push->routes();
    $api($users['creator'],'POST','/push-devices',['installation_id'=>wp_generate_uuid4(),'secret'=>str_repeat('e',64),'token'=>'ExponentPushToken[rsvptest_creator]','platform'=>'android','project_id'=>EVG_App_Push::PROJECT_ID]);

    [$code,$r]=$api($users['a'],'GET','/events/601/participation');
    $check($code===200 && $r['available'] && $r['can_respond'] && $r['my_state']===null && $r['max']===2,'Gruppenmitglied sieht offene Zu-/Absage');
    $check($api($users['other'],'GET','/events/601/participation')[0]===403,'Andere Gruppe hat keinen Zugriff');
    $check($api($users['other'],'PUT','/events/601/participation',['state'=>1])[0]===403 && $writes===0,'Andere Gruppe kann nicht antworten');
    [$code,$r]=$api($users['a'],'PUT','/events/601/participation',['state'=>1]);
    $p=array_values($parts)[0]??[];
    $check($code===200 && $r['my_state']===1 && $r['counts']['yes']===1 && $writes===1 && str_ends_with($p['participation_address'],'/'.$contact('a')) && $p['show_name']===true,'Zusage wird als EasyVerein-Teilnahme des eigenen Kontakts angelegt');
    $check(count(array_filter($r['people'],function($x){return $x['own'] && $x['name']==='Ich';}))===1,'Eigene Antwort ist markiert');
    $api($users['a'],'PUT','/events/601/participation',['state'=>1]);
    $check($writes===1 && count($parts)===1,'Gleiche Antwort erzeugt keinen weiteren Schreibzugriff');
    $api($users['a'],'PUT','/events/601/participation',['state'=>2]);
    $check($writes===2 && count($parts)===1 && array_values($parts)[0]['state']===2,'Änderung aktualisiert die bestehende Teilnahme statt eine neue anzulegen');
    $check($api($users['a'],'PUT','/events/601/participation',['state'=>3])[0]===400 && $api($users['a'],'PUT','/events/601/participation',['state'=>'1'])[0]===400,'Nur Kommt/Vielleicht/Kommt nicht als Ganzzahl erlaubt');
    $check($api($users['nocontact'],'PUT','/events/601/participation',['state'=>1])[0]===409,'Ohne Kontaktdaten keine Antwort');
    $api($users['c'],'PUT','/events/606/participation',['state'=>2]);
    $check(EVG_Event_Chat::subscribed(606,$users['c'])===false,'Vielleicht abonniert die Unterhaltung nicht');
    $api($users['a'],'PUT','/events/601/participation',['state'=>1]);
    $check(EVG_Event_Chat::subscribed(601,$users['a']),'Zusage folgt der Termin-Unterhaltung');
    $jobs=$wpdb->get_results("SELECT * FROM {$prefix}evg_app_push_jobs",ARRAY_A);
    $payload=json_decode($jobs[0]['payload']??'{}',true);
    $check(count($jobs)===3 && (int)$jobs[0]['user_id']===$users['creator'] && $payload['body']==='Anna Test: Kommt' && $payload['data']['feature']==='event-rsvp','Ersteller erhält pro Änderung einen Push mit Name und Antwort');
    $api($users['b'],'PUT','/events/601/participation',['state'=>1]);
    [$code,$r]=$api($users['c'],'PUT','/events/601/participation',['state'=>1]);
    $check($code===409 && $r['code']==='evg_rsvp_full','Ausgebuchte Termine nehmen keine weitere Zusage an');
    $check($api($users['c'],'PUT','/events/601/participation',['state'=>0])[0]===200,'Absage ist trotz Ausbuchung möglich');
    $check($api($users['a'],'PUT','/events/601/participation',['state'=>1])[0]===200,'Bestehende Zusage bleibt bei Ausbuchung bestätigbar');
    $parts[9999]=['id'=>9999,'participation_address'=>'https://easyverein.com/api/v3.0/contact-details/'.$contact('c'),'participation_event'=>'https://easyverein.com/api/v3.0/event/601','state'=>1,'show_name'=>false,'is_companion'=>true,'companion_name'=>'Gast'];
    $wpdb->update($prefix.'evg_members',['contact_details'=>''],['member_id'=>(string)$users['b']]);
    $parts[array_keys(array_filter($parts,function($p)use($contact){return str_ends_with($p['participation_address'],'/'.$contact('b'));}))[0]]['show_name']=false;
    $flush(601);[$code,$r]=$api($users['c'],'GET','/events/601/participation');
    $names=array_column($r['people'],'name');
    $check(in_array('Anna Test',$names,true) && in_array('Name verborgen',$names,true) && in_array('Begleitung',$names,true) && !in_array('Gast',$names,true),'Namen nur bei Freigabe, Begleitungen anonym');
    $check($r['my_state']===0,'Begleitperson wird nicht als eigene Antwort gewertet');

    // Grund der Absage: nur für die Person selbst, Übungsleiter des Kalenders und Administratoren
    $wpdb->insert($prefix.'evg_groups',['group_id'=>'101','name'=>'[testsuite] 101']);
    $mapping=['101'=>['11']]; $wpdb->insert(EVG_Roles::t(),['wp_user_id'=>$users['creator'],'role'=>'trainer','group_ev_id'=>'101','granted_at'=>current_time('mysql')]);
    $admin=wp_insert_user(['user_login'=>'rsvptest_admin_'.substr(md5($prefix),0,8),'user_pass'=>wp_generate_password(40),'role'=>'administrator']); $users['admin']=(int)$admin;
    $ev(607);
    foreach(['creator','b'] as $who) $wpdb->insert($prefix.'evg_event_writes',['request_id'=>wp_generate_uuid4(),'user_id'=>$users[$who],'payload_hash'=>'x','payload'=>'{}','status'=>'confirmed','event_id'=>607,'message'=>'','created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')]);
    $api($users['b'],'POST','/push-devices',['installation_id'=>wp_generate_uuid4(),'secret'=>str_repeat('f',64),'token'=>'ExponentPushToken[rsvptest_b]','platform'=>'android','project_id'=>EVG_App_Push::PROJECT_ID]);
    $wpdb->query("DELETE FROM {$prefix}evg_app_push_jobs");
    $check($api($users['a'],'PUT','/events/607/participation',['state'=>0,'comment'=>str_repeat('x',301)])[0]===400,'Zu langer Grund wird abgewiesen');
    [$code,$r]=$api($users['a'],'PUT','/events/607/participation',['state'=>0,'comment'=>'  krank ']);
    $mine=array_values(array_filter($parts,function($p)use($contact){return str_ends_with($p['participation_event'],'/607') && str_ends_with($p['participation_address'],'/'.$contact('a'));}))[0]??[];
    $check($code===200 && ($mine['description']??null)==='krank' && $r['my_comment']==='krank','Grund wird in EasyVerein (description) gespeichert');
    $own=array_values(array_filter($r['people'],function($x){return $x['own'];}))[0];
    $check(($own['comment']??null)==='krank','Eigene Antwort zeigt den eigenen Grund');
    $flush(607);[$code,$r]=$api($users['c'],'GET','/events/607/participation');
    $check($code===200 && $r['can_see_comments']===false && !in_array('comment',array_merge(...array_map('array_keys',$r['people'])),true),'Andere Mitglieder bekommen keinen Grund geliefert');
    [$code,$r]=$api($users['creator'],'GET','/events/607/participation');
    $check($r['can_see_comments']===true && in_array('krank',array_column($r['people'],'comment'),true),'Übungsleiter des Kalenders sieht den Grund');
    [$code,$r]=$api($users['admin'],'GET','/events/607/participation');
    $check($r['can_see_comments']===true && in_array('krank',array_column($r['people'],'comment'),true),'Administratoren sehen den Grund');
    $mapping=['101'=>['12']];
    $check($api($users['creator'],'GET','/events/607/participation')[1]['can_see_comments']===false,'Übungsleiter anderer Kalender sehen keinen Grund');
    $mapping=['101'=>['11']];
    $bodies=[];foreach($wpdb->get_results("SELECT user_id,payload FROM {$prefix}evg_app_push_jobs",ARRAY_A) as $j)$bodies[(int)$j['user_id']]=json_decode($j['payload'],true)['body'];
    $check(($bodies[$users['creator']]??'')==='Anna Test: Kommt nicht – krank' && ($bodies[$users['b']]??'')==='Anna Test: Kommt nicht','Push mit Grund nur an Berechtigte, sonst ohne');
    $before=$writes;$api($users['a'],'PUT','/events/607/participation',['state'=>0,'comment'=>'krank']);
    $check($writes===$before,'Unveränderter Grund schreibt nichts');
    $api($users['a'],'PUT','/events/607/participation',['state'=>0,'comment'=>'krank, Fieber']);
    $check($writes===$before+1 && $parts[$mine['id']]['description']==='krank, Fieber','Nur geänderter Grund wird übernommen');
    // Mehr als eine Seite Antworten: alle werden gelesen
    [$c,$r0]=$api($users['a'],'GET','/events/601/participation'); $base_yes=$r0['counts']['yes'];
    for($k=0;$k<150;$k++){ $pid=20000+$k; $parts[$pid]=['id'=>$pid,'participation_address'=>'https://easyverein.com/api/v3.0/contact-details/'.(700000+$k),'participation_event'=>'https://easyverein.com/api/v3.0/event/601','state'=>1,'show_name'=>false,'is_companion'=>false,'companion_name'=>'','description'=>'']; }
    $flush(601); [$c,$r1]=$api($users['a'],'GET','/events/601/participation');
    $check($c===200 && $r1['counts']['yes']===$base_yes+150,'Über 100 Antworten werden seitenweise vollständig gelesen');
    $api($users['a'],'PUT','/events/607/participation',['state'=>2]);
    $check($parts[$mine['id']]['state']===2 && $parts[$mine['id']]['description']==='krank, Fieber','Ältere App ohne Grund lässt ihn unverändert');
    $api($users['a'],'PUT','/events/607/participation',['state'=>1,'comment'=>'']);
    $check($parts[$mine['id']]['state']===1 && $parts[$mine['id']]['description']==='','Zusage mit leerem Grund entfernt ihn');
    $mapping=[];

    foreach([602=>'keine Zu- oder Absagen',603=>'Vergangenheit',604=>'Anmeldezeitraum',605=>'abgesagt'] as $id=>$text){
        $before=$writes;[$code,$r]=$api($users['a'],'PUT','/events/'.$id.'/participation',['state'=>1]);
        $check($code===409 && str_contains($r['message'],$text) && $writes===$before,'Gesperrt: '.$text);
    }
    $check($api($users['a'],'GET','/events/602/participation')[1]['available']===false,'Gesperrte Termine melden available=false');

    $offline=true;$before=$writes;[$code,$r]=$api($users['a'],'PUT','/events/606/participation',['state'=>1]);
    $check($code===503 && $writes===$before,'Ohne Vorab-Lesen wird nicht geschrieben');
    $flush(601);[$code,$r]=$api($users['a'],'GET','/events/601/participation');
    $check($code===200 && $r['stale']===true && $r['counts']['yes']>=1,'Bei Ausfall wird der letzte Stand als veraltet geliefert');
    $offline=false;$lose=true;[$code,$r]=$api($users['a'],'PUT','/events/606/participation',['state'=>1]);
    $check($code===200 && $r['my_state']===1,'Verlorene Antwort wird durch Rücklesen bestätigt');
    $count=count($parts);$api($users['a'],'PUT','/events/606/participation',['state'=>1]);
    $check(count($parts)===$count,'Wiederholung nach verlorener Antwort erzeugt keine Dublette');
    $lose=false;$reject=true;[$code,$r]=$api($users['c'],'PUT','/events/606/participation',['state'=>1]);
    $check($code===502,'EasyVerein-Ablehnung wird gemeldet');
    $reject=false;
    $wpdb->query("UPDATE {$prefix}evg_app_push_jobs SET available_at='2000-01-01 00:00:00'");
    $wpdb->query("DELETE FROM {$prefix}evg_app_push_jobs WHERE user_id=".(int)$users['b']); // b bleibt Gruppenmitglied
    $wpdb->query("DELETE FROM {$prefix}evg_member_groups WHERE member_id='".(int)$users['creator']."'");
    $wpdb->delete(EVG_Roles::t(),['wp_user_id'=>$users['creator']]); // geleitete Gruppen geben ebenfalls Sicht (Rollen.md)
    EVG_App_Push::work();
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_app_push_jobs WHERE status='done'")===(int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_app_push_jobs"),'Ohne Gruppenzugehörigkeit und Leitung wird kein wartender Push mehr zugestellt');
} catch(Throwable $e){$fails++;WP_CLI::warning($e->getMessage().' @'.$e->getLine());}
finally {
    foreach([601,602,603,604,605,606,607] as $id)delete_transient('evg_participation_'.$id);
    foreach($tables as $table)$wpdb->query("DROP TABLE IF EXISTS {$prefix}{$table}");
    $wpdb->prefix=$original;foreach($old as $key=>$value){if($value===null)delete_option($key);else update_option($key,$value,false);}
    require_once ABSPATH.'wp-admin/includes/user.php';foreach($users as $uid)wp_delete_user($uid);
}
if($fails)WP_CLI::error("{$fails} Fehler, {$checks} Prüfungen.");WP_CLI::success("{$checks} Prüfungen bestanden; Testtabellen/Konten entfernt.");
