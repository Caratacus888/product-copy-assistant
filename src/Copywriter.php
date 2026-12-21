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
            return self::fitted($demo[$product['sku']], 'demo', (bool)$previous);
        }
        if (!$this->claude) {
            throw new RuntimeException('Demo mode only has saved copy for the sample products. Add an ANTHROPIC_API_KEY to .env to write copy for new products.');
        }
        $reply = $this->claude->complete(Prompt::system($brand), Prompt::user($product['name'], $product['facts'], $previous));
        return self::fitted(Prompt::parseVariants($reply), 'claude', false);
    }

    /**
     * The AI doesn't always count characters accurately, so the app checks the SEO lengths
     * itself as soon as the copy comes back, and shortens anything over before a person sees it.
     */
    private static function fitted(array $variants, string $source, bool $repeat): array
    {
        $shortened = 0;
        foreach ($variants as $k => $copy) {
            [$variants[$k], $cut] = self::fitSeo($copy);
            if ($cut) $shortened++;
        }
        return ['variants' => $variants, 'source' => $source, 'repeat' => $repeat, 'shortened' => $shortened];
    }

    /**
     * Fix what the checks flagged. Live: Claude rewrites the flagged sentences and resizes
     * SEO fields that are the wrong length. Demo mode: flagged sentences are removed.
     * Either way, an SEO title or description that is still too long is then shortened in code,
     * so one press of the button always fixes the length.
     * @return array{copy: array, message: string}
     */
    public function fix(array $product, array $brand, array $draft): array
    {
        $flags = Highlight::flags($draft['checks']);
        $bad = Highlight::offending($draft['copy'], $flags);
        $sizes = self::lengthProblems($draft['checks']);
        if (!$bad && !$sizes) {
            throw new RuntimeException("There's nothing the fix can change automatically. Edit it by hand.");
        }
        $copy = $draft['copy'];
        $done = [];
        if ($this->claude) {
            $problems = array_values(array_filter($draft['checks'], fn($c) => $c['status'] !== 'pass' && (!empty($c['terms']) || in_array($c['id'], $sizes, true))));
            $seo = array_intersect_key($copy, array_flip($sizes));
            $reply = $this->claude->complete('You edit product copy. Reply with JSON only.', Prompt::fix($brand, $product, $bad, $problems, $seo));
            if ($bad) {
                $n = count(Prompt::parseFixes($reply));
                $copy = Highlight::apply($copy, Prompt::parseFixes($reply));
                $done[] = "rewrote $n sentence" . ($n === 1 ? '' : 's');
            }
            $new = array_intersect_key(Prompt::parseSeo($reply), $seo);
            foreach ($new as $f => $v) $copy[$f] = $v;
            if ($new) $done[] = 'rewrote the ' . implode(' and ', array_map(fn($f) => Checks::LABELS[$f], array_keys($new)));
            $who = 'Claude ';
        } else {
            if ($bad) {
                $copy = Highlight::apply($copy, array_map(fn($s) => ['original' => $s['text'], 'replacement' => ''], $bad));
                $n = count($bad);
                $done[] = "removed $n sentence" . ($n === 1 ? '' : 's') . ' with the problem (with an API key, Claude rewrites them instead)';
            }
            $who = '';
        }
        [$copy, $cut] = self::fitSeo($copy);
        if ($cut) $done[] = ($who ? 'then the app ' : '') . 'shortened the ' . implode(' and ', $cut) . ' to fit';
        $msg = $done ? ucfirst($who . implode(', ', $done)) . '.' : 'Nothing could be changed automatically.';
        $short = trim((string)($copy['meta_description'] ?? ''));
        if (mb_strlen($short) < 70 && !$this->claude && in_array('meta_description', $sizes, true)) {
            $msg .= ' The SEO description is too short, so add a little to it by hand.';
        }
        return ['copy' => $copy, 'message' => $msg . ' Read it through, then approve.'];
    }

    /** @return list<string> the SEO fields whose length check didn't pass */
    public static function lengthProblems(array $checks): array
    {
        $out = [];
        foreach ($checks as $c) {
            if (in_array($c['id'], ['meta_title', 'meta_description'], true) && $c['status'] !== 'pass') $out[] = $c['id'];
        }
        return array_values(array_unique($out));
    }

    /**
     * Make sure the SEO title is 60 characters or fewer and the SEO description 160 or fewer.
     * Titles drop middle "|" sections first (keeping the product and the brand), then whole words.
     * Descriptions keep whole sentences where they can.
     * @return array{0: array, 1: list<string>} the copy, and the labels of the fields that were shortened
     */
    public static function fitSeo(array $copy): array
    {
        $cut = [];
        $t = trim((string)($copy['meta_title'] ?? ''));
        if (mb_strlen($t) > 60) {
            $parts = array_map('trim', explode('|', $t));
            while (count($parts) > 2 && mb_strlen(implode(' | ', $parts)) > 60) array_splice($parts, -2, 1);
            $title = implode(' | ', $parts);
            $last = end($parts);
            $room = 60 - mb_strlen(" | $last");
            // keep the brand at the end whole, and shorten the part before it
            $copy['meta_title'] = mb_strlen($title) > 60 && count($parts) > 1 && $room >= 15
                ? self::cutWords(implode(' | ', array_slice($parts, 0, -1)), $room) . " | $last"
                : self::cutWords($title, 60);
            $cut[] = 'SEO title';
        }
        $d = trim((string)($copy['meta_description'] ?? ''));
        if (mb_strlen($d) > 160) {
            $keep = '';
            foreach (preg_split('/(?<=[.!?])\s+/', $d) as $s) {
                $next = $keep === '' ? $s : "$keep $s";
                if (mb_strlen($next) > 160) break;
                $keep = $next;
            }
            if (mb_strlen($keep) < 70) $keep = rtrim(self::cutWords($d, 159), '.') . '.';
            $copy['meta_description'] = $keep;
            $cut[] = 'SEO description';
        }
        return [$copy, $cut];
    }

    private static function cutWords(string $s, int $max): string
    {
        $words = preg_split('/\s+/', trim($s));
        while (count($words) > 1 && mb_strlen(implode(' ', $words)) > $max) array_pop($words);
        // don't end on a dangling "and", "with", "the" etc.
        while (count($words) > 1 && preg_match('/^(and|or|with|for|of|in|on|to|a|an|the|&|\||-|–|—)$/iu', end($words))) array_pop($words);
        $out = rtrim(implode(' ', $words), " |-–—,:;");
        return mb_strlen($out) > $max ? mb_substr($out, 0, $max) : $out;
    }
}
