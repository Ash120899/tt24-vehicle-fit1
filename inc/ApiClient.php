<?php
namespace TT24_VF;
require_once __DIR__ . '/shared/class-tt24-ta-client.php';
use TT24_Shared\TA_Client;

if (!defined('ABSPATH')) exit;

class ApiClient {
  protected $endpoint,$key,$provider,$country,$language,$supplier;

  public function __construct(){
    // Usar la fuente única de verdad
    $o = class_exists('\TT24_Settings') ? \TT24_Settings::get() : [];

    $this->endpoint = rtrim( (string)($o['base_url'] ?? ''), '/' ); // URL COMPLETA
    $this->key      = (string)($o['api_key']  ?? '');
    $this->provider = (int)   ($o['provider'] ?? 24891);
    $this->country  = strtoupper( (string)($o['market'] ?? 'DE') );
    $this->language = strtolower( (string)($o['lang']   ?? 'de') );
    $this->supplier = (int)   ($o['supplier_id'] ?? 128);
  }

  protected function headers(){
    return [
      'Accept'       => 'application/json',
      'Content-Type' => 'application/json',
      'X-Api-Key'    => $this->key,
    ];
  }

  protected function post($payload){
    $res = wp_remote_post($this->endpoint, [
      'headers' => $this->headers(),
      'timeout' => 60,
      'body'    => wp_json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
    ]);

    if (is_wp_error($res)) { Helpers::log($res->get_error_message()); return $res; }
    $code = (int) wp_remote_retrieve_response_code($res);
    $body = wp_remote_retrieve_body($res);
    if ($code < 200 || $code >= 300) {
      Helpers::log('HTTP '.$code.' body: '.$body);
      return new \WP_Error('http_'.$code, 'TecAlliance HTTP '.$code);
    }
    return json_decode($body, true);
  }

  /** Búsqueda por números */
  public function get_by_numbers(array $numbers, $supplierId=0, $includeAll=true){
    $payload=['getArticles'=>[
      'provider'       => $this->provider,
      'country'        => $this->country,
      'articleCountry' => $this->country,
      'lang'           => $this->language,
      'articleNumbers' => (function($nums){
        $raw = array_values(array_unique(array_map('strval',$nums)));
        $up  = array_map(function($n){ return strtoupper(trim($n)); }, $raw);
        return array_values(array_unique(array_merge($raw,$up)));
      })($numbers),
      'includeAll'     => (bool)$includeAll,
      'page'           => 1,
      'perPage'        => 100,
    ]];
    if ($supplierId || $this->supplier) {
      $payload['getArticles']['dataSupplierIds'] = [ $supplierId ?: $this->supplier ];
    }
    return $this->post($payload);
  }

  /** Búsqueda por query */
  public function get_by_query($query, $supplierId=0, $page=1, $perPage=50, $includeAll=true){
    $payload=['getArticles'=>[
      'provider'       => $this->provider,
      'country'        => $this->country,
      'articleCountry' => $this->country,
      'lang'           => $this->language,
      'searchQuery'    => (string)$query,
      'searchType'     => 99,
      'includeAll'     => (bool)$includeAll,
      'page'           => (int)$page,
      'perPage'        => (int)$perPage,
    ]];
    if ($supplierId || $this->supplier) {
      $payload['getArticles']['dataSupplierIds'] = [ $supplierId ?: $this->supplier ];
    }
    return $this->post($payload);
  }
}
