<?php
declare(strict_types=1);

/**
 * The web app: handles form actions (POST), then shows a page (GET).
 * Pages are in /templates; logic is in /src.
 */
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/helpers.php';

session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));

/** Check copy against its client's rules. */
$check = fn(array $copy, array $brand, array $product) => Checks::run($copy, $brand, $product['facts']);

/** Ask the AI (or the saved samples) for two versions and store them for a person to pick. */
$writeFor = function (array $product, ?array $previous = null) use ($repo, $writer, $check): array {
    $brand = $repo->brand((int)$product['brand_id']);
    $res = $writer->write($product, $brand, $previous);
    $variants = [];
    foreach ($res['variants'] as $key => $copy) {
        $checks = $check($copy, $brand, $product);
        $variants[$key] = ['copy' => $copy, 'checks' => $checks, 'result' => Checks::overall($checks)];
    }
    $current = $repo->drafts((int)$product['id'])[0] ?? null;
    if ($current && $current['status'] === 'draft') $repo->setStatus((int)$current['id'], 'rejected');
    $repo->setChoice((int)$product['id'], $res['source'], $variants);
    return $res;
};

// ---------- Actions (POST) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400); exit('Invalid form token. Go back and try again.');
    }
    $action = $_POST['action'] ?? '';
    $pid = (int)($_POST['product_id'] ?? 0);
    $back = ['page' => 'product', 'id' => $pid];

    try {
        switch ($action) {
            case 'create':
                $brand = $repo->brand((int)$_POST['brand_id']);
                $sku = trim((string)$_POST['sku']); $name = trim((string)$_POST['name']); $facts = trim(str_replace("\r\n", "\n", (string)$_POST['facts']));
                if (!$brand || $sku === '' || $name === '' || $facts === '') { flash('Please choose a client and fill in the SKU, product name and facts.', 'err'); go(['page' => 'new']); }
                if ($repo->skuExists($sku)) { flash('That SKU already exists.', 'err'); go(['page' => 'new']); }
                $pid = $repo->addProduct((int)$brand['id'], $sku, $name, $facts);
                flash('Product added. Now press "Write copy".');
                go(['page' => 'product', 'id' => $pid]);

            case 'write_all':
                set_time_limit(0);
                $done = 0; $failed = 0;
                foreach ($repo->productList() as $p) {
                    if ($p['status'] !== null || $p['choosing']) continue;
                    try { $writeFor($repo->product((int)$p['id'])); $done++; } catch (Throwable) { $failed++; }
                }
                flash("Wrote copy for $done product" . ($done === 1 ? '' : 's') . '.' . ($failed ? " $failed couldn't be written (add an API key to write new products)." : '') . ' Pick a version for each in the review queue.', $failed && !$done ? 'err' : 'ok');
                go();

            case 'import_sample':
            case 'import_preview':
                $csv = $action === 'import_sample'
                    ? (string)file_get_contents($dataDir . '/sample-batch.csv')
                    : (string)@file_get_contents($_FILES['csv']['tmp_name'] ?? '');
                if ($csv === '') { flash('Choose a CSV file first.', 'err'); go(['page' => 'import']); }
                $_SESSION['import_client'] = (int)($_POST['client_id'] ?? 0);
                if (!$_SESSION['import_client'] && $action !== 'import_sample') {
                    // No client chosen: a client's own template is named after them, so use that
                    $fromName = Importer::brandFromFilename((string)($_FILES['csv']['name'] ?? ''), $repo->brands());
                    if ($fromName) $_SESSION['import_client'] = (int)$fromName['id'];
                }
                try { $_SESSION['import'] = Importer::prepare($csv, $repo, $_SESSION['import_client'] ?: null); }
                catch (RuntimeException $e) { unset($_SESSION['import']); flash($e->getMessage(), 'err'); }
                go(['page' => 'import']);

            case 'import_confirm':
                $n = 0;
                foreach ($_SESSION['import'] ?? [] as $r) {
                    if ($r['problem'] !== '' || $repo->skuExists($r['sku'])) continue;
                    $repo->addProduct($r['brand_id'], $r['sku'], $r['name'], $r['facts']);
                    $n++;
                }
                unset($_SESSION['import']);
                flash("Imported $n product" . ($n === 1 ? '' : 's') . '. Press "Write copy" to write ' . ($n === 1 ? 'it.' : 'them all.'));
                go();

            case 'save_client':
                $id = (int)($_POST['brand_id'] ?? 0) ?: null;
                $name = trim((string)$_POST['name']); $sector = trim((string)$_POST['sector']); $voice = trim((string)$_POST['voice']);
                if ($name === '' || $sector === '' || $voice === '') { flash('Name, sector and brand voice are required.', 'err'); go(['page' => 'client', 'id' => $id ?? 'new']); }
                $fact = strtolower(trim((string)($_POST['required_fact'] ?? '')));
                $rules = [
                    'banned' => array_values(array_filter(array_map('trim', explode(',', (string)$_POST['banned'])))),
                    'banned_severity' => ($_POST['severity'] ?? 'fail') === 'warn' ? 'warn' : 'fail',
                    'banned_reason' => trim((string)$_POST['reason']),
                    'no_exclamation' => !empty($_POST['no_exclamation']),
                    'required_if_fact' => $fact === '' ? [] : [['fact' => $fact, 'phrase' => rtrim($fact, 's'), 'reason' => "The facts list $fact, so the description must mention them."]],
                ];
                $columns = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['template_columns'] ?? '')))));
                $id = $repo->saveBrand($id, $name, $sector, $voice, $rules, $columns ?: Importer::DEFAULT_COLUMNS);
                // Re-check waiting drafts and versions against the new rules
                $brand = $repo->brand($id); $n = 0;
                foreach ($repo->productsForBrand($id) as $p) {
                    $d = $repo->drafts((int)$p['id'])[0] ?? null;
                    if ($d && $d['status'] === 'draft') { $repo->recheck((int)$d['id'], $check($d['copy'], $brand, $p)); $n++; }
                    if ($c = $repo->choice((int)$p['id'])) {
                        foreach ($c['variants'] as $k => $v) { $chk = $check($v['copy'], $brand, $p); $c['variants'][$k] = ['copy' => $v['copy'], 'checks' => $chk, 'result' => Checks::overall($chk)]; }
                        $repo->setChoice((int)$p['id'], $c['source'], $c['variants']);
                        $n++;
                    }
                }
                flash("Saved {$brand['name']}." . ($n ? " Re-checked the copy for $n product" . ($n === 1 ? '' : 's') . ' with the new rules.' : ''));
                go(['page' => 'clients']);
        }

        // Everything below acts on one product
        $product = $repo->product($pid) ?? throw new RuntimeException('Product not found.');
        $brand = $repo->brand((int)$product['brand_id']);
        $current = $repo->drafts($pid)[0] ?? null;

        switch ($action) {
            case 'generate':
                $res = $writeFor($product, $current['copy'] ?? null);
                if ($res['repeat']) flash('No API key is set, so these are the same saved sample versions. Add ANTHROPIC_API_KEY to .env to get new copy when rewriting.', 'err');
                else flash(($res['source'] === 'claude' ? 'Claude wrote two new versions.' : 'Loaded two saved sample versions (demo mode).')
                    . (!empty($res['shortened']) ? ' The app shortened an SEO title or description that was over the limit.' : '') . ' Pick one.');
                break;

            case 'choose':
                $c = $repo->choice($pid) ?? throw new RuntimeException('There are no versions to choose from.');
                $key = (string)$_POST['variant'];
                if (!isset($c['variants'][$key])) throw new RuntimeException('Unknown version.');
                $repo->addDraft($pid, $c['variants'][$key]['copy'], $check($c['variants'][$key]['copy'], $brand, $product), $c['source'], false, $key);
                $repo->clearChoice($pid);
                flash('Using the ' . strtolower(Prompt::VARIANTS[$key]) . ' version. Edit it if you like, then approve.');
                break;

            case 'save':
                $copy = [];
                foreach (Checks::FIELDS as $f) $copy[$f] = trim(str_replace("\r\n", "\n", (string)($_POST[$f] ?? '')));
                if ($current && $current['status'] === 'draft') $repo->setStatus((int)$current['id'], 'superseded');
                $repo->addDraft($pid, $copy, $check($copy, $brand, $product), $current['source'] ?? 'manual', true, $current['variant'] ?? null);
                flash('Changes saved and checked again.');
                break;

            case 'fix':
                if (!$current || $current['status'] !== 'draft') throw new RuntimeException('There is no draft to fix.');
                $res = $writer->fix($product, $brand, $current);
                $repo->setStatus((int)$current['id'], 'superseded');
                $repo->addDraft($pid, $res['copy'], $check($res['copy'], $brand, $product), $current['source'], true, $current['variant'], 'suggested fix');
                flash($res['message']);
                break;

            case 'approve':
                if (!$current || $current['status'] !== 'draft') throw new RuntimeException('There is no draft waiting for approval.');
                if (!Checks::canApprove($current['checks'])) throw new RuntimeException("This copy fails a check, so it can't be approved. Edit it and save to re-check.");
                foreach ($repo->drafts($pid) as $old) if ($old['status'] === 'approved') $repo->setStatus((int)$old['id'], 'replaced');
                $repo->setStatus((int)$current['id'], 'approved');
                $next = array_values(array_filter($repo->reviewQueue(), fn($p) => (int)$p['id'] !== $pid))[0] ?? null;
                flash('Approved.' . ($next ? " Next: {$next['name']}." : ' Nothing else waiting for review.'));
                break;

            case 'send':
                if (!$current || $current['status'] !== 'approved') throw new RuntimeException('Approve the copy before sending it to the shop.');
                $res = $shop->send($product['sku'], WooClient::payload($current['copy'], 'toHtml'), shopDomain($brand));
                $repo->logShopUpdate($pid, (int)$current['id'], ['method' => $res['method'], 'url' => $res['url'], 'lookup' => $res['lookup'], 'created' => $res['created'], 'body' => $res['body']], $res['simulated'], $res['response']);
                $what = $res['created'] ? 'Not in the shop yet, so it was created as a draft product for the client to add a price and photos.' : 'Updated the existing product.';
                flash(($res['simulated'] ? 'Sent to the shop (simulated). ' : 'Sent to the shop. ') . $what);
                break;

            case 'revise':
                if ($current) $repo->addDraft($pid, $current['copy'], $check($current['copy'], $brand, $product), $current['source'], true, $current['variant'], 'changes after approval');
                flash('Opened a new draft for changes. The approved version stays live until this one is approved.');
                break;
        }
    } catch (Throwable $e) {
        flash($e->getMessage(), 'err');
    }
    go($back);
}

