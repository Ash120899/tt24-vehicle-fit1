<?php
namespace TT24_VF;
if (!defined('ABSPATH')) exit;

class OEM_IAM_Refresh {

  public static $prefer_source = false;
  public static $mode = 'merge';
  public static $dry_run = false;
  public static $verbose = false;
  public static $logfile = '';
  public static $notify = '';
  public static $batch = 200;

  public static $sync_include_refs = false;
  public static $safe_fill_limit  = 50;
  private static $sep_choice       = 'line';
  private static $settings_bootstrapped = false;
  private static $sync_stats       = [
    'primary'      => 0,
    'refs_updated' => 0,
    'refs_nochange'=> 0,
    'refs_skipped' => 0,
    'conflicts'    => 0,
    'errors'       => 0,
  ];

  private const CRON_HOOK  = 'tt24_vf_oem_iam_cron';

  private static function lock_acquire(){
    $key = 'tt24_vf_sync_lock';
    if ( get_transient($key) ) return false;
    set_transient($key, time(), 30 * MINUTE_IN_SECONDS);
    return true;
  }
  private static function lock_release(){ delete_transient('tt24_vf_sync_lock'); }
  private static function log_msg($msg){
    $line = '['.date('Y-m-d H:i:s').'] '.(is_string($msg)?$msg:wp_json_encode($msg))."\n";
    if (self::$verbose) error_log('[TT24_VF] '.$line);
    if (!empty(self::$logfile)) {
      $dir = dirname(self::$logfile);
      if (!file_exists($dir)) @mkdir($dir, 0775, true);
      @file_put_contents(self::$logfile, $line, FILE_APPEND);
    }
  }

  public static function init(){
    if (function_exists('add_action')) {
      add_action(self::CRON_HOOK, array(__CLASS__, 'run'));
    }
  }

  
  public static function run(){
    // cargar opciones
    $opt = function_exists('get_option') ? get_option('tt24_vf_options', []) : [];
    if (is_array($opt)){
      if (!empty($opt['notify'])) self::$notify = $opt['notify'];
      if (!empty($opt['batch'])) self::$batch = max(1,(int)$opt['batch']);
      if (!empty($opt['logfile'])) self::$logfile = $opt['logfile'];
    }
    self::$sync_stats = [
      'primary'      => 0,
      'refs_updated' => 0,
      'refs_nochange'=> 0,
      'refs_skipped' => 0,
      'conflicts'    => 0,
      'errors'       => 0,
    ];
    self::prime_with_settings(true);
    // cron SIEMPRE en replace (estado-verdad mensual)
    self::$mode = 'replace';
    self::refresh_bulk(array('posts_per_page' => self::$batch, 'offset' => 0));
  }


  private static function fetch_car_json($product_id){
    $product_id = (int)$product_id;
    $data = null;
    if (function_exists('apply_filters')) {
      $data = apply_filters('tt24_vf_fetch_car_json', null, $product_id);
    }
    if (is_array($data) || is_string($data)) {
      $to_save = is_array($data) ? wp_json_encode($data) : (string)$data;
      update_post_meta($product_id, 'tt24_car_json', $to_save);
      if (is_string($data)) {
        $tmp = json_decode($data, true);
        if (json_last_error()===JSON_ERROR_NONE) $data = $tmp;
      }
      return $data;
    }
    return null;
  }

