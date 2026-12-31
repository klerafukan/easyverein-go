<?php
/**
 * Moderation der Termin-Unterhaltungen: Nachrichten melden, Personen blockieren, Wortfilter
 * und Schreibsperre. Meldungen prüft ein Administrator unter Easyverein Go → Chat-Meldungen.
 */
if (!defined('ABSPATH')) exit;
class EVG_Chat_Moderation {
    const PAGE = 'evg-chat-reports';
    const WORDS_OPTION = 'evg_chat_blocked_words';   // eigene Ergänzungen, ein Eintrag pro Zeile
    const MAIL_OPTION = 'evg_chat_report_email';     // leer = Admin-Adresse von WordPress
    const BAN_META = 'evg_chat_banned';
    const REPORTS_PER_HOUR = 10;
    const RETENTION_DAYS = 90;
    const REASONS = ['insult'=>'Beleidigung oder Mobbing','hate'=>'Hass oder Diskriminierung','sexual'=>'Sexueller Inhalt','threat'=>'Drohung oder Gewalt','spam'=>'Spam oder Werbung','other'=>'Etwas anderes'];
    /** Grundliste; Beugungsendungen werden mit erkannt, Teilwörter (z. B. „arschkalt“) nicht. */
    const WORDS = ['arschloch','arschlöcher','fotze','hure','hurensohn','hurensöhne','nutte','schlampe','wichser','missgeburt','spast','spasti','schwuchtel','kanake','nigger','neger','judensau','untermensch','sieg heil','heil hitler','fick dich','ficken','gefickt','motherfucker','faggot','cunt','bitch'];

    public function __construct() {
        add_action('init',[__CLASS__,'ensure_tables']);
        add_action('rest_api_init',[$this,'routes']);
        add_action('admin_menu',[$this,'menu'],31);
        add_action('admin_post_evg_chat_report',[$this,'handle_report']);
        add_action('admin_post_evg_chat_unban',[$this,'handle_unban']);
        add_action('admin_post_evg_chat_settings',[$this,'handle_settings']);
        add_action('deleted_user',[__CLASS__,'forget_user']);
        add_action('evg_activity_cleanup',[__CLASS__,'cleanup']);
    }
    private static function reports() {global $wpdb;return $wpdb->prefix.'evg_event_chat_reports';}
    private static function blocks() {global $wpdb;return $wpdb->prefix.'evg_event_chat_blocks';}
    private static function messages() {global $wpdb;return $wpdb->prefix.'evg_event_messages';}

    public static function ensure_tables() {
        global $wpdb;
        if ((int)get_option('evg_chat_moderation_schema')===1 && $wpdb->get_var("SHOW TABLES LIKE '".self::reports()."'")) return;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $charset=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE ".self::reports()." (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            message_id bigint unsigned NOT NULL,
            event_id bigint unsigned NOT NULL,
            reporter_id bigint unsigned NOT NULL,
            author_id bigint unsigned NOT NULL,
            reason varchar(20) NOT NULL,
            body text NOT NULL,
            created_at datetime NOT NULL,
            resolved_at datetime DEFAULT NULL,
            resolved_by bigint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY message_reporter (message_id,reporter_id),
            KEY open_reports (resolved_at,id),
            KEY reporter_time (reporter_id,created_at)
        ) {$charset};");
        dbDelta("CREATE TABLE ".self::blocks()." (
            user_id bigint unsigned NOT NULL,
            blocked_id bigint unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (user_id,blocked_id)
        ) {$charset};");
        update_option('evg_chat_moderation_schema',1,false);
    }

    // ── Abfragen für EVG_Event_Chat ──────────────────────────────────────────

    /** SQL-Bedingung: ohne blockierte Verfasser und ohne selbst gemeldete Nachrichten. */
    public static function visible_sql($uid) {
        $uid=(int)$uid;
        return "user_id NOT IN (SELECT blocked_id FROM ".self::blocks()." WHERE user_id={$uid}) AND id NOT IN (SELECT message_id FROM ".self::reports()." WHERE reporter_id={$uid})";
    }
    public static function is_blocked($uid,$author) {
        global $wpdb;
        return (bool)$wpdb->get_var($wpdb->prepare("SELECT 1 FROM ".self::blocks()." WHERE user_id=%d AND blocked_id=%d",(int)$uid,(int)$author));
    }
    public static function is_banned($uid) {return (bool)get_user_meta((int)$uid,self::BAN_META,true);}
    public static function is_objectionable($text) {
        $custom=preg_split('/\R/u',(string)get_option(self::WORDS_OPTION,''));
        $words=array_filter(array_map('trim',array_merge(self::WORDS,(array)$custom)),'strlen');
        $pattern=implode('|',array_map(function($word){return preg_replace('/\s+/u','\s+',preg_quote(mb_strtolower($word),'/'));},$words));
        return preg_match('/(?<![\p{L}\p{N}])(?:'.$pattern.')(?:e|n|s|en|er|es|in|innen)?(?![\p{L}\p{N}])/u',mb_strtolower((string)$text))===1;
    }

