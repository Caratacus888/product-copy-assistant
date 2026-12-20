<?php
declare(strict_types=1);

/**
 * Product spreadsheets in and out.
 *
 * template(): a blank spreadsheet (CSV, opens in Excel or Google Sheets) for a client to fill in,
 *             with a column for each fact their products usually have.
 * prepare():  reads a filled-in template, or any CSV with sku and name columns, and checks every row.
 *             Each extra column becomes a fact ("Allergens: mustard"); a "facts" or "other facts"
 *             column can also hold several facts separated by "|".
 */
final class Importer
{
    public const DEFAULT_COLUMNS = ['Material', 'Size', 'Colours', 'Care'];
    private const BOM = "\xEF\xBB\xBF"; // tells Excel the file is UTF-8, so £ and ° show correctly

    public static function template(array $brand): string
    {
        $h = fopen('php://temp', 'r+');
        fputcsv($h, array_merge(['sku', 'name'], $brand['template_columns'], ['Other facts']), ',', '"', '');
        rewind($h);
        $csv = (string)stream_get_contents($h);
        fclose($h);
        return self::BOM . $csv;
    }

    public static function templateFilename(array $brand): string
    {
        return $brand['slug'] . '-product-template.csv';
    }

    /** The client a downloaded template belongs to, from its file name (e.g. "fellside-product-template (1).csv"). */
    public static function brandFromFilename(string $filename, array $brands): ?array
    {
        if (!preg_match('/^(.+?)-product-template/i', basename($filename), $m)) return null;
        foreach ($brands as $b) if (strtolower($b['slug']) === strtolower($m[1])) return $b;
        return null;
    }

    /**
     * @param int|null $brandId the client to import for, when the file has no client column
     * @return list<array{client:string, brand_id:?int, sku:string, name:string, facts:string, problem:string}>
     */
    public static function prepare(string $csv, Repo $repo, ?int $brandId = null): array
    {
        $lines = array_values(array_filter(self::parse(self::stripBom($csv)), fn($r) => trim(implode('', $r)) !== ''));
        if (!$lines) throw new RuntimeException('The file is empty.');
        $head = array_map(fn($h) => trim($h), $lines[0]);
        $lower = array_map('strtolower', $head);
        $ix = array_flip($lower);

        if (isset($ix['meta: _yoast_wpseo_title']) || (isset($ix['short description']) && !isset($ix['facts']))) {
            // Someone has tried to import the shop export (finished copy) instead of product facts
            throw new RuntimeException('This looks like a file exported from this app: finished copy for the WooCommerce shop, not product facts. To write copy, import a filled-in client template, or a CSV like the sample file.');
        }
        if (!isset($ix['sku'], $ix['name'])) {
            throw new RuntimeException('The file needs sku and name columns. Download a client template from this page to see the format.');
        }
        $forced = $brandId ? $repo->brand($brandId) : null;
        if (!$forced && !isset($ix['client'])) {
            throw new RuntimeException('This file has no client column. Choose which client the products are for in the Client box, then preview it again.');
        }
        if (count($lines) < 2) {
            throw new RuntimeException('This file has the headings but no products yet. Fill in one product per row, save it as CSV, then choose it again.');
        }

        $special = ['client', 'sku', 'name', 'facts', 'other facts'];
        $brands = $repo->brands();
        $seen = [];
        $rows = [];
        foreach (array_slice($lines, 1) as $r) {
            $client = $forced ? $forced['name'] : trim($r[$ix['client']] ?? '');
            $brand = $forced;
            if (!$brand) {
                foreach ($brands as $b) {
                    if (strcasecmp($b['name'], $client) === 0 || $b['slug'] === strtolower($client)) $brand = $b;
                }
            }
            $facts = [];
            foreach ($head as $i => $col) {
                $value = trim($r[$i] ?? '');
                if ($value === '' || in_array($lower[$i], $special, true)) continue;
                $facts[] = "$col: $value";
            }
            foreach (['facts', 'other facts'] as $col) {
                if (isset($ix[$col])) array_push($facts, ...array_filter(array_map('trim', explode('|', $r[$ix[$col]] ?? ''))));
            }
            $sku = trim($r[$ix['sku']] ?? '');
            $name = trim($r[$ix['name']] ?? '');
            $facts = implode("\n", $facts);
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

    private static function stripBom(string $csv): string
    {
        return str_starts_with($csv, self::BOM) ? substr($csv, 3) : $csv;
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