  public static function refresh_single($product_id){
    self::prime_with_settings();

    $product_id = (int) $product_id;
    if ($product_id <= 0) return new \WP_Error('bad_id', 'ID inválido');

    $oem_raw = array();
    $iam_raw = array();
    $oem_struct = array();
    $oem_norm = null;

    $split = function($s){
      if (!is_string($s) || $s==='') return array();
      $s = str_replace(array("\r\n","\r"), "\n", $s);
      $parts = preg_split('/[\n,;]+/', $s);
      $out = array();
      if (is_array($parts)) foreach ($parts as $pp){ $pp = trim($pp); if ($pp!=='') $out[] = $pp; }
      return $out;
    };

    if (!self::$prefer_source) {
      $oem_meta = get_post_meta($product_id, 'tt24_oem_list', true);
      $iam_meta = get_post_meta($product_id, 'tt24_iam_list', true);
      if ($oem_meta) $oem_raw = $split($oem_meta);
      if ($iam_meta) $iam_raw = $split($iam_meta);
    }

    $car = null;
    if (self::$prefer_source) $car = self::fetch_car_json($product_id);
    if (!$car) $car = get_post_meta($product_id, 'tt24_car_json', true);
    if (is_string($car)) { $tmp = json_decode($car, true); if (json_last_error()===JSON_ERROR_NONE) $car = $tmp; }

    if (is_array($car)) {
      if (!empty($car['oemNumbers']) && is_array($car['oemNumbers'])) {
        $tmp_raw = array(); $tmp_num = array(); $tmp_struct = array();
        foreach ($car['oemNumbers'] as $row) {
          if (is_array($row) && !empty($row['articleNumber'])) {
            $brand = !empty($row['mfrName']) ? \TT24_VF\UTF_Normalizer::normalize_text(trim($row['mfrName'])) : '';
            $num   = \TT24_VF\UTF_Normalizer::normalize_text(trim($row['articleNumber']));
            $tmp_raw[] = ($brand !== '' ? $brand.' ' : '') . $num;
            $tmp_num[] = strtoupper(preg_replace('/[^A-Z0-9]/', '', $num));
            $tmp_struct[] = array(
              'mfrName'       => $brand,
              'articleNumber' => $num,
            );
          }
        }
        if (!empty($tmp_raw)) $oem_raw = $tmp_raw;
        if (!empty($tmp_num)) $oem_norm = $tmp_num;
        if (!empty($tmp_struct)) $oem_struct = $tmp_struct;
      } elseif (!empty($car['oeNumberList']) && is_array($car['oeNumberList'])) {
        $oem_raw = array_map(function($s){ return \TT24_VF\UTF_Normalizer::normalize_text((string)$s); }, $car['oeNumberList']);
        if (!empty($oem_raw)) {
          $oem_struct = array_map(function($s){ return array('mfrName' => '', 'articleNumber' => (string)$s); }, $oem_raw);
        }
      } elseif (!empty($car['originalNumbers']) && is_array($car['originalNumbers'])) {
        $oem_raw = array_map(function($s){ return \TT24_VF\UTF_Normalizer::normalize_text((string)$s); }, $car['originalNumbers']);
        if (!empty($oem_raw)) {
          $oem_struct = array_map(function($s){ return array('mfrName' => '', 'articleNumber' => (string)$s); }, $oem_raw);
        }
      }

      if (!empty($car['tradeNumbers']) && is_array($car['tradeNumbers'])) {
        $tmp = array();
        foreach ($car['tradeNumbers'] as $val) { if (is_string($val) && trim($val)!=='') $tmp[] = \TT24_VF\UTF_Normalizer::normalize_text(trim($val)); }
        if (!empty($tmp)) $iam_raw = $tmp;
      } elseif (!empty($car['tradeNumbersDetails']) && is_array($car['tradeNumbersDetails'])) {
        $tmp = array();
        foreach ($car['tradeNumbersDetails'] as $row) {
          if (is_array($row) && !empty($row['tradeNumber'])) { $v = trim($row['tradeNumber']); if ($v!=='') $tmp[] = $v; }
        }
        if (!empty($tmp)) $iam_raw = $tmp;
      }
    }

    $normalize = function($arr){
      $n = array();
      if (is_array($arr)) {
        foreach ($arr as $v) {
          if (is_array($v)) continue;
          $v = (string)$v;
          $v = preg_replace('/^[A-ZÄÖÜß\.\-\s]+\s+/', '', $v);
          $v = strtoupper(preg_replace('/[^A-Z0-9]/', '', $v));
          $v = trim($v);
          if ($v!=='') $n[] = $v;
        }
      }
      $n = array_values(array_unique($n));
      sort($n, SORT_NATURAL);
      return $n;
    };

    if (!is_array($oem_norm)) $oem_norm = $normalize($oem_raw);
    $iam_norm = $normalize($iam_raw);

    if (is_array($oem_raw) && count($oem_raw)>0) {
      $oem_list = array_values(array_unique(array_map('trim', $oem_raw))); sort($oem_list, SORT_NATURAL);
      if (self::$mode === 'merge') {
        $prev = get_post_meta($product_id, 'tt24_oem_list', true);
        if (is_string($prev) && $prev!=='') {
          $prev_a = preg_split('/\r?\n/', $prev); if (!is_array($prev_a)) $prev_a=[];
          $oem_list = array_values(array_unique(array_merge($prev_a, $oem_list)));
          sort($oem_list, SORT_NATURAL);
        }
        $prevn = get_post_meta($product_id, 'tt24_oem_norm', true);
        $prevn_a = is_string($prevn)&&$prevn!=='' ? preg_split('/\r?\n/', $prevn) : [];
        $oem_norm = array_values(array_unique(array_merge($prevn_a, $oem_norm)));
        sort($oem_norm, SORT_NATURAL);
      }
      $oem_list = array_map(function($s){ return \TT24_VF\UTF_Normalizer::normalize_text((string)$s); }, $oem_list);
      $oem_val = implode("\n", $oem_list);
      $oemn_val = implode("\n", $oem_norm);
      self::log_msg(['pid'=>$product_id,'OEM_list'=>$oem_val,'OEM_norm'=>$oemn_val]);
      if (!self::$dry_run) { update_post_meta($product_id, 'tt24_oem_list', $oem_val); update_post_meta($product_id, 'tt24_oem_norm', $oemn_val); }
    }

    if (is_array($iam_raw) && count($iam_raw)>0) {
      $iam_list = array_values(array_unique(array_map('trim', $iam_raw))); sort($iam_list, SORT_NATURAL);
      if (self::$mode === 'merge') {
        $prev = get_post_meta($product_id, 'tt24_iam_list', true);
        if (is_string($prev) && $prev!=='') { $prev_a = preg_split('/\r?\n/', $prev); if (!is_array($prev_a)) $prev_a=[]; $iam_list = array_values(array_unique(array_merge($prev_a, $iam_list))); sort($iam_list, SORT_NATURAL); }
        $prevn = get_post_meta($product_id, 'tt24_iam_norm', true);
        $prevn_a = is_string($prevn)&&$prevn!=='' ? preg_split('/\r?\n/', $prevn) : [];
        $iam_norm = array_values(array_unique(array_merge($prevn_a, $iam_norm)));
        sort($iam_norm, SORT_NATURAL);
      }
      $iam_list = array_map(function($s){ return \TT24_VF\UTF_Normalizer::normalize_text((string)$s); }, $iam_list);
      $iam_val = implode("\n", $iam_list);
      $iamn_val = implode("\n", $iam_norm);
      self::log_msg(['pid'=>$product_id,'IAM_list'=>$iam_val,'IAM_norm'=>$iamn_val]);
      if (!self::$dry_run) { update_post_meta($product_id, 'tt24_iam_list', $iam_val); update_post_meta($product_id, 'tt24_iam_norm', $iamn_val); }
    }

    if (empty($oem_struct) && !empty($oem_raw)) {
      foreach ($oem_raw as $row) {
        if ($row === '') continue;
        $oem_struct[] = array('mfrName' => '', 'articleNumber' => (string)$row);
      }
    }

    self::$sync_stats['primary']++;

    $article_number_raw = get_post_meta($product_id, 'tt24_article_number', true);
    if (!is_string($article_number_raw) || trim($article_number_raw) === '') {
      $article_number_raw = get_post_meta($product_id, '_sku', true);
    }
    $article_number_raw = (string)$article_number_raw;
    $article_number_norm = strtoupper(trim($article_number_raw));

    $article_payload = self::build_article_payload($product_id, $article_number_raw, $car, $oem_struct, $iam_raw);
    $ctx = array(
      'sep_choice'   => self::$sep_choice,
      'save_fitment' => true,
      'skip_pdfs'    => true,
    );

    Helpers::log(['tt24_sync_before_resolve' => array(
      'sync_primary_id' => $product_id,
      'article_number'  => $article_number_norm,
      'ref_limit'       => self::$safe_fill_limit,
      'include_refs'    => self::$sync_include_refs ? 1 : 0,
    )]);

    if ($article_number_norm === '') {
      Helpers::log(['tt24_sync_match' => array(
        'sync_primary_id' => $product_id,
        'article_number'  => '',
        'note'            => 'no_article_number',
      )]);
      return true;
    }

    $match = Importer_MatchResolver::resolve($article_payload, array('ref_limit' => self::$safe_fill_limit));
    $normalized = self::normalize_match_for_primary($match, $product_id);
    if (!empty($normalized['conflict'])) {
      self::$sync_stats['conflicts']++;
      Helpers::log(['tt24_sync_match' => array(
        'sync_primary_id' => $product_id,
        'article_number'  => $article_number_norm,
        'conflict'        => true,
        'reason'          => $normalized['reason'],
        'conflict_ids'    => $normalized['conflict_ids'],
      )]);
      return true;
    }
    $match = $normalized['match'];

    $ref_ids         = array_map('intval', $match['ref_ids'] ?? array());
    $ref_found_total = (int)($match['ref_found_total'] ?? 0);
    $ref_total       = (int)($match['ref_total'] ?? 0);
    $ref_candidates  = is_array($match['ref_candidates'] ?? null) ? $match['ref_candidates'] : array();
    $ref_over_limit  = is_array($match['ref_over_limit'] ?? null) ? $match['ref_over_limit'] : array();

    Helpers::log(['tt24_sync_match' => array(
      'sync_primary_id' => $product_id,
      'article_number'  => $article_number_norm,
      'primary_id'      => $match['primary_id'] ?? 0,
      'ref_ids'         => $ref_ids,
      'ref_total'       => $ref_total,
      'ref_found_total' => $ref_found_total,
      'ref_limit'       => $match['ref_limit'] ?? self::$safe_fill_limit,
      'ref_limited'     => !empty($match['ref_limited']) ? 1 : 0,
      'include_refs'    => self::$sync_include_refs ? 1 : 0,
    )]);

    if ($ref_found_total <= 0) {
      return true;
    }

    $ref_status_map = array();
    foreach (array_merge($ref_candidates, $ref_over_limit) as $row) {
      if (!is_array($row)) continue;
      $rid = isset($row['id']) ? (int)$row['id'] : 0;
      if ($rid <= 0) continue;
      $ref_status_map[$rid] = (string)($row['status'] ?? '');
    }

    if (self::$sync_include_refs) {
      if (!empty($ref_ids)) {
        foreach ($ref_ids as $ref_id) {
          $res = Importer::safe_fill_product((int)$ref_id, $article_payload, $ctx);
          $updated = !empty($res['updated']);
          if ($updated) {
            self::$sync_stats['refs_updated']++;
          } else {
            self::$sync_stats['refs_nochange']++;
          }
          Helpers::log(['tt24_sync_ref_iter' => array(
            'article_number' => $article_number_norm,
            'ref_id'         => (int)$ref_id,
            'sku'            => self::get_product_sku((int)$ref_id),
            'status'         => $ref_status_map[(int)$ref_id] ?? '',
            'res'            => array(
              'result' => $updated ? 'updated' : 'no_fields',
              'fields' => $res['fields'] ?? array(),
            ),
          )]);
        }
      }

      $skipped_by_limit = $ref_found_total - $ref_total;
      if ($skipped_by_limit > 0) {
        self::$sync_stats['refs_skipped'] += $skipped_by_limit;
        foreach ($ref_over_limit as $row) {
          if (!is_array($row) || empty($row['id'])) continue;
          $rid = (int)$row['id'];
          Helpers::log(['tt24_sync_ref_iter' => array(
            'article_number' => $article_number_norm,
            'ref_id'         => $rid,
            'sku'            => self::get_product_sku($rid),
            'status'         => (string)($row['status'] ?? ''),
            'res'            => array(
              'result' => 'over_limit',
              'fields' => array(),
            ),
          )]);
        }
      }
    } else {
      self::$sync_stats['refs_skipped'] += $ref_found_total;
      foreach (array_merge($ref_candidates, $ref_over_limit) as $row) {
        if (!is_array($row) || empty($row['id'])) continue;
        $rid = (int)$row['id'];
        Helpers::log(['tt24_sync_ref_iter' => array(
          'article_number' => $article_number_norm,
          'ref_id'         => $rid,
          'sku'            => self::get_product_sku($rid),
          'status'         => (string)($row['status'] ?? ''),
          'res'            => array(
            'result' => 'skipped',
            'reason' => 'checkbox_off',
            'fields' => array(),
          ),
        )]);
      }
    }

    return true;
  }

