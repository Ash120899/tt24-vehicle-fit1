<?php
namespace TT24_VF;

if (class_exists(__NAMESPACE__ . '\\CLI_OEMIAM')) {
  return;
}

if ( ! class_exists( '\WP_CLI' ) ) return;

class CLI_OEMIAM {
  /**
   * Ejecuta la actualización de OEM/IAM por ID o SKU.
   *
   * ## OPTIONS
   * [--mode=<merge|replace>]   Modo (default: merge)
   * [--dry-run=<true|false>]   No guarda (default: false)
   * [--verbose=<true|false>]   Log a error_log (default: false)
   * [--logfile=<ruta>]         Archivo de log
   * [--notify=<email>]         Enviar resumen por correo
   * [--batch=<n>]              Tamaño de lote (default: 200)
   * [--id=<post_id>]
   * [--sku=<sku>]
   * [--all]
   * [--limit=<n>]
   * [--offset=<n>]
   * [--fresh=<true|false>]   Obtener datos frescos desde el proveedor (default: true)
   */
  public static function run( $args, $assoc_args ) {
    $fresh = true;
    if (isset($assoc_args['fresh'])) {
      $fresh = filter_var($assoc_args['fresh'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
      if ($fresh === null) $fresh = true;
    }
    \TT24_VF\OEM_IAM_Refresh::$prefer_source = $fresh ? true : false;
\TT24_VF\OEM_IAM_Refresh::$mode = (isset($assoc_args['mode']) && in_array($assoc_args['mode'], ['merge','replace'], true)) ? $assoc_args['mode'] : 'merge';
\TT24_VF\OEM_IAM_Refresh::$dry_run = isset($assoc_args['dry-run']) ? filter_var($assoc_args['dry-run'], FILTER_VALIDATE_BOOLEAN) : false;
\TT24_VF\OEM_IAM_Refresh::$verbose = isset($assoc_args['verbose']) ? filter_var($assoc_args['verbose'], FILTER_VALIDATE_BOOLEAN) : false;
\TT24_VF\OEM_IAM_Refresh::$logfile = isset($assoc_args['logfile']) ? $assoc_args['logfile'] : '';
\TT24_VF\OEM_IAM_Refresh::$notify = isset($assoc_args['notify']) ? sanitize_email($assoc_args['notify']) : '';
\TT24_VF\OEM_IAM_Refresh::$batch = isset($assoc_args['batch']) ? max(1,(int)$assoc_args['batch']) : 200;

    \TT24_VF\OEM_IAM_Refresh::prime_with_settings(true);

    if (array_key_exists('include-refs', $assoc_args)) {
      $include_refs = filter_var($assoc_args['include-refs'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
      \TT24_VF\OEM_IAM_Refresh::$sync_include_refs = $include_refs ? true : false;
    }

    if (array_key_exists('limit', $assoc_args)) {
      \TT24_VF\OEM_IAM_Refresh::$safe_fill_limit = max(0, (int)$assoc_args['limit']);
    }

    if ( !empty($assoc_args['all']) ) {
      $limit  = isset($assoc_args['limit'])  ? (int)$assoc_args['limit']  : 500;
      $offset = isset($assoc_args['offset']) ? (int)$assoc_args['offset'] : 0;
      $done = \TT24_VF\OEM_IAM_Refresh::refresh_bulk([
        'posts_per_page' => $limit,
        'offset'         => $offset,
      ]);
      \TT24_VF\OEM_IAM_Refresh::$prefer_source = false;
      \WP_CLI::success("OEM/IAM actualizados en {$done} productos.");
      return;
    }

    $post_id = 0;
    if (!empty($assoc_args['id'])) $post_id = (int)$assoc_args['id'];
    if (!$post_id && !empty($assoc_args['sku'])) {
      if (function_exists('wc_get_product_id_by_sku')) {
        $product_id = wc_get_product_id_by_sku( sanitize_text_field($assoc_args['sku']) );
        $post_id = (int)$product_id;
      }
    }
    if ($post_id <= 0) {
      \TT24_VF\OEM_IAM_Refresh::$prefer_source = false;
      \WP_CLI::error('Debes pasar --id o --sku, o bien --all.');
      return;
    }

    $ok = \TT24_VF\OEM_IAM_Refresh::refresh_single($post_id);
    \TT24_VF\OEM_IAM_Refresh::$prefer_source = false;
    if (is_wp_error($ok)) { \WP_CLI::error($ok->get_error_message()); }
    else { \WP_CLI::success("Refrescado {$post_id}."); }
  }
}

  \WP_CLI::add_command( 'tt24 oemiam', array( '\TT24_VF\CLI_OEMIAM', 'run' ) );
  \WP_CLI::add_command( 'tt24vf sync-oem-iam', array( '\TT24_VF\CLI_OEMIAM', 'run' ) );
