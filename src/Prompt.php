<?php
declare(strict_types=1);

/**
 * Builds the instructions sent to Claude, and turns its replies back into data.
 * The brand's voice and rules go into the prompt, so one tool serves every client.
 */
final class Prompt
{
    public const VARIANTS = ['descriptive' => 'Descriptive', 'punchy' => 'Short and punchy'];

    public static function rules(array $brand): string
    {
        $rules = $brand['rules'] ?? [];
        $banned = $rules['banned'] ?? [];
        return "- Use ONLY the product facts you are given. Never invent sizes, weights, materials, ratings, awards, reviews or claims.\n"
            . "- Never mention prices, discounts, offers or delivery.\n"
            . ($banned ? '- Never use these words: ' . implode(', ', $banned) . '. ' . ($rules['banned_reason'] ?? '') . "\n" : '')
            . (!empty($rules['no_exclamation']) ? "- Do not use exclamation marks.\n" : '')
            . array_reduce($rules['required_if_fact'] ?? [], fn($c, $r) => $c . "- If the facts list {$r['fact']}, the description must mention them.\n", '')
            . "- If a fact is unclear or missing, leave it out rather than guessing.\n";
    }

    public static function system(array $brand): string
    {
        $fields = "{\"title\": \"product title, as given or lightly tidied\", "
            . "\"short_description\": \"one or two sentences, under 40 words, for product cards\", "
            . "\"description\": \"one or two short paragraphs, then 4 to 6 bullet points each starting with '- ', separated by line breaks\", "
            . "\"meta_title\": \"SEO page title, 60 characters or fewer including spaces (count them), ending with | {$brand['name']}\", "
            . "\"meta_description\": \"SEO description, 70 to 155 characters\"}";

        return "You write product copy for {$brand['name']}, a {$brand['sector']} business, for their online shop.\n\n"
            . "Brand voice: {$brand['voice']}\n\n"
            . "Rules:\n" . self::rules($brand) . "\n"
            . "Write TWO versions in the brand voice: \"descriptive\" (fuller, paints a picture of using it) and \"punchy\" (shorter sentences, more direct).\n"
            . "Reply with ONLY a JSON object: {\"descriptive\": $fields, \"punchy\": { same fields }}";
    }

    public static function user(string $name, string $facts, ?array $previous = null): string
    {
        $text = "Product: {$name}\n\nProduct facts:\n{$facts}";
        if ($previous) {
            // A rewrite: ask for a clearly different take, so "Reject and rewrite" gives something new
            $text .= "\n\nThe reviewer rejected this earlier version. Take a clearly different approach (new opening, different angle and wording), still following every rule:\n"
                . $previous['short_description'] . "\n" . $previous['description'];
        }
        return $text;
    }

    /**
     * Instructions for rewriting only the sentences the checks flagged,
     * plus any SEO fields that are the wrong length.
     * @param array<string,string> $seo field => current text, for SEO fields to resize
     */
    public static function fix(array $brand, array $product, array $sentences, array $problems, array $seo = []): string
    {
        $probs = implode("\n", array_map(fn($c) => "- {$c['label']}: {$c['detail']}", $problems));
        $text = "You are editing product copy for {$brand['name']}. Brand voice: {$brand['voice']}\n\n"
            . "Rules:\n" . self::rules($brand) . "\n"
            . "Problems found by the checks:\n$probs\n\n";
        if ($sentences) {
            $text .= "Rewrite each of these sentences so it no longer has the problem, keeping the meaning and the brand voice, using only the product facts. If a sentence can't be fixed, replace it with an empty string.\n";
            foreach (array_values($sentences) as $i => $s) $text .= ($i + 1) . '. ' . $s['text'] . "\n";
            $text .= "\n";
        }
        foreach ($seo as $f => $current) {
            $text .= $f === 'meta_title'
                ? "Rewrite the SEO title so it is 60 characters or fewer (count them). Keep the product name. It is now " . mb_strlen($current) . " characters: $current\n"
                : "Rewrite the SEO description so it is between 70 and 160 characters (count them). It is now " . mb_strlen($current) . " characters: $current\n";
        }
        $keys = $seo ? ', ' . implode(', ', array_map(fn($f) => "\"$f\": \"new text\"", array_keys($seo))) : '';
        return $text
            . "\nProduct facts:\n{$product['facts']}\n\n"
            . 'Reply with ONLY JSON: {"fixes": [{"original": "exact sentence", "replacement": "new sentence or empty string"}]' . $keys . '}';
    }

    /**
     * Pull the JSON object out of a reply (it may be wrapped in ```json fences).
     * @throws RuntimeException if the reply isn't usable
     */
    public static function json(string $reply): array
    {
        $start = strpos($reply, '{');
        $end = strrpos($reply, '}');
        if ($start === false || $end === false || $end < $start) {
            throw new RuntimeException('The AI reply did not contain a JSON object.');
        }
        $data = json_decode(substr($reply, $start, $end - $start + 1), true);
        if (!is_array($data)) {
            throw new RuntimeException('The AI reply was not valid JSON.');
        }
        return $data;
    }

    public static function copy(array $data): array
    {
        $copy = [];
        foreach (Checks::FIELDS as $f) $copy[$f] = trim((string)($data[$f] ?? ''));
        return $copy;
    }

    /** @return array{descriptive: array, punchy: array} */
    public static function parseVariants(string $reply): array
    {
        $data = self::json($reply);
        if (!isset($data['descriptive'], $data['punchy'])) {
            throw new RuntimeException('The AI reply did not include both versions.');
        }
        return ['descriptive' => self::copy($data['descriptive']), 'punchy' => self::copy($data['punchy'])];
    }

    /** @return list<array{original:string,replacement:string}> */
    public static function parseFixes(string $reply): array
    {
        $data = self::json($reply);
        return array_values(array_map(fn($f) => ['original' => (string)($f['original'] ?? ''), 'replacement' => (string)($f['replacement'] ?? '')], $data['fixes'] ?? []));
    }

    /** @return array<string,string> any rewritten SEO fields in a fix reply */
    public static function parseSeo(string $reply): array
    {
        $data = self::json($reply);
        $out = [];
        foreach (['meta_title', 'meta_description'] as $f) {
            if (is_string($data[$f] ?? null) && trim($data[$f]) !== '') $out[$f] = trim($data[$f]);
        }
        return $out;
    }
}