  private static function normalize_match_for_primary(array $match, int $product_id){
    if (!empty($match['conflict'])) {
      return array(
        'conflict'     => true,
        'reason'       => 'resolver_conflict',
        'conflict_ids' => array_map('intval', (array)($match['conflict_ids'] ?? array())),
      );
    }

    $primary_id = isset($match['primary_id']) ? (int)$match['primary_id'] : 0;
    if ($primary_id && $primary_id !== $product_id) {
      $ids = array_map('intval', (array)($match['conflict_ids'] ?? array()));
      if (!in_array($primary_id, $ids, true)) {
        $ids[] = $primary_id;
      }
      if (!in_array($product_id, $ids, true)) {
        $ids[] = $product_id;
      }
      return array(
        'conflict'     => true,
        'reason'       => 'primary_mismatch',
        'conflict_ids' => $ids,
      );
    }

    if (!$primary_id) {
      $match['primary_id'] = $product_id;
    }

    $ref_ids = array();
    foreach ((array)($match['ref_ids'] ?? array()) as $rid) {
      $rid = (int)$rid;
      if ($rid > 0 && $rid !== $product_id) {
        $ref_ids[] = $rid;
      }
    }

    $clean_candidates = array();
    foreach ((array)($match['ref_candidates'] ?? array()) as $row) {
      if (!is_array($row)) continue;
      $rid = isset($row['id']) ? (int)$row['id'] : 0;
      if ($rid <= 0 || $rid === $product_id) continue;
      $clean_candidates[] = array(
        'id'       => $rid,
        'status'   => (string)($row['status'] ?? ''),
        'date'     => $row['date'] ?? '',
        'date_gmt' => $row['date_gmt'] ?? '',
      );
    }

    $clean_over = array();
    foreach ((array)($match['ref_over_limit'] ?? array()) as $row) {
      if (!is_array($row)) continue;
      $rid = isset($row['id']) ? (int)$row['id'] : 0;
      if ($rid <= 0 || $rid === $product_id) continue;
      $clean_over[] = array(
        'id'       => $rid,
        'status'   => (string)($row['status'] ?? ''),
        'date'     => $row['date'] ?? '',
        'date_gmt' => $row['date_gmt'] ?? '',
      );
    }

    $match['ref_ids']        = $ref_ids;
    $match['ref_candidates'] = $clean_candidates;
    $match['ref_over_limit'] = $clean_over;
    $match['ref_total']      = count($ref_ids);
    $match['ref_found_total']= count($clean_candidates) + count($clean_over);
    $match['ref_limited']    = $match['ref_found_total'] > $match['ref_total'];

    return array(
      'conflict'     => false,
      'match'        => $match,
      'reason'       => '',
      'conflict_ids' => array(),
    );
  }

