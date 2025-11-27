<?php
namespace TT24_VF;

if (!defined('ABSPATH')) exit;

/**
 * Sanea tt24_car_json al guardar el producto si quedó como string con \uXXXX.
 */
add_action('save_post_product', function($post_id){
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (!current_user_can('manage_options')) return;

    $v = get_post_meta($post_id, 'tt24_car_json', true);
    if (!$v || !is_string($v)) return;

    $test = json_decode($v, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $v2 = \TT24_VF\UTF_Normalizer::normalize_text($v);
        if ($v2 !== $v) update_post_meta($post_id, 'tt24_car_json', $v2);
    }
}, 20);
