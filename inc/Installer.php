<?php
namespace TT24_VF;
if (!defined('ABSPATH')) exit;

class Installer {
  public static function install(){
    $defaults = [
      'base_url'       => 'https://webservice.tecalliance.services/pegasus-3-0',
      'legacy_endpoint'=> '/services/TecdocToCatDLB.jsonEndpoint',
      'api_key'        => '',
      'provider_id'    => '24891',
      'supplier_id'    => '128',
      'country'        => 'DE',
      'language'       => 'de',
      'sep'            => 'comma',
      'debug'          => 0
    ];
    $opt = get_option(TT24_VF_OPT);
    if (!is_array($opt)) $opt = [];
    update_option(TT24_VF_OPT, array_merge($defaults, $opt));
    // Muy importante: crear también la tabla relacional
    tt24vffit_create_relation_table();
  }
  public static function deactivate(){}
}

/**
 * Crea la tabla relacional producto-vehículo (optimizada para búsquedas por car_id, manufacturer_id, etc.)
 * Ejecuta esto SOLO en activación (o al actualizar con cambios de estructura)
 */
function tt24vffit_create_relation_table() {
    global $wpdb;
    $table = $wpdb->prefix . 'tt24_product_fit';
    $charset_collate = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE IF NOT EXISTS $table (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        product_id BIGINT UNSIGNED NOT NULL,
        car_id INT UNSIGNED NOT NULL,
        manufacturer_id INT UNSIGNED NOT NULL,
        model_id INT UNSIGNED DEFAULT 0,
        type_id INT UNSIGNED DEFAULT 0,
        meta JSON DEFAULT NULL,
        KEY (product_id),
        KEY (car_id),
        KEY (manufacturer_id),
        KEY (model_id),
        KEY (type_id)
    ) $charset_collate;";
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
}

// ACTIVA la función cuando se activa el plugin principal
register_activation_hook(__FILE__, '\TT24_VF\Installer::install');
