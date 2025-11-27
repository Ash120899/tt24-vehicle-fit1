<?php
namespace TT24_VF;
if (!defined('ABSPATH')) exit;

/**
 * Admin: sincronización de accesorios TA (kits / oil_lines) → upsell/cross-sell + metas/ACF
 * Fuente de verdad: tt24_car_json
 */
class Admin {

  /** ==== Metas / ACF ==== */
  private const META_RELATED_ARRAY = 'tt24_zugehörige_produkte'; // array PHP (con diéresis)
  private const META_RELATED_JSON  = 'tt24_related_products';    // string JSON ASCII
  private const ACF_FIELD_NAME     = 'tt24_zugehorige_produkte'; // textarea ACF (sin diéresis)
  private const ACF_FIELD_KEY      = 'field_68dce6335b0ad';      // key declarada en tu ACF

  /** ==== GenericArticleId (clasificación idioma-agnóstico) ==== */
  private const GA_KIT      = 2420; // Montagesatz, Lader
  private const GA_OIL_LINE = 3739; // Ölleitung, Lader

  /** ==== Cola de pendientes y CRON ==== */
  private const OPT_PENDING = 'tt24_vf_pending_relations'; // option con shape: sku => [parent_id, ...]
  private const CRON_HOOK   = 'tt24_vf_pending_cron';
  
  private static $saving_guard = false;

  /** Bootstrap */
  public static function init() {
    // Metabox (resync manual + visor JSON)
    add_action('add_meta_boxes',            [__CLASS__, 'register_metabox']);
    add_action('admin_post_tt24_vf_resync', [__CLASS__, 'handle_manual_resync']);

    // Disparadores automáticos
    add_action('save_post_product', [__CLASS__, 'after_save_sync'], 20, 3);
    add_action('added_post_meta',   [__CLASS__, 'maybe_sync_on_meta'], 10, 4);
    add_action('updated_post_meta', [__CLASS__, 'maybe_sync_on_meta'], 10, 4);

    // Si guardo cualquier producto (hijo potencial), y su _sku estaba pendiente → resync padres
    add_action('save_post_product', [__CLASS__, 'maybe_process_pending_for_saved_product'], 25, 3);

    // CRON: reintenta pendientes
    add_action(self::CRON_HOOK, [__CLASS__, 'cron_process_pending']);
    add_filter('cron_schedules', [__CLASS__, 'register_cron_interval']);
    add_action('init', [__CLASS__, 'ensure_cron']);

    // Backfill visual del ACF si está vacío al abrir el editor
    add_action('load-post.php', [__CLASS__, 'backfill_acf_if_empty']);

    // ACF: si el textarea está vacío, carga desde nuestras metas
    add_filter('acf/load_value/name=tt24_zugehorige_produkte', [__CLASS__, 'acf_load_related_json'], 10, 3);
  }

  /* ===========================
   *       METABOX (UI)
   * =========================== */
  public static function register_metabox() {
    add_meta_box(
      'tt24_vf_rel',
      __('TecAlliance: Accesorios (resync)', 'tt24vf'),
      [__CLASS__, 'render_metabox'],
      'product',
      'side',
      'default'
    );
  }

