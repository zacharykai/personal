<?php
/**
 * release-lib.php
 * Puts a rendered note into a copy of the site: the note page with its dates
 * and Issue, its sitemap.xml entry, and its line on a collection page.
 *
 * Used by publish.php here and by release.php on the server, so it needs no
 * git, no composer packages and nothing from the vault.
 */

require_once __DIR__ . '/issue-lib.php';

const SITE_URL = 'https://zacharykai.net';

// Sitemap groups whose notes are also listed on a collection page, under an
// <h3> with this id and heading inside the page's Entries section.
const COLLECTION_GROUPS = [
    'indieweb_carnival' => ['collections/iwc.html', 'indieweb-carnival', 'IndieWeb Carnival'],
    'indieweb_fiction_carnival' => ['collections/iwc.html', 'indieweb-fiction-carnival', 'IndieWeb Fiction Carnival'],
    'bear_blog_carnival' => ['collections/iwc.html', 'bear-blog-carnival', 'Bear Blog Carnival'],
];

function esc(string $s): string {
    return htmlspecialchars($s, ENT_NOQUOTES | ENT_HTML5, 'UTF-8', false);
}

function human_date(string $ymd): string {
    return date('j M Y', strtotime($ymd));
}

/** Returns [start, length] of the <url> block for $url in the sitemap, or null. */
function find_entry(string $xml, string $url): ?array {
    $loc = strpos($xml, '<loc>' . $url . '</loc>');
    if ($loc === false) {
        return null;
    }
    $start = strrpos(substr($xml, 0, $loc), '    <url>');
    $end = strpos($xml, "    </url>\n", $loc);
    if ($start === false || $end === false) {
        return null;
    }
    return [$start, $end + strlen("    </url>\n") - $start];
}

function sitemap_entry(string $title, string $url, string $lastmod, string $blurb, string $section, string $group, array $tags, ?int $issue = null): string {
    $x = fn($s) => htmlspecialchars($s, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
    $comment = str_replace('--', '–', $title);
    return "    <url>\n"
        . "        <!-- $comment -->\n"
        . "        <zk:title>{$x($title)}</zk:title>\n"
        . ($issue !== null ? "        <zk:issue>$issue</zk:issue>\n" : '')
        . "        <loc>$url</loc>\n"
        . "        <lastmod>$lastmod</lastmod>\n"
        . "        <zk:content>{$x($blurb)}</zk:content>\n"
        . "        <zk:category>notes</zk:category>\n"
        . "        <zk:subcategory>$section</zk:subcategory>\n"
        . ($group !== '' ? "        <zk:subsubcategory>$group</zk:subsubcategory>\n" : '')
        . "        <zk:tags>" . implode(',', $tags) . "</zk:tags>\n"
        . "    </url>\n";
}

/**
 * Lists the note on a collection page: inside the Entries section, under the
 * group's <h3> (added at the end if it's missing), newest first. An existing
 * entry for the note is replaced where it stands. Returns null if the page has
 * no Entries section.
 */
function collection_with_entry(string $html, string $headingId, string $heading, string $href, string $li): ?string {
    $open = strpos($html, '<!-- Entries -->');
    $close = $open === false ? false : strpos($html, '</section>', $open);
    if ($close === false) {
        return null;
    }
    $entries = substr($html, $open, $close - $open);
    $pad = str_repeat(' ', 20);
    $existing = '#^ *<li><a href="' . preg_quote($href, '#') . '">.*</li>$#m';
    if (preg_match($existing, $entries)) {
        $entries = preg_replace($existing, "$pad    $li", $entries, 1);
    } elseif (preg_match('#<h3 id="' . preg_quote($headingId, '#') . '">[^\n]*\n\s*<ul>\n#', $entries, $m, PREG_OFFSET_CAPTURE)) {
        $at = $m[0][1] + strlen($m[0][0]);
        $entries = substr_replace($entries, "$pad    $li\n", $at, 0);
    } else {
        $entries = rtrim($entries, " \n") . "\n"
            . "$pad<h3 id=\"$headingId\">" . esc($heading) . "</h3>\n"
            . "$pad<ul>\n$pad    $li\n$pad</ul>\n"
            . str_repeat(' ', 16);
    }
    return substr_replace($html, $entries, $open, $close - $open);
}

/** Replaces the note's entry, or adds it where notes end. Null if that marker is missing. */
function sitemap_with_entry(string $sitemap, string $url, string $entry): ?string {
    $found = find_entry($sitemap, $url);
    if ($found) {
        return substr_replace($sitemap, $entry, $found[0], $found[1]);
    }
    $marker = "    <!-- OFFERINGS -->";
    return str_contains($sitemap, $marker) ? str_replace($marker, $entry . "\n" . $marker, $sitemap) : null;
}

/** The note's line on its collection page. */
function collection_line(string $slug, string $title, string $published, string $blurb): string {
    return '<li><a href="/notes/' . $slug . '">' . esc($title) . '</a> (<time datetime="' . $published . '">'
        . human_date($published) . '</time>) — ' . esc($blurb) . '</li>';
}

/** Fills in what is only known when a note goes live. The rest of the page is already rendered. */
function stamp_note(string $html, string $published, string $updated, ?int $issue): string {
    return strtr(issue_fill($html, $issue), [
        '{{PUBLISHED}}' => $published,
        '{{UPDATED}}' => $updated,
        '{{PUBLISHED_HUMAN}}' => human_date($published),
        '{{UPDATED_HUMAN}}' => human_date($updated),
    ]);
}
