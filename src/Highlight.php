<?php
declare(strict_types=1);

/** Finds the exact words the checks flagged, so reviewers can see them and fix them. */
final class Highlight
{
    /** @return list<array{t:string,s:string}> each flagged term and its severity */
    public static function flags(array $checks): array
    {
        $out = [];
        foreach ($checks as $c) {
            if ($c['status'] === 'pass') continue;
            foreach ($c['terms'] ?? [] as $t) $out[] = ['t' => (string)$t, 's' => $c['status']];
        }
        return $out;
    }

    public static function pattern(string $term): string
    {
        $q = preg_quote($term, '/');
        if (preg_match('/^\d/', $term)) return '/(?<![\d.,])' . $q . '(?!\d)/iu';
        if (preg_match('/^\w/u', $term)) return '/\b' . $q . '\b/iu';
        return '/' . $q . '/iu';
    }

    /** Escape the text and wrap each flagged term in <mark>. */
    public static function html(string $text, array $flags): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        foreach ($flags as $f) {
            $html = preg_replace(self::pattern(htmlspecialchars($f['t'], ENT_QUOTES, 'UTF-8')), '<mark class="' . $f['s'] . '">$0</mark>', $html);
        }
        return $html;
    }

    public static function fieldHasFlag(string $text, array $flags): bool
    {
        foreach ($flags as $f) if (preg_match(self::pattern($f['t']), $text)) return true;
        return false;
    }

    /**
     * The sentences (or whole bullet lines) that contain a flagged term.
     * @return list<array{field:string,text:string}>
     */
    public static function offending(array $copy, array $flags): array
    {
        $out = [];
        foreach (Checks::FIELDS as $f) {
            foreach (explode("\n", (string)($copy[$f] ?? '')) as $line) {
                $parts = str_starts_with(ltrim($line), '- ') ? [$line] : preg_split('/(?<=[.!?])\s+/', $line);
                foreach ($parts as $s) {
                    if ($s !== '' && self::fieldHasFlag($s, $flags)) $out[] = ['field' => $f, 'text' => $s];
                }
            }
        }
        return $out;
    }

    /** Apply replacements (an empty replacement removes the sentence) and tidy the spacing. */
    public static function apply(array $copy, array $fixes): array
    {
        foreach ($fixes as $fx) {
            foreach (Checks::FIELDS as $f) {
                if ($fx['original'] !== '' && str_contains($copy[$f], $fx['original'])) {
                    $next = str_replace($fx['original'], $fx['replacement'], $copy[$f]);
                    if (trim($next) !== '') $copy[$f] = $next; // never empty a field completely
                }
            }
        }
        foreach (Checks::FIELDS as $f) {
            $lines = array_map(fn($l) => preg_replace('/ {2,}/', ' ', rtrim($l)), explode("\n", $copy[$f]));
            $copy[$f] = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
        }
        return $copy;
    }
}