    // ── REST ─────────────────────────────────────────────────────────────────

    public function routes() {
        $auth=function(){return is_user_logged_in();};
        $message='/events/(?P<id>\d+)/chat/(?P<message>\d+)';
        register_rest_route('easyverein-go/v1',$message.'/report',['methods'=>'POST','permission_callback'=>$auth,'callback'=>[$this,'report']]);
        register_rest_route('easyverein-go/v1',$message.'/block',['methods'=>'POST','permission_callback'=>$auth,'callback'=>[$this,'block']]);
        register_rest_route('easyverein-go/v1','/chat/blocks',['methods'=>'GET','permission_callback'=>$auth,'callback'=>[$this,'list_blocks']]);
        register_rest_route('easyverein-go/v1','/chat/blocks/(?P<user>\d+)',['methods'=>'DELETE','permission_callback'=>$auth,'callback'=>[$this,'unblock']]);
    }
    private static function error($code,$message,$status=400) {return new WP_Error($code,$message,['status'=>$status]);}
    /** Fremde Nachricht, auf die das angemeldete Konto Zugriff hat, sonst Fehler. */
    private static function foreign_message(WP_REST_Request $request) {
        global $wpdb;
        $uid=get_current_user_id();
        if (!EVG_Event_Chat::can_access($uid,(int)$request['id'])) return self::error('evg_chat_forbidden','Die Unterhaltung steht nur Mitgliedern der Gruppen dieses Kalenders offen.',403);
        $row=$wpdb->get_row($wpdb->prepare("SELECT * FROM ".self::messages()." WHERE id=%d AND event_id=%d",(int)$request['message'],(int)$request['id']),ARRAY_A);
        if (!$row) return self::error('evg_chat_message','Nachricht nicht gefunden.',404);
        if ((int)$row['user_id']===$uid) return self::error('evg_chat_own','Das geht nur bei Nachrichten anderer Personen.');
        return $row;
    }
    public function report(WP_REST_Request $request) {
        global $wpdb;
        $row=self::foreign_message($request);
        if (is_wp_error($row)) return $row;
        $reason=$request->get_param('reason');
        if (!is_string($reason) || !isset(self::REASONS[$reason])) return self::error('evg_chat_input','Bitte einen Grund auswählen.');
        $uid=get_current_user_id(); $table=self::reports();
        if ($wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$table} WHERE message_id=%d AND reporter_id=%d",(int)$row['id'],$uid))) return new WP_REST_Response(['reported'=>true],200);
        if ($row['deleted_at']!==null) return self::error('evg_chat_message','Die Nachricht wurde bereits gelöscht.',404);
        $recent=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE reporter_id=%d AND created_at>%s",$uid,gmdate('Y-m-d H:i:s',time()-HOUR_IN_SECONDS)));
        if ($recent>=self::REPORTS_PER_HOUR) return self::error('evg_chat_rate','Zu viele Meldungen in kurzer Zeit. Bitte später erneut versuchen.',429);
        $already=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE message_id=%d AND resolved_at IS NULL",(int)$row['id']));
        // Der Text wird mitgespeichert, damit die Meldung auch nach dem Löschen prüfbar bleibt.
        $ok=$wpdb->insert($table,['message_id'=>(int)$row['id'],'event_id'=>(int)$row['event_id'],'reporter_id'=>$uid,'author_id'=>(int)$row['user_id'],'reason'=>$reason,'body'=>$row['body'],'created_at'=>current_time('mysql',true)]);
        if (!$ok) return self::error('evg_chat_storage','Die Meldung konnte nicht gespeichert werden.',503);
        if (!$already) self::notify_admin($reason);
        return new WP_REST_Response(['reported'=>true],201);
    }
    /** Die Mail nennt weder Personen noch Nachrichtentext. */
    private static function notify_admin($reason) {
        $to=(string)get_option(self::MAIL_OPTION,'');
        wp_mail(is_email($to)?$to:get_option('admin_email'),'TV Miesbach App: Nachricht gemeldet',
            "In einer Termin-Unterhaltung wurde eine Nachricht gemeldet.\n\nGrund: ".self::REASONS[$reason]."\n\nBitte innerhalb von 24 Stunden prüfen:\n".admin_url('admin.php?page='.self::PAGE)."\n");
    }
    public function block(WP_REST_Request $request) {
        global $wpdb;
        $row=self::foreign_message($request);
        if (is_wp_error($row)) return $row;
        $wpdb->query($wpdb->prepare("INSERT IGNORE INTO ".self::blocks()." (user_id,blocked_id,created_at) VALUES (%d,%d,%s)",get_current_user_id(),(int)$row['user_id'],current_time('mysql',true)));
        return new WP_REST_Response(['blocked'=>true],200);
    }
    public function list_blocks() {
        global $wpdb;
        $ids=(array)$wpdb->get_col($wpdb->prepare("SELECT blocked_id FROM ".self::blocks()." WHERE user_id=%d ORDER BY created_at DESC,blocked_id",get_current_user_id()));
        return new WP_REST_Response(['items'=>array_map(function($id){return ['id'=>(int)$id,'name'=>EVG_Event_Chat::author_name((int)$id)];},$ids)],200);
    }
    public function unblock(WP_REST_Request $request) {
        global $wpdb;
        $wpdb->delete(self::blocks(),['user_id'=>get_current_user_id(),'blocked_id'=>(int)$request['user']]);
        return new WP_REST_Response(['blocked'=>false],200);
    }

