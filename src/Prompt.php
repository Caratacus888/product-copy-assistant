<?php
declare(strict_types=1);

/**
 * Builds the instructions sent to Claude, and turns its reply back into copy fields.
 * The brand's voice and rules go into the prompt, so one tool serves every client.
 */
final class Prompt
{
    public static function system(array $brand): string
    {
        $rules = $brand['rules'] ?? [];
        $banned = $rules['banned'] ?? [];

        return "You write product copy for {$brand['name']}, a {$brand['sector']} business, for their online shop.\n\n"
            . "Brand voice: {$brand['voice']}\n\n"
            . "Rules:\n"
            . "- Use ONLY the product facts you are given. Never invent sizes, weights, materials, ratings, awards, reviews or claims.\n"
            . "- Never mention prices, discounts, offers or delivery.\n"
            . ($banned ? '- Never use these words: ' . implode(', ', $banned) . ". {$rules['banned_reason']}\n" : '')
            . (!empty($rules['no_exclamation']) ? "- Do not use exclamation marks.\n" : '')
            . array_reduce($rules['required_if_fact'] ?? [], fn($c, $r) => $c . "- If the facts list {$r['fact']}, the description must mention them.\n", '')
            . "- If a fact is unclear or missing, leave it out rather than guessing.\n\n"
            . "Reply with ONLY a JSON object with these fields:\n"
            . "{\n"
            . "  \"title\": \"product title, as given or lightly tidied\",\n"
            . "  \"short_description\": \"one or two sentences, under 40 words, for product cards\",\n"
            . "  \"description\": \"one or two short paragraphs, then 4 to 6 bullet points each starting with '- ', separated by line breaks\",\n"
            . "  \"meta_title\": \"SEO page title, 60 characters or fewer, ending with | {$brand['name']}\",\n"
            . "  \"meta_description\": \"SEO description, 70 to 155 characters\"\n"
            . "}";
    }

    public static function user(string $name, string $facts): string
    {
        return "Product: {$name}\n\nProduct facts:\n{$facts}";
    }

    /**
     * Pull the JSON object out of the model's reply (it may wrap it in ```json fences).
     * @throws RuntimeException if the reply isn't usable
     */
    public static function parse(string $reply): array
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
        $copy = [];
        foreach (Checks::FIELDS as $f) {
            $copy[$f] = trim((string)($data[$f] ?? ''));
        }
        return $copy;
    }
}
