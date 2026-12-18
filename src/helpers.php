<?php
declare(strict_types=1);

/** Small helpers shared by the controller and the templates. */

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function url(array $q = []): string { return '?' . http_build_query($q); }
function flash(string $msg, string $type = 'ok'): void { $_SESSION['flash'] = [$msg, $type]; }
function go(array $q = []): never { header('Location: ' . url($q)); exit; }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'; }

/** Render a template from /templates with the given variables. */
function view(string $name, array $vars = []): string
{
    extract($vars);
    ob_start();
    require dirname(__DIR__) . "/templates/$name.php";
    return (string)ob_get_clean();
}

/** Possessive form: "Fellside Outdoor's", but "Little Fern Toys'". */
function poss(string $name): string { return $name . (str_ends_with($name, 's') ? "'" : "'s"); }

/** Turn plain-text copy into shop HTML: paragraphs, and "- " lines as a bullet list. */
function toHtml(string $text): string
{
    $out = ''; $list = [];
    foreach (preg_split('/\n\s*\n/', trim($text)) as $block) {
        $para = [];
        foreach (array_filter(array_map('trim', explode("\n", $block))) as $line) {
            if (str_starts_with($line, '- ')) { $list[] = '<li>' . h(substr($line, 2)) . '</li>'; }
            else { if ($list) { $out .= '<ul>' . implode('', $list) . '</ul>'; $list = []; } $para[] = h($line); }
        }
        if ($para) $out .= '<p>' . implode(' ', $para) . '</p>';
    }
    if ($list) $out .= '<ul>' . implode('', $list) . '</ul>';
    return $out;
}

/** Status badge for a product row. */
function badge(array $p): string
{
    return match (true) {
        (bool)$p['choosing'] => '<span class="badge purple">Choose a version</span>',
        $p['status'] === null => '<span class="badge grey">No copy yet</span>',
        $p['status'] === 'approved' && $p['sent_at'] => '<span class="badge green">Live on shop</span>',
        $p['status'] === 'approved' => '<span class="badge green">Approved</span>',
        $p['result'] === 'fail' => '<span class="badge red">Blocked by checks</span>',
        $p['result'] === 'warn' => '<span class="badge amber">Ready to review (warnings)</span>',
        default => '<span class="badge blue">Ready to review</span>',
    };
}

function resultBadge(string $result): string
{
    return ['fail' => '<span class="badge red">Blocked by checks</span>', 'warn' => '<span class="badge amber">Warnings</span>', 'pass' => '<span class="badge blue">Passes checks</span>'][$result];
}

/** A guessed shop domain for the previews, e.g. "Clearwell Skin" -> www.clearwellskin.co.uk */
function shopDomain(array $brand): string
{
    return 'www.' . preg_replace('/[^a-z]/', '', strtolower($brand['name'])) . '.co.uk';
}