// ---------- Downloads ----------
$page = $_GET['page'] ?? 'home';
if ($page === 'template' && ($brand = $repo->brand((int)($_GET['id'] ?? 0)))) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . Importer::templateFilename($brand) . '"');
    echo Importer::template($brand);
    exit;
}
if ($page === 'export' || $page === 'sample_csv') {
    header('Content-Type: text/csv; charset=utf-8');
    if ($page === 'sample_csv') {
        header('Content-Disposition: attachment; filename="sample-products.csv"');
        readfile($dataDir . '/sample-batch.csv');
        exit;
    }
    header('Content-Disposition: attachment; filename="approved-product-copy.csv"');
    $out = fopen('php://output', 'w');
    // Column names that WooCommerce's product importer understands, plus Yoast SEO fields
    fputcsv($out, ['SKU', 'Name', 'Short description', 'Description', 'Meta: _yoast_wpseo_title', 'Meta: _yoast_wpseo_metadesc'], ',', '"', '');
    foreach ($repo->approved() as $r) {
        $c = $r['copy'];
        fputcsv($out, [$r['sku'], $c['title'], $c['short_description'], toHtml($c['description']), $c['meta_title'], $c['meta_description']], ',', '"', '');
    }
    exit;
}

// ---------- Pages ----------
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$content = match ($page) {
    'new' => view('new', ['brands' => $repo->brands(), 'live' => $writer->isLive()]),
    'import' => view('import', ['rows' => $_SESSION['import'] ?? null, 'brands' => $repo->brands(), 'clientId' => $_SESSION['import_client'] ?? 0]),
    'clients' => view('clients', ['brands' => $repo->brands(), 'products' => $repo->productList()]),
    'client' => view('client_form', ['brand' => ($_GET['id'] ?? 'new') === 'new' ? null : $repo->brand((int)$_GET['id'])]),
    'data' => view('data', ['brands' => $repo->brands(), 'products' => $repo->productList(), 'drafts' => $repo->allDrafts(), 'queue' => $repo->reviewQueue()]),
    'product' => (function () use ($repo, $shop) {
        $product = $repo->product((int)($_GET['id'] ?? 0));
        if (!$product) return '<p>Product not found. <a href="?">Back to all products</a></p>';
        $queue = array_values(array_filter($repo->reviewQueue(), fn($p) => (int)$p['id'] !== (int)$product['id']));
        $next = array_values(array_filter($queue, fn($p) => (int)$p['id'] > (int)$product['id']))[0] ?? ($queue[0] ?? null);
        return view('product', [
            'product' => $product, 'brand' => $repo->brand((int)$product['brand_id']), 'drafts' => $repo->drafts((int)$product['id']),
            'choice' => $repo->choice((int)$product['id']), 'sent' => $repo->lastShopUpdate((int)$product['id']), 'next' => $next, 'shopLive' => $shop->isLive(),
        ]);
    })(),
    default => view('home', ['products' => $repo->productList(), 'counts' => $repo->counts(), 'queue' => $repo->reviewQueue()]),
};

echo view('layout', ['content' => $content, 'flash' => $flash, 'live' => $writer->isLive(), 'shopLive' => $shop->isLive()]);
