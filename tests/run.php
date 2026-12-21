<?php
declare(strict_types=1);

// Run with: php tests/run.php   (no frameworks needed)
$src = dirname(__DIR__) . '/src';
foreach (['Checks', 'Prompt', 'Repo', 'Highlight', 'Importer', 'Copywriter', 'ClaudeClient', 'WooClient'] as $c) require "$src/$c.php";
require "$src/helpers.php";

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

echo "Sample products give the expected results\n";
$expected = [
    'FS-SCAF-JKT' => ['descriptive' => 'warn', 'punchy' => 'pass'],
    'MP-CHILLI-220' => ['descriptive' => 'pass', 'punchy' => 'pass'],
    'CW-NIGHT-50' => ['descriptive' => 'fail', 'punchy' => 'pass'],
    'LF-RAINBOW-7' => ['descriptive' => 'pass', 'punchy' => 'fail'],
];
foreach ($expected as $sku => $want) {
    $p = $products[$sku];
    foreach ($want as $v => $res) {
        $got = Checks::overall(Checks::run($demo[$sku][$v], $brands[$p['brand']], $p['facts']));
        test("$sku $v → $res (got $got)", $got === $res);
    }
}

echo "Individual rules\n";
$fs = $brands['fellside']; $mp = $brands['marlow-pantry']; $cw = $brands['clearwell'];
$jacket = $products['FS-SCAF-JKT']['facts']; $jam = $products['MP-CHILLI-220']['facts']; $cream = $products['CW-NIGHT-50']['facts'];
$base = $demo['MP-CHILLI-220']['descriptive'];

$c = $base; $c['description'] .= "\nNow only £4.50.";
test('a price in the copy fails', status(Checks::run($c, $mp, $jam), 'no_price') === 'fail');

$c = $base; $c['short_description'] = 'A healthy chilli jam.';
test('a health claim fails for the food brand', status(Checks::run($c, $mp, $jam), 'banned') === 'fail');

$c = $base; $c['description'] = str_replace('- Allergens: contains mustard', '', $c['description']);
test('missing allergens fails when the facts list them', status(Checks::run($c, $mp, $jam), 'required_allergens') === 'fail');

$c = $demo['FS-SCAF-JKT']['descriptive']; $c['short_description'] = 'The ultimate jacket.';
test('a hype word only warns for the outdoor brand', status(Checks::run($c, $fs, $jacket), 'banned') === 'warn');

$c = $demo['FS-SCAF-JKT']['descriptive']; $c['description'] .= "\n- Rated to -10°C";
test('a number not in the facts is flagged', status(Checks::run($c, $fs, $jacket), 'facts') === 'warn');
$c = $demo['CW-NIGHT-50']['punchy']; $c['description'] .= "\n- Niacinamide, a form of vitamin B3.";
$d = array_values(array_filter(Checks::run($c, $cw, $cream), fn($x) => $x['id'] === 'facts'))[0]['detail'];
test('the warning shows where the number is, e.g. vitamin B3', str_contains($d, '3 (in "vitamin B3")'));

$c = $base; $c['meta_title'] = '';
test('an empty field fails', status(Checks::run($c, $mp, $jam), 'complete') === 'fail');

$lf = $brands['little-fern']; $toy = $products['LF-RAINBOW-7']['facts'];
test('a toy missing its safety warning fails', status(Checks::run($demo['LF-RAINBOW-7']['punchy'], $lf, $toy), 'required_warning') === 'fail');
$c = $demo['LF-RAINBOW-7']['descriptive']; $c['short_description'] = 'Completely safe and unbreakable.';
test('absolute safety promises are blocked for the toy brand', status(Checks::run($c, $lf, $toy), 'banned') === 'fail');
test('"wholesale" is not mistaken for "sale"', status(Checks::run(['description' => 'Available wholesale'] + $base, $mp, $jam), 'no_price') === 'pass');

echo "Highlighting and fixing\n";
$bad = $demo['CW-NIGHT-50']['descriptive'];
$checks = Checks::run($bad, $cw, $cream);
$flags = Highlight::flags($checks);
test('the flagged words are found', array_column($flags, 't') === ['treat', 'eczema']);
test('they are highlighted in the text', str_contains(Highlight::html($bad['description'], $flags), '<mark class="fail">treat</mark>'));
$off = Highlight::offending($bad, $flags);
test('only the one offending sentence is picked out', count($off) === 1 && $off[0]['text'] === 'It also helps treat eczema-prone skin.');
$writer = new Copywriter(null, "$data/demo_replies.json");
$fixed = $writer->fix($products['CW-NIGHT-50'], $cw, ['copy' => $bad, 'checks' => $checks])['copy'];
test('suggest a fix (demo mode) removes it and the copy then passes', Checks::canApprove(Checks::run($fixed, $cw, $cream)) && !str_contains($fixed['description'], 'eczema'));
test('the rest of the description is kept', str_contains($fixed['description'], 'squalane to leave it soft'));
$rewritten = Highlight::apply($bad, [['original' => 'It also helps treat eczema-prone skin.', 'replacement' => 'It suits dry and sensitive skin.']]);
test("Claude's rewrite is put in place of the sentence", str_contains($rewritten['description'], 'It suits dry and sensitive skin.'));


