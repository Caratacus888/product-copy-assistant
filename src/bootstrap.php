<?php
declare(strict_types=1);

require __DIR__ . '/Checks.php';
require __DIR__ . '/Prompt.php';
require __DIR__ . '/ClaudeClient.php';
require __DIR__ . '/Repo.php';
require __DIR__ . '/Copywriter.php';
require __DIR__ . '/Highlight.php';
require __DIR__ . '/Importer.php';
require __DIR__ . '/WooClient.php';

// Read settings from .env (kept out of Git) into the environment.
$envFile = dirname(__DIR__) . '/.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        if (getenv($k) === false) putenv("$k=$v");
    }
}

function env(string $key, ?string $default = null): ?string
{
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
}

$dataDir = dirname(__DIR__) . '/data';
$repo = Repo::connect(
    env('DB_DSN', 'sqlite:' . $dataDir . '/app.sqlite'),
    env('DB_USER'),
    env('DB_PASS'),
);
$repo->seed($dataDir);

$apiKey = env('ANTHROPIC_API_KEY');
$writer = new Copywriter(
    $apiKey ? new ClaudeClient($apiKey, env('CLAUDE_MODEL', 'claude-sonnet-5-5')) : null,
    $dataDir . '/demo_replies.json',
);

// Sending to the shop: live if WooCommerce API keys are set, otherwise simulated.
// In the simulation, the three original sample products count as already being in the shop.
$shop = new WooClient(env('WC_URL'), env('WC_KEY'), env('WC_SECRET'),
    array_column(json_decode((string)file_get_contents($dataDir . '/products.json'), true), 'sku'));
