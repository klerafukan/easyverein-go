<?php
/** Isolierter Test des Termin-Chats: eigene Tabellen/Konten, externe Aufrufe abgefangen. */
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type()!=='staging') WP_CLI::error('Nur auf Staging ausführen.');
if (class_exists('EVG_Event_Chat')) WP_CLI::error('Mit --skip-plugins ausführen, damit exakt die Testquelle geladen wird.');
foreach (['class-evg-roles.php','class-evg-training-calendars.php','class-evg-events-sync.php','class-evg-event-writes.php','class-evg-event-reservations.php','class-evg-app-push.php','class-evg-event-chat.php','class-evg-chat-moderation.php'] as $file) require $args[0].'/'.$file;
class EVG_Plugin { public static function live_table_prefix(){ return 'evg'; } }
class EVG_Group_Requests { public static function can_receive_push(){ return false; } }
function evg_api_throttle() {}
function evg_debug_dir(){ return sys_get_temp_dir(); }
$test_mapping=[];
add_filter('pre_option_'.EVG_Training_Calendars::OPTION,function()use(&$test_mapping){return $test_mapping;});
add_filter('pre_schedule_event',function($pre,$event){return $event->hook===EVG_App_Push::HOOK ? false : $pre;},10,2);
$sent=[];
add_filter('pre_http_request',function($pre,$opts,$url)use(&$sent){
    if ($url==='https://exp.host/--/api/v2/push/send') {$sent[]=json_decode($opts['body'],true);return ['body'=>wp_json_encode(['data'=>['status'=>'ok','id'=>'t'.count($sent)]]),'response'=>['code'=>200],'headers'=>[],'cookies'=>[]];}
    return new WP_Error('blocked','Alle externen Aufrufe im Test blockiert.');
},999,3);
$mails=[];add_filter('pre_wp_mail',function($pre,$mail)use(&$mails){$mails[]=$mail;return true;},999,2);
add_filter('pre_option_'.EVG_Chat_Moderation::WORDS_OPTION,function(){return "Testwort\nzwei  Worte";});
global $wpdb; $original=$wpdb->prefix; $prefix=$original.'chtest_'.substr(md5(wp_generate_uuid4()),0,8).'_';
$tables=['evg_role_assignments','evg_departments','evg_department_groups','evg_department_heads','evg_calendars','evg_locations','evg_events','evg_event_writes','evg_member_groups','evg_groups','evg_members','evg_event_messages','evg_event_chat_subs','evg_event_chat_reports','evg_event_chat_blocks','evg_app_devices','evg_app_push_jobs'];
$options=['evg_events_schema','evg_event_writes_schema','evg_event_chat_schema','evg_app_push_schema','evg_chat_moderation_schema'];$old=[];foreach($options as $key)$old[$key]=get_option($key,null);
$users=[];$checks=0;$fails=0;
$check=function($yes,$label)use(&$checks,&$fails){$checks++;if(!$yes)$fails++;WP_CLI::line(($yes?'ok ':'not ok ').$checks.' - '.$label);};
$api=function($uid,$method,$path,$body=null){wp_set_current_user($uid);$q=[];if(str_contains($path,'?')){[$path,$qs]=explode('?',$path,2);parse_str($qs,$q);}$r=new WP_REST_Request($method,'/easyverein-go/v1'.$path);$r->set_query_params($q);if($body!==null){$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode($body));}$res=rest_do_request($r);return [$res->get_status(),$res->get_data()];};
$msg=function($text){return ['client_id'=>wp_generate_uuid4(),'body'=>$text];};
try {
    $wpdb->prefix=$prefix;
    $wpdb->query("CREATE TABLE {$prefix}evg_role_assignments (id bigint unsigned AUTO_INCREMENT PRIMARY KEY,wp_user_id bigint unsigned,role varchar(20),group_ev_id varchar(191),granted_by bigint unsigned DEFAULT 0,granted_at datetime,UNIQUE KEY urg(wp_user_id,role,group_ev_id))"); foreach(['departments'=>'id int unsigned AUTO_INCREMENT PRIMARY KEY,name varchar(100),active tinyint(1) DEFAULT 1','department_groups'=>'group_ev_id varchar(191) PRIMARY KEY,department_id int unsigned','department_heads'=>'department_id int unsigned,wp_user_id bigint unsigned,PRIMARY KEY(department_id,wp_user_id)'] as $rt=>$rd) $wpdb->query("CREATE TABLE {$prefix}evg_{$rt} ($rd)"); // Rollen (Rollen.md)

    $wpdb->query("CREATE TABLE {$prefix}evg_groups (group_id varchar(50) PRIMARY KEY,name varchar(255))");
    foreach(['101','102','103'] as $g)$wpdb->insert($prefix.'evg_groups',['group_id'=>$g,'name'=>'[testsuite] '.$g]);
    $wpdb->query("CREATE TABLE {$prefix}evg_member_groups (member_id varchar(50),group_id varchar(50))");
    $wpdb->query("CREATE TABLE {$prefix}evg_members (member_id varchar(50) PRIMARY KEY,first_name varchar(100),family_name varchar(100))");
    EVG_Events_Sync::ensure_tables(); EVG_Event_Writes::ensure_table(); EVG_App_Push::ensure_tables(true);
    delete_option('evg_event_chat_schema'); EVG_Event_Chat::ensure_tables(); delete_option('evg_chat_moderation_schema'); EVG_Chat_Moderation::ensure_tables();
    foreach(['member','member2','trainer','other','unlinked','admin'] as $role){
        $id=wp_insert_user(['user_login'=>'chtest_'.$role.'_'.substr(md5($prefix),0,8),'user_pass'=>wp_generate_password(40),'role'=>$role==='admin'?'administrator':'subscriber','display_name'=>'Konto '.$role]);
        if(is_wp_error($id))throw new Exception('Testkonto fehlt.');$users[$role]=(int)$id;
        if($role!=='unlinked')update_user_meta($id,'evg_member_id',(string)$id);
    }
    $wpdb->insert($prefix.'evg_members',['member_id'=>(string)$users['member'],'first_name'=>'Erika','family_name'=>'Muster']);
    foreach(['member'=>'101','member2'=>'101','trainer'=>'103','other'=>'102','unlinked'=>'101'] as $role=>$g)$wpdb->insert($prefix.'evg_member_groups',['member_id'=>(string)$users[$role],'group_id'=>$g]);
    $wpdb->insert($prefix.'evg_calendars',['id'=>11,'name'=>'Jugend','allowed_groups'=>'101','synced_at'=>current_time('mysql')]);
    $wpdb->insert($prefix.'evg_calendars',['id'=>13,'name'=>'Verein','allowed_groups'=>'','synced_at'=>current_time('mysql')]);
    $day=wp_date('Y-m-d',strtotime('+2 days'));
    foreach([[501,11,'Jugendtraining',0],[502,13,'Vereinsfest',1],[503,13,'Trainingslager',0]] as [$id,$cal,$name,$public])
        $wpdb->insert($prefix.'evg_events',['id'=>$id,'name'=>$name,'calendar_id'=>$cal,'start_dt'=>$day.' 18:00:00','is_public'=>$public,'synced_at'=>current_time('mysql')]);
    $push=new EVG_App_Push();$push->routes();$chat=new EVG_Event_Chat();$chat->routes();$moderation=new EVG_Chat_Moderation();$moderation->routes();

    [$code,$r]=$api($users['member'],'GET','/events/501/chat');
    $check($code===200 && $r['messages']===[] && $r['subscribed']===false,'Gruppenmitglied öffnet leere Unterhaltung');
    $check($api($users['other'],'GET','/events/501/chat')[0]===403,'Mitglied einer anderen Gruppe hat keinen Zugriff');
    $check($api($users['unlinked'],'GET','/events/501/chat')[0]===403,'Konto ohne Mitgliedsverknüpfung hat keinen Zugriff');
    $check($api(0,'GET','/events/501/chat')[0]===401,'Ohne Anmeldung kein Zugriff');
    $check($api($users['admin'],'GET','/events/501/chat')[0]===200,'Administratoren haben Zugriff');
    $check($api($users['member'],'GET','/events/502/chat')[0]===403,'Öffentlicher Termin ohne Kalendergruppe hat keinen Chat');
    $check($api($users['member'],'GET','/events/999/chat')[0]===404,'Unbekannter Termin liefert 404');
    // Übungsleiter müssen nicht Mitglied ihrer Gruppe sein: Die zugewiesene Rolle genügt (Rollen.md).
    $wpdb->delete($prefix.'evg_member_groups',['member_id'=>(string)$users['other']]);
    $sees=function($uid)use($wpdb,$prefix){return (bool)$wpdb->get_var("SELECT e.id FROM {$prefix}evg_events e LEFT JOIN {$prefix}evg_calendars c ON c.id=e.calendar_id WHERE e.id=501 AND ".EVG_Events_Sync::visibility_sql($uid));};
    $check(!$sees($users['other']),'Ohne Rolle und ohne Gruppe ist der Gruppentermin unsichtbar');
    $wpdb->insert(EVG_Roles::t(),['wp_user_id'=>$users['other'],'role'=>'trainer','group_ev_id'=>'101','granted_at'=>current_time('mysql')]); $test_mapping=['101'=>['11']];
    $check($sees($users['other']) && $api($users['other'],'GET','/events/501/chat')[0]===200,'Übungsleiter ohne Mitgliedschaft sieht Termin und Unterhaltung seiner Gruppe');
    $check(in_array('11',EVG_Event_Writes::calendar_ids($users['other']),true) && EVG_Roles::member_scope($users['other'])===[false,['101']] && EVG_Roles::training_groups($users['other'])===['101'],'Übungsleiter ohne Mitgliedschaft verwaltet Termine, sieht Mitglieder und erfasst Trainings');
    $wpdb->delete(EVG_Roles::t(),['wp_user_id'=>$users['other']]); $test_mapping=[];
    $check(!$sees($users['other']),'Nach Entzug der Rolle ist der Termin sofort wieder unsichtbar');
    $wpdb->insert($prefix.'evg_member_groups',['member_id'=>(string)$users['other'],'group_id'=>'102']);
    $check($api($users['trainer'],'GET','/events/503/chat')[0]===403,'Ohne Trainingskalender-Zuordnung kein Zugriff auf Kalender ohne Gruppen');
    $test_mapping=['103'=>['13']];
    $check($api($users['trainer'],'GET','/events/503/chat')[0]===200,'Trainingskalender-Zuordnung macht Gruppe zur Kalendergruppe');
    $test_mapping=[];

    $device=['installation_id'=>wp_generate_uuid4(),'secret'=>str_repeat('c',64),'token'=>'ExponentPushToken[chtest_member2_device]','platform'=>'android','project_id'=>EVG_App_Push::PROJECT_ID];
    $check($api($users['member2'],'POST','/push-devices',$device)[0]===200,'Push-Gerät für zweites Gruppenmitglied registriert');
    $device2=['installation_id'=>wp_generate_uuid4(),'secret'=>str_repeat('d',64),'token'=>'ExponentPushToken[chtest_member1_device]','platform'=>'android','project_id'=>EVG_App_Push::PROJECT_ID];
    $api($users['member'],'POST','/push-devices',$device2);

    $first=$msg('Wer bringt die Bälle mit? <b>bitte</b>');
    [$code,$r]=$api($users['member'],'POST','/events/501/chat',$first);
    $check($code===201 && $r['message']['author']==='Erika Muster' && $r['message']['own']===true && $r['message']['body']==='Wer bringt die Bälle mit? bitte','Nachricht wird mit Mitgliedsnamen und ohne HTML gespeichert');
    $first_id=$r['message']['id'];
    [$code,$r]=$api($users['member'],'POST','/events/501/chat',$first);
    $check($code===200 && $r['message']['id']===$first_id && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_event_messages")===1,'Wiederholtes Senden derselben Kennung erzeugt keine zweite Nachricht');
    $check($api($users['member2'],'POST','/events/501/chat',$first)[0]===409,'Fremde Nachrichtenkennung wird abgewiesen');
    $check($api($users['member'],'POST','/events/501/chat',$msg('   '))[0]===400,'Leere Nachricht wird abgewiesen');
    $check($api($users['member'],'POST','/events/501/chat',$msg(str_repeat('x',2001)))[0]===400,'Zu lange Nachricht wird abgewiesen');
    $check($api($users['other'],'POST','/events/501/chat',$msg('Hallo'))[0]===403,'Fremde Gruppe kann nicht schreiben');
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_app_push_jobs")===0,'Erste Nachricht ohne weitere Abonnenten erzeugt keinen Push (auch nicht an sich selbst)');

    [$code,$r]=$api($users['member2'],'GET','/events/501/chat');
    $check(count($r['messages'])===1 && $r['messages'][0]['own']===false && $r['messages'][0]['can_delete']===false,'Andere sehen die Nachricht ohne Löschrecht');
    [$code,$r]=$api($users['member2'],'POST','/events/501/chat',$msg('Ich bringe sie mit.'));
    $second_id=$r['message']['id'];
    $check($r['message']['author']==='Konto member2','Ohne Mitgliedsdatensatz wird der Kontoname verwendet');
    $jobs=$wpdb->get_results("SELECT * FROM {$prefix}evg_app_push_jobs",ARRAY_A);
    $check(count($jobs)===1 && (int)$jobs[0]['user_id']===$users['member'],'Verfasser früherer Nachrichten erhalten Push, der Absender nicht');
    $payload=json_decode($jobs[0]['payload'],true);
    $check($payload['data']['feature']==='event-chat' && $payload['data']['eventId']==='501' && $payload['channelId']==='event-chat' && $payload['body']==='Neue Nachricht zum Termin.' && !str_contains($jobs[0]['payload'],'member2') && !str_contains($jobs[0]['payload'],'bringe'),'Push enthält Termin und Kanal, aber weder Namen noch Nachrichtentext');
    $wpdb->query("UPDATE {$prefix}evg_app_push_jobs SET available_at='2000-01-01 00:00:00'");
    EVG_App_Push::work();
    $check(count($sent)===1 && $sent[0]['channelId']==='event-chat' && $sent[0]['to']===$device2['token'],'Push wird über den Chat-Kanal zugestellt');
    $check($wpdb->get_row("SELECT status,payload FROM {$prefix}evg_app_push_jobs",ARRAY_A)['status']==='receipt','Auftrag wartet nach dem Versand auf die Zustellbestätigung');

    [$code,$r]=$api($users['member'],'GET','/events/501/chat?after_id='.$first_id);
    $check(count($r['messages'])===1 && $r['messages'][0]['id']===$second_id,'Abruf neuer Nachrichten ab bekannter ID');
    $check($api($users['member'],'DELETE','/events/501/chat/'.$second_id)[0]===403,'Fremde Nachrichten können nicht gelöscht werden');
    $check($api($users['member2'],'DELETE','/events/501/chat/'.$second_id)[0]===200,'Eigene Nachricht kann gelöscht werden');
    [$code,$r]=$api($users['member'],'GET','/events/501/chat?after_id='.$second_id);
    $check($r['deleted_ids']===[$second_id],'Löschung wird beim nächsten Abruf gemeldet');
    [$code,$r]=$api($users['member'],'GET','/events/501/chat');
    $check($r['messages'][1]['deleted']===true && $r['messages'][1]['body']==='' && $wpdb->get_var("SELECT body FROM {$prefix}evg_event_messages WHERE id=".(int)$second_id)===null,'Gelöschter Inhalt wird auch serverseitig entfernt');
    $check($api($users['admin'],'DELETE','/events/501/chat/'.$first_id)[0]===200,'Administratoren können Nachrichten entfernen');

    $check($api($users['member'],'PUT','/events/501/chat/subscription',['subscribed'=>false])[1]['subscribed']===false,'Benachrichtigungen für einen Termin abbestellbar');
    $wpdb->query("DELETE FROM {$prefix}evg_app_push_jobs");
    $api($users['member2'],'POST','/events/501/chat',$msg('Noch jemand da?'));
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_app_push_jobs")===0,'Abbestellte Personen erhalten keinen Push');
    $api($users['member'],'PUT','/events/501/chat/subscription',['subscribed'=>true]);
    [$code,$r]=$api($users['member2'],'POST','/events/501/chat',$msg('Und jetzt?'));
    $job=$wpdb->get_row("SELECT * FROM {$prefix}evg_app_push_jobs",ARRAY_A);
    $check($job && (int)$job['user_id']===$users['member'],'Wieder abonnierte Personen erhalten Push');
    $wpdb->query("DELETE FROM {$prefix}evg_member_groups WHERE member_id='".(int)$users['member']."'");
    $wpdb->query("UPDATE {$prefix}evg_app_push_jobs SET available_at='2000-01-01 00:00:00'");
    $before=count($sent);EVG_App_Push::work();
    $check(count($sent)===$before && $wpdb->get_var("SELECT status FROM {$prefix}evg_app_push_jobs WHERE id=".(int)$job['id'])==='done','Gruppenaustritt wird vor dem wartenden Versand berücksichtigt');
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_app_push_jobs WHERE payload='' AND id=".(int)$job['id'])===1,'Text wird beim Abschluss des Auftrags geleert');
    $wpdb->query("DELETE FROM {$prefix}evg_app_push_jobs");
    $add=function($key,$status,$days)use($wpdb,$prefix,$users){$wpdb->insert($prefix.'evg_app_push_jobs',['user_id'=>$users['member'],'token_hash'=>'x','event_key'=>$key,'payload'=>'{"body":"alt"}','status'=>$status,'available_at'=>gmdate('Y-m-d H:i:s',time()-$days*DAY_IN_SECONDS)]);};
    $add('done-old','done',8);$add('failed-old','failed',8);$add('done-new','done',6);$add('pending-old','pending',8);$add('receipt-old','receipt',8);
    EVG_App_Push::cleanup();
    $left=array_column($wpdb->get_results("SELECT event_key,payload FROM {$prefix}evg_app_push_jobs",ARRAY_A),'payload','event_key');ksort($left);
    $check($left===['done-new'=>'','pending-old'=>'{"body":"alt"}','receipt-old'=>'{"body":"alt"}'],'Aufräumen löscht nur abgeschlossene Aufträge nach 7 Tagen und leert jüngere Texte');
    $check($api($users['member'],'GET','/events/501/chat')[0]===403,'Gruppenaustritt entzieht den Lesezugriff');

    // Moderation: melden, blockieren, filtern, sperren
    $wpdb->insert($prefix.'evg_member_groups',['member_id'=>(string)$users['member'],'group_id'=>'101']);
    $wpdb->query("DELETE FROM {$prefix}evg_app_push_jobs"); $wpdb->query("UPDATE {$prefix}evg_event_messages SET created_at='2026-01-01 00:00:00'");
    $bad=$api($users['member2'],'POST','/events/501/chat',$msg('Du bist doof'))[1]['message']['id'];
    $ids=function($uid)use($api){return array_column($api($uid,'GET','/events/501/chat')[1]['messages'],'id');};
    [$code,$r]=$api($users['member'],'GET','/events/501/chat');
    $check(end($r['messages'])['can_report']===true && $r['can_write']===true,'Fremde Nachrichten sind meldbar');
    $check($api($users['member2'],'POST',"/events/501/chat/{$bad}/report",['reason'=>'insult'])[0]===400,'Eigene Nachricht ist nicht meldbar');
    $check($api($users['other'],'POST',"/events/501/chat/{$bad}/report",['reason'=>'insult'])[0]===403,'Ohne Zugriff keine Meldung');
    $check($api($users['member'],'POST',"/events/501/chat/{$bad}/report",['reason'=>'quatsch'])[0]===400,'Unbekannter Grund wird abgewiesen');
    $check($api($users['member'],'POST',"/events/501/chat/{$bad}/report",['reason'=>'insult'])[0]===201 && count($mails)===1,'Meldung wird gespeichert und per E-Mail angezeigt');
    $check(!str_contains(wp_json_encode($mails),'doof') && !str_contains(wp_json_encode($mails),'member2'),'E-Mail nennt weder Text noch Person');
    $check($api($users['member'],'POST',"/events/501/chat/{$bad}/report",['reason'=>'spam'])[0]===200 && count($mails)===1,'Wiederholte Meldung erzeugt keinen zweiten Eintrag');
    $check(!in_array($bad,$ids($users['member']),true) && in_array($bad,$ids($users['admin']),true),'Gemeldete Nachricht verschwindet nur beim Meldenden');
    $check($api($users['admin'],'POST',"/events/501/chat/{$bad}/report",['reason'=>'hate'])[0]===201 && count($mails)===1,'Weitere Meldung derselben Nachricht löst keine neue E-Mail aus');
    $check($api($users['member2'],'DELETE','/events/501/chat/'.$bad)[0]===200 && $wpdb->get_var("SELECT body FROM {$prefix}evg_event_chat_reports LIMIT 1")==='Du bist doof','Meldung bleibt nach dem Löschen durch den Verfasser prüfbar');
    $next=$api($users['member2'],'POST','/events/501/chat',$msg('Noch eine'))[1]['message']['id'];
    $wpdb->query("DELETE FROM {$prefix}evg_app_push_jobs");
    $check($api($users['member'],'POST',"/events/501/chat/{$next}/block")[0]===200 && !in_array($next,$ids($users['member']),true),'Nachrichten blockierter Personen sind ausgeblendet');
    $check(!array_intersect($ids($users['member']),array_map('intval',$wpdb->get_col("SELECT id FROM {$prefix}evg_event_messages WHERE user_id=".(int)$users['member2']))),'Auch ältere Nachrichten blockierter Personen sind ausgeblendet');
    $check(in_array($next,$ids($users['admin']),true),'Blockieren wirkt nur für das eigene Konto');
    $api($users['member2'],'POST','/events/501/chat',$msg('Hallo Erika'));
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_app_push_jobs WHERE user_id=".(int)$users['member'])===0,'Kein Push von blockierten Personen');
    $check(!EVG_Event_Chat::can_receive_push($users['member'],['data'=>['eventId'=>'501','messageId'=>$next]]),'Blockieren stoppt auch wartende Pushs');
    [$code,$r]=$api($users['member'],'GET','/chat/blocks');
    $check($r['items']===[['id'=>$users['member2'],'name'=>'Konto member2']] && $api($users['member2'],'GET','/chat/blocks')[1]['items']===[],'Sperrliste zeigt nur eigene Einträge');
    $check($api($users['member'],'DELETE','/chat/blocks/'.$users['member2'])[0]===200 && in_array($next,$ids($users['member']),true),'Aufheben zeigt die Nachrichten wieder');
    $check($api($users['member2'],'POST','/events/501/chat',$msg('So ein ARSCHLOCH!'))[0]===400 && $api($users['member2'],'POST','/events/501/chat',$msg('zwei worte'))[0]===400,'Wortfilter weist Grundliste und eigene Ausdrücke ab');
    $check(EVG_Chat_Moderation::is_objectionable('ihr Wichsern') && !EVG_Chat_Moderation::is_objectionable('Es war arschkalt, Testwortliste und Hürdenlauf'),'Wortfilter erkennt Beugungen, aber keine Teilwörter');
    $check(EVG_Chat_Moderation::resolve($bad,$users['admin'],true,true) && (int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_event_chat_reports WHERE resolved_at IS NULL OR body<>''")===0,'Entscheidung erledigt alle Meldungen und entfernt den Text');
    $check(!EVG_Chat_Moderation::resolve($bad,$users['admin'],true,true),'Erledigte Meldung wird nicht doppelt entschieden');
    [$code,$r]=$api($users['member2'],'POST','/events/501/chat',$msg('Hallo'));
    $check($code===403 && $r['code']==='evg_chat_banned' && $api($users['member2'],'GET','/events/501/chat')[1]['can_write']===false,'Gesperrte Personen lesen, aber schreiben nicht');
    delete_user_meta($users['member2'],EVG_Chat_Moderation::BAN_META);
    $wpdb->query("UPDATE {$prefix}evg_event_chat_reports SET resolved_at='2020-01-01 00:00:00' WHERE reporter_id=".(int)$users['admin']); EVG_Chat_Moderation::cleanup();
    $check((int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}evg_event_chat_reports")===1,'Aufräumen löscht erledigte Meldungen nach 90 Tagen');
    ob_start();$_GET=[];wp_set_current_user($users['admin']);$moderation->page();$html=ob_get_clean();
    $check(str_contains($html,'Keine offenen Meldungen'),'Prüfseite wird ohne Fehler ausgegeben');

    $wpdb->insert($prefix.'evg_event_writes',['request_id'=>wp_generate_uuid4(),'user_id'=>$users['admin'],'payload_hash'=>'x','payload'=>'{}','status'=>'confirmed','event_id'=>501,'message'=>'','created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')]);
    $check(EVG_Event_Chat::subscribed(501,$users['admin']),'Ersteller eines App-Termins folgt der Unterhaltung automatisch');
    for($i=0;$i<12;$i++)$last=$api($users['member2'],'POST','/events/501/chat',$msg('Flut '.$i))[0];
    $check($last===429,'Sendebegrenzung greift');
} catch(Throwable $e){$fails++;WP_CLI::warning($e->getMessage());}
finally {
    foreach($tables as $table)$wpdb->query("DROP TABLE IF EXISTS {$prefix}{$table}");
    $wpdb->prefix=$original;foreach($old as $key=>$value){if($value===null)delete_option($key);else update_option($key,$value,false);}
    require_once ABSPATH.'wp-admin/includes/user.php';foreach($users as $uid)wp_delete_user($uid);
}
if($fails)WP_CLI::error("{$fails} Fehler, {$checks} Prüfungen.");WP_CLI::success("{$checks} Prüfungen bestanden; Testtabellen/Konten entfernt.");
