<?php
declare(strict_types=1);

/**
 * Sends approved copy to a client's WooCommerce shop through its REST API.
 * Without WC_URL / WC_KEY / WC_SECRET in .env it runs as a simulation: it builds the
 * exact request and records it, but sends nothing.
 */
final class WooClient
{
    public function __construct(
        private ?string $baseUrl = null,
        private ?string $key = null,
        private ?string $secret = null,
    ) {}

    public function isLive(): bool
    {
        return $this->baseUrl && $this->key && $this->secret;
    }

    /** The product update WooCommerce expects, including Yoast SEO fields. */
    public static function payload(array $copy, callable $toHtml): array
    {
        return [
            'name' => $copy['title'],
            'short_description' => $copy['short_description'],
            'description' => $toHtml($copy['description']),
            'meta_data' => [
                ['key' => '_yoast_wpseo_title', 'value' => $copy['meta_title']],
                ['key' => '_yoast_wpseo_metadesc', 'value' => $copy['meta_description']],
            ],
        ];
    }

    /** @return array{simulated: bool, method: string, url: string, body: array, response: string} */
    public function updateBySku(string $sku, array $body, string $shopHint): array
    {
        if (!$this->isLive()) {
            return ['simulated' => true, 'method' => 'PUT', 'url' => "https://$shopHint/wp-json/wc/v3/products/{id of SKU $sku}", 'body' => $body, 'response' => 'Not sent (simulation).'];
        }
        $base = rtrim((string)$this->baseUrl, '/') . '/wp-json/wc/v3/products';
        $found = $this->request('GET', $base . '?sku=' . rawurlencode($sku));
        $id = $found[0]['id'] ?? null;
        if (!$id) {
            throw new RuntimeException("No product with SKU $sku was found in the shop.");
        }
        $res = $this->request('PUT', "$base/$id", $body);
        return ['simulated' => false, 'method' => 'PUT', 'url' => "$base/$id", 'body' => $body, 'response' => 'Updated product ' . ($res['id'] ?? $id) . '.'];
    }

    private function request(string $method, string $url, ?array $body = null): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_USERPWD => $this->key . ':' . $this->secret,
            CURLOPT_HTTPHEADER => ['content-type: application/json'],
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = json_decode((string)$raw, true);
        if ($raw === false || $status >= 400) {
            throw new RuntimeException('The shop returned an error: ' . ($data['message'] ?? "HTTP $status"));
        }
        return is_array($data) ? $data : [];
    }
}
