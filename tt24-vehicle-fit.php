<?php
require_once __DIR__ . '/inc/CLI_TT24.php';

require_once __DIR__ . '/inc/CLI_OEMIAM.php';

require_once __DIR__ . '/inc/shared/class-tt24-cache.php';
require_once __DIR__ . '/inc/shared/class-tt24-ta-client.php';
// i18n
add_action('init', function(){
    \TT24_Shared\Cache::ensure_table();
    load_plugin_textdomain('tt24-vehicle-fit', false, dirname(plugin_basename(__FILE__)).'/languages');
});

/**
 * Plugin Name: TT24 TecDoc Tools (TecAlliance)
Version: 1.4.0
 * Description: Importador TecAlliance unificado (PRO): exact match, OEM/IAM con separador, PDFs/Imágenes, fitment JSON y metacampos TT24.
 * \1 1.4.0
 * Author: TimeTec24
 * Text Domain: tt24-vehicle-fit
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) exit;

if (!defined('TT24_TEC_VERSION')) define('TT24_TEC_VERSION', '1.3.3');
if (!defined('TT24_TEC_DIR')) define('TT24_TEC_DIR', plugin_dir_path(__FILE__));
if (!defined('TT24_TEC_URL')) define('TT24_TEC_URL', plugin_dir_url(__FILE__));

// Forzar menú unificado y desactivar menú antiguo
if (!defined('TT24_UNIFIED_MENU')) define('TT24_UNIFIED_MENU', true);


/** Núcleo: Ajustes + Cliente TecAlliance */
require_once TT24_TEC_DIR . 'inc/class-tt24-settings.php';
require_once TT24_TEC_DIR . 'inc/class-tt24-tec-client.php';

/** Módulo Vehicle Fit (importador + admin) */
if (!defined('TT24_VF_DIR')) define('TT24_VF_DIR', plugin_dir_path(__FILE__));
if (!defined('TT24_VF_URL')) define('TT24_VF_URL', plugin_dir_url(__FILE__));

// Compatibilidad con código antiguo
if (!defined('TT24_VF_OPT')) {
    define('TT24_VF_OPT', 'tt24_vf_options');
}

// Cargar clases del módulo
require_once TT24_VF_DIR . 'inc/Installer.php';
require_once TT24_VF_DIR . 'inc/Helpers.php';
require_once TT24_VF_DIR . 'inc/Admin.php';
require_once TT24_VF_DIR . 'inc/ApiClient.php';
require_once TT24_VF_DIR . 'inc/Importer.php';

// (Opcional) Refresco OEM/IAM
$refresh_path = TT24_VF_DIR . 'inc/class-oem-iam-refresh.php';
if ( file_exists( $refresh_path ) ) {
    require_once $refresh_path;
    if (class_exists('\TT24_VF\OEM_IAM_Refresh')) {
        \TT24_VF\OEM_IAM_Refresh::init();
    }
} else {
    // No es crítico; solo registra en log si falta
    error_log('[TT24_VF] Missing file: ' . $refresh_path);
}

register_activation_hook(__FILE__, ['TT24_VF\\Installer', 'install']);
register_deactivation_hook(__FILE__, ['TT24_VF\\Installer', 'deactivate']);

/**
 * Menú de administración (top-level + submenús Importar / Ajustes)
 */
