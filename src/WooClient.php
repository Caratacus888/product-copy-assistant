<?php
declare(strict_types=1);

/**
 * Sends approved copy to a client's WooCommerce shop through its REST API.
 *
 * It looks the product up by SKU. If it exists, the copy is updated (PUT).
 * If it doesn't, a new product is created as a hidden draft (POST), so the client
 * can add the price, photos and stock in WooCommerce before publishing it.
 *
 * Without WC_URL / WC_KEY / WC_SECRET in .env it runs as a simulation: it builds the
 * exact request and records it, but sends nothing. In the simulation, the SKUs passed
 * as $simulatedShopSkus count as already being in the shop.
 */
final class WooClient
{
    public function __construct(
        private ?string $baseUrl = null,
        private ?string $key = null,
        private ?string $secret = null,
        private array $simulatedShopSkus = [],
    ) {}

    public function isLive(): bool
    {
        return $this->baseUrl && $this->key && $this->secret;
    }

    /** The copy WooCommerce expects, including Yoast SEO fields. */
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

    /** Extra fields for a new product: it starts as a hidden draft. */
    public static function newProduct(string $sku, array $body): array
    {
        return ['sku' => $sku, 'type' => 'simple', 'status' => 'draft'] + $body;
    }

    /**
     * @return array{simulated: bool, created: bool, method: string, url: string, lookup: string, body: array, response: string}
     */
    public function send(string $sku, array $body, string $shopHint): array
    {
        if (!$this->isLive()) {
            $base = "https://$shopHint/wp-json/wc/v3/products";
            $exists = in_array($sku, $this->simulatedShopSkus, true);
            return $exists
                ? ['simulated' => true, 'created' => false, 'method' => 'PUT', 'url' => "$base/{id of SKU $sku}", 'lookup' => "GET $base?sku=$sku → found", 'body' => $body, 'response' => 'Not sent (simulation).']
                : ['simulated' => true, 'created' => true, 'method' => 'POST', 'url' => $base, 'lookup' => "GET $base?sku=$sku → not found, so create it as a draft", 'body' => self::newProduct($sku, $body), 'response' => 'Not sent (simulation).'];
        }
        $base = rtrim((string)$this->baseUrl, '/') . '/wp-json/wc/v3/products';
        $found = $this->request('GET', $base . '?sku=' . rawurlencode($sku));
        $id = $found[0]['id'] ?? null;
        if ($id) {
            $res = $this->request('PUT', "$base/$id", $body);
            return ['simulated' => false, 'created' => false, 'method' => 'PUT', 'url' => "$base/$id", 'lookup' => "GET $base?sku=$sku → found product $id", 'body' => $body, 'response' => 'Updated product ' . ($res['id'] ?? $id) . '.'];
        }
        $body = self::newProduct($sku, $body);
        $res = $this->request('POST', $base, $body);
        return ['simulated' => false, 'created' => true, 'method' => 'POST', 'url' => $base, 'lookup' => "GET $base?sku=$sku → not found", 'body' => $body, 'response' => 'Created draft product ' . ($res['id'] ?? '') . '.'];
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
