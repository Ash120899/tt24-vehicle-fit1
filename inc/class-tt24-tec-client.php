<?php
class TT24_Tec_Client {
    public static function request($operation, $payload){
        $o = TT24_Settings::get();
        $body = [$operation => $payload];
        $args = [
            'headers' => [
                'Content-Type' => 'application/json',
                'x-api-key' => $o['api_key'],
                'TecDoc-Provider' => $o['provider'],
                'TecDoc-Market' => $o['market'],
                'TecDoc-Language' => $o['lang'],
            ],
            'timeout' => 30,
            'body' => wp_json_encode($body),
        ];
        $res = wp_remote_post($o['base_url'], $args);
        if(is_wp_error($res)){
            return $res;
        }
        $code = wp_remote_retrieve_response_code($res);
        $json = json_decode(wp_remote_retrieve_body($res), true);
        return ['code'=>$code,'json'=>$json];
    }

    public static function article_id_from_number($brandNo, $number){
        $o = TT24_Settings::get();
        $payload = [
            'articleCountry' => $o['market'],
            'articleNumber'  => (string)$number,
            'brandId'        => intval($brandNo),
            'lang'           => $o['lang'],
            'provider'       => intval($o['provider']),
            'searchExact'    => true,
        ];
        $out = self::request('getArticleDirectSearchAllNumbersWithState', $payload);
        if(is_wp_error($out)) return $out;
        $arr = $out['json']['data']['array'] ?? [];
        return $arr[0]['articleId'] ?? 0;
    }

    public static function manufacturers_for_article($articleId){
        $o = TT24_Settings::get();
        $payload = [
            'articleCountry' => $o['market'],
            'articleId' => intval($articleId),
            'country' => $o['market'],
            'lang' => $o['lang'],
            'linkingTargetType' => 'p',
            'provider' => intval($o['provider']),
        ];
        $out = self::request('getArticleLinkedAllLinkingTargetManufacturer2',$payload);
        if(is_wp_error($out)) return $out;
        $arr = $out['json']['data']['array'] ?? [];
        return array_map(function($r){ return ['manuId'=>$r['manuId'],'manuName'=>$r['manuName']]; }, $arr);
    }

    public static function vehicles_for_pairs($articleId, $pairs){
        $o = TT24_Settings::get();
        $payload = [
            'articleCountry' => $o['market'],
            'articleId' => intval($articleId),
            'lang' => $o['lang'],
            'linkedArticlePairs' => ['array'=>$pairs],
            'linkingTargetType' => 'P',
            'provider' => intval($o['provider']),
        ];
        return self::request('getArticleLinkedAllLinkingTargetsByIds3',$payload);
    }

    public static function series_for_manu($manuId){
        $o = TT24_Settings::get();
        $payload = [
            'mfrIds' => [intval($manuId)],
            'linkageTargetCountry' => $o['market'],
            'lang' => $o['lang'],
            'provider' => intval($o['provider']),
            'page' => 1,
            'perPage' => 50,
            'includeVehicleModelSeriesFacets' => true,
            'includeYearFacets' => true
        ];
        return self::request('getLinkageTargets',$payload);
    }
}
