<?php
if (!defined('ABSPATH')) { exit; }
if (!class_exists('TT24_TecAlliance')):
class TT24_TecAlliance {
    const BASE = 'https://webservice.tecalliance.services/pegasus-3-0';
    protected static function headers(){
        return [
            'Content-Type'=>'application/json','Accept'=>'application/json',
            'x-api-key'=> get_option('tt24_tecdoc_api_key',''),
            'X-TecDoc-Provider'=> get_option('tt24_tecdoc_provider','24891'),
            'X-TecDoc-Market'=> get_option('tt24_tecdoc_market','DE'),
            'X-TecDoc-Language'=> get_option('tt24_tecdoc_lang','de'),
            'User-Agent'=> 'TT24-Compat/1.2.0',
        ];
    }
    protected static function svc($method,$payload,$ttl=86400){
        global $wpdb; $table=$wpdb->prefix.'tt24_cache_ext';
        $key='svc:'.$method.':'.md5(wp_json_encode($payload));
        $row=$wpdb->get_row($wpdb->prepare("SELECT payload FROM $table WHERE cache_key=%s",$key),ARRAY_A);
        if($row){ return json_decode($row['payload'],true); }
        $url=self::BASE.'/services/'.$method;
        $res=wp_remote_post($url,['headers'=>self::headers(),'timeout'=>25,'body'=>wp_json_encode($payload)]);
        if(is_wp_error($res)) return ['ok'=>false,'error'=>$res->get_error_message()];
        $code=wp_remote_retrieve_response_code($res); $raw=wp_remote_retrieve_body($res);
        $json=json_decode($raw,true); $out=['ok'=>($code>=200 && $code<300),'code'=>$code,'json'=>$json,'raw'=>$raw];
        $wpdb->replace($table,['cache_key'=>$key,'payload'=>wp_json_encode($out,JSON_UNESCAPED_UNICODE),'ts'=>current_time('mysql')],['%s','%s','%s']);
        return $out;
    }
    public static function getLinkageTargets($input){
        $body=['getLinkageTargets'=>array_merge(['linkageTargetCountry'=>'DE','lang'=>'de','provider'=>(int)get_option('tt24_tecdoc_provider','24891'),'page'=>1,'perPage'=>50],$input)];
        return self::svc('getLinkageTargets',$body);
    }
    public static function getVehiclesByVIN($vin){
        $body=['getVehiclesByVIN'=>['vin'=>strtoupper(trim($vin)),'country'=>'DE','lang'=>'de','provider'=>(int)get_option('tt24_tecdoc_provider','24891')]];
        return self::svc('getVehiclesByVIN',$body,3600);
    }
    public static function getVehicleIdsByKBA($hsn,$tsn){
        $body=['getVehicleIdsByKBA'=>['kbaHsn'=>trim($hsn),'kbaTsn'=>strtoupper(trim($tsn)),'country'=>'DE','lang'=>'de','provider'=>(int)get_option('tt24_tecdoc_provider','24891')]];
        return self::svc('getVehicleIdsByKBA',$body,3600);
    }
}
endif;