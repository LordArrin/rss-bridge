<?php

declare(strict_types=1);

/**
 * HTML srcset attribute parsing utilities.
 *
 * The srcset attribute contains a list of image URLs with associated
 * sizes (e.g. "image-640w.jpg 640w, image-1024w.jpg 1024w"). These
 * functions parse srcset values and extract the URLs, typically to
 * find the largest/highest-quality image for RSS feed enclosures.
 *
 * Loading mechanism: registered in composer.json "files" autoload,
 * so the functions are available globally without any require.
 */

/**
 * Parse an HTML srcset attribute into a descriptor => URL mapping.
 *
 * Tokenization follows the HTML "URL = run of non-whitespace" rule (same as
 * html_sanitize_srcset()), so commas inside data: URIs are not mistaken for
 * candidate separators. Descriptors may be fractional ("1.5x"); a candidate
 * without a descriptor gets the spec default "1x". On duplicate descriptors
 * the first candidate wins (duplicates are invalid per spec).
 *
 * Example: "a.jpg 1x, b.jpg 1.5x, c.jpg 2x"
 *   => ['1x' => 'a.jpg', '1.5x' => 'b.jpg', '2x' => 'c.jpg']
 *
 * @param string $srcset The raw srcset attribute value.
 * @return array<string, string> Associative array of descriptor => URL mappings.
 */
function parseSrcset(string $srcset): array
{
    $entries = [];
    $len = strlen($srcset);
    $i = 0;

    while ($i < $len) {
        // Skip ASCII whitespace and stray separator commas between candidates.
        while ($i < $len && (ctype_space($srcset[$i]) === true || $srcset[$i] === ',')) {
            $i++;
        }
        if ($i >= $len) {
            break;
        }

        // URL: a run of non-whitespace characters (keeps internal data: commas).
        $start = $i;
        while ($i < $len && ctype_space($srcset[$i]) === false) {
            $i++;
        }
        $url = substr($srcset, $start, $i - $start);

        $descriptor = '';
        if (str_ends_with($url, ',') === true) {
            // Bare URL immediately followed by a separator comma: no descriptor.
            $url = rtrim($url, ',');
        } else {
            // Collect descriptor tokens up to the next separator comma.
            while ($i < $len && $srcset[$i] !== ',') {
                if (ctype_space($srcset[$i]) === true) {
                    $i++;
                    continue;
                }
                $dstart = $i;
                while ($i < $len && ctype_space($srcset[$i]) === false && $srcset[$i] !== ',') {
                    $i++;
                }
                $token = substr($srcset, $dstart, $i - $dstart);
                // Keep the first well-formed descriptor (320w, 1.5x, 100h); drop garbage.
                if ($descriptor === '' && preg_match('/^[0-9]+(?:\.[0-9]+)?[wxh]$/', $token) === 1) {
                    $descriptor = $token;
                }
            }
        }

        if ($url === '') {
            continue;
        }
        if ($descriptor === '') {
            $descriptor = '1x';
        }
        if (array_key_exists($descriptor, $entries) === false) {
            $entries[$descriptor] = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }

    return $entries;
}

/**
 * Parse an HTML srcset attribute and return the URL of the largest image.
 *
 * Absolute pixel descriptors (w/h) describe real dimensions; density (x) is
 * relative to the layout slot. The two unit classes are never compared against
 * each other: w candidates win over h, h over x; within a class the largest
 * numeric value wins (fractional descriptors included).
 *
 * @param string $srcset The raw srcset attribute value.
 * @return string|null The URL of the largest image, or null if no valid entries found.
 */
function parseSrcsetLargestImageUrl(string $srcset): ?string
{
    $entries = parseSrcset($srcset);

    foreach (['w', 'h', 'x'] as $unit) {
        $bestUrl = null;
        $bestSize = -1.0;
        foreach ($entries as $descriptor => $url) {
            if (str_ends_with($descriptor, $unit) === false) {
                continue;
            }
            $size = (float) substr($descriptor, 0, -1);
            if ($size > $bestSize) {
                $bestSize = $size;
                $bestUrl = $url;
            }
        }
        if ($bestUrl !== null) {
            return $bestUrl;
        }
    }

    return null;
}
