<?php
namespace TT24_VF;
if (!defined('ABSPATH')) exit;

/**
 * Normaliza OEM/IAM y tt24_car_json en cada guardado de producto.
 * - Evita loops guardando solo si hay cambios.
 * - Aplica UTF_Normalizer a cada línea / string y al JSON.
 */
add_action('save_post_product', function($post_id){
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (!current_user_can('manage_options')) return;

    $targets = [
        'tt24_oem_numbers',   // textarea líneas "Marca Num"
        'tt24_iam_numbers',   // textarea líneas IAM
        'tt24_car_json',      // fitment JSON (string o array)
    ];

    foreach ($targets as $key) {
        $raw = get_post_meta($post_id, $key, true);
        if ($raw === '' || $raw === null) continue;

        $normalized = $raw;

        if ($key === 'tt24_car_json') {
            if (is_string($raw)) {
                $normalized = UTF_Normalizer::normalize_text($raw);
                // Si es JSON válido, intenta decodificar y re-emitir limpio
                $decoded = json_decode($normalized, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $decoded = UTF_Normalizer::normalize_array($decoded);
                    $normalized = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            } elseif (is_array($raw)) {
                $normalized = UTF_Normalizer::normalize_array($raw);
                $normalized = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        } else {
            // OEM/IAM: aceptar string (textarea) o array de líneas
            if (is_array($raw)) {
                $lines = array_map(function($v){
                    $v = is_string($v) ? $v : (is_scalar($v) ? strval($v) : '');
                    return UTF_Normalizer::normalize_text($v);
                }, $raw);
                $normalized = implode("\n", array_filter(array_map('trim', $lines)));
            } else {
                // string -> normalizar por líneas
                $parts = preg_split("/\r?\n/", (string)$raw);
                $parts = array_map(function($v){ return UTF_Normalizer::normalize_text($v); }, $parts);
                $normalized = implode("\n", array_filter(array_map('trim', $parts)));
            }
        }

        if ($normalized !== $raw) {
            // Evitar loop: actualizar solo si cambia
            remove_action('save_post_product', __FUNCTION__, 10);
            update_post_meta($post_id, $key, $normalized);
            add_action('save_post_product', __FUNCTION__, 10, 1);
        }
    }
}, 10, 1);

/**
 * Filtros opcionales por si el importador expone arrays de OEM/IAM.
 * Usa estos filtros en tu pipeline si existen:
 * - apply_filters('tt24_vf_filter_oem_lines', array $lines, int $post_id)
 * - apply_filters('tt24_vf_filter_iam_lines', array $lines, int $post_id)
 * - apply_filters('tt24_vf_filter_car_array', array $fitment, int $post_id)
 */
add_filter('tt24_vf_filter_oem_lines', function($lines){ 
    return is_array($lines) ? UTF_Normalizer::normalize_array($lines) : $lines; 
}, 10, 1);

add_filter('tt24_vf_filter_iam_lines', function($lines){ 
    return is_array($lines) ? UTF_Normalizer::normalize_array($lines) : $lines; 
}, 10, 1);

add_filter('tt24_vf_filter_car_array', function($fitment){ 
    return is_array($fitment) ? UTF_Normalizer::normalize_array($fitment) : $fitment; 
}, 10, 1);
