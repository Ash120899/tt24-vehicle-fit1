<?php
namespace TT24_VF;
if (!defined('ABSPATH')) exit;

$__tt24vf_targets = ['tt24_oem_list','tt24_iam_list','tt24_oem_norm','tt24_iam_norm'];

function tt24vf_normalize_preserve_lines($value) {
    if (is_array($value)) $value = implode("\n", array_map('strval', $value));
    $lines = preg_split("/\r?\n/", (string)$value);
    foreach ($lines as &$ln) { $ln = UTF_Normalizer::normalize_text($ln); }
    unset($ln);
    return implode("\n", $lines);
}

// Actions post-escritura (cualquier ruta que las dispare)
add_action('added_post_meta', function($meta_id, $post_id, $meta_key, $meta_value) use ($__tt24vf_targets){
    if (!in_array($meta_key, $__tt24vf_targets, true)) return;
    $current = get_post_meta($post_id, $meta_key, true);
    $normalized = tt24vf_normalize_preserve_lines($current);
    if ($normalized !== $current) {
        remove_action('added_post_meta', __FUNCTION__, 10);
        update_post_meta($post_id, $meta_key, $normalized);
        add_action('added_post_meta', __FUNCTION__, 10, 4);
    }
}, 10, 4);

add_action('updated_post_meta', function($meta_id, $post_id, $meta_key, $meta_value) use ($__tt24vf_targets){
    if (!in_array($meta_key, $__tt24vf_targets, true)) return;
    $current = get_post_meta($post_id, $meta_key, true);
    $normalized = tt24vf_normalize_preserve_lines($current);
    if ($normalized !== $current) {
        remove_action('updated_post_meta', __FUNCTION__, 10);
        update_post_meta($post_id, $meta_key, $normalized);
        add_action('updated_post_meta', __FUNCTION__, 10, 4);
    }
}, 10, 4);

add_action('save_post_product', function($post_id) use ($__tt24vf_targets){
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    foreach ($__tt24vf_targets as $k) {
        $v = get_post_meta($post_id, $k, true);
        if ($v === '' || $v === null) continue;
        $n = tt24vf_normalize_preserve_lines($v);
        if ($n !== $v) update_post_meta($post_id, $k, $n);
    }
}, 20, 1);

// Filters meta-level (short-circuit) para atrapar escrituras desde WP-CLI/cron/etc.
add_filter('update_post_metadata', function($check, $object_id, $meta_key, $meta_value, $prev_value) use ($__tt24vf_targets){
    static $reentry = false;
    if ($reentry) return $check;
    if (!in_array($meta_key, $__tt24vf_targets, true)) return $check;
    $reentry = true;
    $normalized = tt24vf_normalize_preserve_lines($meta_value);
    if ($normalized === $meta_value) { $reentry = false; return $check; }
    update_metadata('post', $object_id, $meta_key, $normalized, $prev_value);
    $reentry = false;
    return true;
}, 10, 5);

add_filter('add_post_metadata', function($check, $object_id, $meta_key, $meta_value){
    static $reentry = false;
    if ($reentry) return $check;
    $__tt24vf_targets = ['tt24_oem_list','tt24_iam_list','tt24_oem_norm','tt24_iam_norm'];
    if (!in_array($meta_key, $__tt24vf_targets, true)) return $check;
    $reentry = true;
    $normalized = tt24vf_normalize_preserve_lines($meta_value);
    if ($normalized === $meta_value) { $reentry = false; return $check; }
    add_metadata('post', $object_id, $meta_key, $normalized);
    $reentry = false;
    return true;
}, 10, 4);
