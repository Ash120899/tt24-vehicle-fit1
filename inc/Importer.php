<?php
namespace TT24_VF;
if (!defined('ABSPATH')) exit;

class Importer_MatchResolver {

  private const PRIMARY_STATUSES = ['publish','pending','draft'];
  private const REF_STATUSES     = ['publish','pending','draft'];

  public static function resolve(array $article, array $args = []){
    $article_number_raw  = (string)($article['articleNumber'] ?? '');
    $article_number_norm = self::normalize_article_number($article_number_raw);
    $legacy_id           = self::extract_legacy_id($article);
    $ref_limit           = isset($args['ref_limit']) ? max(0, (int)$args['ref_limit']) : 50;

    $steps        = [];
    $conflict     = false;
    $conflict_ids = [];
    $primary_id   = 0;
    $primary_rule = '';
    $primary_choice_meta = [];

    if ($article_number_norm !== '') {
      $primary_meta_candidates = self::query_primary_candidates('tt24_article_number', $article_number_norm);
      $steps[] = self::format_step('ARTICLE_NUMBER', $article_number_norm, wp_list_pluck($primary_meta_candidates, 'id'));
      if (!empty($primary_meta_candidates)) {
        $choice = self::select_primary($primary_meta_candidates);
        if ($choice['status'] === 'ok') {
          $primary_id = (int)$choice['id'];
          $primary_rule = 'ARTICLE_NUMBER';
          $primary_choice_meta = $choice['candidate'];
        } elseif ($choice['status'] === 'conflict') {
          $conflict = true;
          $conflict_ids = $choice['ids'];
        }
      }
    }

    if (!$primary_id && !$conflict && $article_number_norm !== '') {
      $primary_sku_candidates = self::query_primary_candidates('_sku', $article_number_norm);
      $steps[] = self::format_step('SKU', $article_number_norm, wp_list_pluck($primary_sku_candidates, 'id'));
      if (!empty($primary_sku_candidates)) {
        $choice = self::select_primary($primary_sku_candidates);
        if ($choice['status'] === 'ok') {
          $primary_id = (int)$choice['id'];
          $primary_rule = 'SKU';
          $primary_choice_meta = $choice['candidate'];
        } elseif ($choice['status'] === 'conflict') {
          $conflict = true;
          $conflict_ids = $choice['ids'];
        }
      }
    }

    $ref_data = [
      'ref_ids'          => [],
      'ref_total'        => 0,
      'ref_found_total'  => 0,
      'ref_limited'      => false,
      'ref_over_limit'   => [],
      'ref_candidates'   => [],
      'ref_limit'        => $ref_limit,
    ];

    if ($article_number_norm !== '') {
      $ref_data = self::query_ref_candidates($article_number_norm, $primary_id, $ref_limit);
    }

    return [
      'articleNumber'      => $article_number_raw,
      'articleNumberNorm'  => $article_number_norm,
      'legacyId'           => $legacy_id,
      'primary_id'         => $primary_id,
      'primary_rule'       => $primary_rule,
      'primary_candidate'  => $primary_choice_meta,
      'conflict'           => $conflict,
      'conflict_ids'       => array_map('intval', $conflict_ids),
      'ref_ids'            => $ref_data['ref_ids'],
      'ref_total'          => $ref_data['ref_total'],
      'ref_found_total'    => $ref_data['ref_found_total'],
      'ref_limited'        => $ref_data['ref_limited'],
      'ref_limit'          => $ref_data['ref_limit'],
      'ref_candidates'     => $ref_data['ref_candidates'],
      'ref_over_limit'     => $ref_data['ref_over_limit'],
      'steps'              => $steps,
    ];
  }

  public static function extract_legacy_id(array $article){
    if (!empty($article['genericArticles'][0]['legacyArticleId'])) {
      return (int)$article['genericArticles'][0]['legacyArticleId'];
    }
    return 0;
  }

  public static function extract_gtin(array $article){
    if (!empty($article['gtins'][0])) {
      return (string)$article['gtins'][0];
    }
    return '';
  }

  private static function select_primary(array $candidates){
    if (!$candidates) {
      return ['status' => 'none'];
    }

    $by_status = [
      'publish' => [],
      'pending' => [],
      'draft'   => [],
    ];

    foreach ($candidates as $row) {
      $status = $row['status'];
      if (isset($by_status[$status])) {
        $by_status[$status][] = $row;
      }
    }

    $priority = [];
    foreach (['publish','pending','draft'] as $status) {
      if (!empty($by_status[$status])) {
        $priority = $by_status[$status];
        break;
      }
    }

    if (!$priority) {
      $priority = $candidates;
    }

    if (count($priority) === 1) {
      $only = $priority[0];
      return ['status' => 'ok', 'id' => (int)$only['id'], 'candidate' => $only];
    }

    $latest = [];
    $latest_ts = null;

    foreach ($priority as $row) {
      $raw = ($row['date_gmt'] && $row['date_gmt'] !== '0000-00-00 00:00:00') ? $row['date_gmt'] : $row['date'];
      $ts = $raw ? strtotime($raw) : 0;
      if ($latest_ts === null || $ts > $latest_ts) {
        $latest_ts = $ts;
        $latest = [$row];
      } elseif ($ts === $latest_ts) {
        $latest[] = $row;
      }
    }

    if (count($latest) === 1) {
      $only = $latest[0];
      return ['status' => 'ok', 'id' => (int)$only['id'], 'candidate' => $only];
    }

    $conflict_ids = array_map('intval', wp_list_pluck($latest ?: $priority, 'id'));
    return ['status' => 'conflict', 'ids' => $conflict_ids];
  }

  private static function format_step($rule, $value, array $ids){
    return [
      'rule'   => $rule,
      'value'  => $value,
      'ids'    => array_map('intval', $ids),
    ];
  }

  private static function query_primary_candidates(string $meta_key, string $normalized_value){
    if ($normalized_value === '') {
      return [];
    }

    $rows = self::fetch_meta_matches($meta_key, $normalized_value, self::PRIMARY_STATUSES, 0);
    if (!$rows) {
      return [];
    }

    $allowed = [];
    foreach ($rows as $row) {
      $allowed[] = [
        'id'       => (int)$row['ID'],
        'status'   => $row['post_status'],
        'date'     => $row['post_date'],
        'date_gmt' => $row['post_date_gmt'],
      ];
    }

    return $allowed;
  }

  private static function query_ref_candidates(string $article_norm, int $primary_id, int $ref_limit){
    global $wpdb;

    $ref_limit = max(0, (int)$ref_limit);
    $article_norm = strtoupper(trim($article_norm));

    if ($article_norm === '') {
      return [
        'ref_ids'         => [],
        'ref_total'       => 0,
        'ref_found_total' => 0,
        'ref_limited'     => false,
        'ref_over_limit'  => [],
        'ref_candidates'  => [],
        'ref_limit'       => $ref_limit,
      ];
    }

    $statuses = self::REF_STATUSES;
    $params   = ['tt24_article_number', $article_norm];

    $sql = "SELECT p.ID, p.post_status, p.post_date, p.post_date_gmt\n            FROM {$wpdb->posts} p\n            INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID\n            WHERE pm.meta_key = %s\n              AND p.post_type = 'product'\n              AND UPPER(TRIM(pm.meta_value)) = %s";

    if (!empty($statuses)) {
      $placeholders = implode(',', array_fill(0, count($statuses), '%s'));
      $sql .= " AND p.post_status IN ({$placeholders})";
      $params = array_merge($params, $statuses);
    }

    if ($primary_id > 0) {
      $sql .= " AND p.ID <> %d";
      $params[] = (int)$primary_id;
    }

    $sql .= " ORDER BY (p.post_status='publish') DESC, p.post_date DESC, p.ID DESC";

    $prepared = $wpdb->prepare($sql, $params);
    $rows = $wpdb->get_results($prepared, ARRAY_A);

    if (!$rows) {
      return [
        'ref_ids'         => [],
        'ref_total'       => 0,
        'ref_found_total' => 0,
        'ref_limited'     => false,
        'ref_over_limit'  => [],
        'ref_candidates'  => [],
        'ref_limit'       => $ref_limit,
      ];
    }

    $all = [];
    foreach ($rows as $row) {
      $all[] = [
        'id'       => (int)$row['ID'],
        'status'   => (string)$row['post_status'],
        'date'     => $row['post_date'],
        'date_gmt' => $row['post_date_gmt'],
      ];
    }

    if ($ref_limit > 0) {
      $limited    = array_slice($all, 0, $ref_limit);
      $over_limit = array_slice($all, $ref_limit);
    } else {
      $limited    = $all;
      $over_limit = [];
    }

    return [
      'ref_ids'         => array_map('intval', wp_list_pluck($limited, 'id')),
      'ref_total'       => count($limited),
      'ref_found_total' => count($all),
      'ref_limited'     => count($all) > count($limited),
      'ref_over_limit'  => $over_limit,
      'ref_candidates'  => $limited,
      'ref_limit'       => $ref_limit,
    ];
  }