if ( ! defined('TT24_UNIFIED_MENU') || ! TT24_UNIFIED_MENU ) {
add_action('admin_menu', function () {
    if (!current_user_can('manage_options')) return;

    // Top-level
    add_menu_page(
        'TT24 Vehicle Fit',
        'TT24 Vehicle Fit',
        'manage_options',
        'tt24-vf',
        function () {
            wp_safe_redirect(admin_url('admin.php?page=tt24-vf-import'));
            exit;
        },
        'dashicons-car',
        56
    );

    // Submenú: Importar (callback robusto)
    if (class_exists('\\TT24_VF\\Importer')) {
        // Detectar método disponible
        $cb = null;
        if (method_exists('\\TT24_VF\\Importer', 'render_page')) {
            $cb = ['\\TT24_VF\\Importer', 'render_page'];
        } elseif (method_exists('\\TT24_VF\\Importer', 'page')) {
            $cb = ['\\TT24_VF\\Importer', 'page'];
        } else {
            // Fallback seguro (evita fatal si no existe ninguno)
            $cb = function () {
                echo '<div class="wrap"><h1>Importar</h1><p>No se encontró el método de render del importador (render_page() / page()).</p></div>';
            };
        }

        add_submenu_page(
            'tt24-vf',
            'Importar',
            'Importar',
            'manage_options',
            'tt24-vf-import',
            $cb
        );
    }

    // Submenú: Ajustes (pantalla moderna)
    add_submenu_page(
        'tt24-vf',
        'Ajustes',
        'Ajustes',
        'manage_options',
        'tt24-tec-settings',
        function () {
            if (class_exists('\\TT24_Settings')) {
                \TT24_Settings::render();
            } else {
                echo '<div class="wrap"><h1>TT24 Ajustes</h1><p>No se encontró la clase TT24_Settings.</p></div>';
            }
        }
    );
}, 9);


}
/**
 * Bootstrap cuando todos los plugins ya están cargados
 */
add_action('plugins_loaded', function () {
    if (class_exists('\\TT24_VF\\Admin') && method_exists('\\TT24_VF\\Admin','init')) {
        \TT24_VF\Admin::init();
    }
    if (class_exists('\\TT24_VF\\Importer') && method_exists('\\TT24_VF\\Importer','init')) {
        \TT24_VF\Importer::init();
    }
});


/**
 * Cron mensual: día 21 a las 02:00 (hora del servidor)
 */
if ( function_exists('add_action') ) {
  add_action('plugins_loaded', function(){
    if ( !wp_next_scheduled('tt24_vf_oem_iam_cron') ) {
      $ts = tt24_vf_next_21_2am_timestamp();
      if ($ts) wp_schedule_event($ts, 'tt24_monthly_21', 'tt24_vf_oem_iam_cron');
    }
  });

  add_filter('cron_schedules', function($schedules){
    // 1 mes aproximado (30 días) – el rescheduler ajusta a la siguiente fecha exacta
    $schedules['tt24_monthly_21'] = array(
      'interval' => 30 * DAY_IN_SECONDS,
      'display'  => __('TT24 Monthly (21st 02:00)', 'tt24-vf')
    );
    return $schedules;
  });

  // Tras ejecutar, reprograma exactamente el siguiente 21 02:00
  add_action('tt24_vf_oem_iam_cron', function(){
    $next = tt24_vf_next_21_2am_timestamp();
    if ($next) {
      $ts = wp_next_scheduled('tt24_vf_oem_iam_cron');
      if ($ts) wp_unschedule_event($ts, 'tt24_vf_oem_iam_cron');
      wp_schedule_event($next, 'tt24_monthly_21', 'tt24_vf_oem_iam_cron');
    }
  }, 1);

  if ( !function_exists('tt24_vf_next_21_2am_timestamp') ) {
    function tt24_vf_next_21_2am_timestamp() {
      // Hora del servidor
      $now = current_time('timestamp', false); // local según WP
      $y = (int) date('Y', $now);
      $m = (int) date('n', $now);
      $candidate = mktime(2, 0, 0, $m, 21, $y);
      if ($candidate <= $now) {
        // siguiente mes
        if ($m == 12) { $m = 1; $y++; } else { $m++; }
        $candidate = mktime(2, 0, 0, $m, 21, $y);
      }
      return $candidate;
    }
  }
}

// TT24 VF: Sync Log CPT
if ( file_exists( TT24_VF_DIR . 'inc/class-sync-log-cpt.php' ) ) { require_once TT24_VF_DIR . 'inc/class-sync-log-cpt.php'; \TT24_VF\Sync_Log_CPT::init(); }

// TT24 VF: Admin Menu centralizado
if ( file_exists( TT24_VF_DIR . 'inc/class-admin-menu.php' ) ) { require_once TT24_VF_DIR . 'inc/class-admin-menu.php'; \TT24_VF\Admin_Menu::init(); }

// TT24 VF: UTF Normalizer (integrated)
require_once TT24_VF_DIR . 'inc/class-utf-normalizer.php'; \TT24_VF\UTF_Normalizer::init();