  private static function build_article_payload(int $product_id, string $article_number_raw, $car, array $oem_struct, array $iam_raw){
    $payload = array(
      'articleNumber' => $article_number_raw,
    );

    if (!empty($oem_struct)) {
      $payload['oemNumbers'] = array();
      foreach ($oem_struct as $row) {
        if (!is_array($row)) continue;
        $payload['oemNumbers'][] = array(
          'mfrName'       => (string)($row['mfrName'] ?? ''),
          'articleNumber' => (string)($row['articleNumber'] ?? ''),
        );
      }
    }

    if (!empty($iam_raw)) {
      $payload['tradeNumbers'] = array_map('strval', array_values($iam_raw));
    }

    $linkages = self::normalize_car_payload($car);
    if ($linkages !== null) {
      $payload['linkages'] = $linkages;
    }

    $ean = get_post_meta($product_id, 'tt24_ean_gtin', true);
    if (is_string($ean) && trim($ean) !== '') {
      $payload['gtins'] = array(trim($ean));
    }

    $condition = get_post_meta($product_id, 'tt24_condition', true);
    if (is_string($condition) && $condition !== '') {
      $payload['misc'] = array(
        'isRemanufacturedPart' => ($condition === 'reman'),
      );
    }

    $legacy = get_post_meta($product_id, 'tt24_tecdoc_article_id', true);
    if ($legacy !== '' && $legacy !== null) {
      $payload['genericArticles'] = array(array('legacyArticleId' => (int)$legacy));
    }

    $supplier = get_post_meta($product_id, 'tt24_tecdoc_supplier_id', true);
    if ($supplier !== '' && $supplier !== null) {
      $payload['dataSupplierId'] = (int)$supplier;
    }

    return $payload;
  }