  private static function fetch_meta_matches(string $meta_key, string $normalized_value, array $statuses, int $limit){
    global $wpdb;

    $normalized_value = strtoupper(trim($normalized_value));

    if ($normalized_value === '') {
      return [];
    }

    $sql = "SELECT p.ID, p.post_status, p.post_date, p.post_date_gmt\n            FROM {$wpdb->posts} p\n            INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID\n            WHERE pm.meta_key = %s\n              AND p.post_type = 'product'\n              AND UPPER(TRIM(pm.meta_value)) = %s";

    $params = [$meta_key, $normalized_value];

    if ($statuses) {
      $placeholders = implode(',', array_fill(0, count($statuses), '%s'));
      $sql .= " AND p.post_status IN ({$placeholders})";
      $params = array_merge($params, $statuses);
    }

    $sql .= " ORDER BY p.ID ASC";

    if ($limit > 0) {
      $sql .= " LIMIT %d";
      $params[] = $limit;
    }

    $prepared = $wpdb->prepare($sql, $params);
    return $wpdb->get_results($prepared, ARRAY_A);
  }

  private static function normalize_article_number($value){
    return strtoupper(trim((string)$value));
  }
}

class Importer {

  public static function init(){
    add_action('admin_post_tt24_vf_preview',[__CLASS__,'preview']);
    add_action('admin_post_tt24_vf_import',[__CLASS__,'import']);
  }

  /* ------------------------------- UI helpers ------------------------------- */
  private static function notice($type, $msg){
    printf(
      '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
      esc_attr($type),
      wp_kses_post($msg)
    );
  }

  private static function print_notices(){
    // Error de pasos anteriores
    if ( isset($_GET['tt24_err']) ) {
      $err = get_transient('tt24_vf_last_error');
      if ($err) {
        self::notice('error', esc_html($err));
        delete_transient('tt24_vf_last_error');
      } else {
        self::notice('error', esc_html__('Ha ocurrido un error en el proceso.', 'tt24'));
      }
    }

    // Resumen de importación
    if ( isset($_GET['created']) || isset($_GET['updated_primary']) || isset($_GET['errors']) ) {
      $created         = absint($_GET['created'] ?? 0);
      $updated_primary = absint($_GET['updated_primary'] ?? 0);
      $updated_ref     = absint($_GET['updated_ref'] ?? 0);
      $refs_nochange   = absint($_GET['refs_nochange'] ?? 0);
      $refs_skipped    = absint($_GET['refs_skipped'] ?? ($_GET['skipped_ref_off'] ?? 0));
      $conflicts       = absint($_GET['conflicts'] ?? 0);
      $errors          = absint($_GET['errors']  ?? 0);

      $sum_key = 'tt24_vf_last_summary_'.get_current_user_id();
      $sum = get_transient($sum_key);
      $detail = '';
      if ( is_array($sum) ) {
        $c = array_slice((array)($sum['created_skus'] ?? []), 0, 10);
        $u = array_slice((array)($sum['updated_primary_skus'] ?? []), 0, 10);
        if ($c) $detail .= '<br><small><strong>'.esc_html__('Creados', 'tt24').':</strong> '.esc_html(implode(', ', $c)). (count($sum['created_skus']??[])>10?' …':'') .'</small>';
        if ($u) $detail .= '<br><small><strong>'.esc_html__('Primary', 'tt24').':</strong> '.esc_html(implode(', ', $u)). (count($sum['updated_primary_skus']??[])>10?' …':'') .'</small>';
        if (!empty($sum['details'])) {
          $detail .= '<br><small>'.esc_html__('Ver detalle en logs TT24 (safe-fill/refs).', 'tt24').'</small>';
        }
        delete_transient($sum_key);
      }

      $type = ($errors || $conflicts) ? 'warning' : 'success';

      if ($created === 0 && $updated_primary === 0 && $updated_ref > 0 && $refs_skipped === 0 && $conflicts === 0 && $errors === 0) {
        $msg = sprintf(
          esc_html__('Import abgeschlossen: 0 erstellt, 0 aktualisiert, %1$d Ref aktualisiert (kein Primärprodukt), %2$d Ref ohne Änderungen, 0 Ref übersprungen, 0 Konflikte, 0 Fehler.', 'tt24'),
          $updated_ref,
          $refs_nochange
        );
      } elseif ($created === 0 && $updated_primary === 0 && $updated_ref === 0 && $refs_skipped === 0 && $conflicts > 0 && $errors === 0) {
        $msg = sprintf(
          esc_html__('Import abgeschlossen: 0 erstellt, 0 aktualisiert, 0 Ref aktualisiert, 0 Ref ohne Änderungen, 0 Ref übersprungen, %1$d Konflikte (mehrere Primärkandidaten), 0 Fehler.', 'tt24'),
          $conflicts
        );
      } else {
        $msg = sprintf(
          esc_html__('Import abgeschlossen: %1$d erstellt, %2$d aktualisiert, %3$d Ref aktualisiert, %4$d Ref ohne Änderungen, %5$d Ref übersprungen, %6$d Konflikte, %7$d Fehler.', 'tt24'),
          $created,
          $updated_primary,
          $updated_ref,
          $refs_nochange,
          $refs_skipped,
          $conflicts,
          $errors
        );
      }
      self::notice($type, $msg . $detail);
    }

    // Vorschau lista
    if ( isset($_GET['k']) ) {
      $k = sanitize_text_field($_GET['k']);
      $d = get_transient('tt24_vf_prev_'.$k);
      if ( $d && is_array($d) ) {
        $count = !empty($d['articles']) && is_array($d['articles']) ? count($d['articles']) : 0;
        self::notice('info', sprintf(esc_html__('Vorschau lista: %d Artikel para seleccionar.', 'tt24'), $count));
      }
    }
  }

