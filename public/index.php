<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function url(array $q = []): string { return '?' . http_build_query($q); }
function flash(string $msg, string $type = 'ok'): void { $_SESSION['flash'] = [$msg, $type]; }
function go(array $q = []): never { header('Location: ' . url($q)); exit; }

/** Turn the plain-text description into shop HTML: paragraphs, and "- " lines as a bullet list. */
function toHtml(string $text): string
{
    $out = ''; $list = [];
    foreach (preg_split('/\n\s*\n/', trim($text)) as $block) {
        $lines = array_filter(array_map('trim', explode("\n", $block)));
        $para = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, '- ')) { $list[] = '<li>' . h(substr($line, 2)) . '</li>'; }
            else { if ($list) { $out .= '<ul>' . implode('', $list) . '</ul>'; $list = []; } $para[] = h($line); }
        }
        if ($para) $out .= '<p>' . implode(' ', $para) . '</p>';
    }
    if ($list) $out .= '<ul>' . implode('', $list) . '</ul>';
    return $out;
}

// ---------- Actions (POST) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400); exit('Invalid form token. Go back and try again.');
    }
    $action = $_POST['action'] ?? '';
    $pid = (int)($_POST['product_id'] ?? 0);

    try {
        if ($action === 'create') {
            $brand = $repo->brand((int)$_POST['brand_id']);
            $sku = trim((string)$_POST['sku']); $name = trim((string)$_POST['name']); $facts = trim((string)$_POST['facts']);
            if (!$brand || $sku === '' || $name === '' || $facts === '') {
                flash('Please choose a client and fill in the SKU, product name and facts.', 'err'); go(['page' => 'new']);
            }
            $pid = $repo->addProduct((int)$brand['id'], $sku, $name, $facts);
            flash('Product added. Now press "Write copy".');
            go(['page' => 'product', 'id' => $pid]);
        }

        $product = $repo->product($pid) ?? throw new RuntimeException('Product not found.');
        $brand = $repo->brand((int)$product['brand_id']);

        if ($action === 'generate') {
            $current = $repo->drafts($pid)[0] ?? null;
            if ($current && $current['status'] === 'draft') $repo->setStatus((int)$current['id'], 'rejected');
            $res = $writer->write($product, $brand);
            $repo->addDraft($pid, $res['copy'], Checks::run($res['copy'], $brand, $product['facts']), $res['source']);
            flash($res['source'] === 'claude' ? 'Claude wrote a new version. Review the checks below.' : 'Loaded the saved sample copy (demo mode). Review the checks below.');
        } elseif ($action === 'save') {
            $copy = [];
            foreach (Checks::FIELDS as $f) $copy[$f] = trim(str_replace("\r\n", "\n", (string)($_POST[$f] ?? '')));
            $current = $repo->drafts($pid)[0] ?? null;
            if ($current && $current['status'] === 'draft') $repo->setStatus((int)$current['id'], 'superseded');
            $repo->addDraft($pid, $copy, Checks::run($copy, $brand, $product['facts']), $current['source'] ?? 'manual', true);
            flash('Changes saved and checked again.');
        } elseif ($action === 'approve') {
            $current = $repo->drafts($pid)[0] ?? null;
            if (!$current || $current['status'] !== 'draft') throw new RuntimeException('There is no draft waiting for approval.');
            if (!Checks::canApprove($current['checks'])) throw new RuntimeException('This copy fails a check, so it can\'t be approved. Edit it and save to re-check.');
            foreach ($repo->drafts($pid) as $old) {
                if ($old['status'] === 'approved') $repo->setStatus((int)$old['id'], 'replaced');
            }
            $repo->setStatus((int)$current['id'], 'approved');
            flash('Approved. It will be included in the next export to the shop.');
        } elseif ($action === 'revise') {
            $current = $repo->drafts($pid)[0] ?? null;
            if ($current) $repo->addDraft($pid, $current['copy'], Checks::run($current['copy'], $brand, $product['facts']), $current['source'], true);
            flash('Opened a new draft for changes. The approved version stays live until this one is approved.');
        }
    } catch (Throwable $e) {
        flash($e->getMessage(), 'err');
    }
    go(['page' => 'product', 'id' => $pid]);
}

// ---------- Export (CSV for WooCommerce's product importer) ----------
$page = $_GET['page'] ?? 'home';
if ($page === 'export') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="approved-product-copy.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['SKU', 'Name', 'Short description', 'Description', 'Meta: _yoast_wpseo_title', 'Meta: _yoast_wpseo_metadesc']);
    foreach ($repo->approved() as $r) {
        $c = $r['copy'];
        fputcsv($out, [$r['sku'], $c['title'], $c['short_description'], toHtml($c['description']), $c['meta_title'], $c['meta_description']]);
    }
    exit;
}

