<?php
/**
 * Raumreservierungen zu Terminen. In EasyVerein ist eine Reservierung ein eigener Termin mit
 * is_reservation=true, Ort (location_object) und Verweis auf den Haupttermin
 * (reservation_parent_event). Live geprüft am 8.12.2026:
 *  - EasyVerein legt die Reservierung nicht selbst an, wenn der Termin einen reservierbaren Ort hat.
 *  - Überschneidende Reservierungen desselben Orts lehnt EasyVerein mit HTTP 400 ab.
 *  - Verschieben, Absagen oder Löschen des Haupttermins ändert die Reservierung nicht mit;
 *    das übernimmt dieses Plugin.
 * Die Belegung gibt nur Zeiträume heraus, keine Namen (Reservierungen tragen teils Personennamen).
 */
if (!defined('ABSPATH')) exit;
class EVG_Event_Reservations {
    public function __construct() {
        add_action('rest_api_init',[$this,'routes']);
    }
    public function routes() {
        register_rest_route('easyverein-go/v1','/locations/(?P<id>\d+)/occupancy',['methods'=>'GET','permission_callback'=>function(){return is_user_logged_in();},'callback'=>[$this,'occupancy_route']]);
    }
    private static function error($code,$message,$status=400) {return new WP_Error($code,$message,['status'=>$status]);}