  /* --------------------------------- Página -------------------------------- */
  public static function page(){
    if ( ! current_user_can('manage_woocommerce') && ! current_user_can('manage_options') ) {
      wp_die( esc_html__('No tienes permisos.', 'tt24') );
    }

    self::print_notices();

    // Opciones unificadas
    $opts = class_exists('\TT24_Settings') ? \TT24_Settings::get() : [];

    // Mapeo separador global (COMMA|LINE) -> UI (comma|line)
    $global_sep = strtoupper($opts['oemiam_separator'] ?? 'LINE');
    $sep = ($global_sep === 'COMMA') ? 'comma' : 'line';

    // Defaults desde Ajustes
    $def_supplier   = isset($opts['supplier_id']) ? (int)$opts['supplier_id'] : 128;
    $def_exact      = !empty($opts['exact_match_default']);
    $def_skip_imgs  = !empty($opts['omit_images_default']);
    $def_skip_pdfs  = !empty($opts['omit_pdfs_default']); // por defecto viene en 1

    // Mantener valores si venimos de un postback
    $numbers_old = isset($_REQUEST['numbers']) ? (string) wp_unslash($_REQUEST['numbers']) : '';
    $query_old   = isset($_REQUEST['query'])   ? sanitize_text_field(wp_unslash($_REQUEST['query'])) : '';

    ?>
    <div class="wrap"><h1>Importar Artículos (FINAL)</h1>

      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="tt24_vf_preview">
        <?php wp_nonce_field('tt24_vf_preview'); ?>
        <table class="form-table">
          <tr>
            <th><label for="numbers">Artikelnummern</label></th>
            <td>
              <textarea id="numbers" name="numbers" rows="5" class="large-text code" placeholder="129576, 124115&#10;ABS402"><?php echo esc_textarea($numbers_old); ?></textarea>
              <p class="description">Akzeptiert Kommas, Semikolons, Schrägstriche, Leerzeichen oder neue Zeilen.</p>
            </td>
          </tr>
          <tr>
            <th><label for="query">oder Suchbegriff</label></th>
            <td><input type="text" id="query" name="query" class="regular-text" style="width:520px" placeholder="124115" value="<?php echo esc_attr($query_old); ?>"></td>
          </tr>
          <tr>
            <th><label for="supplier_id">Lieferant (Marke) ID</label></th>
            <td>
              <input type="number" id="supplier_id" name="supplier_id" value="<?php echo esc_attr($def_supplier); ?>" class="small-text">
              <span class="description">BE TURBO = 128</span>
            </td>
          </tr>
          <tr>
            <th>Exakte Übereinstimmung</th>
            <td>
              <label>
                <input type="checkbox" name="exact" value="1" <?php checked($def_exact); ?>>
                Nur exakt eingegebene Nummern filtern und auswählen.
              </label>
            </td>
          </tr>
          <tr>
            <th>Fitment speichern (tt24_car_json)</th>
            <td>
              <label>
                <input type="checkbox" name="save_fitment" value="1" checked>
                Linkages speichern und Motor/Baujahre/Kraftstoff/kW‑PS ableiten.
              </label>
            </td>
          </tr>
          <tr>
            <th>OEM/IAM‑Trennzeichen</th>
            <td>
              <label><input type="radio" name="sep" value="comma" <?php checked($sep,'comma'); ?>> Kommas</label>&nbsp;
              <label><input type="radio" name="sep" value="line"  <?php checked($sep,'line');  ?>> Zeilenumbrüche</label>
            </td>
          </tr>
          <tr>
            <th>Downloads</th>
            <td>
              <label><input type="checkbox" name="skip_media" value="1" <?php checked($def_skip_imgs); ?>> Bilder überspringen</label>&nbsp;
              <label><input type="checkbox" name="skip_pdfs"  value="1" <?php checked($def_skip_pdfs); ?>> PDFs überspringen</label>
            </td>
          </tr>
        </table>
        <p class="submit"><button class="button button-primary">Vorschau</button></p>
      </form>

      <?php
      if(!empty($_GET['k'])){
        $k = sanitize_text_field($_GET['k']);
        $d = get_transient('tt24_vf_prev_'.$k);
        if($d){
          $articles   = $d['articles'];
          $numbers    = (array)($d['numbers']??[]);
          $sep_choice = $d['sep']??'comma';
          $matches    = (array)($d['matches'] ?? []);
          $include_refs_default = !empty($d['include_refs']);
          $ref_limit = self::get_safe_fill_limit();
          $safe_fill_label = self::get_safe_fill_label();
          $ref_limit_text = ($ref_limit === 0)
            ? esc_html__('Safe-Fill Limit: ohne Limit.', 'tt24')
            : sprintf(esc_html__('Safe-Fill Limit: %d Ref-Produkte pro Artikel.', 'tt24'), $ref_limit);
          ?>
          <style>
            .tt24-badge{display:inline-block;padding:2px 6px;border-radius:4px;font-size:11px;font-weight:600;letter-spacing:.03em;margin:0 4px 4px 0;background:#e2e8f0;color:#1f2937;text-transform:uppercase;}
            .tt24-badge--primary{background:#2563eb;color:#fff;}
            .tt24-badge--ref{background:#16a34a;color:#fff;}
            .tt24-badge--conflict{background:#dc2626;color:#fff;}
            .tt24-match-cell{min-width:180px;}
            .tt24-ref-warning{margin-top:4px;font-size:12px;color:#b45309;}
            .tt24-ref-warning--info{color:#0369a1;}
            .tt24-safe-fill{margin:12px 0;}
            .tt24-safe-fill .description{margin:4px 0 0;font-size:12px;color:#475569;}
          </style>
          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="tt24_vf_import"><?php wp_nonce_field('tt24_vf_import'); ?>
            <input type="hidden" name="k" value="<?php echo esc_attr($k); ?>">
            <input type="hidden" name="save_fitment" value="<?php echo !empty($d['save_fitment'])?'1':'0'; ?>">
            <input type="hidden" name="sep" value="<?php echo esc_attr($sep_choice); ?>">
            <input type="hidden" name="skip_media" value="<?php echo !empty($d['skip_media'])?'1':'0'; ?>">
            <input type="hidden" name="skip_pdfs" value="<?php echo !empty($d['skip_pdfs'])?'1':'0'; ?>">

            <fieldset class="tt24-safe-fill">
              <label>
                <input type="checkbox" name="tt24_include_ref" value="1" <?php checked($include_refs_default); ?>>
                <?php echo esc_html($safe_fill_label); ?>
              </label>
              <p class="description"><?php echo esc_html($ref_limit_text); ?></p>
            </fieldset>

            <p class="tt24-toolbar">
              <button type="button" class="button" id="tt24-none">Deseleccionar todo</button>
              <button type="button" class="button" id="tt24-all">Seleccionar todo</button>
              <button type="button" class="button" id="tt24-exact">Marcar exactos</button>
              <input type="text" id="tt24-exact-input" placeholder="Números exactos separados por coma (opcional)" style="min-width:280px;margin-left:8px">
            </p>

            <table class="widefat striped">
              <thead>
                <tr><th>Importar</th><th>SKU</th><th>Marca</th><th>Genérico</th><th>GTIN</th><th><?php esc_html_e('Matches', 'tt24'); ?></th><th>OEM(n)</th><th>Imgs</th><th>PDFs</th></tr>
              </thead>
              <tbody>
              <?php foreach($articles as $a){
                $sku  = $a['articleNumber']??''; if(!$sku) continue;
                $mfr  = $a['mfrName']??'';
                $gen  = $a['genericArticles'][0]['genericArticleDescription']??'';
                $gtin = $a['gtins'][0]??'';
                $oemc = is_array($a['oemNumbers']??null)?count($a['oemNumbers']):0;
                $imgs = is_array($a['images']??null)?count($a['images']):0;
                $pdfs = is_array($a['pdfs']??null)?count($a['pdfs']):0;
                $match = $matches[$sku] ?? null;
                $primary_id = isset($match['primary_id']) ? (int)$match['primary_id'] : 0;
                $primary_rule = isset($match['primary_rule']) ? (string)$match['primary_rule'] : '';
                $ref_total = isset($match['ref_total']) ? (int)$match['ref_total'] : 0;
                $ref_found_total = isset($match['ref_found_total']) ? (int)$match['ref_found_total'] : $ref_total;
                $ref_limited = !empty($match['ref_limited']);
                $ref_candidates = (array)($match['ref_candidates'] ?? []);
                $ref_over_limit = (array)($match['ref_over_limit'] ?? []);
                $ref_tooltip_attr = '';
                if ($ref_found_total) {
                  $labels = [];
                  foreach ($ref_candidates as $row) {
                    if (empty($row['id'])) continue;
                    $rid = (int)$row['id'];
                    $sku_ref = self::get_product_sku($rid);
                    $label = '#' . $rid;
                    if ($sku_ref !== '') {
                      $label .= ' · ' . $sku_ref;
                    }
                    $labels[] = $label;
                  }
                  if ($ref_over_limit) {
                    foreach ($ref_over_limit as $extra) {
                      if (empty($extra['id'])) continue;
                      $rid = (int)$extra['id'];
                      $sku_ref = self::get_product_sku($rid);
                      $label = '#' . $rid;
                      if ($sku_ref !== '') {
                        $label .= ' · ' . $sku_ref;
                      }
                      $labels[] = $label . ' (Limit)';
                    }
                  }
                  if ($labels) {
                    $tooltip_text = sprintf(
                      /* translators: %s: list of ref product IDs */
                      esc_html__('Gefundene Ref-Produkte: [%s]', 'tt24'),
                      implode(', ', $labels)
                    );
                    $ref_tooltip_attr = ' title="' . esc_attr($tooltip_text) . '"';
                  }
                }
                $conflict = !empty($match['conflict']);
                ?>
                <tr data-sku="<?php echo esc_attr($sku); ?>">
                  <td><input type="checkbox" name="sel[]" value="<?php echo esc_attr($sku); ?>" checked></td>
                  <td><code><?php echo esc_html($sku); ?></code></td>
                  <td><?php echo esc_html($mfr); ?></td>
                  <td><?php echo esc_html($gen); ?></td>
                  <td><?php echo esc_html($gtin); ?></td>
                  <td class="tt24-match-cell">
                    <?php
                      if ($conflict) {
                        echo '<span class="tt24-badge tt24-badge--conflict">KONFLIKT</span>';
                      } else {
                        if ($primary_id) {
                          $primary_label = 'PRIMÄR #'.$primary_id;
                          if ($primary_rule) {
                            $primary_label .= ' · '.$primary_rule;
                          }
                          echo '<span class="tt24-badge tt24-badge--primary">'.esc_html($primary_label).'</span>';
                        }
                        if ($ref_found_total) {
                          $ref_label = 'REFS: '.$ref_found_total;
                          if ($ref_limited) {
                            $ref_label .= ' · LIMIT';
                          }
                          echo '<span class="tt24-badge tt24-badge--ref"'.$ref_tooltip_attr.'>'.esc_html($ref_label).'</span>';
                        }
                      }
                      if (!$conflict && $ref_found_total && !$include_refs_default) {
                        echo '<div class="tt24-ref-warning">'.sprintf(esc_html__('Ref-Produkte gefunden: %d. (Safe-Fill deaktiviert)', 'tt24'), $ref_found_total).'</div>';
                      }
                    ?>
                  </td>
                  <td><?php echo esc_html($oemc); ?></td>
                  <td><?php echo esc_html($imgs); ?></td>
                  <td><?php echo esc_html($pdfs); ?></td>
                </tr>
              <?php } ?>
              </tbody>
            </table>
            <p class="submit"><button class="button button-primary">Importar seleccionados</button></p>

            <script>
            (function(){
              function norm(s){ return (s||'').toUpperCase().replace(/[^A-Z0-9]/g,''); }
              var form=document.currentScript.closest('form');
              var btnNone=form.querySelector('#tt24-none');
              var btnAll=form.querySelector('#tt24-all');
              var btnExact=form.querySelector('#tt24-exact');
              var input=form.querySelector('#tt24-exact-input');
              function setAll(v){ form.querySelectorAll('input[name="sel[]"]').forEach(function(cb){ cb.checked=!!v; }); }
              function mark(list){
                var set={};
                list.split(',').map(function(s){return norm(s.trim());}).filter(Boolean).forEach(function(k){ set[k]=true; });
                form.querySelectorAll('tr[data-sku]').forEach(function(tr){
                  var sku=norm(tr.getAttribute('data-sku')); var cb=tr.querySelector('input[name="sel[]"]');
                  if(!cb) return; cb.checked = !!set[sku];
                });
              }
              if(btnNone) btnNone.addEventListener('click', function(){ setAll(false); });
              if(btnAll)  btnAll.addEventListener('click', function(){ setAll(true); });
              if(btnExact)btnExact.addEventListener('click', function(){
                var manual = (input && input.value) ? input.value : "<?php echo esc_js(implode(',', $numbers)); ?>";
                setAll(false); mark(manual);
              });
            })();
            </script>
          </form>
      <?php } } ?>
    </div>
    <?php
  }

  /* ------------------------------ Vorschau ------------------------------ */
 public static function preview(){
    if ( ! current_user_can('manage_woocommerce') && ! current_user_can('manage_options') ) wp_die('forbidden');
    check_admin_referer('tt24_vf_preview');

    $opts = class_exists('\TT24_Settings') ? \TT24_Settings::get() : [];
    $def_supplier  = isset($opts['supplier_id']) ? (int)$opts['supplier_id'] : 128;
    $def_exact     = !empty($opts['exact_match_default']);
    $def_skip_imgs = !empty($opts['omit_images_default']);
    $def_skip_pdfs = !empty($opts['omit_pdfs_default']);
    $def_sep       = (strtoupper($opts['oemiam_separator'] ?? 'LINE') === 'COMMA') ? 'comma' : 'line';

    $supplier     = isset($_POST['supplier_id']) ? absint($_POST['supplier_id']) : $def_supplier;
    $sep_choice   = ($_POST['sep'] ?? $def_sep) === 'line' ? 'line' : 'comma';
    $save_fitment = !empty($_POST['save_fitment']);
    $skip_media   = isset($_POST['skip_media']) ? (bool)$_POST['skip_media'] : $def_skip_imgs;
    $skip_pdfs    = isset($_POST['skip_pdfs'])  ? (bool)$_POST['skip_pdfs']  : $def_skip_pdfs;
    $exact        = isset($_POST['exact'])      ? (bool)$_POST['exact']      : $def_exact;

    $numbers = self::fallback_split_numbers($_POST['numbers']??'');
    $query   = sanitize_text_field($_POST['query']??'');

    $api  = new ApiClient(); // usa Base URL completa
    $arts = [];

    if (!empty($numbers)) {
        // ---- Intento 1: endpoint "por números" (si tu contrato lo soporta)
        $res = $api->get_by_numbers($numbers, $supplier, true);
        if (!is_wp_error($res) && !empty($res['articles'])) {
            foreach ($res['articles'] as $a) { $arts[] = $a; }
        }

        // ---- Fallback estable: buscar cada número comoder Suchbegriff y filtrar exacto
        // Dedupe por SKU normalizado
        $acc = [];
        foreach ($numbers as $n) {
            $rq = $api->get_by_query($n, $supplier, 1, 100, true);
            if (is_wp_error($rq) || empty($rq['articles'])) {
                continue;
            }
            $target = self::norm_code($n);
            foreach ($rq['articles'] as $a) {
                $sku = isset($a['articleNumber']) ? self::norm_code($a['articleNumber']) : '';
                // Guardar sólo coincidencia exacta para cada número introducido
                if ($sku && $sku === $target) {
                    $acc[$sku] = $a;
                }
            }
        }
        if (!empty($acc)) {
            // Si encontramos exactos via fallback, priorizamos esos
            $arts = array_values($acc);
        }
    } elseif ($query !== '') {
        if ($exact) {
            // Intento directo por números
            $r1 = $api->get_by_numbers([$query], $supplier, true);
            if (!is_wp_error($r1) && !empty($r1['articles'])) $arts = $r1['articles'];

            // Fallback por query con filtrado exacto
            if (!$arts) {
                $r2 = $api->get_by_query($query, $supplier, 1, 100, true);
                if (!is_wp_error($r2) && !empty($r2['articles'])) {
                    $t = self::norm_code($query);
                    $arts = array_values(array_filter($r2['articles'], function($a) use($t){
                        $sku = isset($a['articleNumber']) ? self::norm_code($a['articleNumber']) : '';
                        return $sku && $sku === $t;
                    }));
                }
            }
        } else {
            $r = $api->get_by_query($query, $supplier, 1, 100, true);
            if (!is_wp_error($r) && !empty($r['articles'])) $arts = $r['articles'];
        }
    } else {
        set_transient('tt24_vf_last_error','Debes ingresar Artikelnummern o un searchQuery.',60);
        wp_safe_redirect(admin_url('admin.php?page=tt24-vf-import&tt24_err=1')); exit;
    }

    if (!$arts) {
        set_transient('tt24_vf_last_error','La API no devolvió artículos.',60);
        wp_safe_redirect(admin_url('admin.php?page=tt24-vf-import&tt24_err=1')); exit;
    }

    // Si el usuario marcó "Exakte Übereinstimmung" y llegó por múltiples números,
    // este filtrado extra mantiene solo exactos (por seguridad).
    if ($exact && !empty($numbers)) {
        $targets = [];
        foreach ($numbers as $n) { $targets[self::norm_code($n)] = true; }
        $arts = array_values(array_filter($arts, function($a) use($targets){
            $sku = isset($a['articleNumber']) ? self::norm_code($a['articleNumber']) : '';
            return $sku && isset($targets[$sku]);
        }));
        if (!$arts) {
            set_transient('tt24_vf_last_error','No hubo coincidencias exactas para los Artikelnummern ingresados.',60);
            wp_safe_redirect(admin_url('admin.php?page=tt24-vf-import&tt24_err=1')); exit;
        }
    }

    $ref_limit = self::get_safe_fill_limit();
    $preview_matches = [];
    foreach ($arts as $art) {
        $sku_key = isset($art['articleNumber']) ? (string)$art['articleNumber'] : '';
        if ($sku_key === '') continue;
        $preview_matches[$sku_key] = Importer_MatchResolver::resolve($art, ['ref_limit' => $ref_limit]);
    }

    $k = wp_generate_password(8,false,false);
    set_transient('tt24_vf_prev_'.$k, [
        'articles'     => $arts,
        'numbers'      => $numbers,
        'save_fitment' => $save_fitment,
        'sep'          => $sep_choice,
        'skip_media'   => $skip_media,
        'skip_pdfs'    => $skip_pdfs,
        'matches'      => $preview_matches,
        'include_refs' => false,
    ], 60*30);

    wp_safe_redirect(admin_url('admin.php?page=tt24-vf-import&k='.$k)); exit;
}


  /* --------------------------------- Import -------------------------------- */
  public static function import(){
    if ( ! current_user_can('manage_woocommerce') && ! current_user_can('manage_options') ) wp_die('forbidden');
    check_admin_referer('tt24_vf_import');

    $k  = sanitize_text_field($_POST['k']??'');
    $d  = $k ? get_transient('tt24_vf_prev_'.$k) : null;
    $arts = (array)($d['articles']??[]);
    $sel  = (array)($_POST['sel']??[]);

    $save_fitment = !empty($_POST['save_fitment']);
    $sep_choice   = $_POST['sep']??'comma';
    $skip_media   = !empty($_POST['skip_media']);
    $skip_pdfs    = !empty($_POST['skip_pdfs']);
    $include_refs = !empty($_POST['tt24_include_ref']);
    $ref_limit    = self::get_safe_fill_limit();

    if (empty($arts) || empty($sel)){
      set_transient('tt24_vf_last_error','No se seleccionó ningún artículo o expiró la vista previa.',60);
      wp_safe_redirect(admin_url('admin.php?page=tt24-vf-import&tt24_err=1')); exit;
    }

    require_once ABSPATH.'wp-admin/includes/file.php';
    require_once ABSPATH.'wp-admin/includes/media.php';
    require_once ABSPATH.'wp-admin/includes/image.php';

    $idx = [];
    foreach ($arts as $a) {
      $sku = (string)($a['articleNumber'] ?? '');
      if ($sku === '') continue;
      $idx[$sku] = $a;
    }

    $created=0; $updated_primary=0; $updated_ref=0; $refs_skipped=0; $refs_nochange=0; $conflicts=0; $errors=0;
    $created_skus=[]; $updated_primary_skus=[]; $article_logs=[];

    foreach ($sel as $sku) {
      if (empty($idx[$sku])) continue;
      $a = $idx[$sku];

      Helpers::log([
        'tt24_dbg_before_resolve' => [
          'sku'         => $sku,
          'ref_limit'   => $ref_limit,
          'include_refs'=> $include_refs ? 1 : 0,
        ],
      ]);

      $match = Importer_MatchResolver::resolve($a, ['ref_limit' => $ref_limit]);

      Helpers::log([
        'tt24_dbg_match' => [
          'sku'             => $sku,
          'primary_id'      => (int)($match['primary_id'] ?? 0),
          'ref_ids'         => array_map('intval', (array)($match['ref_ids'] ?? [])),
          'ref_total'       => (int)($match['ref_total'] ?? 0),
          'ref_found_total' => (int)($match['ref_found_total'] ?? 0),
          'ref_limited'     => !empty($match['ref_limited']) ? 1 : 0,
          'ref_limit'       => $match['ref_limit'] ?? $ref_limit,
        ],
      ]);

      $log_entry = [
        'sku'          => $sku,
        'steps'        => $match['steps'],
        'match'        => $match,
        'include_ref'  => $include_refs ? 1 : 0,
      ];

      if (!empty($match['conflict'])) {
        $conflicts++;
        $log_entry['action'] = 'conflict';
        $article_logs[] = $log_entry;
        Helpers::log(['tt24_vf_conflict' => $log_entry]);
        continue;
      }

      $primary_id = (int)($match['primary_id'] ?? 0);
      $is_new = false;
      $ref_ids = array_map('intval', $match['ref_ids'] ?? []);
      $ref_total = count($ref_ids);
      $ref_found_total = isset($match['ref_found_total']) ? (int)$match['ref_found_total'] : $ref_total;
      $ref_candidates = array_map(function($row){
        return [
          'id'     => (int)($row['id'] ?? 0),
          'status' => (string)($row['status'] ?? ''),
        ];
      }, (array)($match['ref_candidates'] ?? []));
      $ref_over_limit = array_map(function($row){
        return [
          'id'     => (int)($row['id'] ?? 0),
          'status' => (string)($row['status'] ?? ''),
        ];
      }, (array)($match['ref_over_limit'] ?? []));
      $ref_found_ids = $ref_ids;
      foreach ($ref_over_limit as $extra) {
        if (empty($extra['id'])) {
          continue;
        }
        $ref_found_ids[] = (int)$extra['id'];
      }
      if (!empty($ref_found_ids)) {
        $log_entry['refs_found'] = array_values(array_unique(array_map('intval', $ref_found_ids)));
      }
      $ref_status_map = [];
      foreach (array_merge($ref_candidates, $ref_over_limit) as $row) {
        if (empty($row['id'])) continue;
        $ref_status_map[(int)$row['id']] = $row['status'];
      }

      if (!$primary_id && $ref_found_total > 0) {
        $log_entry['ref_total'] = $ref_total;
        $log_entry['ref_found_total'] = $ref_found_total;
        $log_entry['ref_limit'] = $match['ref_limit'] ?? $ref_limit;
        if (!empty($match['ref_limited'])) {
          $log_entry['ref_limited'] = true;
        }
        if ($ref_ids) {
          $log_entry['ref_ids'] = $ref_ids;
        }
        if (!empty($ref_over_limit)) {
          $log_entry['ref_over_limit'] = array_map('intval', wp_list_pluck($ref_over_limit, 'id'));
        }

        if ($include_refs && $ref_total > 0) {
          $ref_updated = 0;
          $ref_nochange = 0;
          $ref_detail_log = [];
          foreach ($ref_ids as $ref_id) {
            $res = self::safe_fill_product((int)$ref_id, $a, [
              'save_fitment' => $save_fitment,
              'sep_choice'   => $sep_choice,
              'skip_pdfs'    => $skip_pdfs,
            ]);
            $detail = [
              'id'     => $ref_id,
              'sku'    => self::get_product_sku($ref_id),
              'status' => $ref_status_map[$ref_id] ?? '',
              'fields' => $res['fields'] ?? [],
            ];
            if (!empty($res['updated'])) {
              $ref_updated++;
              $updated_ref++;
              $detail['action'] = 'updated';
              $detail['reason'] = 'updated';
            } else {
              $ref_nochange++;
              $refs_nochange++;
              $detail['action'] = 'nochange';
              $detail['reason'] = 'no_fields_to_fill';
            }
            $ref_detail_log[] = $detail;
            Helpers::log(['tt24_dbg_ref_iter' => [
              'sku'    => $sku,
              'ref_id' => $ref_id,
              'res'    => [
                'result' => ($detail['action'] === 'updated') ? 'updated' : 'no_fields',
                'reason' => $detail['reason'],
                'fields' => $detail['fields'],
              ],
            ]]);
          }

          $skipped_due_limit = max(0, $ref_found_total - $ref_total);
          if ($skipped_due_limit > 0) {
            $refs_skipped += $skipped_due_limit;
            $log_entry['ref_skipped'] = $skipped_due_limit;
          }

          if ($ref_over_limit) {
            foreach ($ref_over_limit as $extra) {
              if (empty($extra['id'])) continue;
              $rid = (int)$extra['id'];
              $detail = [
                'id'     => $rid,
                'sku'    => self::get_product_sku($rid),
                'status' => $ref_status_map[$rid] ?? '',
                'action' => 'skipped',
                'reason' => 'over_limit',
                'fields' => [],
              ];
              $ref_detail_log[] = $detail;
              Helpers::log(['tt24_dbg_ref_iter' => [
                'sku'    => $sku,
                'ref_id' => $rid,
                'res'    => [
                  'result' => 'skipped',
                  'reason' => 'over_limit',
                  'fields' => [],
                ],
              ]]);
            }
          }

          $log_entry['ref_updated'] = $ref_updated;
          $log_entry['ref_nochange'] = $ref_nochange;
          if (!empty($ref_detail_log)) {
            $log_entry['ref_details'] = $ref_detail_log;
          }
          $log_entry['action'] = 'safe_fill_refs_only';
          $log_entry['reason'] = 'safe_fill_only';
          $article_logs[] = $log_entry;
          Helpers::log(['tt24_vf_import' => $log_entry]);
          continue;
        }

        if ($include_refs) {
          $refs_skipped += $ref_found_total;
          $log_entry['ref_skipped'] = $ref_found_total;
          $ref_detail_log = [];
          foreach (array_merge($ref_candidates, $ref_over_limit) as $row) {
            if (empty($row['id'])) continue;
            $rid = (int)$row['id'];
            $detail = [
              'id'     => $rid,
              'sku'    => self::get_product_sku($rid),
              'status' => $ref_status_map[$rid] ?? '',
              'action' => 'skipped',
              'reason' => 'over_limit',
              'fields' => [],
            ];
            $ref_detail_log[] = $detail;
            Helpers::log(['tt24_dbg_ref_iter' => [
              'sku'    => $sku,
              'ref_id' => $rid,
              'res'    => [
                'result' => 'skipped',
                'reason' => 'over_limit',
                'fields' => [],
              ],
            ]]);
          }
          if (!empty($ref_detail_log)) {
            $log_entry['ref_details'] = $ref_detail_log;
          }
          $log_entry['action'] = 'skipped_ref_without_primary';
          $log_entry['reason'] = 'over_limit';
          $article_logs[] = $log_entry;
          Helpers::log(['tt24_vf_import' => $log_entry]);
          continue;
        }

        $refs_skipped += $ref_found_total;
        $log_entry['ref_skipped'] = $ref_found_total;
        $ref_detail_log = [];
        foreach (array_merge($ref_candidates, $ref_over_limit) as $row) {
          if (empty($row['id'])) continue;
          $rid = (int)$row['id'];
          $detail = [
            'id'     => $rid,
            'sku'    => self::get_product_sku($rid),
            'status' => $ref_status_map[$rid] ?? '',
            'action' => 'skipped',
            'reason' => 'checkbox_off',
          ];
          $ref_detail_log[] = $detail;
          Helpers::log(['tt24_dbg_ref_iter' => [
            'sku'    => $sku,
            'ref_id' => $rid,
            'res'    => [
              'result' => 'skipped',
              'reason' => 'checkbox_off',
              'fields' => [],
            ],
          ]]);
        }
        if (!empty($ref_detail_log)) {
          $log_entry['ref_details'] = $ref_detail_log;
        }
        $log_entry['action'] = 'skipped_ref_without_primary';
        $log_entry['reason'] = 'safe_fill_off';
        $article_logs[] = $log_entry;
        Helpers::log(['tt24_vf_import' => $log_entry]);
        continue;
      }

      if ($primary_id) {
        if (get_post_status($primary_id) === 'trash') {
          wp_untrash_post($primary_id);
        }
        $updated_primary++;
        $updated_primary_skus[] = $sku;
      } else {
        $title = self::build_article_title($a);
        $postarr = ['post_title'=>wp_strip_all_tags($title),'post_status'=>'draft','post_type'=>'product'];
        $primary_id = wp_insert_post($postarr,true);
        if(is_wp_error($primary_id)||!$primary_id){ $errors++; $log_entry['action'] = 'insert_error'; $article_logs[] = $log_entry; continue; }
        $created++; $created_skus[]=$sku; $is_new = true;
      }

      self::full_update_product($primary_id, $a, [
        'save_fitment' => $save_fitment,
        'sep_choice'   => $sep_choice,
        'skip_media'   => $skip_media,
        'skip_pdfs'    => $skip_pdfs,
        'is_new'       => $is_new,
      ]);

      $log_entry['primary_id']     = $primary_id;
      $log_entry['primary_rule']   = $match['primary_rule'];
      $log_entry['primary_action'] = $is_new ? 'created' : 'updated';

      if ($ref_ids && empty($log_entry['ref_ids'])) {
        $log_entry['ref_ids'] = $ref_ids;
      }
      if (!empty($ref_over_limit) && empty($log_entry['ref_over_limit'])) {
        $log_entry['ref_over_limit'] = array_map('intval', wp_list_pluck($ref_over_limit, 'id'));
      }

      if ($include_refs && $ref_ids) {
        $ref_updated = 0;
        $ref_nochange = 0;
        $ref_detail_log = [];
        foreach ($ref_ids as $ref_id) {
          $res = self::safe_fill_product((int)$ref_id, $a, [
            'save_fitment' => $save_fitment,
            'sep_choice'   => $sep_choice,
            'skip_pdfs'    => $skip_pdfs,
          ]);
          $detail = [
            'id'     => $ref_id,
            'sku'    => self::get_product_sku($ref_id),
            'status' => $ref_status_map[$ref_id] ?? '',
            'fields' => $res['fields'] ?? [],
          ];
          if (!empty($res['updated'])) {
            $ref_updated++;
            $updated_ref++;
            $detail['action'] = 'updated';
            $detail['reason'] = 'updated';
          } else {
            $ref_nochange++;
            $refs_nochange++;
            $detail['action'] = 'nochange';
            $detail['reason'] = 'no_fields_to_fill';
          }
          $ref_detail_log[] = $detail;
          Helpers::log(['tt24_dbg_ref_iter' => [
            'sku'    => $sku,
            'ref_id' => $ref_id,
            'res'    => [
              'result' => ($detail['action'] === 'updated') ? 'updated' : 'no_fields',
              'reason' => $detail['reason'],
              'fields' => $detail['fields'],
            ],
          ]]);
        }
        $log_entry['ref_updated'] = $ref_updated;
        $log_entry['ref_nochange'] = $ref_nochange;
        $log_entry['ref_ids']     = $ref_ids;
        if ($ref_found_total && $ref_found_total !== $ref_total) {
          $log_entry['ref_found_total'] = $ref_found_total;
        }
        if (!empty($ref_over_limit)) {
          $log_entry['ref_over_limit'] = array_map('intval', wp_list_pluck($ref_over_limit, 'id'));
          foreach ($ref_over_limit as $extra) {
            if (empty($extra['id'])) continue;
            $rid = (int)$extra['id'];
            $detail = [
              'id'     => $rid,
              'sku'    => self::get_product_sku($rid),
              'status' => $ref_status_map[$rid] ?? '',
              'action' => 'skipped',
              'reason' => 'over_limit',
              'fields' => [],
            ];
            $ref_detail_log[] = $detail;
            Helpers::log(['tt24_dbg_ref_iter' => [
              'sku'    => $sku,
              'ref_id' => $rid,
              'res'    => [
                'result' => 'skipped',
                'reason' => 'over_limit',
                'fields' => [],
              ],
            ]]);
          }
        }
        $skipped_due_limit = max(0, $ref_found_total - $ref_total);
        if ($skipped_due_limit > 0) {
          $refs_skipped += $skipped_due_limit;
          $log_entry['ref_skipped'] = $skipped_due_limit;
        }
        if (!empty($ref_detail_log)) {
          $log_entry['ref_details'] = $ref_detail_log;
        }
      } else {
        if ($include_refs && $ref_found_total > 0) {
          $refs_skipped += $ref_found_total;
          $log_entry['ref_skipped'] = $ref_found_total;
          $ref_detail_log = [];
          foreach (array_merge($ref_candidates, $ref_over_limit) as $row) {
            if (empty($row['id'])) continue;
            $rid = (int)$row['id'];
            $detail = [
              'id'     => $rid,
              'sku'    => self::get_product_sku($rid),
              'status' => $ref_status_map[$rid] ?? '',
              'action' => 'skipped',
              'reason' => 'over_limit',
              'fields' => [],
            ];
            $ref_detail_log[] = $detail;
            Helpers::log(['tt24_dbg_ref_iter' => [
              'sku'    => $sku,
              'ref_id' => $rid,
              'res'    => [
                'result' => 'skipped',
                'reason' => 'over_limit',
                'fields' => [],
              ],
            ]]);
          }
          if (!empty($ref_detail_log)) {
            $log_entry['ref_details'] = $ref_detail_log;
          }
        } elseif ($ref_found_total > 0) {
          $refs_skipped += $ref_found_total;
          $log_entry['ref_skipped'] = $ref_found_total;
          $ref_detail_log = [];
          foreach (array_merge($ref_candidates, $ref_over_limit) as $row) {
            if (empty($row['id'])) continue;
            $rid = (int)$row['id'];
            $detail = [
              'id'     => $rid,
              'sku'    => self::get_product_sku($rid),
              'status' => $ref_status_map[$rid] ?? '',
              'action' => 'skipped',
              'reason' => 'checkbox_off',
              'fields' => [],
            ];
            $ref_detail_log[] = $detail;
            Helpers::log(['tt24_dbg_ref_iter' => [
              'sku'    => $sku,
              'ref_id' => $rid,
              'res'    => [
                'result' => 'skipped',
                'reason' => 'checkbox_off',
                'fields' => [],
              ],
            ]]);
          }
          if (!empty($ref_detail_log)) {
            $log_entry['ref_details'] = $ref_detail_log;
          }
          if (!empty($ref_over_limit)) {
            $log_entry['ref_over_limit'] = array_map('intval', wp_list_pluck($ref_over_limit, 'id'));
          }
        }
      }

      if ($ref_total || $ref_found_total) {
        $log_entry['ref_total'] = $ref_total;
        if ($ref_found_total) {
          $log_entry['ref_found_total'] = $ref_found_total;
        }
        $log_entry['ref_limit'] = $match['ref_limit'];
        if (!empty($match['ref_limited'])) $log_entry['ref_limited'] = true;
      }

      $article_logs[] = $log_entry;
      Helpers::log(['tt24_vf_import' => $log_entry]);
    }

    set_transient('tt24_vf_last_summary_'.get_current_user_id(), [
      'created_skus'         => $created_skus,
      'updated_primary_skus' => $updated_primary_skus,
      'updated_ref'          => $updated_ref,
      'refs_skipped'         => $refs_skipped,
      'refs_nochange'        => $refs_nochange,
      'conflicts'            => $conflicts,
      'details'              => $article_logs,
    ], MINUTE_IN_SECONDS * 10);

    wp_safe_redirect(admin_url('admin.php?page=tt24-vf-import'
      .'&created='.$created
      .'&updated_primary='.$updated_primary
      .'&updated_ref='.$updated_ref
      .'&refs_skipped='.$refs_skipped
      .'&skipped_ref_off='.$refs_skipped
      .'&refs_nochange='.$refs_nochange
      .'&conflicts='.$conflicts
      .'&errors='.$errors));
    exit;
  }

  /* ------------------------------- Utilidades ------------------------------- */

  private static function get_safe_fill_limit(){
    $opts = class_exists('\\TT24_Settings') ? \TT24_Settings::get() : [];
    $limit = isset($opts['safe_fill_limit']) ? (int)$opts['safe_fill_limit'] : 50;
    return max(0, $limit);
  }

  private static function get_safe_fill_label(){
    return 'Auch verknüpfte Ref-Produkte (nur leere Felder) aktualisieren';
  }

  private static function get_product_sku(int $product_id){
    $sku = get_post_meta($product_id, '_sku', true);
    return is_string($sku) ? $sku : '';
  }

  private static function build_article_title(array $article){
    $sku = (string)($article['articleNumber'] ?? '');
    $mfr = trim((string)($article['mfrName'] ?? 'BE TURBO'));
    if ($mfr === '') $mfr = 'BE TURBO';
    $generic = (string)($article['genericArticles'][0]['genericArticleDescription'] ?? 'Artikel');
    return trim($mfr.' '.$sku.' – '.$generic);
  }

  private static function compute_oem_payload(array $article){
    $oem_list = [];
    if (!empty($article['oemNumbers']) && is_array($article['oemNumbers'])) {
      foreach ($article['oemNumbers'] as $oe) {
        $oem_list[] = trim(($oe['mfrName'] ?? '').' '.($oe['articleNumber'] ?? ''));
      }
    }
    $oem_list = array_values(array_filter($oem_list, function($v){ return strlen(trim((string)$v)) > 0; }));
    $oem_norm = array_map(function($s){
      return preg_replace('/[^A-Za-z0-9]/','', strtoupper(preg_replace('/^.*\s/','',$s)) );
    }, $oem_list);
    return ['list' => $oem_list, 'norm' => $oem_norm];
  }

  private static function compute_iam_payload(array $article){
    $iam_list = (!empty($article['tradeNumbers']) && is_array($article['tradeNumbers'])) ? array_map('strval', $article['tradeNumbers']) : [];
    $iam_list = array_values(array_filter($iam_list, function($v){ return strlen(trim((string)$v)) > 0; }));
    $iam_norm = array_map(function($s){ return preg_replace('/[^A-Za-z0-9]/','', strtoupper($s) ); }, $iam_list);
    return ['list' => $iam_list, 'norm' => $iam_norm];
  }

  private static function compute_fitment_summary(array $article){
    $raw_json = wp_json_encode($article);
    $link_src = [];
    if (!empty($article['linkages']) && is_array($article['linkages'])) {
      $link_src = $article['linkages'];
    }
    $car_json = $link_src ? wp_json_encode($link_src) : $raw_json;

    $engs = [];
    $fuels = [];
    $kw = 0;
    $ps = 0;
    $yf = 9999;
    $yt = 0;
    foreach ($link_src as $L) {
      if (!empty($L['engineCode'])) $engs[$L['engineCode']] = true;
      if (!empty($L['fuelType']))   $fuels[$L['fuelType']]   = true;
      if (!empty($L['yearFrom']))   $yf = min($yf, (int)$L['yearFrom']);
      if (!empty($L['yearTo']))     $yt = max($yt, (int)$L['yearTo']);
      if (!empty($L['kw']))         $kw = max($kw, (int)$L['kw']);
      if (!empty($L['hp']))         $ps = max($ps, (int)$L['hp']);
    }

    return [
      'car_json'      => $car_json,
      'engine_codes'  => $engs ? implode(', ', array_keys($engs)) : '',
      'fuel'          => $fuels ? implode(', ', array_keys($fuels)) : '',
      'year_from'     => $yf !== 9999 ? (string)$yf : '',
      'year_to'       => $yt !== 0    ? (string)$yt : '',
      'kw'            => $kw ? (string)$kw : '',
      'ps'            => $ps ? (string)$ps : '',
    ];
  }

  private static function collect_pdf_urls(array $article, int $product_id, bool $skip_pdfs){
    $pdf_urls = [];
    if ($skip_pdfs || empty($article['pdfs']) || !is_array($article['pdfs'])) {
      return $pdf_urls;
    }
    foreach ($article['pdfs'] as $doc) {
      $u = $doc['url'] ?? '';
      if (!$u) continue;
      $tmp = download_url($u, 30);
      if (is_wp_error($tmp)) {
        $pdf_urls[] = $u;
        continue;
      }
      $file = ['name' => basename(parse_url($u, PHP_URL_PATH)), 'tmp_name' => $tmp];
      $id = media_handle_sideload($file, $product_id);
      if (is_wp_error($id)) {
        @unlink($tmp);
        $pdf_urls[] = $u;
      } else {
        $pdf_urls[] = (string) wp_get_attachment_url($id);
      }
    }
    return array_values(array_unique(array_filter($pdf_urls)));
  }

  private static function maybe_handle_images(int $product_id, array $article, bool $skip_media, bool $is_new){
    if ($skip_media) return;
    if (!$is_new && get_post_thumbnail_id($product_id)) return;
    if (empty($article['images']) || !is_array($article['images'])) return;

    $urls = [];
    foreach ($article['images'] as $im) {
      if (!empty($im['imageURL1600'])) {
        $urls[] = $im['imageURL1600'];
      } elseif (!empty($im['imageURL800'])) {
        $urls[] = $im['imageURL800'];
      }
    }
    $urls = array_values(array_unique(array_filter($urls)));
    if (!$urls) return;

    $thumb = array_shift($urls);
    if ($thumb) {
      $tmp = download_url($thumb, 30);
      if (!is_wp_error($tmp)) {
        $file = ['name' => basename(parse_url($thumb, PHP_URL_PATH)), 'tmp_name' => $tmp];
        $tid = media_handle_sideload($file, $product_id);
        if (!is_wp_error($tid)) {
          set_post_thumbnail($product_id, $tid);
        }
      }
    }

    if ($urls) {
      $gids = [];
      foreach ($urls as $u) {
        $tmp = download_url($u, 30);
        if (is_wp_error($tmp)) continue;
        $file = ['name' => basename(parse_url($u, PHP_URL_PATH)), 'tmp_name' => $tmp];
        $id = media_handle_sideload($file, $product_id);
        if (!is_wp_error($id)) $gids[] = $id;
      }
      if ($gids) update_post_meta($product_id, '_product_image_gallery', implode(',', $gids));
    }
  }

  private static function full_update_product(int $product_id, array $article, array $ctx){
    $sep_choice   = $ctx['sep_choice'] ?? 'comma';
    $save_fitment = !empty($ctx['save_fitment']);
    $skip_media   = !empty($ctx['skip_media']);
    $skip_pdfs    = !empty($ctx['skip_pdfs']);
    $is_new       = !empty($ctx['is_new']);

    $sku = (string)($article['articleNumber'] ?? '');
    $sku_trim = trim($sku);
    if ($sku_trim !== '') {
      update_post_meta($product_id, '_sku', $sku_trim);
      update_post_meta($product_id, 'tt24_article_number', $sku_trim);
    }

    $legacy_id   = Importer_MatchResolver::extract_legacy_id($article);
    $supplier_id = isset($article['dataSupplierId']) ? (int)$article['dataSupplierId'] : 0;
    $supplier_value = $supplier_id ?: '';
    $tt24_uid    = ($supplier_id && $legacy_id) ? ($supplier_id . ':' . $legacy_id) : '';
    $ean_gtin    = Importer_MatchResolver::extract_gtin($article);

    update_post_meta($product_id, 'tt24_tecdoc_article_id', $legacy_id);
    update_post_meta($product_id, 'tt24_tecdoc_supplier_id', $supplier_value);
    if ($tt24_uid !== '') update_post_meta($product_id, 'tt24_uid', $tt24_uid);
    update_post_meta($product_id, 'tt24_ean_gtin', $ean_gtin);
    update_post_meta($product_id, 'tt24_tecdoc_lai', '');

    if ($save_fitment) {
      $fit = self::compute_fitment_summary($article);
      update_post_meta($product_id, 'tt24_car_json', $fit['car_json']);
      if ($fit['engine_codes'] !== '') update_post_meta($product_id, 'tt24_engine_codes', $fit['engine_codes']);
      if ($fit['year_from'] !== '')   update_post_meta($product_id, 'tt24_baujahr_von', $fit['year_from']);
      if ($fit['year_to'] !== '')     update_post_meta($product_id, 'tt24_baujahr_bis', $fit['year_to']);
      if ($fit['fuel'] !== '')        update_post_meta($product_id, 'tt24_kraftstoff', $fit['fuel']);
      if ($fit['kw'] !== '')          update_post_meta($product_id, 'tt24_kw', $fit['kw']);
      if ($fit['ps'] !== '')          update_post_meta($product_id, 'tt24_ps', $fit['ps']);
    }

    $oem = self::compute_oem_payload($article);
    update_post_meta($product_id, 'tt24_oem_list', Helpers::implode_sep($oem['list'], $sep_choice));
    update_post_meta($product_id, 'tt24_oem_norm', Helpers::implode_sep($oem['norm'], $sep_choice));

    $iam = self::compute_iam_payload($article);
    update_post_meta($product_id, 'tt24_iam_list', Helpers::implode_sep($iam['list'], $sep_choice));
    update_post_meta($product_id, 'tt24_iam_norm', Helpers::implode_sep($iam['norm'], $sep_choice));

    $ga = $article['genericArticles'][0] ?? [];
    $short = !empty($article['articleText']) ? implode(' | ', array_map('strval', $article['articleText'])) : ($ga['genericArticleDescription'] ?? '');
    update_post_meta($product_id, 'tt24_short_text_tecdoc', $short);

    $has_kit = false;
    if (!empty($ga['genericArticleDescription']) && stripos($ga['genericArticleDescription'], 'montagesatz') !== false) {
      $has_kit = true;
    }
    if (!$has_kit && !empty($article['accessoryList']) && is_array($article['accessoryList'])) {
      $has_kit = true;
    }
    update_post_meta($product_id, 'tt24_anbausatz_vorhanden', $has_kit ? '1' : '0');
    update_post_meta($product_id, 'tt24_anbausatz_product', '');
    update_post_meta($product_id, 'tt24_pfand_product', '');

    $pdf_urls = self::collect_pdf_urls($article, $product_id, $skip_pdfs);
    update_post_meta($product_id, 'tt24_pdf_urls', Helpers::implode_sep($pdf_urls, $sep_choice));

    self::maybe_handle_images($product_id, $article, $skip_media, $is_new);

    $condition = !empty($article['misc']['isRemanufacturedPart']) ? 'reman' : 'new';
    update_post_meta($product_id, 'tt24_condition', $condition);
    update_post_meta($product_id, 'tt24_kba_hsn', '');
    update_post_meta($product_id, 'tt24_kba_tsn', '');
    update_post_meta($product_id, 'tt24_vin_raw', '');
    update_post_meta($product_id, 'tt24_payload_hash', md5(wp_json_encode($article)));
  }

  public static function safe_fill_product(int $product_id, array $article, array $ctx){
    $sep_choice   = $ctx['sep_choice'] ?? 'comma';
    $save_fitment = !empty($ctx['save_fitment']);
    $skip_pdfs    = !empty($ctx['skip_pdfs']);

    $changed = [];

    $ean_gtin = Importer_MatchResolver::extract_gtin($article);
    if ($ean_gtin !== '') self::safe_fill_update_meta($product_id, 'tt24_ean_gtin', $ean_gtin, $changed);

    $oem = self::compute_oem_payload($article);
    if ($oem['list']) self::safe_fill_update_meta($product_id, 'tt24_oem_list', Helpers::implode_sep($oem['list'], $sep_choice), $changed);
    if ($oem['norm']) self::safe_fill_update_meta($product_id, 'tt24_oem_norm', Helpers::implode_sep($oem['norm'], $sep_choice), $changed);

    $iam = self::compute_iam_payload($article);
    if ($iam['list']) self::safe_fill_update_meta($product_id, 'tt24_iam_list', Helpers::implode_sep($iam['list'], $sep_choice), $changed);
    if ($iam['norm']) self::safe_fill_update_meta($product_id, 'tt24_iam_norm', Helpers::implode_sep($iam['norm'], $sep_choice), $changed);

    if ($save_fitment) {
      $fit = self::compute_fitment_summary($article);
      if ($fit['car_json'] !== '') self::safe_fill_update_meta($product_id, 'tt24_car_json', $fit['car_json'], $changed);
      if ($fit['engine_codes'] !== '') self::safe_fill_update_meta($product_id, 'tt24_engine_codes', $fit['engine_codes'], $changed);
      if ($fit['year_from'] !== '')   self::safe_fill_update_meta($product_id, 'tt24_baujahr_von', $fit['year_from'], $changed);
      if ($fit['year_to'] !== '')     self::safe_fill_update_meta($product_id, 'tt24_baujahr_bis', $fit['year_to'], $changed);
      if ($fit['fuel'] !== '')        self::safe_fill_update_meta($product_id, 'tt24_kraftstoff', $fit['fuel'], $changed);
      if ($fit['kw'] !== '')          self::safe_fill_update_meta($product_id, 'tt24_kw', $fit['kw'], $changed);
      if ($fit['ps'] !== '')          self::safe_fill_update_meta($product_id, 'tt24_ps', $fit['ps'], $changed);
    }

    if (!$skip_pdfs) {
      $current = get_post_meta($product_id, 'tt24_pdf_urls', true);
      if (self::meta_is_empty($current)) {
        $pdf_urls = self::collect_pdf_urls($article, $product_id, false);
        if ($pdf_urls) {
          update_post_meta($product_id, 'tt24_pdf_urls', Helpers::implode_sep($pdf_urls, $sep_choice));
          $changed[] = 'tt24_pdf_urls';
        }
      }
    }

    $condition = !empty($article['misc']['isRemanufacturedPart']) ? 'reman' : 'new';
    self::safe_fill_update_meta($product_id, 'tt24_condition', $condition, $changed);

    return ['updated' => !empty($changed), 'fields' => $changed];
  }

  private static function safe_fill_update_meta($post_id, $key, $value, array &$changed){
    if ($value === '' || $value === null) return false;
    $current = get_post_meta($post_id, $key, true);
    if (!self::meta_is_empty($current)) return false;
    update_post_meta($post_id, $key, $value);
    $changed[] = $key;
    return true;
  }

  private static function meta_is_empty($value){
    if (is_array($value)) {
      foreach ($value as $item) {
        if (!self::meta_is_empty($item)) return false;
      }
      return true;
    }
    $value = (string)$value;
    return trim($value) === '';
  }

  // Fallback si Helpers::split_numbers no existe
  private static function fallback_split_numbers($text){
    if (class_exists('\\TT24_VF\\Helpers') && method_exists('\\TT24_VF\\Helpers','split_numbers')) {
      return Helpers::split_numbers($text);
    }
    $text = (string)$text;
    if ($text==='') return [];
    $text = str_replace([",",";","|","/","\t"], "\n", $text);
    $parts = preg_split('/\r?\n+|\s{2,}/', $text);
    $parts = array_filter(array_map(function($s){
      $s = trim($s);
      $s = preg_replace('/[^A-Za-z0-9\-\._]/','', $s);
      return $s;
    }, $parts));
    return array_values(array_unique($parts));
  }

  private static function norm_code($s){
    return strtoupper(preg_replace('/[^A-Za-z0-9]/','', (string)$s));
  }
}
