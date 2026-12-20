<?php
declare(strict_types=1);

/**
 * Fixed rules that every piece of AI-written copy must pass before a person can approve it.
 * The AI writes; these checks decide whether it's safe to publish.
 *
 * Each check returns pass, warn or fail:
 *   fail = can't be approved until it's fixed (e.g. a medical claim, a price)
 *   warn = worth a look, but a person can still approve it (e.g. meta title a bit long)
 */
final class Checks
{
    public const FIELDS = ['title', 'short_description', 'description', 'meta_title', 'meta_description'];

    public const LABELS = [
        'title' => 'Product title',
        'short_description' => 'Short description',
        'description' => 'Full description',
        'meta_title' => 'SEO title',
        'meta_description' => 'SEO description',
    ];

    /** @return list<array{id:string,label:string,status:string,detail:string}> */
    public static function run(array $copy, array $brand, string $facts): array
    {
        $results = [];
        $all = implode("\n", array_map(fn($f) => (string)($copy[$f] ?? ''), self::FIELDS));
        $rules = $brand['rules'] ?? [];

        // 1. Every field is filled in
        $missing = array_values(array_filter(self::FIELDS, fn($f) => trim((string)($copy[$f] ?? '')) === ''));
        $results[] = $missing
            ? self::r('complete', 'All fields written', 'fail', 'Missing: ' . implode(', ', array_map(fn($f) => self::LABELS[$f], $missing)) . '.')
            : self::r('complete', 'All fields written', 'pass', 'Title, descriptions and SEO fields are all there.');

        // 2. No prices or offers: those come from the shop, not the copy
        if (preg_match_all('/£\s?\d[\d,.]*|\d+\s?% off|\bsale\b|\bfree delivery\b|\bdiscount\b/i', $all, $m)) {
            $results[] = self::r('no_price', 'No prices or offers', 'fail', 'Found "' . $m[0][0] . '". Prices and offers come from the shop, so they must not be written into the copy.', $m[0]);
        } else {
            $results[] = self::r('no_price', 'No prices or offers', 'pass', 'No prices, discounts or offers mentioned.');
        }

        // 3. The client's banned words (health claims, medical claims, hype)
        $found = [];
        foreach ($rules['banned'] ?? [] as $word) {
            if (preg_match('/\b' . preg_quote($word, '/') . '\b/i', $all)) {
                $found[] = $word;
            }
        }
        if ($found) {
            $sev = ($rules['banned_severity'] ?? 'fail') === 'warn' ? 'warn' : 'fail';
            $results[] = self::r('banned', 'Brand and legal wording', $sev, 'Found: "' . implode('", "', $found) . '". ' . ($rules['banned_reason'] ?? ''), $found);
        } else {
            $results[] = self::r('banned', 'Brand and legal wording', 'pass', 'None of ' . $brand['name'] . (str_ends_with($brand['name'], 's') ? "'" : "'s") . ' blocked words are used.');
        }

        // 4. Required mentions (e.g. allergens for food)
        foreach ($rules['required_if_fact'] ?? [] as $req) {
            if (preg_match('/^\s*' . preg_quote($req['fact'], '/') . '\s*:/im', $facts)) {
                $ok = stripos($all, $req['phrase']) !== false;
                $results[] = self::r('required_' . $req['fact'], 'Mentions ' . $req['fact'], $ok ? 'pass' : 'fail', $ok ? 'Included, as required.' : $req['reason']);
            }
        }

        // 5. Every number in the copy must come from the product facts (no invented specs)
        $factNums = self::numbers($facts);
        $invented = array_values(array_unique(array_filter(self::numbers($all), fn($n) => !in_array($n, $factNums, true))));
        $results[] = $invented
            ? self::r('facts', 'Numbers match the facts', 'warn', 'These numbers are not in the product facts: ' . implode(', ', array_map(fn($n) => self::inContext($n, $all), $invented)) . '. Check they are correct.', $invented)
            : self::r('facts', 'Numbers match the facts', 'pass', 'Every size, weight and figure comes from the product facts.');

        // 6. SEO lengths
        $mt = mb_strlen(trim((string)($copy['meta_title'] ?? '')));
        $results[] = $mt > 60
            ? self::r('meta_title', 'SEO title length', 'warn', "$mt characters. Google usually cuts titles off after about 60.")
            : self::r('meta_title', 'SEO title length', 'pass', "$mt characters (60 or fewer).");

        $md = mb_strlen(trim((string)($copy['meta_description'] ?? '')));
        $results[] = ($md < 70 || $md > 160)
            ? self::r('meta_description', 'SEO description length', 'warn', "$md characters. Aim for 70 to 160 so it shows in full in search results.")
            : self::r('meta_description', 'SEO description length', 'pass', "$md characters (70 to 160).");

        // 7. Short description stays short
        $words = str_word_count(strip_tags((string)($copy['short_description'] ?? '')));
        $results[] = $words > 40
            ? self::r('short', 'Short description length', 'warn', "$words words. Keep it under 40 so it fits on product cards.")
            : self::r('short', 'Short description length', 'pass', "$words words.");

        // 8. House style
        if (!empty($rules['no_exclamation'])) {
            $results[] = str_contains($all, '!')
                ? self::r('style', 'House style', 'warn', $brand['name'] . ' avoids exclamation marks.', ['!'])
                : self::r('style', 'House style', 'pass', 'No exclamation marks.');
        }

        return $results;
    }

    /** Overall result: fail if anything fails, warn if anything warns, otherwise pass. */
    public static function overall(array $results): string
    {
        $statuses = array_column($results, 'status');
        return in_array('fail', $statuses, true) ? 'fail' : (in_array('warn', $statuses, true) ? 'warn' : 'pass');
    }

    public static function canApprove(array $results): bool
    {
        return self::overall($results) !== 'fail';
    }

    /** Show a number with the words around it, e.g. 3 (in "vitamin B3"), so the reviewer can find it. */
    public static function inContext(string $n, string $text): string
    {
        if (!preg_match('/(?<![\d.,])' . preg_quote($n, '/') . '(?!\d)/', str_replace(',', '', $text), $m, PREG_OFFSET_CAPTURE)) return $n;
        $plain = str_replace(',', '', $text);
        $start = $m[0][1]; $end = $start + strlen($n);
        while ($start > 0 && !ctype_space($plain[$start - 1])) $start--;
        while ($end < strlen($plain) && !ctype_space($plain[$end])) $end++;
        $before = preg_split('/\s+/', rtrim(substr($plain, 0, $start)));
        $phrase = trim(end($before) . ' ' . substr($plain, $start, $end - $start));
        $phrase = trim(preg_replace('/^[^\w£-]+|[^\w%°]+$/u', '', $phrase));
        return $phrase === $n ? $n : "$n (in \"$phrase\")";
    }

    /** @return list<string> numbers found in text, normalised (e.g. "1,000" -> "1000") */
    public static function numbers(string $text): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*/', $text, $m);
        return array_values(array_unique(array_map(fn($n) => str_replace(',', '', $n), $m[0])));
    }

    private static function r(string $id, string $label, string $status, string $detail, array $terms = []): array
    {
        return ['id' => $id, 'label' => $label, 'status' => $status, 'detail' => $detail, 'terms' => $terms];
    }
}
