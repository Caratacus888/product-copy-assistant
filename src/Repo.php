<?php
declare(strict_types=1);

/**
 * All database access, using PDO with prepared statements.
 * Works with MySQL (production) or SQLite (local demo) by changing DB_DSN.
 */
final class Repo
{
    public function __construct(private PDO $pdo) {}

    public static function connect(string $dsn, ?string $user = null, ?string $pass = null): self
    {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $repo = new self($pdo);
        $repo->migrate();
        return $repo;
    }

    public function migrate(): void
    {
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $id = $mysql ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS brands (
            id $id, slug VARCHAR(64) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL,
            sector VARCHAR(120) NOT NULL, voice $text NOT NULL, rules_json $text NOT NULL, template_json $text NULL)");
        // Databases made before templates existed get the new column
        try { $this->pdo->query('SELECT template_json FROM brands LIMIT 1'); }
        catch (PDOException) { $this->pdo->exec("ALTER TABLE brands ADD COLUMN template_json $text NULL"); }
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS products (
            id $id, brand_id INT NOT NULL, sku VARCHAR(64) NOT NULL UNIQUE, name VARCHAR(200) NOT NULL,
            facts $text NOT NULL, created_at VARCHAR(20) NOT NULL)");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS drafts (
            id $id, product_id INT NOT NULL, version INT NOT NULL, copy_json $text NOT NULL,
            checks_json $text NOT NULL, result VARCHAR(8) NOT NULL, status VARCHAR(12) NOT NULL,
            source VARCHAR(12) NOT NULL, edited INT NOT NULL DEFAULT 0, variant VARCHAR(16) NULL, note VARCHAR(40) NULL,
            created_at VARCHAR(20) NOT NULL, reviewed_at VARCHAR(20) NULL)");
        // Two AI versions waiting for a person to pick one
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS choices (
            product_id INT NOT NULL PRIMARY KEY, source VARCHAR(12) NOT NULL, variants_json $text NOT NULL, created_at VARCHAR(20) NOT NULL)");
        // Every update sent (or simulated) to a client's shop
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS shop_updates (
            id $id, product_id INT NOT NULL, draft_id INT NOT NULL, request_json $text NOT NULL,
            simulated INT NOT NULL, response VARCHAR(255) NOT NULL, created_at VARCHAR(20) NOT NULL)");
    }

    /** Load the example clients and products if the database is empty. */
    public function seed(string $dataDir): void
    {
        if ((int)$this->pdo->query('SELECT COUNT(*) FROM brands')->fetchColumn() > 0) {
            return;
        }
        $brands = json_decode((string)file_get_contents($dataDir . '/brands.json'), true);
        $ins = $this->pdo->prepare('INSERT INTO brands (slug, name, sector, voice, rules_json, template_json) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($brands as $b) {
            $ins->execute([$b['slug'], $b['name'], $b['sector'], $b['voice'], json_encode($b['rules']), json_encode($b['template_columns'] ?? [])]);
        }
        $products = json_decode((string)file_get_contents($dataDir . '/products.json'), true);
        foreach ($products as $p) {
            $brand = $this->brandBySlug($p['brand']);
            $this->addProduct((int)$brand['id'], $p['sku'], $p['name'], $p['facts']);
        }
    }

    public function brands(): array
    {
        return array_map([$this, 'hydrateBrand'], $this->pdo->query('SELECT * FROM brands ORDER BY name')->fetchAll());
    }

    public function brand(int $id): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM brands WHERE id = ?');
        $s->execute([$id]);
        $row = $s->fetch();
        return $row ? $this->hydrateBrand($row) : null;
    }

    /** Add or update a client's brand profile. */
    public function saveBrand(?int $id, string $name, string $sector, string $voice, array $rules, array $templateColumns = []): int
    {
        if ($id) {
            $s = $this->pdo->prepare('UPDATE brands SET name = ?, sector = ?, voice = ?, rules_json = ?, template_json = ? WHERE id = ?');
            $s->execute([$name, $sector, $voice, json_encode($rules), json_encode($templateColumns), $id]);
            return $id;
        }
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'client';
        $s = $this->pdo->prepare('INSERT INTO brands (slug, name, sector, voice, rules_json, template_json) VALUES (?, ?, ?, ?, ?, ?)');
        $s->execute([$slug, $name, $sector, $voice, json_encode($rules), json_encode($templateColumns)]);
        return (int)$this->pdo->lastInsertId();
    }

    public function productsForBrand(int $brandId): array
    {
        $s = $this->pdo->prepare('SELECT * FROM products WHERE brand_id = ?');
        $s->execute([$brandId]);
        return $s->fetchAll();
    }

    public function skuExists(string $sku): bool
    {
        $s = $this->pdo->prepare('SELECT COUNT(*) FROM products WHERE sku = ?');
        $s->execute([$sku]);
        return (int)$s->fetchColumn() > 0;
    }

    public function brandBySlug(string $slug): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM brands WHERE slug = ?');
        $s->execute([$slug]);
        $row = $s->fetch();
        return $row ? $this->hydrateBrand($row) : null;
    }

    public function addProduct(int $brandId, string $sku, string $name, string $facts): int
    {
        $s = $this->pdo->prepare('INSERT INTO products (brand_id, sku, name, facts, created_at) VALUES (?, ?, ?, ?, ?)');
        $s->execute([$brandId, $sku, $name, $facts, self::now()]);
        return (int)$this->pdo->lastInsertId();
    }

    public function product(int $id): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM products WHERE id = ?');
        $s->execute([$id]);
        return $s->fetch() ?: null;
    }

    /** Products with their brand name and the status of their latest draft. */
    public function productList(): array
    {
        return $this->pdo->query(
            'SELECT p.*, b.name AS brand_name,
                (SELECT d.status FROM drafts d WHERE d.product_id = p.id ORDER BY d.version DESC LIMIT 1) AS status,
                (SELECT d.result FROM drafts d WHERE d.product_id = p.id ORDER BY d.version DESC LIMIT 1) AS result,
                (SELECT COUNT(*) FROM choices c WHERE c.product_id = p.id) AS choosing,
                (SELECT MAX(u.created_at) FROM shop_updates u WHERE u.product_id = p.id) AS sent_at
             FROM products p JOIN brands b ON b.id = p.brand_id
             ORDER BY b.name, p.name'
        )->fetchAll();
    }

    public function addDraft(int $productId, array $copy, array $checks, string $source, bool $edited = false, ?string $variant = null, ?string $note = null): int
    {
        $s = $this->pdo->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM drafts WHERE product_id = ?');
        $s->execute([$productId]);
        $version = (int)$s->fetchColumn();
        $ins = $this->pdo->prepare('INSERT INTO drafts (product_id, version, copy_json, checks_json, result, status, source, edited, variant, note, created_at)
                                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([$productId, $version, json_encode($copy), json_encode($checks), Checks::overall($checks), 'draft', $source, $edited ? 1 : 0, $variant, $note, self::now()]);
        return (int)$this->pdo->lastInsertId();
    }

    public function drafts(int $productId): array
    {
        $s = $this->pdo->prepare('SELECT * FROM drafts WHERE product_id = ? ORDER BY version DESC');
        $s->execute([$productId]);
        return array_map([$this, 'hydrateDraft'], $s->fetchAll());
    }

    /** Re-run the checks on a draft (e.g. after a client's rules change). */
    public function recheck(int $draftId, array $checks): void
    {
        $s = $this->pdo->prepare('UPDATE drafts SET checks_json = ?, result = ? WHERE id = ?');
        $s->execute([json_encode($checks), Checks::overall($checks), $draftId]);
    }

    public function setChoice(int $productId, string $source, array $variants): void
    {
        $this->clearChoice($productId);
        $s = $this->pdo->prepare('INSERT INTO choices (product_id, source, variants_json, created_at) VALUES (?, ?, ?, ?)');
        $s->execute([$productId, $source, json_encode($variants), self::now()]);
    }

    /** @return array{source:string, variants:array}|null */
    public function choice(int $productId): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM choices WHERE product_id = ?');
        $s->execute([$productId]);
        $row = $s->fetch();
        return $row ? ['source' => $row['source'], 'variants' => json_decode($row['variants_json'], true)] : null;
    }

    public function clearChoice(int $productId): void
    {
        $this->pdo->prepare('DELETE FROM choices WHERE product_id = ?')->execute([$productId]);
    }

    public function logShopUpdate(int $productId, int $draftId, array $request, bool $simulated, string $response): void
    {
        $s = $this->pdo->prepare('INSERT INTO shop_updates (product_id, draft_id, request_json, simulated, response, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $s->execute([$productId, $draftId, json_encode($request), $simulated ? 1 : 0, $response, self::now()]);
    }

    public function lastShopUpdate(int $productId): ?array
    {
        $s = $this->pdo->prepare('SELECT * FROM shop_updates WHERE product_id = ? ORDER BY id DESC LIMIT 1');
        $s->execute([$productId]);
        $row = $s->fetch();
        return $row ? $row + ['request' => json_decode($row['request_json'], true)] : null;
    }

    /** Every draft, for the Data page. */
    public function allDrafts(): array
    {
        $rows = $this->pdo->query('SELECT d.*, p.brand_id FROM drafts d JOIN products p ON p.id = d.product_id')->fetchAll();
        return array_map([$this, 'hydrateDraft'], $rows);
    }

    public function setStatus(int $draftId, string $status): void
    {
        $s = $this->pdo->prepare('UPDATE drafts SET status = ?, reviewed_at = ? WHERE id = ?');
        $s->execute([$status, self::now(), $draftId]);
    }

    /** The latest approved copy for every product, for export to the shop. */
    public function approved(): array
    {
        $rows = $this->pdo->query(
            "SELECT p.sku, p.name, b.name AS brand_name, d.copy_json, d.reviewed_at
             FROM drafts d JOIN products p ON p.id = d.product_id JOIN brands b ON b.id = p.brand_id
             WHERE d.status = 'approved'
               AND d.version = (SELECT MAX(d2.version) FROM drafts d2 WHERE d2.product_id = d.product_id AND d2.status = 'approved')
             ORDER BY b.name, p.name"
        )->fetchAll();
        return array_map(fn($r) => $r + ['copy' => json_decode($r['copy_json'], true)], $rows);
    }

    public function counts(): array
    {
        $c = ['products' => 0, 'approved' => 0, 'waiting' => 0, 'blocked' => 0, 'live' => 0, 'todo' => 0];
        foreach ($this->productList() as $p) {
            $c['products']++;
            if ($p['status'] === 'approved') $c['approved']++;
            if ($p['choosing'] || $p['status'] === 'draft') $c['waiting']++;
            if (!$p['choosing'] && $p['status'] === 'draft' && $p['result'] === 'fail') $c['blocked']++;
            if ($p['sent_at'] && $p['status'] === 'approved') $c['live']++;
            if (!$p['choosing'] && $p['status'] === null) $c['todo']++;
        }
        return $c;
    }

    /** Products waiting for a person: a version to pick, or a draft to approve. */
    public function reviewQueue(): array
    {
        return array_values(array_filter($this->productList(), fn($p) => $p['choosing'] || $p['status'] === 'draft'));
    }

    private function hydrateBrand(array $r): array
    {
        $r['rules'] = json_decode($r['rules_json'], true) ?: [];
        $r['template_columns'] = json_decode((string)($r['template_json'] ?? ''), true) ?: Importer::DEFAULT_COLUMNS;
        return $r;
    }

    private function hydrateDraft(array $r): array
    {
        $r['copy'] = json_decode($r['copy_json'], true) ?: [];
        $r['checks'] = json_decode($r['checks_json'], true) ?: [];
        return $r;
    }

    private static function now(): string
    {
        return date('Y-m-d H:i');
    }
}