// ---------- Pages ----------
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
$badge = fn(?string $status, ?string $result) => match (true) {
    $status === null => '<span class="badge grey">No copy yet</span>',
    $status === 'approved' => '<span class="badge green">Approved</span>',
    $result === 'fail' => '<span class="badge red">Blocked by checks</span>',
    $result === 'warn' => '<span class="badge amber">Ready to review (warnings)</span>',
    default => '<span class="badge blue">Ready to review</span>',
};
$icon = ['pass' => '✓', 'warn' => '!', 'fail' => '✕'];
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Product copy assistant</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<header>
  <div><h1><a href="?">Product copy assistant</a></h1><p>AI writes product copy in each client's brand voice. Fixed checks and a person decide what goes live.</p></div>
  <nav><a href="?">Products</a><a href="?page=new">+ Add product</a><a href="?page=export">Export approved (CSV)</a></nav>
</header>
<?php if (!$writer->isLive()): ?><div class="mode">Demo mode: no API key set, so the three sample products use saved copy. Add <code>ANTHROPIC_API_KEY</code> to <code>.env</code> to write copy live with Claude.</div><?php endif; ?>
<main>
<?php if ($flash): ?><p class="flash <?= h($flash[1]) ?>"><?= h($flash[0]) ?></p><?php endif; ?>

<?php if ($page === 'new'): ?>
  <section class="card narrow">
    <h2>Add a product</h2>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="create">
      <label>Client<select name="brand_id" required><?php foreach ($repo->brands() as $b): ?><option value="<?= (int)$b['id'] ?>"><?= h($b['name']) ?> (<?= h($b['sector']) ?>)</option><?php endforeach; ?></select></label>
      <label>SKU<input name="sku" required placeholder="e.g. FS-HELV-HAT"></label>
      <label>Product name<input name="name" required placeholder="e.g. Helvellyn Wool Beanie"></label>
      <label>Product facts <span class="hint">One per line. Only what's true: the AI is told to use nothing else.</span>
        <textarea name="facts" rows="8" required placeholder="Material: 100% British wool&#10;Sizes: one size&#10;Care: hand wash cold"></textarea></label>
      <button>Add product</button>
    </form>
  </section>

<?php elseif ($page === 'product' && ($product = $repo->product((int)($_GET['id'] ?? 0)))):
  $brand = $repo->brand((int)$product['brand_id']);
  $drafts = $repo->drafts((int)$product['id']);
  $d = $drafts[0] ?? null;
  $canEdit = $d && $d['status'] === 'draft';