echo "Fixing SEO lengths\n";
$jacket = $demo['FS-SCAF-JKT']['descriptive'];
$jc = Checks::run($jacket, $fs, $products['FS-SCAF-JKT']['facts']);
test('a long SEO title gets the Suggest a fix option', Copywriter::lengthProblems($jc) === ['meta_title']);
$jf = $writer->fix($products['FS-SCAF-JKT'], $fs, ['copy' => $jacket, 'checks' => $jc]);
test('one fix brings the SEO title to 60 characters or fewer', mb_strlen($jf['copy']['meta_title']) <= 60 && status(Checks::run($jf['copy'], $fs, $products['FS-SCAF-JKT']['facts']), 'meta_title') === 'pass');
test('it keeps the product name and the brand', $jf['copy']['meta_title'] === 'Scafell Insulated Jacket | Fellside Outdoor');
test('the message says what was shortened', str_contains($jf['message'], 'SEO title'));
[$fitted] = Copywriter::fitSeo(['meta_title' => 'Warm waterproof walking jacket with recycled insulation and a packable hood', 'meta_description' => str_repeat('A warm jacket for cold days on the fells. ', 6)]);
test('a title with no sections is cut at a whole word', mb_strlen($fitted['meta_title']) <= 60 && $fitted['meta_title'] === 'Warm waterproof walking jacket with recycled insulation');
test('a long SEO description keeps whole sentences and fits', mb_strlen($fitted['meta_description']) <= 160 && str_ends_with($fitted['meta_description'], 'fells.'));
[$two] = Copywriter::fitSeo(['meta_title' => 'Scafell Insulated Jacket with Recycled Insulation | Fellside Outdoor', 'meta_description' => '']);
test('when shortening, the brand name at the end is kept whole', $two['meta_title'] === 'Scafell Insulated Jacket with Recycled | Fellside Outdoor' && mb_strlen($two['meta_title']) <= 60);
test("Claude's rewritten SEO fields are read from the reply", Prompt::parseSeo('{"fixes":[],"meta_title":"Short title"}') === ['meta_title' => 'Short title']);
test('the fix prompt asks for the right length', str_contains(Prompt::fix($fs, $products['FS-SCAF-JKT'], [], [], ['meta_title' => $jacket['meta_title']]), '60 characters or fewer'));

$w = $writer->write($products['FS-SCAF-JKT'], $fs);
test('copy is checked for SEO length as soon as it is written, so the title is never over 60', mb_strlen($w['variants']['descriptive']['meta_title']) <= 60 && $w['shortened'] === 1);

echo "Importing a client template\n";
$bl = [['id' => 1, 'slug' => 'fellside'], ['id' => 2, 'slug' => 'bean-house']];
test('a downloaded template is matched to its client by file name', (Importer::brandFromFilename('bean-house-product-template (1).csv', $bl)['id'] ?? 0) === 2);
test('other file names are not matched', Importer::brandFromFilename('my-products.csv', $bl) === null);

echo "Reading the AI's replies\n";
$reply = "Here you go:\n```json\n" . json_encode($demo['MP-CHILLI-220']) . "\n```";
$v = Prompt::parseVariants($reply);
test('both versions are read from a fenced JSON reply', $v['punchy']['title'] === $demo['MP-CHILLI-220']['punchy']['title']);
$threw = false; try { Prompt::parseVariants('{"descriptive": {}}'); } catch (RuntimeException) { $threw = true; }
test('a reply missing a version is rejected', $threw);
$threw = false; try { Prompt::parseVariants('Sorry, I can\'t help with that.'); } catch (RuntimeException) { $threw = true; }
test('a reply with no JSON is rejected, not saved', $threw);
test('fixes are read from the reply', Prompt::parseFixes('{"fixes":[{"original":"a","replacement":"b"}]}') === [['original' => 'a', 'replacement' => 'b']]);
test("the prompt includes the client's blocked words", str_contains(Prompt::system($cw), 'eczema'));
test('the prompt tells the AI to use only the facts', str_contains(Prompt::system($fs), 'Use ONLY the product facts'));
$threw = false; try { $writer->write(['sku' => 'NEW-1', 'name' => 'x', 'facts' => 'y'], $fs); } catch (RuntimeException) { $threw = true; }
test('demo mode refuses new products instead of inventing copy', $threw);