    // ── Aufräumen ────────────────────────────────────────────────────────────

    public static function cleanup() {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM ".self::reports()." WHERE resolved_at IS NOT NULL AND resolved_at<%s",gmdate('Y-m-d H:i:s',time()-self::RETENTION_DAYS*DAY_IN_SECONDS)));
    }
    public static function forget_user($uid) {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM ".self::blocks()." WHERE user_id=%d OR blocked_id=%d",(int)$uid,(int)$uid));
    }

    // ── Prüfung durch Administratoren ────────────────────────────────────────

    /** Erledigt alle offenen Meldungen zu einer Nachricht; der gespeicherte Text wird dabei entfernt. */
    public static function resolve($message_id,$admin,$delete,$ban) {
        global $wpdb;
        $author=(int)$wpdb->get_var($wpdb->prepare("SELECT author_id FROM ".self::reports()." WHERE message_id=%d AND resolved_at IS NULL LIMIT 1",(int)$message_id));
        if (!$author) return false;
        if ($delete) $wpdb->query($wpdb->prepare("UPDATE ".self::messages()." SET body='',deleted_at=%s WHERE id=%d AND deleted_at IS NULL",current_time('mysql',true),(int)$message_id));
        if ($ban) update_user_meta($author,self::BAN_META,1);
        $wpdb->query($wpdb->prepare("UPDATE ".self::reports()." SET body='',resolved_at=%s,resolved_by=%d WHERE message_id=%d AND resolved_at IS NULL",current_time('mysql',true),(int)$admin,(int)$message_id));
        return true;
    }
    private static function open_count() {
        global $wpdb;
        return (int)$wpdb->get_var("SELECT COUNT(DISTINCT message_id) FROM ".self::reports()." WHERE resolved_at IS NULL");
    }
    public function menu() {
        if (!current_user_can('manage_options')) return;
        $open=self::open_count();
        $badge=$open?' <span class="awaiting-mod">'.$open.'</span>':'';
        add_submenu_page(EVG_SLUG,'Chat-Meldungen','Chat-Meldungen'.$badge,'manage_options',self::PAGE,[$this,'page']);
    }
    private static function check($action) {
        if (!current_user_can('manage_options')) wp_die('Kein Zugriff.');
        check_admin_referer($action);
    }
    private static function back($text) {
        wp_safe_redirect(add_query_arg(['page'=>self::PAGE,'evg_msg'=>rawurlencode($text)],admin_url('admin.php')));
        exit;
    }
    public function handle_report() {
        self::check('evg_chat_report');
        $do=sanitize_key($_POST['do']??'');
        if (!in_array($do,['keep','delete','ban'],true)) self::back('Ungültige Auswahl.');
        $done=self::resolve(absint($_POST['message']??0),get_current_user_id(),$do!=='keep',$do==='ban');
        self::back($done?'Meldung erledigt.':'Diese Meldung ist bereits erledigt.');
    }
    public function handle_unban() {
        self::check('evg_chat_unban');
        delete_user_meta(absint($_POST['user']??0),self::BAN_META);
        self::back('Schreibsperre aufgehoben.');
    }
    public function handle_settings() {
        self::check('evg_chat_settings');
        update_option(self::MAIL_OPTION,sanitize_email(wp_unslash($_POST['email']??'')),false);
        update_option(self::WORDS_OPTION,sanitize_textarea_field(wp_unslash($_POST['words']??'')),false);
        self::back('Einstellungen gespeichert.');
    }
    private static function form($action,$fields) {
        return '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'.wp_nonce_field('evg_'.$action,'_wpnonce',true,false).'<input type="hidden" name="action" value="evg_'.esc_attr($action).'">'.$fields.'</form>';
    }
    public function page() {
        global $wpdb;
        if (!current_user_can('manage_options')) wp_die('Kein Zugriff.');
        echo '<div class="wrap"><h1>Chat-Meldungen</h1>';
        if (!empty($_GET['evg_msg'])) echo '<div class="notice notice-success is-dismissible"><p>'.esc_html(wp_unslash($_GET['evg_msg'])).'</p></div>';
        echo '<p>Gemeldete Nachrichten bitte innerhalb von 24 Stunden prüfen.</p>';
        $grouped=[];
        foreach ((array)$wpdb->get_results("SELECT r.*,e.name AS event_name FROM ".self::reports()." r LEFT JOIN {$wpdb->prefix}evg_events e ON e.id=r.event_id WHERE r.resolved_at IS NULL ORDER BY r.id",ARRAY_A) as $row) $grouped[$row['message_id']][]=$row;
        if (!$grouped) echo '<p>Keine offenen Meldungen.</p>';
        else {
            echo '<table class="widefat striped"><thead><tr><th>Termin</th><th>Verfasst von</th><th>Nachricht</th><th>Gemeldet</th><th>Entscheidung</th></tr></thead><tbody>';
            foreach ($grouped as $message=>$rows) {
                $by=array_map(function($r){return esc_html(self::REASONS[$r['reason']]??$r['reason']).'<br><small>'.esc_html(EVG_Event_Chat::author_name((int)$r['reporter_id'])).', '.esc_html(get_date_from_gmt($r['created_at'],'d.m.Y H:i')).'</small>';},$rows);
                $first=$rows[0];
                echo '<tr><td>'.esc_html($first['event_name']?:'Termin '.$first['event_id']).'</td><td>'.esc_html(EVG_Event_Chat::author_name((int)$first['author_id'])).'</td><td>'.nl2br(esc_html($first['body'])).'</td><td>'.implode('<br>',$by).'</td><td>'
                    .self::form('chat_report','<input type="hidden" name="message" value="'.(int)$message.'"><button class="button" name="do" value="keep">In Ordnung</button> <button class="button button-primary" name="do" value="delete">Nachricht löschen</button> <button class="button" name="do" value="ban" onclick="return confirm(\'Nachricht löschen und dieser Person das Schreiben in allen Unterhaltungen sperren?\')">Löschen und Schreiben sperren</button>').'</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<h2>Schreibsperren</h2>';
        $banned=get_users(['meta_key'=>self::BAN_META,'meta_value'=>'1','fields'=>'ID']);
        if (!$banned) echo '<p>Niemand ist gesperrt.</p>';
        foreach ($banned as $id) echo self::form('chat_unban','<p>'.esc_html(EVG_Event_Chat::author_name((int)$id)).' <input type="hidden" name="user" value="'.(int)$id.'"><button class="button button-small">Sperre aufheben</button></p>');
        echo '<h2>Einstellungen</h2>'.self::form('chat_settings','<table class="form-table"><tr><th><label for="evg-chat-mail">Meldungen per E-Mail an</label></th><td><input type="email" class="regular-text" id="evg-chat-mail" name="email" value="'.esc_attr(get_option(self::MAIL_OPTION,'')).'" placeholder="'.esc_attr(get_option('admin_email')).'"><p class="description">Leer: Administrator-Adresse der Website.</p></td></tr><tr><th><label for="evg-chat-words">Zusätzliche gesperrte Wörter</label></th><td><textarea class="large-text" rows="6" id="evg-chat-words" name="words">'.esc_textarea(get_option(self::WORDS_OPTION,'')).'</textarea><p class="description">Ein Wort oder Ausdruck pro Zeile. Eine Grundliste mit Beleidigungen ist immer aktiv.</p></td></tr></table><p><button class="button button-primary">Speichern</button></p>').'</div>';
    }
}
