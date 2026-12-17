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
            sector VARCHAR(120) NOT NULL, voice $text NOT NULL, rules_json $text NOT NULL)");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS products (
            id $id, brand_id INT NOT NULL, sku VARCHAR(64) NOT NULL UNIQUE, name VARCHAR(200) NOT NULL,
            facts $text NOT NULL, created_at VARCHAR(20) NOT NULL)");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS drafts (
            id $id, product_id INT NOT NULL, version INT NOT NULL, copy_json $text NOT NULL,
            checks_json $text NOT NULL, result VARCHAR(8) NOT NULL, status VARCHAR(12) NOT NULL,
            source VARCHAR(12) NOT NULL, edited INT NOT NULL DEFAULT 0,
            created_at VARCHAR(20) NOT NULL, reviewed_at VARCHAR(20) NULL)");
    }

    /** Load the example clients and products if the database is empty. */
    public function seed(string $dataDir): void
    {
        if ((int)$this->pdo->query('SELECT COUNT(*) FROM brands')->fetchColumn() > 0) {
            return;
        }
        $brands = json_decode((string)file_get_contents($dataDir . '/brands.json'), true);
        $ins = $this->pdo->prepare('INSERT INTO brands (slug, name, sector, voice, rules_json) VALUES (?, ?, ?, ?, ?)');
        foreach ($brands as $b) {
            $ins->execute([$b['slug'], $b['name'], $b['sector'], $b['voice'], json_encode($b['rules'])]);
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
                (SELECT d.result FROM drafts d WHERE d.product_id = p.id ORDER BY d.version DESC LIMIT 1) AS result
             FROM products p JOIN brands b ON b.id = p.brand_id
             ORDER BY b.name, p.name'
        )->fetchAll();
    }

    public function addDraft(int $productId, array $copy, array $checks, string $source, bool $edited = false): int
    {
        $s = $this->pdo->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM drafts WHERE product_id = ?');
        $s->execute([$productId]);
        $version = (int)$s->fetchColumn();
        $ins = $this->pdo->prepare('INSERT INTO drafts (product_id, version, copy_json, checks_json, result, status, source, edited, created_at)
                                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([$productId, $version, json_encode($copy), json_encode($checks), Checks::overall($checks), 'draft', $source, $edited ? 1 : 0, self::now()]);
        return (int)$this->pdo->lastInsertId();
    }

    public function drafts(int $productId): array
    {
        $s = $this->pdo->prepare('SELECT * FROM drafts WHERE product_id = ? ORDER BY version DESC');
        $s->execute([$productId]);
        return array_map([$this, 'hydrateDraft'], $s->fetchAll());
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
        $c = ['products' => 0, 'approved' => 0, 'waiting' => 0, 'blocked' => 0];
        foreach ($this->productList() as $p) {
            $c['products']++;
            if ($p['status'] === 'approved') $c['approved']++;
            elseif ($p['status'] === 'draft' && $p['result'] === 'fail') $c['blocked']++;
            elseif ($p['status'] === 'draft') $c['waiting']++;
        }
        return $c;
    }

    private function hydrateBrand(array $r): array
    {
        $r['rules'] = json_decode($r['rules_json'], true) ?: [];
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
