<?php
declare(strict_types=1);

/**
 * Writes copy for one product: asks Claude (live mode) or uses a saved sample (demo mode),
 * then runs the checks. The AI only writes; the checks and a person decide what gets published.
 */
final class Copywriter
{
    public function __construct(
        private ?ClaudeClient $claude,
        private string $demoFile,
    ) {}

    public function isLive(): bool
    {
        return $this->claude !== null;
    }

    /** @return array{copy: array, source: string} */
    public function write(array $product, array $brand): array
    {
        if ($this->claude) {
            $reply = $this->claude->complete(Prompt::system($brand), Prompt::user($product['name'], $product['facts']));
            return ['copy' => Prompt::parse($reply), 'source' => 'claude'];
        }
        $demo = json_decode((string)file_get_contents($this->demoFile), true);
        if (!isset($demo[$product['sku']])) {
            throw new RuntimeException('Demo mode only has saved copy for the three sample products. Add an ANTHROPIC_API_KEY to .env to write copy for new products.');
        }
        return ['copy' => $demo[$product['sku']], 'source' => 'demo'];
    }
}
