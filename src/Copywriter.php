<?php
declare(strict_types=1);

/**
 * Writes copy for one product: asks Claude (live mode) or uses saved samples (demo mode).
 * The AI only writes; the checks and a person decide what gets published.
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

    /**
     * @param array|null $previous the rejected copy, when rewriting
     * @return array{variants: array{descriptive: array, punchy: array}, source: string, repeat: bool}
     */
    public function write(array $product, array $brand, ?array $previous = null): array
    {
        $demo = json_decode((string)file_get_contents($this->demoFile), true);
        if (isset($demo[$product['sku']]) && !($previous && $this->claude)) {
            // repeat = a rewrite was asked for, but without an API key only the saved samples exist
            return ['variants' => $demo[$product['sku']], 'source' => 'demo', 'repeat' => (bool)$previous];
        }
        if (!$this->claude) {
            throw new RuntimeException('Demo mode only has saved copy for the sample products. Add an ANTHROPIC_API_KEY to .env to write copy for new products.');
        }
        $reply = $this->claude->complete(Prompt::system($brand), Prompt::user($product['name'], $product['facts'], $previous));
        return ['variants' => Prompt::parseVariants($reply), 'source' => 'claude', 'repeat' => false];
    }

    /**
     * Fix the sentences the checks flagged. Live: Claude rewrites them.
     * Demo mode: the flagged sentences are removed, so the reviewer can still see the idea work.
     * @return array{copy: array, message: string}
     */
    public function fix(array $product, array $brand, array $draft): array
    {
        $flags = Highlight::flags($draft['checks']);
        $bad = Highlight::offending($draft['copy'], $flags);
        if (!$bad) {
            throw new RuntimeException("There's nothing highlighted in the text to fix automatically. Edit it by hand.");
        }
        if ($this->claude) {
            $problems = array_values(array_filter($draft['checks'], fn($c) => $c['status'] !== 'pass' && !empty($c['terms'])));
            $reply = $this->claude->complete('You edit product copy. Reply with JSON only.', Prompt::fix($brand, $product, $bad, $problems));
            $fixes = Prompt::parseFixes($reply);
            $n = count($fixes);
            return ['copy' => Highlight::apply($draft['copy'], $fixes), 'message' => "Claude rewrote $n sentence" . ($n === 1 ? '' : 's') . '. Read it through, then approve.'];
        }
        $fixes = array_map(fn($s) => ['original' => $s['text'], 'replacement' => ''], $bad);
        $n = count($fixes);
        return ['copy' => Highlight::apply($draft['copy'], $fixes), 'message' => "Removed $n sentence" . ($n === 1 ? '' : 's') . ' with the problem (with an API key, Claude rewrites them instead). Read it through, then approve.'];
    }
}
