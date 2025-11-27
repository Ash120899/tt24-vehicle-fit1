<?php
namespace TT24_Shared;
if (!defined('ABSPATH')) exit;

if (!class_exists('\\TT24_Shared\\Cache')) {
class Cache {
  const TABLE = 'tt24_ta_cache'; // wp_prefix will be added
  public static function ensure_table() {
    global $wpdb;
    $table = $wpdb->prefix . self::TABLE;
    $charset = $wpdb->get_charset_collate();
    $sql = "CREATE TABLE IF NOT EXISTS `{$table}` (
      `cache_key` varchar(191) NOT NULL,
      `scope` varchar(50) NOT NULL,
      `value` longtext NULL,
      `expires_at` int(11) NOT NULL DEFAULT 0,
      PRIMARY KEY (`cache_key`,`scope`),
      KEY `expires_idx` (`expires_at`)
    ) {$charset};";
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
  }
  public static function get(string $scope, string $key) {
    global $wpdb;
    $table = $wpdb->prefix . self::TABLE;
    $row = $wpdb->get_row($wpdb->prepare(
      "SELECT `value`,`expires_at` FROM `{$table}` WHERE `cache_key`=%s AND `scope`=%s",
      $key, $scope
    ), ARRAY_A);
    if (!$row) return null;
    if ((int)$row['expires_at'] > 0 && time() > (int)$row['expires_at']) {
      // expired: delete async
      $wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE `cache_key`=%s AND `scope`=%s", $key, $scope));
      return null;
    }
    $val = json_decode($row['value'], true);
    return $val === null ? $row['value'] : $val;
  }
  public static function set(string $scope, string $key, $value, int $ttl = 3600) {
    global $wpdb;
    $table = $wpdb->prefix . self::TABLE;
    $expires = $ttl > 0 ? (time() + $ttl) : 0;
    $val = is_string($value) ? $value : wp_json_encode($value);
    $wpdb->replace($table, [
      'cache_key' => $key,
      'scope' => $scope,
      'value' => $val,
      'expires_at' => $expires
    ], ['%s','%s','%s','%d']);
  }
}

}