echo "Database, import and shop\n";
$repo = Repo::connect('sqlite::memory:');
$repo->seed($data);
test('four clients and four products are loaded', count($repo->brands()) === 4 && count($repo->productList()) === 4);
$rows = Importer::prepare(file_get_contents("$data/sample-batch.csv"), $repo);
test('the sample CSV gives 4 ready rows', count($rows) === 4 && !array_filter(array_column($rows, 'problem')));
test('facts separated by | become one per line', substr_count($rows[0]['facts'], "\n") === 4);
$rows2 = Importer::prepare("client,sku,name,facts\nNobody Ltd,X1,Thing,Size: 1\nFellside Outdoor,FS-SCAF-JKT,Dup,Size: 1\n", $repo);
$msg = ''; try { Importer::prepare("SKU,Name,\"Short description\",Description,\"Meta: _yoast_wpseo_title\",\"Meta: _yoast_wpseo_metadesc\"\nA,B,C,D,E,F\n", $repo); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
test('importing the shop export explains it is finished copy, not facts', str_contains($msg, 'exported from this app'));
$hat = $repo->brandBySlug('marlow-pantry');
$tpl = Importer::template($hat);
test("each client's template has a column for each of their facts", str_contains($tpl, 'sku,name,Size,Ingredients,Allergens'));
$filled = $tpl . "MP-FUDGE-150,Sea Salt Fudge 150g,150 g,\"sugar, butter, cream, sea salt\",milk,,,,,Hand-cut | Gift box\n";
$rowsT = Importer::prepare($filled, $repo, (int)$hat['id']);
test('a filled-in template imports, with each column as a fact', count($rowsT) === 1 && $rowsT[0]['problem'] === '' && str_contains($rowsT[0]['facts'], "Allergens: milk") && str_contains($rowsT[0]['facts'], 'Gift box'));
$msg = ''; try { Importer::prepare($filled, $repo); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
test('a template without a chosen client asks for one', str_contains($msg, 'Choose which client'));
test('unknown clients and duplicate SKUs are flagged', $rows2[0]['problem'] !== '' && $rows2[1]['problem'] === 'SKU already exists');
$p = $repo->productList()[0];
$repo->setChoice((int)$p['id'], 'demo', ['descriptive' => ['copy' => $base], 'punchy' => ['copy' => $base]]);
test('a product with versions to pick is in the review queue', count($repo->reviewQueue()) === 1);
$repo->clearChoice((int)$p['id']);
$id = $repo->addDraft((int)$p['id'], $base, Checks::run($base, $mp, $jam), 'demo', false, 'punchy');
$repo->setStatus($id, 'approved');
test('approved copy appears in the export', count($repo->approved()) === 1);
$woo = new WooClient(null, null, null, ['MP-CHILLI-220']);
$sent = $woo->send('MP-CHILLI-220', WooClient::payload($base, 'toHtml'), 'www.marlowpantry.co.uk');
test('without shop keys, sending is simulated', $sent['simulated']);
test('a product already in the shop is updated (PUT)', $sent['method'] === 'PUT' && !$sent['created']);
test('the shop update includes the Yoast SEO fields', $sent['body']['meta_data'][0]['key'] === '_yoast_wpseo_title');
$new = $woo->send('MP-NEW-1', WooClient::payload($base, 'toHtml'), 'www.marlowpantry.co.uk');
test('a product not in the shop is created as a hidden draft (POST)', $new['method'] === 'POST' && $new['created'] && $new['body']['status'] === 'draft' && $new['body']['sku'] === 'MP-NEW-1');
$bid = $repo->saveBrand(null, 'Tarn Coffee Roasters', 'Coffee', 'Friendly.', ['banned' => ['best'], 'banned_severity' => 'warn', 'banned_reason' => '', 'no_exclamation' => false, 'required_if_fact' => []]);
test('a new client can be added', $repo->brand($bid)['slug'] === 'tarn-coffee-roasters');
$msg = ''; try { Importer::prepare(Importer::template($repo->brand($bid)), $repo, $bid); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
test("a new client's unfilled template says it has no products yet", str_contains($msg, 'no products yet'));
$rows3 = Importer::prepare(Importer::template($repo->brand($bid)) . "TC-HUILA-250,Huila Coffee 250g,250 g\n", $repo, $bid);
test("a new client's filled-in template previews its products", count($rows3) === 1 && $rows3[0]['problem'] === '' && $rows3[0]['client'] === 'Tarn Coffee Roasters');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