?>
  <p class="crumb"><a href="?">← All products</a></p>
  <div class="cols">
    <aside>
      <section class="card">
        <h3><?= h($product['name']) ?></h3>
        <p class="muted"><?= h($product['sku']) ?> · <?= h($brand['name']) ?></p>
        <h4>Product facts</h4><pre><?= h($product['facts']) ?></pre>
      </section>
      <section class="card">
        <h4>Brand voice</h4><p><?= h($brand['voice']) ?></p>
        <h4>Blocked words (<?= $brand['rules']['banned_severity'] === 'warn' ? 'warning' : 'must fix' ?>)</h4>
        <p class="muted"><?= h(implode(', ', $brand['rules']['banned'])) ?></p>
        <p class="muted small"><?= h($brand['rules']['banned_reason']) ?></p>
      </section>
    </aside>

    <div>
    <?php if (!$d): ?>
      <section class="card"><p>No copy written yet.</p>
        <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>">
          <button name="action" value="generate">Write copy</button></form></section>
    <?php else: ?>
      <section class="card">
        <div class="row"><h3>Version <?= (int)$d['version'] ?></h3><?= $badge($d['status'] === 'draft' ? 'draft' : $d['status'], $d['result']) ?>
          <span class="muted small"><?= $d['source'] === 'claude' ? 'Written by Claude' : ($d['source'] === 'demo' ? 'Saved sample (demo mode)' : 'Written by hand') ?><?= $d['edited'] ? ', edited by a person' : '' ?> · <?= h($d['created_at']) ?></span></div>
        <?php if ($d['source'] === 'demo' && $product['sku'] === 'CW-NIGHT-50' && (int)$d['version'] === 1): ?>
          <p class="note">This sample deliberately includes a phrase that breaks the client's rules, so you can see the checks block it. Remove it, save, and the checks pass.</p>
        <?php endif; ?>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>">
          <?php foreach (Checks::FIELDS as $f): $long = $f === 'description'; ?>
            <label><?= h(Checks::LABELS[$f]) ?>
              <?php if (str_starts_with($f, 'meta')): ?><span class="hint"><?= mb_strlen($d['copy'][$f] ?? '') ?> characters</span><?php endif; ?>
              <textarea name="<?= $f ?>" rows="<?= $long ? 11 : ($f === 'title' || $f === 'meta_title' ? 1 : 2) ?>" <?= $canEdit ? '' : 'readonly' ?>><?= h($d['copy'][$f] ?? '') ?></textarea></label>
          <?php endforeach; ?>
          <div class="buttons">
          <?php if ($canEdit): ?>
            <button name="action" value="approve" <?= Checks::canApprove($d['checks']) ? '' : 'disabled title="Fix the failed checks first"' ?>>✓ Approve</button>
            <button name="action" value="save" class="ghost">Save changes and re-check</button>
            <button name="action" value="generate" class="ghost">Reject and rewrite</button>
          <?php elseif ($d['status'] === 'approved'): ?>
            <span class="muted">Approved <?= h($d['reviewed_at']) ?>. Included in the CSV export.</span>
            <button name="action" value="revise" class="ghost">Make changes</button>
          <?php endif; ?>
          </div>
        </form>
      </section>

      <section class="card">
        <h3>Checks</h3>
        <ul class="checks">
          <?php foreach ($d['checks'] as $c): ?>
            <li class="<?= h($c['status']) ?>"><span class="ic"><?= $icon[$c['status']] ?></span><b><?= h($c['label']) ?></b> <?= h($c['detail']) ?></li>
          <?php endforeach; ?>
        </ul>
      </section>

      <div class="cols2">
        <section class="card"><h4>Shop preview</h4><div class="shop"><h3><?= h($d['copy']['title']) ?></h3><p class="lead"><?= h($d['copy']['short_description']) ?></p><?= toHtml($d['copy']['description']) ?></div></section>
        <section class="card"><h4>Google preview</h4><div class="serp"><span class="u">www.<?= h(preg_replace('/[^a-z]/', '', strtolower($brand['name']))) ?>.co.uk › products</span><span class="t"><?= h(mb_strimwidth($d['copy']['meta_title'], 0, 63, '…')) ?></span><span class="d"><?= h(mb_strimwidth($d['copy']['meta_description'], 0, 163, '…')) ?></span></div></section>
      </div>

      <?php if (count($drafts) > 1): ?>
      <section class="card"><h4>History</h4><table><tr><th>Version</th><th>Status</th><th>Checks</th><th>Source</th><th>Created</th></tr>
        <?php foreach ($drafts as $x): ?><tr><td><?= (int)$x['version'] ?></td><td><?= h($x['status']) ?></td><td><?= h($x['result']) ?></td><td><?= h($x['source']) ?><?= $x['edited'] ? ' (edited)' : '' ?></td><td><?= h($x['created_at']) ?></td></tr><?php endforeach; ?>
      </table></section>
      <?php endif; ?>
    <?php endif; ?>
    </div>
  </div>

<?php else: $c = $repo->counts(); ?>
  <div class="kpis">
    <div><b><?= $c['products'] ?></b>products</div>
    <div><b><?= $c['waiting'] ?></b>ready to review</div>
    <div><b><?= $c['blocked'] ?></b>blocked by checks</div>
    <div><b><?= $c['approved'] ?></b>approved</div>
  </div>
  <section class="card">
    <table class="list">
      <tr><th>Client</th><th>Product</th><th>SKU</th><th>Status</th><th></th></tr>
      <?php foreach ($repo->productList() as $p): ?>
        <tr><td><?= h($p['brand_name']) ?></td><td><a href="<?= url(['page' => 'product', 'id' => $p['id']]) ?>"><?= h($p['name']) ?></a></td><td class="muted"><?= h($p['sku']) ?></td><td><?= $badge($p['status'], $p['result']) ?></td><td><a href="<?= url(['page' => 'product', 'id' => $p['id']]) ?>">Open →</a></td></tr>
      <?php endforeach; ?>
    </table>
  </section>
  <p class="muted small">Three fictional clients with different rules: an outdoor clothing brand (no hype words), a food brand (no health claims, allergens required) and a skincare brand (no medical claims). Approved copy exports as a CSV that WooCommerce's product importer can read, including Yoast SEO fields.</p>
<?php endif; ?>
</main>
</body>
</html>