  private static function normalize_car_payload($car){
    if (is_array($car)) {
      return $car;
    }
    if (is_string($car) && $car !== '') {
      $decoded = json_decode($car, true);
      if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        return $decoded;
      }
    }
    return null;
  }

  private static function get_product_sku(int $product_id){
    $sku = get_post_meta($product_id, '_sku', true);
    return is_string($sku) ? $sku : '';
  }

  public static function prime_with_settings($force = false){
    if (self::$settings_bootstrapped && !$force) {
      return;
    }
    $settings = self::get_tt24_settings();
    self::$safe_fill_limit  = self::parse_safe_fill_limit($settings);
    self::$sync_include_refs = !empty($settings['sync_safe_fill_refs']);
    $sep = strtoupper($settings['oemiam_separator'] ?? 'LINE');
    self::$sep_choice = ($sep === 'COMMA') ? 'comma' : 'line';
    self::$settings_bootstrapped = true;
  }

  private static function get_tt24_settings(){
    if (class_exists('\\TT24_Settings')) {
      return \TT24_Settings::get();
    }
    return array();
  }

  private static function parse_safe_fill_limit($settings){
    $limit = isset($settings['safe_fill_limit']) ? (int)$settings['safe_fill_limit'] : 50;
    return max(0, $limit);
  }

  public static function refresh_bulk($args = array()){
    if (!self::lock_acquire()) { self::log_msg('Lock activo, abortando.'); return 0; }
    $started = microtime(true);
    $defaults = array('post_type'=>'product','post_status'=>'publish','fields'=>'ids','posts_per_page'=>self::$batch);
    $qargs = wp_parse_args($args, $defaults);
    $paged = 1; $total = 0; $done = 0; $errors = 0;
    do {
      $qargs['paged'] = $paged;
      $q = new \WP_Query($qargs);
      if ($paged===1) { $total = (int) $q->found_posts; }
      if (!empty($q->posts)) {
        foreach ($q->posts as $pid) {
          $ok = self::refresh_single((int)$pid);
          if (is_wp_error($ok)) {
            $errors++;
            self::$sync_stats['errors']++;
            self::log_msg(['error'=>$ok->get_error_message(),'pid'=>$pid]);
          } elseif ($ok) {
            $done++;
          }
        }
      }
      $paged++;
    } while (!empty($q->posts));
    $secs = round(microtime(true)-$started,2);
    self::$sync_stats['errors'] = $errors;
    $summary = [
      'total'          => $total,
      'done'           => $done,
      'errors'         => $errors,
      'secs'           => $secs,
      'primary'        => self::$sync_stats['primary'],
      'refs_updated'   => self::$sync_stats['refs_updated'],
      'refs_nochange'  => self::$sync_stats['refs_nochange'],
      'refs_skipped'   => self::$sync_stats['refs_skipped'],
      'conflicts'      => self::$sync_stats['conflicts'],
    ];
    $final_message = sprintf(
      'Synchronisierung abgeschlossen: %1$d aktualisiert, %2$d Ref aktualisiert, %3$d Ref ohne Änderungen, %4$d Ref übersprungen, %5$d Konflikte, %6$d Fehler.',
      self::$sync_stats['primary'],
      self::$sync_stats['refs_updated'],
      self::$sync_stats['refs_nochange'],
      self::$sync_stats['refs_skipped'],
      self::$sync_stats['conflicts'],
      self::$sync_stats['errors']
    );
    $summary['message'] = $final_message;
    self::log_msg(['summary'=>$summary]);
    self::log_msg($final_message);
    if (!empty(self::$notify) && is_email(self::$notify)) {
      $body = 'TT24 Sync resumen: '.print_r($summary,true)."\n".$final_message;
      if (!empty(self::$logfile) && file_exists(self::$logfile)) { $body .= "\nLog: ".self::$logfile; }
      @wp_mail(self::$notify, 'TT24 OEM/IAM Sync', $body);
    }
    if ( class_exists('\TT24_VF\Sync_Log_CPT') ) {
      $ctx = array(
        'mode'    => self::$mode,
        'dry_run' => self::$dry_run ? '1':'0',
        'batch'   => self::$batch,
        'fresh'   => self::$prefer_source ? '1':'0',
        'logfile' => self::$logfile,
      );
      \TT24_VF\Sync_Log_CPT::add($summary, $ctx);
    }
    self::lock_release();
    return $done;
  }
}
