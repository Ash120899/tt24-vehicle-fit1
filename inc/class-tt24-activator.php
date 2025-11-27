<?php
class TT24_Activator {
    public static function activate(){
        global $wpdb;
        $table = $wpdb->prefix.'tt24_fitments';
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE IF NOT EXISTS $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            product_id BIGINT UNSIGNED NOT NULL,
            manu_id INT NOT NULL,
            manu_name VARCHAR(120) NOT NULL,
            model_id INT NULL,
            model_name VARCHAR(190) NULL,
            vehicle_id INT NULL,
            description VARCHAR(190) NULL,
            ccm INT NULL,
            kw INT NULL,
            ps INT NULL,
            year_from INT NULL,
            year_to INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY(id),
            KEY product_manu (product_id, manu_id),
            KEY vehicle_id (vehicle_id)
        ) $charset;";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }
}