    /** Reservierbare Orte aus dem Cache. */
    public static function locations() {
        global $wpdb;
        $rows=(array)$wpdb->get_results("SELECT id,name FROM {$wpdb->prefix}evg_locations WHERE is_reservable=1 ORDER BY name",ARRAY_A);
        return array_map(function($r){return ['location_id'=>(string)$r['id'],'name'=>(string)$r['name']];},$rows);
    }
    public static function location_name($id) {
        foreach (self::locations() as $l) if ($l['location_id']===(string)$id) return $l['name'];
        return null;
    }
    /** Reservierungen eines Haupttermins; null bei Lesefehler. Abgesagte zählen nicht. */
    public static function of_event($event_id) {
        $data=EVG_Event_Writes::data(EVG_Event_Writes::request('GET','event?is_reservation=true&reservation_parent_event='.(int)$event_id.'&limit=20'));
        if (!$data || !isset($data['results']) || !is_array($data['results'])) return null;
        return array_values(array_filter($data['results'],function($r)use($event_id){
            return !empty($r['is_reservation']) && empty($r['canceled']) && EVG_Event_Writes::ref_id($r['reservation_parent_event']??0)===(int)$event_id;
        }));
    }
    /**
     * Reservierungen mit Haupttermin in einem Zeitfenster, gruppiert nach Haupttermin.
     * Für Serienaktionen: wenige Seiten statt einer Abfrage je Termin. null bei Lesefehler.
     */
    public static function by_parent($from_ts,$to_ts) {
        $query='event?is_reservation=true&limit=100&ordering=start&start__gte='.rawurlencode(gmdate('Y-m-d\TH:i:s\Z',$from_ts-86400))
            .'&start__lte='.rawurlencode(gmdate('Y-m-d\TH:i:s\Z',$to_ts+86400));
        $map=[];
        for ($offset=0;$offset<2000;$offset+=100) {
            $data=EVG_Event_Writes::data(EVG_Event_Writes::request('GET',$query.'&offset='.$offset));
            if (!$data || !isset($data['results']) || !is_array($data['results'])) return null;
            foreach ($data['results'] as $r) {
                $parent=EVG_Event_Writes::ref_id($r['reservation_parent_event']??0);
                if ($parent && !empty($r['is_reservation']) && empty($r['canceled'])) $map[$parent][]=$r;
            }
            if (empty($data['next'])) break;
        }
        return $map;
    }
    /**
     * Belegung eines Orts im Zeitraum [from, to). Reservierungen können mehrere Tage dauern,
     * daher auch kurz vorher beginnende lesen. Optional ohne die Reservierungen eines Haupttermins.
     * Liefert [['start'=>ATOM,'end'=>ATOM],…] oder null bei Lesefehler.
     */
    public static function occupancy($location_id,$from_ts,$to_ts,$exclude_parent=0) {
        $query='event?is_reservation=true&location_object='.(int)$location_id.'&limit=100&ordering=start'
            .'&start__gte='.rawurlencode(gmdate('Y-m-d\TH:i:s\Z',$from_ts-14*86400)).'&start__lte='.rawurlencode(gmdate('Y-m-d\TH:i:s\Z',$to_ts));
        $items=[];
        for ($offset=0;$offset<1000;$offset+=100) {
            $data=EVG_Event_Writes::data(EVG_Event_Writes::request('GET',$query.'&offset='.$offset));
            if (!$data || !isset($data['results']) || !is_array($data['results'])) return null;
            foreach ($data['results'] as $r) {
                if (empty($r['is_reservation']) || !empty($r['canceled'])) continue;
                if (EVG_Event_Writes::ref_id($r['location_object']??0)!==(int)$location_id) continue;
                if ($exclude_parent && EVG_Event_Writes::ref_id($r['reservation_parent_event']??0)===(int)$exclude_parent) continue;
                $s=strtotime((string)$r['start']); $e=strtotime((string)($r['end'] ?: $r['start']));
                if ($s<$to_ts && $e>$from_ts) $items[]=['start'=>$s,'end'=>$e];
            }
            if (empty($data['next'])) break;
        }
        usort($items,function($a,$b){return $a['start']<=>$b['start'];});
        return array_map(function($i){return ['start'=>wp_date(DATE_ATOM,$i['start']),'end'=>wp_date(DATE_ATOM,$i['end'])];},$items);
    }
    public static function conflict_text($name,array $busy) {
        $parts=array_map(function($b){
            $s=strtotime($b['start']); $e=strtotime($b['end']);
            return wp_date('d.m. H:i',$s).'–'.(wp_date('Y-m-d',$s)===wp_date('Y-m-d',$e) ? wp_date('H:i',$e) : wp_date('d.m. H:i',$e));
        },array_slice($busy,0,3));
        return ($name ?: 'Der Raum').' ist in diesem Zeitraum bereits reserviert ('.implode(', ',$parts).'). Bitte eine andere Zeit oder keinen Raum wählen.';
    }
    /** Fehlermeldung aus einer EasyVerein-Antwort (HTML entfernt, gekürzt). */
    public static function upstream_message($response) {
        if (is_wp_error($response)) return '';
        $body=json_decode(wp_remote_retrieve_body($response),true);
        $flat=[]; array_walk_recursive($body,function($v)use(&$flat){if(is_string($v))$flat[]=$v;});
        return mb_substr(trim(preg_replace('/\s+/',' ',wp_strip_all_tags(str_replace('<br>',' ',implode(' ',$flat))))),0,300);
    }
    /** Reservierung für einen Haupttermin anlegen. Liefert [HTTP-Code, Antwort]. */
    public static function create(array $parent,$location_id) {
        $name=self::location_name($location_id) ?: 'Raum';
        $response=EVG_Event_Writes::request('POST','event',['name'=>'Reservierung für '.$name,'start'=>$parent['start'],'end'=>$parent['end'] ?: $parent['start'],
            'all_day'=>!empty($parent['all_day']),'location_object'=>(int)$location_id,'location_name'=>$name,'is_reservation'=>true,
            'reservation_parent_event'=>(int)$parent['id'],'is_public'=>false,'note'=>'EVG-App-Reservierung:'.(int)$parent['id']]);
        return [is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response),$response];
    }
    public static function move(array $reservation,$start,$end,$all_day) {
        $response=EVG_Event_Writes::request('PATCH','event/'.(int)$reservation['id'],['start'=>$start,'end'=>$end,'all_day'=>(bool)$all_day]);
        return [is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response),$response];
    }
    /** Löschen und per 404 bestätigen. */
    public static function delete($reservation_id) {
        $r=EVG_Event_Writes::request('DELETE','event/'.(int)$reservation_id);
        $code=is_wp_error($r)?0:(int)wp_remote_retrieve_response_code($r);
        if ($code!==404 && ($code<200 || $code>=300)) return false;
        $check=EVG_Event_Writes::request('GET','event/'.(int)$reservation_id);
        return !is_wp_error($check) && (int)wp_remote_retrieve_response_code($check)===404;
    }
    /** Alle Reservierungen eines Haupttermins löschen; liefert die Orte oder null bei Fehler. */
    public static function delete_all($event_id,$list=null) {
        $list=$list ?? self::of_event($event_id);
        if ($list===null) return null;
        $locations=[];
        foreach ($list as $r) {
            if (!self::delete((int)$r['id'])) return null;
            $locations[]=EVG_Event_Writes::ref_id($r['location_object']??0);
        }
        return $locations;
    }

    /** GET /locations/<id>/occupancy?date=Y-m-d[&exclude_event=ID] – Belegung eines Tages, nur Zeiten. */
    public function occupancy_route(WP_REST_Request $request) {
        if (!EVG_Event_Writes::calendar_ids(get_current_user_id())) return self::error('evg_reservation_forbidden','Dir fehlt die Berechtigung, Räume zu reservieren.',403);
        $id=(int)$request['id'];
        if (self::location_name($id)===null) return self::error('evg_reservation_location','Dieser Ort ist nicht reservierbar.',404);
        $date=(string)$request->get_param('date');
        $day=DateTimeImmutable::createFromFormat('!Y-m-d',$date,wp_timezone());
        if (!$day || $day->format('Y-m-d')!==$date) return self::error('evg_event_input','Ungültiges Datum.');
        $items=self::occupancy($id,$day->getTimestamp(),$day->modify('+1 day')->getTimestamp(),(int)$request->get_param('exclude_event'));
        if ($items===null) return self::error('evg_reservation_upstream','Die Belegung konnte nicht gelesen werden.',503);
        return new WP_REST_Response(['location_id'=>(string)$id,'date'=>$date,'items'=>$items],200);
    }
}
