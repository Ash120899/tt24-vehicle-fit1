<?php
namespace TT24_Shared;
if (!defined('ABSPATH')) exit;

class Logger {
    protected static function dir(): string {
        $uploads = wp_upload_dir();
        $dir = trailingslashit($uploads['basedir']) . 'tt24-fitment/logs/';
        if (!file_exists($dir)) wp_mkdir_p($dir);
        return $dir;
    }
    public static function log(string $level, string $message, array $ctx = []): void {
        $line = '['.date('Y-m-d H:i:s').'] ['.$level.'] '.$message;
        if ($ctx) $line .= ' '.wp_json_encode($ctx);
        $file = self::dir() . 'ta.log';
        file_put_contents($file, $line.PHP_EOL, FILE_APPEND);
    }
}
