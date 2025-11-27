<?php
namespace TT24_VF;
if (!defined('ABSPATH')) exit;

class Helpers {
  public static function log($m){
    $o = get_option(TT24_VF_OPT, []);
    if (empty($o['debug'])) return;
    error_log('[TT24_VF] ' . (is_string($m) ? $m : print_r($m, true)));
  }

  public static function norm_code($s){
    return preg_replace('/[^A-Za-z0-9]/', '', strtoupper((string)$s));
  }

  public static function implode_sep(array $arr, $sep='comma'){
    $g = ($sep === 'line') ? "\n" : ', ';
    $out = array_filter($arr, function($v){ return strlen(trim((string)$v)) > 0; });
    return implode($g, $out);
  }

  public static function split_numbers($raw){
    $raw = (string)$raw;
    $raw = str_replace("\r", '', $raw);
    $pieces = preg_split('/[\n,;\|\t ]+/', $raw);
    $out = [];
    foreach($pieces as $p){
      $p = trim($p);
      if($p === '') continue;
      $out[] = $p;
    }
    return array_values(array_unique($out));
  }

  public static function find_product_by_meta($key, $value){
    $q = new \WP_Query([
      'post_type'      => 'product',
      'post_status'    => ['publish','draft','pending','private','trash'],
      'meta_key'       => $key,
      'meta_value'     => $value,
      'fields'         => 'ids',
      'posts_per_page' => 1,
      'no_found_rows'  => true,
    ]);
    return $q->have_posts() ? (int)$q->posts[0] : 0;
  }
}
