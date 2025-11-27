<?php
namespace TT24_VF;

if (!defined('ABSPATH')) exit;

/**
 * Normaliza textos con secuencias \uXXXX, entidades HTML y combinaciones
 * raras (p.ej. CITROu00cbN/PEUGEOT → CITROËN/PEUGEOT).
 */
class UTF_Normalizer {
    public static function normalize_text($text) {
        if (!is_string($text) || $text === '') return $text;

        // 1) Decodificar secuencias \uXXXX (JSON escapado dentro de strings)
        $text = preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', function ($m) {
            $bin = pack('H*', $m[1]);
            return mb_convert_encoding($bin, 'UTF-8', 'UCS-2BE');
        }, $text);

        // 2) Entidades HTML → UTF-8 real (por si llegan como &Auml;, etc.)
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // 3) Correcciones puntuales conocidas
        $text = str_replace(["\\u00cb", "u00cb"], "Ë", $text);

        // 4) Colapsar espacios raros
        $text = preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }

    /** Normaliza cada string de un array. */
    public static function normalize_array(array $arr) {
        return array_map(function($v){
            return is_string($v) ? self::normalize_text($v) : $v;
        }, $arr);
    }

    /** Compat init (no-op). Permite llamar \TT24_VF\UTF_Normalizer::init() sin romper. */
    public static function init() {}
}
