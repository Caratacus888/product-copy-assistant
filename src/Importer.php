<?php
declare(strict_types=1);

/**
 * Reads a CSV of products (client, sku, name, facts) and checks each row before import.
 * Facts are separated by "|" so a whole product fits on one spreadsheet row.
 */
final class Importer
{
    /** @return list<array{client:string, brand_id:?int, sku:string, name:string, facts:string, problem:string}> */
    public static function prepare(string $csv, Repo $repo): array
    {
        $lines = array_values(array_filter(self::parse($csv), fn($r) => implode('', $r) !== ''));
        if (!$lines) return [];
        $head = array_map(fn($h) => strtolower(trim($h)), $lines[0]);
        $ix = array_flip($head);
        if (isset($ix['meta: _yoast_wpseo_title']) || (isset($ix['short description']) && !isset($ix['facts']))) {
            // Someone has tried to import the shop export (finished copy) instead of product facts
            throw new RuntimeException("This looks like a file exported from this app: finished copy for the WooCommerce shop, not product facts. To write copy, import a CSV with the columns client, sku, name and facts, like the sample file.");
        }
        foreach (['client', 'sku', 'name', 'facts'] as $col) {
            if (!isset($ix[$col])) throw new RuntimeException('The CSV needs the columns client, sku, name and facts. Download the sample file to see the format.');
        }
        $brands = $repo->brands();
        $seen = [];
        $rows = [];
        foreach (array_slice($lines, 1) as $r) {
            $client = trim($r[$ix['client']] ?? '');
            $brand = null;
            foreach ($brands as $b) {
                if (strcasecmp($b['name'], $client) === 0 || $b['slug'] === strtolower($client)) $brand = $b;
            }
            $sku = trim($r[$ix['sku']] ?? '');
            $name = trim($r[$ix['name']] ?? '');
            $facts = implode("\n", array_filter(array_map('trim', explode('|', $r[$ix['facts']] ?? ''))));
            $problem = match (true) {
                !$brand => "Unknown client \"$client\"",
                $sku === '' || $name === '' || $facts === '' => 'Missing SKU, name or facts',
                $repo->skuExists($sku) || isset($seen[$sku]) => 'SKU already exists',
                default => '',
            };
            $seen[$sku] = true;
            $rows[] = ['client' => $client, 'brand_id' => $brand ? (int)$brand['id'] : null, 'sku' => $sku, 'name' => $name, 'facts' => $facts, 'problem' => $problem];
        }
        return $rows;
    }

    /** @return list<list<string>> */
    private static function parse(string $csv): array
    {
        $h = fopen('php://temp', 'r+');
        fwrite($h, $csv);
        rewind($h);
        $rows = [];
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) $rows[] = array_map(fn($c) => (string)$c, $r);
        fclose($h);
        return $rows;
    }
}
