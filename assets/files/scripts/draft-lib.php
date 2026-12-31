<?php
/**
 * draft-lib.php
 * Reads and edits the frontmatter of a vault draft. It understands only the
 * simple YAML Obsidian writes: scalars, inline [lists] and "- item" lists.
 *
 * Used by publish.php and schedule.php.
 */

/** Splits a draft into [frontmatter lines, body]. */
function split_draft(string $text): array {
    $text = str_replace("\r\n", "\n", $text);
    if (!preg_match('/\A---\n(.*?)\n---\n?(.*)\z/s', $text, $m)) {
        return [[], $text];
    }
    return [explode("\n", $m[1]), $m[2]];
}

/** Strips one pair of matching YAML quotes, unescaping as YAML does. */
function unquote(string $v): string {
    $v = trim($v);
    if (strlen($v) >= 2 && $v[0] === '"' && str_ends_with($v, '"')) {
        return stripcslashes(substr($v, 1, -1));
    }
    if (strlen($v) >= 2 && $v[0] === "'" && str_ends_with($v, "'")) {
        return str_replace("''", "'", substr($v, 1, -1));
    }
    return $v;
}

/** Parses the simple YAML Obsidian writes: scalars, inline [lists] and "- item" lists. */
function parse_frontmatter(array $lines): array {
    $fields = [];
    $key = null;
    foreach ($lines as $line) {
        if (preg_match('/^\s+-\s*(.*)$/', $line, $m) && $key !== null) {
            $fields[$key][] = unquote($m[1]);
        } elseif (preg_match('/^([^\s:#][^:]*):\s*(.*)$/', $line, $m)) {
            $key = trim($m[1]);
            $value = trim($m[2]);
            if ($value === '') {
                $fields[$key] = [];
            } elseif (str_starts_with($value, '[') && str_ends_with($value, ']')) {
                $fields[$key] = array_values(array_filter(array_map(
                    fn($v) => unquote($v), explode(',', substr($value, 1, -1))
                ), 'strlen'));
            } else {
                $fields[$key] = [unquote($value)];
            }
        }
    }
    return $fields;
}

function field(array $fields, string $key): string {
    return trim($fields[$key][0] ?? '');
}

/** Replaces (or appends) a frontmatter key, written in the vault's list style. */
function set_frontmatter(array $lines, string $key, string $value, bool $asList = true): array {
    $new = $asList ? ["$key:", "  - $value"] : ["$key: $value"];
    $out = [];
    $placed = false;
    $skipping = false;
    foreach ($lines as $line) {
        if ($skipping && preg_match('/^\s+-/', $line)) {
            continue;
        }
        $skipping = false;
        if (preg_match('/^' . preg_quote($key, '/') . ':/', $line)) {
            array_push($out, ...$new);
            $placed = true;
            $skipping = true;
            continue;
        }
        $out[] = $line;
    }
    if (!$placed) {
        array_push($out, ...$new);
    }
    return $out;
}

/** Removes a frontmatter key, along with any list items under it. */
function remove_frontmatter(array $lines, string $key): array {
    $out = [];
    $skipping = false;
    foreach ($lines as $line) {
        if ($skipping && preg_match('/^\s+-/', $line)) {
            continue;
        }
        $skipping = (bool) preg_match('/^' . preg_quote($key, '/') . ':/', $line);
        if (!$skipping) {
            $out[] = $line;
        }
    }
    return $out;
}
