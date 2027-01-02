<?php

declare(strict_types=1);

/**
 * Remove the first $length visible characters from an HTML fragment and return
 * the remainder with balanced tags.
 *
 * Companion to truncate_html_preserve_tags(): that keeps the head, this keeps
 * the tail. Used to split a post into a short title (the head) and the body
 * (the tail) without duplicating the title text inside the body.
 *
 * Counting rules (match the plain-text view of the fragment):
 *   - <br> counts as one space;
 *   - runs of whitespace collapse to a single space;
 *   - HTML entities (&amp;, &#160;, &#x2026;) count as one character;
 *   - tags themselves count as zero.
 *
 * Tags opened before the cut are re-opened at the start of the remainder;
 * tags closed after the cut are emitted, so the result stays well-formed.
 * Void elements (img, hr, source, …) are never re-opened.
 *
 * @param string $html   Source HTML fragment.
 * @param int    $length Number of leading visible characters to drop.
 * @return string The remainder, or '' when the whole fragment was consumed.
 */
function html_remove_prefix(string $html, int $length): string
{
    if ($length <= 0) {
        return $html;
    }

    // Quote-aware tag tokenizer: '>' inside a quoted attribute value is legal
    // HTML and must not split the tag (serializer keeps it unescaped).
    $tokens = preg_split('/(<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($tokens === false) {
        return $html;
    }

    $void = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    $consumed = 0;
    $cut = false;
    $lastWasSpace = false;
    $stack = [];
    $out = '';

    foreach ($tokens as $token) {
        if ($token === '') {
            continue;
        }

        if ($cut === true) {
            $out .= $token;
            continue;
        }

        if ($token[0] === '<') {
            if (preg_match('/^<\s*\/\s*(\w+)/u', $token, $m) === 1) {
                $tag = strtolower($m[1]);
                for ($s = count($stack) - 1; $s >= 0; $s--) {
                    if ($stack[$s]['tag'] === $tag) {
                        array_splice($stack, $s, 1);
                        break;
                    }
                }
                continue;
            }

            if (preg_match('/^<\s*(\w+)/u', $token, $m) === 1) {
                $tag = strtolower($m[1]);
                $isVoid = in_array($tag, $void, true) === true || str_ends_with(rtrim($token, '>'), '/') === true;
                if ($tag === 'br') {
                    if ($lastWasSpace === false) {
                        if ($consumed >= $length) {
                            $cut = true;
                            $out .= implode('', array_column($stack, 'html'));
                        } else {
                            $consumed++;
                            $lastWasSpace = true;
                        }
                    }
                } elseif ($isVoid === true) {
                    $out .= $token;
                } else {
                    $stack[] = ['tag' => $tag, 'html' => $token];
                }
            }
            continue;
        }

        $collapsed = preg_replace('/\s+/u', ' ', $token) ?? $token;
        preg_match_all('/&[a-zA-Z][a-zA-Z0-9]*;|&#\d+;|&#x[0-9a-fA-F]+;|./us', $collapsed, $m);
        $units = $m[0] ?? [];

        foreach ($units as $i => $unit) {
            $isSpace = $unit === ' ';
            if ($isSpace === true && $lastWasSpace === true) {
                continue;
            }
            if ($consumed >= $length) {
                $cut = true;
                $out .= implode('', array_column($stack, 'html')) . implode('', array_slice($units, $i));
                break;
            }
            $consumed++;
            $lastWasSpace = $isSpace;
        }
    }

    if ($cut === false) {
        return '';
    }

    return ltrim(preg_replace('/^(?:\s*<br\s*\/?>)+\s*/i', '', $out) ?? '');
}