  public static function acf_load_related_json($value, $post_id, $field){
    if (is_string($value) && $value !== '') return $value;
    $json = (string) get_post_meta($post_id, self::META_RELATED_JSON, true);
    if ($json !== '') return $json;
    $arr = get_post_meta($post_id, self::META_RELATED_ARRAY, true);
    if (is_array($arr)) return wp_json_encode($arr, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    return '';
  }

  public static function render_metabox(\WP_Post $post) {
    if (!current_user_can('edit_product', $post->ID)) return;

    // Prioridad: el JSON ASCII estable
    $json = (string) get_post_meta($post->ID, self::META_RELATED_JSON, true);
    if ($json === '') {
      $rels = get_post_meta($post->ID, self::META_RELATED_ARRAY, true);
      if (is_array($rels)) $json = wp_json_encode($rels, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
      else $json = (string) get_post_meta($post->ID, self::ACF_FIELD_NAME, true);
    }
    $pretty = $json !== '' ? wp_json_encode(json_decode($json, true), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : "[]";

    $action = admin_url('admin-post.php');
    $nonce  = wp_create_nonce('tt24_vf_resync_'.$post->ID);
    ?>
    <p><?php esc_html_e('Relee', 'tt24vf'); ?> <code>tt24_car_json</code>, <?php esc_html_e('resuelve SKUs → IDs y actualiza Upsell/Cross-sell.', 'tt24vf'); ?></p>
    <form method="post" action="<?php echo esc_url($action); ?>">
      <input type="hidden" name="action" value="tt24_vf_resync">
      <input type="hidden" name="pid" value="<?php echo (int)$post->ID; ?>">
      <input type="hidden" name="nonce" value="<?php echo esc_attr($nonce); ?>">
      <p><button type="submit" class="button button-primary"><?php esc_html_e('Re-sincronizar accesorios TA', 'tt24vf'); ?></button></p>
    </form>
    <p><code><?php echo esc_html(self::META_RELATED_JSON); ?></code></p>
    <textarea style="width:100%;min-height:180px;font-family:monospace;"><?php echo esc_textarea($pretty); ?></textarea>
    <?php
  }

  public static function handle_manual_resync() {
    $pid   = isset($_POST['pid']) ? absint($_POST['pid']) : 0;
    $nonce = isset($_POST['nonce']) ? (string) $_POST['nonce'] : '';
    if (!$pid || !wp_verify_nonce($nonce, 'tt24_vf_resync_'.$pid)) wp_die(__('Permisos insuficientes.', 'tt24vf'));
    if (!current_user_can('edit_product', $pid))                 wp_die(__('No autorizado.', 'tt24vf'));
    self::sync_related_from_carjson($pid);
    wp_safe_redirect( admin_url('post.php?post='.$pid.'&action=edit') );
    exit;
  }

  /* ===========================
   *   DISPARADORES AUTOMÁTICOS
   * =========================== */
public static function after_save_sync($post_id, \WP_Post $post, $update){
  if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
  if ($post->post_type !== 'product') return;
  if (wp_is_post_revision($post_id)) return;

  // Si estamos guardando nosotros mismos, no volver a entrar
  if (self::$saving_guard) return;

  self::sync_related_from_carjson((int)$post_id);
}


  public static function maybe_sync_on_meta($meta_id, $object_id, $meta_key, $meta_value){
    if ($meta_key !== 'tt24_car_json') return;
    if (get_post_type($object_id) !== 'product') return;
    static $running = [];
    if (!empty($running[$object_id])) return;
    $running[$object_id] = true;
    self::sync_related_from_carjson((int)$object_id);
    $running[$object_id] = false;
  }

  /** Si guardo un PRODUCTO (hijo potencial) y su SKU estaba en cola → resync de todos sus padres */
  public static function maybe_process_pending_for_saved_product($post_id, \WP_Post $post, $update){
    if ($post->post_type !== 'product') return;
    $sku = (string) get_post_meta($post_id, '_sku', true);
    if ($sku === '') return;

    $pend = self::get_pending();
    if (empty($pend[$sku]) || !is_array($pend[$sku])) return;

    $parents = array_values(array_unique(array_map('intval', (array)$pend[$sku])));
    unset($pend[$sku]);
    self::set_pending($pend);

    foreach ($parents as $pid) self::sync_related_from_carjson($pid);
    self::log('PENDING resolved by SKU save', ['sku'=>$sku, 'parents'=>$parents]);
  }

  /** Backfill del ACF si está vacío al cargar el editor (lee tt24_related_products) */
  public static function backfill_acf_if_empty(){
    if (empty($_GET['post'])) return;
    $pid = (int) $_GET['post'];
    if ($pid <= 0 || get_post_type($pid) !== 'product') return;

    $acf_val = (string) get_post_meta($pid, self::ACF_FIELD_NAME, true);
    if ($acf_val !== '') return;

    $json = (string) get_post_meta($pid, self::META_RELATED_JSON, true);
    if ($json === '') return;

    update_post_meta($pid, self::ACF_FIELD_NAME, $json);
    update_post_meta($pid, '_'.self::ACF_FIELD_NAME, self::ACF_FIELD_KEY);
    self::log('ACF backfilled on load', ['pid'=>$pid, 'name'=>self::ACF_FIELD_NAME]);
  }

  /* ===========================
   *    LÓGICA PRINCIPAL SYNC
   * =========================== */
  public static function sync_related_from_carjson(int $product_id){
    if ($product_id <= 0) return;
    if (!function_exists('wc_get_product')) return;

    // 1) Fuente de verdad
    $car = get_post_meta($product_id, 'tt24_car_json', true);
    if (is_string($car)) {
      $tmp = json_decode($car, true);
      if (json_last_error() === JSON_ERROR_NONE && is_array($tmp)) $car = $tmp;
    }
    if (!is_array($car)) {
      self::persist_related($product_id, []);
      self::log('REL no car json', ['pid'=>$product_id]);
      return;
    }

    /* --- A) MAPEO ACF desde JSON (no pisa si ya hay valor manual) --- */
    self::update_core_acf_fields($product_id, $car);

    /* --- B) ACCESORIOS y relaciones Woo --- */
    if (empty($car['accessoryList']) || !is_array($car['accessoryList'])) {
      self::persist_related($product_id, []);
      self::log('REL no accessoryList', ['pid'=>$product_id]);
      return;
    }

    $rels = self::normalize_ta_accessories($car['accessoryList']);

    // Resolver product_id por SKU (batch)
    $skus  = array_values(array_unique(array_filter(array_map(function($r){
      return is_array($r) ? (string)($r['sku'] ?? '') : '';
    }, $rels))));
    $found = self::resolve_products_by_skus_batch($skus); // sku => product_id

    $missing = [];
    foreach ($rels as &$r) {
      $sku = (string)$r['sku'];
      $pid = isset($found[$sku]) ? (int)$found[$sku] : 0;
      $r['product_id'] = $pid > 0 ? $pid : null;
      if ($pid <= 0) $missing[] = $sku;
    }
    unset($r);

    // Guardar siempre (UI + ACF)
    self::persist_related($product_id, $rels);

    // Aplicar relaciones Woo
    self::apply_woo_relations($product_id, $rels);

    // Registrar pendientes (no encontrados)
    if (!empty($missing)) self::register_pending_skus($missing, $product_id);

    // Limpiar transients
    if (function_exists('wc_delete_product_transients')) wc_delete_product_transients($product_id);

    self::log('REL sync ok', [
      'pid'     => $product_id,
      'rels'    => array_map(function($r){ return [
        'type'=>$r['type'], 'sku'=>$r['sku'], 'product_id'=>$r['product_id'], 'ga'=>$r['ga'], 'qty'=>$r['qty'],
      ];}, $rels),
      'missing' => array_values(array_unique($missing)),
    ]);
  }

  /** ==== MAPEO ACF SIMPLE (desde tt24_car_json) ==== */
  private static function update_core_acf_fields(int $product_id, array $car, array $rels = []): void {
    $crit = self::criteria_map($car);

    // ayudante: guardar solo si el campo está vacío (no pisar edición manual)
    $maybeSet = function(string $meta_key, $value) use ($product_id){
      $value = is_string($value) ? trim($value) : $value;
      if ($value === '' || $value === null) return;
      $current = get_post_meta($product_id, $meta_key, true);
      if ($current !== '' && $current !== null) return;
      update_post_meta($product_id, $meta_key, $value);
      if (function_exists('update_field')) @update_field($meta_key, $value, $product_id);
    };

    // 1) Calidad (120), 2) Aufladungsart (492), 3) Garantía (1553), 4) Accesorio recomendado (1538)
    $maybeSet('tt24_quality',               $crit[120]  ?? '');
    $maybeSet('tt24_charge_type',           $crit[492]  ?? '');
    $maybeSet('tt24_warranty',              $crit[1553] ?? '');
    $maybeSet('tt24_recommended_accessory', $crit[1538] ?? '');

    // 5) Artículo fabricante
    $maybeSet('tt24_article_number', (string)($car['articleNumber'] ?? ''));

    // 6) EAN/GTIN (tu campo existente)
    if (!empty($car['gtins']) && is_array($car['gtins'])) {
      $maybeSet('tt24_ean_gtin', (string)$car['gtins'][0]);
    }

    // 7) Zustand (lógica robusta)
    $zustand = self::compute_zustand($car, $product_id);
  //  $maybeSet('tt24_zustand', $zustand);
  // Siempre fijar/corregir el Zustand según la regla estricta
$currentZ = (string) get_post_meta($product_id, 'tt24_zustand', true);
if ($zustand !== '' && strtoupper($currentZ) !== strtoupper($zustand)) {
  update_post_meta($product_id, 'tt24_zustand', $zustand);
  if (function_exists('update_field')) {
    @update_field('tt24_zustand', $zustand, $product_id);
  }
}


    // 8) Línea de números (principal + accesorios, solo números)
    $bundle = self::generate_bundle_numbers($car);
    $maybeSet('tt24_brand_bundle_line', $bundle);
  }

  /** Devuelve [criteriaId] => formattedValue|rawValue */
  private static function criteria_map(array $car): array {
    $out = [];
    if (!empty($car['articleCriteria']) && is_array($car['articleCriteria'])) {
      foreach ($car['articleCriteria'] as $c) {
        if (!is_array($c) || !isset($c['criteriaId'])) continue;
        $id  = (int) $c['criteriaId'];
        $val = (string) ($c['formattedValue'] ?? $c['rawValue'] ?? '');
        $val = self::fix_umlauts($val);   // ← AÑADE ESTA LÍNEA
        if ($id && $val !== '') $out[$id] = $val;
      }
    }
    return $out;
  }

    /** Convierte “u00e4”, “\u00e4”, latin-1, etc. → UTF-8 correcto y normalizado (NFC) */
  private static function fix_umlauts($value){
    if (!is_string($value) || $value === '') return $value;
    $out = $value;

    // Caso 1: “u00e4” (sin backslash). Convierte cada u00XX a un byte
    $out = preg_replace_callback('/(?<!\\\\)u00([0-9a-fA-F]{2})/', function($m){
      return chr(hexdec($m[1]));
    }, $out);

    // Caso 2: “\u00e4” (con backslash). Usa json_decode para decodificar unicode
    if (preg_match('/\\\\u[0-9a-fA-F]{4}/', $out)) {
      $json = '"'.addcslashes($out, "\"\\").'"';
      $decoded = json_decode($json);
      if (is_string($decoded)) $out = $decoded;
    }

    // Caso 3: si aún no es UTF-8 válido, intenta desde latin-1 / Windows-1252
    if (!mb_check_encoding($out, 'UTF-8')) {
      $out = @mb_convert_encoding($out, 'UTF-8', 'ISO-8859-1,Windows-1252');
    }

    // Normaliza (requiere intl). Evita combinaciones raras (ä → U+00E4)
    if (class_exists('\Normalizer')) {
      $out = \Normalizer::normalize($out, \Normalizer::FORM_C);
    }

    return $out;
  }


/**
 * Regla estricta:
 * - Si articleNumber o _sku TERMINAN en "RED"  => Wiederaufbereitet
 * - En cualquier otro caso                      => Neu
 */
private static function compute_zustand(array $car, int $product_id): string {
  $article = strtoupper(trim((string)($car['articleNumber'] ?? '')));
  $skuMeta = strtoupper(trim((string) get_post_meta($product_id, '_sku', true)));

  $endsWithRed = function(string $s): bool {
    return ($s !== '') && (bool) preg_match('/RED$/', $s);
  };

  return ($endsWithRed($article) || $endsWithRed($skuMeta)) ? 'Wiederaufbereitet' : 'Neu';
}




  /** Construye "principal, acc1, acc2, ..." solo desde tt24_car_json */
  private static function generate_bundle_numbers(array $car): string {
    $main = isset($car['articleNumber']) ? trim((string)$car['articleNumber']) : '';
    $acc  = [];
    if (!empty($car['accessoryList']) && is_array($car['accessoryList'])) {
      foreach ($car['accessoryList'] as $a) {
        if (!is_array($a)) continue;
        $sku = isset($a['articleNumber']) ? trim((string)$a['articleNumber']) : '';
        if ($sku !== '') $acc[] = $sku;
      }
    }
    $acc   = array_values(array_unique($acc));
    $parts = array_values(array_filter(array_merge([$main], $acc)));
    return implode(', ', $parts);
  }

  /** Normaliza accessoryList TA → {type, sku, ga, qty, product_id:null, source:'TA'} */
  private static function normalize_ta_accessories(array $list){
    $out = [];
    foreach ($list as $a){
      if (!is_array($a)) continue;
      $ga  = isset($a['genericArticleId']) ? (int)$a['genericArticleId'] : 0;
      $sku = (string)($a['articleNumber'] ?? '');
      $qty = isset($a['quantity']) ? (int)$a['quantity'] : 1;
      if ($sku === '' || $ga <= 0) continue;

      $type = null;
      if     ($ga === self::GA_KIT)      $type = 'kit';
      elseif ($ga === self::GA_OIL_LINE) $type = 'oil_line';

      if (!$type) {
        $gad = strtolower((string)($a['genericArticleDescription'] ?? ''));
        if (strpos($gad, 'montagesatz') !== false) $type = 'kit';
        if (strpos($gad, 'ölle') !== false || strpos($gad, 'oelleitung') !== false || strpos($gad, 'oelleit') !== false) $type = 'oil_line';
      }
      if (!$type) continue;

      $out[] = [
        'type'       => $type,
        'sku'        => $sku,
        'ga'         => $ga,
        'qty'        => $qty,
        'product_id' => null,
        'source'     => 'TA',
      ];
    }

    // Unificar duplicados por (type, sku)
    $keyed = [];
    foreach ($out as $r){
      $k = $r['type'].'|'.$r['sku'];
      if (!isset($keyed[$k])) $keyed[$k] = $r;
      else $keyed[$k]['qty'] += max(1, (int)$r['qty']);
    }
    return array_values($keyed);
  }

  /** Batch: sku[] → [sku => product_id] */
  private static function resolve_products_by_skus_batch(array $skus){
    global $wpdb;
    $skus = array_values(array_unique(array_filter(array_map('strval', $skus))));
    if (!$skus) return [];

    $placeholders = implode(',', array_fill(0, count($skus), '%s'));
    $sql = "
      SELECT pm.meta_value AS sku, p.ID AS product_id
      FROM {$wpdb->postmeta} pm
      INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
      WHERE pm.meta_key = '_sku'
        AND pm.meta_value IN ($placeholders)
        AND p.post_type = 'product'
        AND p.post_status IN ('publish','draft','pending','private')
      LIMIT " . (int)(count($skus) * 2);

    $rows = $wpdb->get_results($wpdb->prepare($sql, $skus), ARRAY_A);
    $out  = [];
    foreach ($rows as $r) {
      $sku = (string)$r['sku'];
      $pid = (int)$r['product_id'];
      if ($sku !== '' && $pid > 0) $out[$sku] = $pid;
    }
    return $out;
  }

  /** Persiste en: array PHP + JSON ASCII + ACF textarea (name) + puntero _name→key (sin pisarlo) */
  private static function persist_related(int $product_id, array $rels){
    // 1) Array PHP
    update_post_meta($product_id, self::META_RELATED_ARRAY, $rels);
    // 2) JSON ASCII
    $json = wp_json_encode($rels, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    update_post_meta($product_id, self::META_RELATED_JSON, $json);
    // 3) ACF (si existe)
    if (function_exists('update_field')) {
      @update_field(self::ACF_FIELD_KEY,  $json, $product_id);
      @update_field(self::ACF_FIELD_NAME, $json, $product_id);
    }
    // 4) Meta plano que ACF leerá en el textarea
    update_post_meta($product_id, self::ACF_FIELD_NAME, $json);
    // 5) Puntero ACF (_name → field key) si no existe
    $ptr_key = '_'.self::ACF_FIELD_NAME;
    $current_ptr = (string) get_post_meta($product_id, $ptr_key, true);
    if ($current_ptr === '') {
      update_post_meta($product_id, $ptr_key, self::ACF_FIELD_KEY);
    } elseif ($current_ptr !== self::ACF_FIELD_KEY) {
      self::log('ACF pointer differs; keeping existing key', ['pid'=>$product_id,'have'=>$current_ptr,'want'=>self::ACF_FIELD_KEY]);
    }
  }

  /** Aplica upsells (kits) y cross-sells (oil_lines) preservando relaciones no-TA */
private static function apply_woo_relations(int $product_id, array $rels){
  // 1) Construir listas nuevas desde $rels
  $kit_ids = array_values(array_unique(array_filter(array_map(function($r){
    return ($r['type']==='kit' && !empty($r['product_id'])) ? (int)$r['product_id'] : null;
  }, $rels)), SORT_NUMERIC));

  $oil_ids = array_values(array_unique(array_filter(array_map(function($r){
    return ($r['type']==='oil_line' && !empty($r['product_id'])) ? (int)$r['product_id'] : null;
  }, $rels)), SORT_NUMERIC));

  // 2) Estado actual leído del producto (si Woo está cargado) o de meta
  if (function_exists('wc_get_product')) {
    $product = wc_get_product($product_id);
    $current_ups   = $product ? array_map('intval', (array) $product->get_upsell_ids())   : (array) get_post_meta($product_id, '_upsell_ids', true);
    $current_cross = $product ? array_map('intval', (array) $product->get_cross_sell_ids()) : (array) get_post_meta($product_id, '_crosssell_ids', true);
  } else {
    $current_ups   = (array) get_post_meta($product_id, '_upsell_ids', true);
    $current_cross = (array) get_post_meta($product_id, '_crosssell_ids', true);
  }

  // 3) Preservar relaciones NO gestionadas por TA (quitamos las de TA previas)
  $prev = get_post_meta($product_id, self::META_RELATED_ARRAY, true);
  $prev_managed_ups = [];
  $prev_managed_x   = [];
  if (is_array($prev)) {
    foreach ($prev as $r){
      if (!is_array($r) || empty($r['product_id'])) continue;
      if (($r['type'] ?? '') === 'kit')      $prev_managed_ups[] = (int)$r['product_id'];
      if (($r['type'] ?? '') === 'oil_line') $prev_managed_x[]   = (int)$r['product_id'];
    }
  }

  $next_ups = array_values(array_unique(array_merge(
    array_diff($current_ups, $prev_managed_ups),
    $kit_ids
  ), SORT_NUMERIC));

  $next_cross = array_values(array_unique(array_merge(
    array_diff($current_cross, $prev_managed_x),
    $oil_ids
  ), SORT_NUMERIC));

  // 4) Escribir metas DIRECTAMENTE (sin $product->save())
  $changed_ups   = (implode(',', $next_ups)   !== implode(',', $current_ups));
  $changed_cross = (implode(',', $next_cross) !== implode(',', $current_cross));

  if ($changed_ups) {
    update_post_meta($product_id, '_upsell_ids', $next_ups);
  }
  if ($changed_cross) {
    update_post_meta($product_id, '_crosssell_ids', $next_cross);
  }

  // 5) Limpiar transients (seguro, no dispara save_post)
  if (function_exists('wc_delete_product_transients')) {
    wc_delete_product_transients($product_id);
    foreach (array_merge($kit_ids, $oil_ids) as $rid) {
      wc_delete_product_transients($rid);
    }
  }

  self::log('REL applied (meta only)', [
    'pid'        => $product_id,
    'ups_prev'   => $current_ups,
    'ups_next'   => $next_ups,
    'cross_prev' => $current_cross,
    'cross_next' => $next_cross,
    'changed_u'  => $changed_ups,
    'changed_c'  => $changed_cross,
  ]);
}



  /* ===========================
   *       COLA DE PENDIENTES
   * =========================== */
  private static function register_pending_skus(array $skus, int $parent_id){
    $parent_id = (int)$parent_id; if ($parent_id <= 0) return;
    $pend = self::get_pending();
    foreach ($skus as $s) {
      $sku = (string)$s; if ($sku === '') continue;
      if (empty($pend[$sku])) $pend[$sku] = [];
      $pend[$sku][$parent_id] = $parent_id;
    }
    self::set_pending($pend);
    self::log('PENDING registered', ['parent'=>$parent_id, 'skus'=>array_values(array_unique($skus))]);
  }

  private static function get_pending(){ $o = get_option(self::OPT_PENDING, []); return is_array($o) ? $o : []; }
  private static function set_pending(array $pend){ update_option(self::OPT_PENDING, $pend, false); }

  public static function cron_process_pending(){
    $pend = self::get_pending(); if (!$pend) return;
    $skus   = array_keys($pend);
    $found  = self::resolve_products_by_skus_batch($skus); // sku => pid
    $changed = false;

    foreach ($pend as $sku => $parents) {
      $pid_child = isset($found[$sku]) ? (int)$found[$sku] : 0;
      if ($pid_child > 0) {
        $parents = array_values(array_unique(array_map('intval', (array)$parents)));
        foreach ($parents as $p) self::sync_related_from_carjson($p);
        unset($pend[$sku]); $changed = true;
        self::log('PENDING resolved by CRON', ['sku'=>$sku, 'parents'=>$parents]);
      }
    }
    if ($changed) self::set_pending($pend);
  }

  public static function register_cron_interval($schedules){
    if (!isset($schedules['quarterhour'])) {
      $schedules['quarterhour'] = ['interval' => 15 * 60, 'display' => __('Cada 15 minutos', 'tt24vf')];
    }
    return $schedules;
  }
  public static function ensure_cron(){
    if (!wp_next_scheduled(self::CRON_HOOK)) {
      wp_schedule_event(time() + 60, 'quarterhour', self::CRON_HOOK);
    }
  }

  /* ===========================
   *           LOG
   * =========================== */
  private static function log($msg, $ctx = null){
    if ($ctx !== null && !is_scalar($ctx)) $ctx = wp_json_encode($ctx, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if (class_exists('\TT24_FA\Log')) \TT24_FA\Log::write((string)$msg, $ctx);
    else error_log('[TT24_VF] '.$msg.($ctx ? ' :: '.$ctx : ''));
  }
}
