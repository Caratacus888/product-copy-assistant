<?php
declare(strict_types=1);

// Run with: php tests/run.php   (no frameworks needed)
require dirname(__DIR__) . '/src/Checks.php';
require dirname(__DIR__) . '/src/Prompt.php';
require dirname(__DIR__) . '/src/Repo.php';

$pass = 0; $fail = 0;
function test(string $name, bool $ok): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? "  ✓ " : "  ✕ ") . $name . "\n";
}
function status(array $checks, string $id): ?string
{
    foreach ($checks as $c) if ($c['id'] === $id) return $c['status'];
    return null;
}

$data = dirname(__DIR__) . '/data';
$brands = array_column(json_decode(file_get_contents("$data/brands.json"), true), null, 'slug');
$products = array_column(json_decode(file_get_contents("$data/products.json"), true), null, 'sku');
$demo = json_decode(file_get_contents("$data/demo_replies.json"), true);

echo "Sample products give the expected overall result\n";
$expected = ['FS-SCAF-JKT' => 'warn', 'MP-CHILLI-220' => 'pass', 'CW-NIGHT-50' => 'fail'];
foreach ($expected as $sku => $want) {
    $p = $products[$sku];
    $got = Checks::overall(Checks::run($demo[$sku], $brands[$p['brand']], $p['facts']));
    test("$sku → $want (got $got)", $got === $want);
}

echo "Individual rules\n";
$fs = $brands['fellside']; $mp = $brands['marlow-pantry']; $cw = $brands['clearwell'];
$jacket = $products['FS-SCAF-JKT']['facts']; $jam = $products['MP-CHILLI-220']['facts']; $cream = $products['CW-NIGHT-50']['facts'];
$base = $demo['MP-CHILLI-220'];

$c = $base; $c['description'] .= "\nNow only £4.50.";
test('a price in the copy fails', status(Checks::run($c, $mp, $jam), 'no_price') === 'fail');

$c = $base; $c['short_description'] = 'A healthy chilli jam.';
test('a health claim fails for the food brand', status(Checks::run($c, $mp, $jam), 'banned') === 'fail');

$c = $base; $c['description'] = str_replace('- Allergens: contains mustard', '', $c['description']);
test('missing allergens fails when the facts list them', status(Checks::run($c, $mp, $jam), 'required_allergens') === 'fail');

$c = $demo['FS-SCAF-JKT']; $c['short_description'] = 'The ultimate jacket.';
test('a hype word only warns for the outdoor brand', status(Checks::run($c, $fs, $jacket), 'banned') === 'warn');

$c = $demo['FS-SCAF-JKT']; $c['description'] .= "\n- Rated to -10°C";
test('a number not in the facts is flagged', status(Checks::run($c, $fs, $jacket), 'facts') === 'warn');

$c = $demo['CW-NIGHT-50']; $c['description'] = str_replace(' It also helps treat eczema-prone skin.', '', $c['description']);
test('removing the medical claim lets the skincare copy pass', Checks::canApprove(Checks::run($c, $cw, $cream)));

$c = $base; $c['meta_title'] = '';
test('an empty field fails', status(Checks::run($c, $mp, $jam), 'complete') === 'fail');

test('"wholesale" is not mistaken for "sale"', status(Checks::run(['description' => 'Available wholesale'] + $base, $mp, $jam), 'no_price') === 'pass');

echo "Reading the AI's reply\n";
$parsed = Prompt::parse("Here you go:\n```json\n" . json_encode($base) . "\n```");
test('JSON inside code fences is read correctly', $parsed['title'] === $base['title']);
$threw = false; try { Prompt::parse('Sorry, I can\'t help with that.'); } catch (RuntimeException) { $threw = true; }
test('a reply with no JSON is rejected, not saved', $threw);
test('the prompt includes the client\'s blocked words', str_contains(Prompt::system($cw), 'eczema'));
test('the prompt tells the AI to use only the facts', str_contains(Prompt::system($fs), 'Use ONLY the product facts'));

echo "Database\n";
$repo = Repo::connect('sqlite::memory:');
$repo->seed($data);
test('three clients and three products are loaded', count($repo->brands()) === 3 && count($repo->productList()) === 3);
$p = $repo->productList()[0];
$id = $repo->addDraft((int)$p['id'], $base, Checks::run($base, $mp, $jam), 'demo');
$repo->setStatus($id, 'approved');
test('approved copy appears in the export', count($repo->approved()) === 1);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
