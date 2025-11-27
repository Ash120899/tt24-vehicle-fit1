<?php
/**
 * Unified TecAlliance/TecDoc client for TT24 plugins.
 * Uses WP HTTP API. Reads settings from \TT24_Settings::get().
 */
namespace TT24_Shared;
if (!defined('ABSPATH')) exit;

if (!class_exists('\\TT24_Shared\\TA_Client')) {
class TA_Client {
    protected $endpoint;
    protected $key;
    protected $provider;
    protected $country;
    protected $language;
    protected $timeout;

    public function __construct(array $override = []) {
        $o = class_exists('\TT24_Settings') ? (array)\TT24_Settings::get() : [];
        $this->endpoint = rtrim((string)($override['base_url'] ?? ($o['base_url'] ?? '')), '/');
        $this->key      = (string)($override['api_key']   ?? ($o['api_key'] ?? ''));
        $this->provider = (int)   ($override['provider']  ?? ($o['provider'] ?? 24891));
        $this->country  = strtoupper((string)($override['market'] ?? ($o['market'] ?? 'DE')));
        $this->language = strtolower((string)($override['lang']   ?? ($o['lang'] ?? 'de')));
        $this->timeout  = (int)($override['timeout'] ?? 25);
    }

    protected function headers(): array {
        return [
            'X-Api-Key'   => $this->key,
            'Content-Type'=> 'application/json',
        ];
    }

    protected function base_body(): array {
        return [
            'provider' => $this->provider,
            'country'  => $this->country,
            'lang'     => $this->language,
        ];
    }

    protected function request(string $method): array {
        $url = trailingslashit($this->endpoint) . 'services/TecdocToCatDLB.jsonEndpoint/' . ltrim($method, '/');
        return [$url, $this->headers()];
    }

    protected function post(string $method, array $payload): array {
        list($url, $headers) = $this->request($method);
        $args = [
            'headers' => $headers,
            'timeout' => $this->timeout,
            'body'    => wp_json_encode($payload),
        ];
        $resp = wp_remote_post($url, $args);
        if (is_wp_error($resp)) {
            return ['ok'=>false, 'error'=>$resp->get_error_message(), 'code'=>0, 'data'=>null];
        }
        $code = wp_remote_retrieve_response_code($resp);
        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if ($code >= 200 && $code < 300 && is_array($body)) {
            return ['ok'=>true, 'code'=>$code, 'data'=>$body];
        }
        return ['ok'=>false, 'code'=>$code, 'error'=>'HTTP '.$code, 'data'=>$body];
    }

    /** Methods used across both plugins (wrappers) */
    public function getArticles(array $query): array {
        $payload = array_merge($this->base_body(), $query);
        return $this->post('getArticles', $payload);
    }

    public function getArticleDirectSearchAllNumbersWithState(array $query): array {
        $payload = array_merge($this->base_body(), $query);
        return $this->post('getArticleDirectSearchAllNumbersWithState', $payload);
    }

    public function getArticleLinkedAllLinkingTargetManufacturer2(array $query): array {
        $payload = array_merge($this->base_body(), $query);
        return $this->post('getArticleLinkedAllLinkingTargetManufacturer2', $payload);
    }

    public function getLinkageTargets(array $query): array {
        $payload = array_merge($this->base_body(), $query);
        return $this->post('getLinkageTargets', $payload);
    }

    public function getVehicleIdsByKBA(array $query): array {
        $payload = array_merge($this->base_body(), $query);
        return $this->post('getVehicleIdsByKBA', $payload);
    }

    public function getVehiclesByVIN(array $query): array {
        $payload = array_merge($this->base_body(), $query);
        return $this->post('getVehiclesByVIN', $payload);
    }

    public function getVehicleIdsByCriteria(array $query): array {
        $payload = array_merge($this->base_body(), $query);
        return $this->post('getVehicleIdsByCriteria', $payload);
    }
}

}
