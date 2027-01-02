<?php

declare(strict_types=1);

/**
 * HTML escaping, generation, and sanitization utilities.
 *
 * This file provides a set of pure functions for safely building and cleaning HTML.
 * All output is escaped by default unless explicitly marked as raw. These helpers
 * are used by templates and by bridges that build or clean HTML content for feed items.
 *
 * Loading mechanism: registered in composer.json "files" autoload,
 * so every function here is available globally without any require.
 */

// =============================================================================
// 1. CORE ESCAPING & MARKERS
// =============================================================================

/**
 * Escape a string for safe use in an HTML context.
 *
 * Applies htmlspecialchars() with ENT_QUOTES | ENT_SUBSTITUTE and UTF-8
 * encoding. This prevents XSS by converting <, >, &, " and ' into their
 * corresponding HTML entities.
 *
 * @param string $s The raw string to escape.
 * @return string The HTML-safe string.
 */
function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Explicitly mark a string as safe (do NOT escape).
 *
 * This is a semantic no-op that serves as a marker in templates:
 * it tells the reader "this value is intentionally not escaped".
 *
 * @param string $s The already-safe HTML string.
 * @return string The same string, unmodified.
 */
function raw(string $s): string
{
    return $s;
}

// =============================================================================
// 2. STRING UTILITIES
// =============================================================================

/**
 * Truncate a string to a maximum length, appending a marker if cut.
 *
 * @param string $s      The input string.
 * @param int    $length Maximum number of characters to keep (default 150).
 * @param string $marker Suffix appended when truncation occurs (default '...').
 * @return string The original or truncated string.
 */
function truncate(string $s, int $length = 150, string $marker = '...'): string
{
    $s = trim_unicode($s);
    if (mb_strlen($s) <= $length) {
        return $s;
    }
    return mb_substr($s, 0, $length) . $marker;
}

// =============================================================================
// 3. HTML GENERATION (Building safe HTML)
// =============================================================================

/**
 * Generate an arbitrary HTML tag with validated attributes.
 *
 * Enforces a strict whitelist of allowed attribute names to prevent
 * accidental injection of event handlers (onclick, onerror, etc.).
 * The tag name and attribute values are caller-controlled: never pass
 * untrusted input as $name or into oncontextmenu.
 *
 * @param string              $name       Tag name (e.g. 'div', 'input').
 * @param string|null         $content    Inner text content (will be escaped), or null for self-closing.
 * @param array<string, mixed> $attributes Associative array of allowed attributes.
 * @return string The rendered HTML tag.
 * @throws \Exception If an attribute name is not in the whitelist.
 */
function html_tag(string $name, ?string $content = null, array $attributes = []): string
{
    $html = "<{$name}";

    foreach ($attributes as $key => $value) {
        match ($key) {
            // String attributes: rendered as key="escaped_value"
            'type', 'id', 'name', 'value', 'placeholder', 'title', 'pattern',
            'class', 'for', 'oncontextmenu', 'data-for', 'formtarget',
            'tabindex', 'role', 'aria-label' => (function () use (&$html, $key, $value): void {
                if (is_scalar($value) === true && $value !== false && $value !== '') {
                    $html .= sprintf(' %s="%s"', $key, e((string) $value));
                }
            })(),

            // Boolean attributes: rendered as bare keyword when strictly true
            'checked', 'required', 'selected' => (function () use (&$html, $key, $value): void {
                if ($value === true) {
                    $html .= sprintf(' %s', $key);
                }
            })(),

            // Unknown attribute: reject to prevent XSS
            default => throw new \Exception(sprintf('Illegal html tag attribute: %s', $key)),
        };
    }

    // Void elements never have content or a closing tag. Non-void elements must
    // use an explicit closing tag even when empty: HTML5 ignores the "/" in
    // "<div />" / "<option />", leaving the element open and breaking nesting.
    $voidElements = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];
    if (in_array(strtolower($name), $voidElements, true) === true) {
        $html .= ' />';
    } elseif ($content !== null && $content !== '') {
        $html .= sprintf('>%s</%s>', e($content), $name);
    } else {
        $html .= sprintf('></%s>', $name);
    }

    return $html;
}

/**
 * Generate a self-closing <input> tag.
 *
 * @param array<string, mixed> $attributes Associative array of HTML attributes.
 * @return string The rendered <input /> tag.
 */
function html_input(array $attributes): string
{
    return html_tag('input', null, $attributes);
}

/**
 * Generate an <option> tag for use inside a <select> element.
 *
 * @param string $name     The visible label text (will be escaped).
 * @param string $value    The value attribute (will be escaped).
 * @param bool   $selected Whether the option should be pre-selected.
 * @return string The rendered <option> tag.
 */
function html_option(string $name, string $value, bool $selected = false): string
{
    return html_tag('option', $name, [
        'value'    => $value,
        'selected' => $selected,
    ]);
}

// =============================================================================
// 4. DOM-BASED HTML SANITIZATION
// =============================================================================

const HTML_SANITIZE_HTML_NS = 'http://www.w3.org/1999/xhtml';
const HTML_SANITIZE_SVG_NS = 'http://www.w3.org/2000/svg';
const HTML_SANITIZE_MATH_NS = 'http://www.w3.org/1998/Math/MathML';

const HTML_SANITIZE_DROP_TAGS = [
    'script', 'style', 'noscript', 'template', 'title', 'head', 'meta', 'link', 'base',
    'frame', 'frameset', 'keygen', 'param', 'portal', 'fencedframe',
];

const HTML_SANITIZE_UNWRAP_TAGS = ['object', 'applet', 'embed', 'xmp', 'plaintext', 'noembed', 'noframes'];

const HTML_SANITIZE_SVG_TAGS = [
    'svg', 'a', 'altglyph', 'altglyphdef', 'altglyphitem', 'animatecolor', 'animatemotion', 'animatetransform',
    'circle', 'clippath', 'defs', 'desc', 'ellipse', 'filter', 'font', 'g', 'glyph', 'glyphref', 'hkern',
    'image', 'line', 'lineargradient', 'marker', 'mask', 'metadata', 'mpath', 'path', 'pattern', 'polygon',
    'polyline', 'radialgradient', 'rect', 'stop', 'switch', 'symbol', 'text', 'textpath', 'title', 'tref',
    'tspan', 'view', 'vkern', 'feblend', 'fecolormatrix', 'fecomponenttransfer', 'fecomposite', 'feconvolvematrix',
    'fediffuselighting', 'fedisplacementmap', 'fedistantlight', 'fedropshadow', 'feflood', 'fefunca', 'fefuncb',
    'fefuncg', 'fefuncr', 'fegaussianblur', 'feimage', 'femerge', 'femergenode', 'femorphology', 'feoffset',
    'fepointlight', 'fespecularlighting', 'fespotlight', 'fetile', 'feturbulence',
];

const HTML_SANITIZE_MATH_TAGS = [
    'math', 'menclose', 'merror', 'mfenced', 'mfrac', 'mglyph', 'mi', 'mlabeledtr', 'mmultiscripts', 'mn',
    'mo', 'mover', 'mpadded', 'mphantom', 'mroot', 'mrow', 'ms', 'mspace', 'msqrt', 'mstyle', 'msub', 'msup',
    'msubsup', 'mtable', 'mtd', 'mtext', 'mtr', 'munder', 'munderover', 'mprescripts',
];

const HTML_SANITIZE_FOREIGN_DROP_TAGS = ['foreignobject', 'annotation-xml', 'script', 'style', 'discard', 'handler'];

const HTML_SANITIZE_SVG_HTML_POINTS = ['title', 'desc'];
const HTML_SANITIZE_MATH_HTML_POINTS = ['mi', 'mn', 'mo', 'ms', 'mtext'];
const HTML_SANITIZE_MATH_HTML_EXCEPTIONS = ['mglyph', 'malignmark'];

const HTML_SANITIZE_DROP_ATTRIBUTES = ['srcdoc', 'is', 'ping', 'nonce', 'dynsrc', 'lowsrc', 'http-equiv', 'codebase', 'classid', 'archive'];

const HTML_SANITIZE_URI_ATTRIBUTES = ['href', 'src', 'xlink:href', 'action', 'formaction', 'poster', 'background', 'cite', 'longdesc', 'data', 'manifest', 'profile'];

const HTML_SANITIZE_IFRAME_ATTRIBUTES = ['src', 'width', 'height', 'title', 'loading', 'frameborder', 'allow', 'allowfullscreen', 'referrerpolicy', 'scrolling', 'style', 'class', 'id'];

/**
 * Sanitize an HTML fragment for safe rendering in feed previews.
 *
 * Parses the fragment with the native HTML5 parser and walks the resulting DOM,
 * removing dangerous elements, stripping event handlers and unsafe URIs, and
 * validating namespaces. Forbidden elements are unwrapped (their children are
 * kept) unless they carry no renderable content, so legitimate markup survives.
 * SVG and MathML are preserved through allowlists with namespace checks. The
 * result is re-parsed until stable (fixed point) to defeat mutation XSS; if it
 * does not stabilize, the original input is escaped as a safe fallback.
 *
 * @param string $html             The untrusted HTML fragment.
 * @param bool   $allowVideoEmbeds Keep <iframe> embeds from trusted video hosts
 *                                 (see video_embed_hosts()).
 * @return string The sanitized HTML.
 */
function break_annoying_html_tags(string $html, bool $allowVideoEmbeds = false): string
{
    if (trim($html) === '') {
        return $html;
    }

    $current = $html;
    for ($pass = 0; $pass < 3; $pass++) {
        $clean = html_sanitize_pass($current, $allowVideoEmbeds);
        if ($clean === null) {
            return e($html);
        }
        if ($clean === $current) {
            return $clean;
        }
        $current = $clean;
    }

    return e($html);
}

/**
 * One parse-sanitize-serialize pass over an HTML fragment.
 *
 * @param string $html             The fragment to sanitize.
 * @param bool   $allowVideoEmbeds Whether trusted video iframes are kept.
 * @return string|null The sanitized fragment, or null if parsing failed.
 */
function html_sanitize_pass(string $html, bool $allowVideoEmbeds): ?string
{
    try {
        $document = parseHtmlDocument($html);
    } catch (\Throwable) {
        return null;
    }

    $body = $document->body;
    if ($body === null) {
        return null;
    }

    html_sanitize_children($body, 'html', $allowVideoEmbeds);

    return $body->innerHTML;
}

/**
 * Iteratively sanitize the children of a node, tracking the namespace context.
 *
 * Uses an explicit stack (no recursion) so deeply nested markup cannot overflow
 * the call stack. Forbidden elements are either dropped with their content or
 * unwrapped, keeping their children in the surrounding context.
 *
 * @param \Dom\Node $parent          The node whose children are sanitized.
 * @param string    $context         Namespace context: 'html', 'svg' or 'math'.
 * @param bool      $allowVideoEmbeds Whether trusted video iframes are kept.
 */
function html_sanitize_children(\Dom\Node $parent, string $context, bool $allowVideoEmbeds): void
{
    $stack = [];
    for ($child = $parent->lastChild; $child !== null; $child = $child->previousSibling) {
        $stack[] = [$child, $context];
    }

    while ($stack !== []) {
        [$node, $ctx] = array_pop($stack);

        if ($node instanceof \Dom\Comment) {
            $node->remove();
            continue;
        }
        if ($node instanceof \Dom\Element === false) {
            continue;
        }

        $tag = strtolower($node->localName);
        $ns = $node->namespaceURI;
        $keep = false;
        $unwrap = false;
        $childContext = $ctx;

        if ($ctx === 'html') {
            if ($ns === HTML_SANITIZE_HTML_NS) {
                if (in_array($tag, HTML_SANITIZE_DROP_TAGS, true) === true) {
                    $node->remove();
                    continue;
                }
                if ($tag === 'iframe') {
                    $trusted = $allowVideoEmbeds === true
                        && $node->hasAttribute('srcdoc') === false
                        && video_embed_provider(trim($node->getAttribute('src') ?? '')) !== null;
                    if ($trusted === true) {
                        html_sanitize_iframe_attributes($node);
                        $node->textContent = '';
                    } else {
                        $unwrap = true;
                    }
                } elseif (in_array($tag, HTML_SANITIZE_UNWRAP_TAGS, true) === true) {
                    $unwrap = true;
                } else {
                    $keep = true;
                }
            } elseif ($ns === HTML_SANITIZE_SVG_NS && $tag === 'svg') {
                $keep = true;
                $childContext = 'svg';
            } elseif ($ns === HTML_SANITIZE_MATH_NS && ($tag === 'math' || in_array($tag, HTML_SANITIZE_MATH_HTML_EXCEPTIONS, true) === true)) {
                $keep = true;
                $childContext = 'math';
            } else {
                $node->remove();
                continue;
            }
        } elseif ($ctx === 'svg') {
            if ($ns !== HTML_SANITIZE_SVG_NS) {
                $node->remove();
                continue;
            }
            if (in_array($tag, HTML_SANITIZE_SVG_TAGS, true) === true) {
                $keep = true;
                $childContext = in_array($tag, HTML_SANITIZE_SVG_HTML_POINTS, true) === true ? 'html' : 'svg';
            } elseif (in_array($tag, HTML_SANITIZE_FOREIGN_DROP_TAGS, true) === true) {
                $node->remove();
                continue;
            } else {
                $unwrap = true;
            }
        } else {
            if ($ns !== HTML_SANITIZE_MATH_NS) {
                $node->remove();
                continue;
            }
            if (in_array($tag, HTML_SANITIZE_MATH_TAGS, true) === true) {
                $keep = true;
                $childContext = in_array($tag, HTML_SANITIZE_MATH_HTML_POINTS, true) === true ? 'html' : 'math';
            } elseif (in_array($tag, HTML_SANITIZE_FOREIGN_DROP_TAGS, true) === true) {
                $node->remove();
                continue;
            } else {
                $unwrap = true;
            }
        }

        if ($keep === true) {
            html_sanitize_attributes($node);
            for ($c = $node->lastChild; $c !== null; $c = $c->previousSibling) {
                $stack[] = [$c, $childContext];
            }
        } elseif ($unwrap === true) {
            for ($c = $node->lastChild; $c !== null; $c = $c->previousSibling) {
                $stack[] = [$c, $ctx];
            }
            $node->replaceWith(...$node->childNodes);
        }
    }
}

/**
 * Strip dangerous attributes from an element, validating URIs and inline CSS.
 *
 * Removes event handlers, a dangerous-attribute denylist, attributes whose value
 * contains a comment/raw-text breakout sequence, and animated hrefs. URI-bearing
 * attributes are validated through is_safe_uri(); srcset/imagesrcset candidate
 * lists are filtered per URL and rebuilt; style is run through sanitize_inline_css().
 * All other attributes (including data-* and aria-*) stay.
 *
 * @param \Dom\Element $element The element whose attributes are sanitized.
 */
function html_sanitize_attributes(\Dom\Element $element): void
{
    $remove = [];
    foreach ($element->attributes as $attr) {
        $name = strtolower($attr->name);
        $value = $attr->value;
        if (
            str_starts_with($name, 'on') === true
            || in_array($name, HTML_SANITIZE_DROP_ATTRIBUTES, true) === true
            || preg_match('#--!?>|]>|</(?:style|script|title|xmp|textarea|noscript|iframe|noembed|noframes)#i', $value) === 1
            || ($name === 'attributename' && stripos($value, 'href') !== false)
        ) {
            $remove[] = $attr->name;
            continue;
        }
        // srcset / imagesrcset hold a comma-separated candidate list, not a single
        // URI. Keep the candidates whose URL is safe, preserve order/descriptors,
        // and drop the attribute only when nothing safe remains.
        if ($name === 'srcset' || $name === 'imagesrcset') {
            $clean = html_sanitize_srcset($value);
            if ($clean === '') {
                $remove[] = $attr->name;
            } else {
                $element->setAttribute($attr->name, $clean);
            }
            continue;
        }
        if (in_array($name, HTML_SANITIZE_URI_ATTRIBUTES, true) === true) {
            if (is_safe_uri($value) === false) {
                $remove[] = $attr->name;
            }
            continue;
        }
        if ($name === 'style') {
            $element->setAttribute('style', sanitize_inline_css($value));
        }
    }
    foreach ($remove as $name) {
        $element->removeAttribute($name);
    }
}

/**
 * Restrict a trusted video iframe to a safe attribute whitelist.
 *
 * @param \Dom\Element $element The trusted iframe element.
 */
function html_sanitize_iframe_attributes(\Dom\Element $element): void
{
    $remove = [];
    foreach ($element->attributes as $attr) {
        $name = strtolower($attr->name);
        if (in_array($name, HTML_SANITIZE_IFRAME_ATTRIBUTES, true) === false) {
            $remove[] = $attr->name;
        } elseif ($name === 'style') {
            $element->setAttribute('style', sanitize_inline_css($attr->value));
        }
    }
    foreach ($remove as $name) {
        $element->removeAttribute($name);
    }
}

/**
 * Filter a srcset/imagesrcset candidate list, keeping only candidates whose URL
 * passes is_safe_uri(), and rebuild the value preserving order and descriptors.
 * Returns '' when no candidate survives (the caller then removes the attribute).
 *
 * Parsing follows the HTML "URL = run of non-whitespace" rule, so commas inside
 * data: URIs are not mistaken for candidate separators.
 *
 * @param string $value The raw srcset attribute value.
 * @return string The rebuilt value with only safe candidates, or '' if none.
 */
function html_sanitize_srcset(string $value): string
{
    $kept = [];
    $len = strlen($value);
    $i = 0;

    while ($i < $len) {
        // Skip ASCII whitespace and stray separator commas between candidates.
        while ($i < $len && (ctype_space($value[$i]) === true || $value[$i] === ',')) {
            $i++;
        }
        if ($i >= $len) {
            break;
        }

        // URL: a run of non-whitespace characters (keeps internal data: commas).
        $start = $i;
        while ($i < $len && ctype_space($value[$i]) === false) {
            $i++;
        }
        $url = substr($value, $start, $i - $start);

        $descriptor = '';
        if (str_ends_with($url, ',') === true) {
            // Bare URL immediately followed by a separator comma: no descriptor.
            $url = rtrim($url, ',');
        } else {
            // Collect descriptor tokens up to the next separator comma.
            while ($i < $len && $value[$i] !== ',') {
                if (ctype_space($value[$i]) === true) {
                    $i++;
                    continue;
                }
                $dstart = $i;
                while ($i < $len && ctype_space($value[$i]) === false && $value[$i] !== ',') {
                    $i++;
                }
                $token = substr($value, $dstart, $i - $dstart);
                // Keep a single well-formed descriptor (320w, 1.5x, 100h); drop garbage.
                if ($descriptor === '' && preg_match('/^[0-9]+(?:\.[0-9]+)?[wxh]$/', $token) === 1) {
                    $descriptor = $token;
                }
            }
        }

        if ($url !== '' && is_safe_uri($url) === true) {
            $kept[] = $descriptor === '' ? $url : $url . ' ' . $descriptor;
        }
    }

    return implode(', ', $kept);
}

// =============================================================================
// 5. ATTRIBUTE WHITELIST, URI & CSS VALIDATION, TEXT UTILITIES
// =============================================================================

/**
 * Sanitizes a DOM element by stripping all attributes except a strict whitelist.
 * This is a whitelist companion to break_annoying_html_tags() for bridges that
 * want to keep only a known set of attributes on a parsed element.
 *
 * @param \Dom\Element $element The DOM element to sanitize.
 * @param array<string, array<string>> $allowedAttributes Map of tag names to allowed attributes.
 */
function sanitize_dom_element_attributes(\Dom\Element $element, array $allowedAttributes = []): void
{
    $tagName = $element->localName;
    $allowed = $allowedAttributes[$tagName] ?? [];

    // Default safe attributes for common tags if not explicitly defined
    if ($allowed === []) {
        $allowed = match ($tagName) {
            'a' => ['href', 'title', 'rel'],
            'img' => ['src', 'alt', 'title', 'width', 'height'],
            'p', 'div', 'span', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'b', 'i', 'u', 'em', 'strong', 'br', 'ul', 'ol', 'li' => ['class', 'id', 'style'],
            default => [],
        };
    }

    $attrsToRemove = [];
    foreach ($element->attributes as $attr) {
        $attrName = strtolower($attr->name);

        // 1. Remove if not in whitelist (Explicit false comparison)
        if (in_array($attrName, $allowed, true) === false) {
            $attrsToRemove[] = $attr->name;
            continue;
        }

        // 2. URI validation for every URI-bearing attribute, not just href/src:
        // custom whitelists may allow poster/action/formaction/cite/xlink:href...
        if (in_array($attrName, HTML_SANITIZE_URI_ATTRIBUTES, true) === true) {
            if (is_safe_uri($attr->value) === false) {
                $attrsToRemove[] = $attr->name;
            }
            continue;
        }

        // 2b. srcset/imagesrcset: filter candidates like html_sanitize_attributes()
        if ($attrName === 'srcset' || $attrName === 'imagesrcset') {
            $clean = html_sanitize_srcset($attr->value);
            if ($clean === '') {
                $attrsToRemove[] = $attr->name;
            } else {
                $element->setAttribute($attr->name, $clean);
            }
            continue;
        }

        // 3. Sanitize inline CSS if style attribute is allowed
        if ($attrName === 'style') {
            $element->setAttribute('style', sanitize_inline_css($attr->value));
        }
    }

    // Apply removals using the original attribute name (case preserved for foreign content)
    foreach ($attrsToRemove as $attrName) {
        $element->removeAttribute($attrName);
    }
}

/**
 * Validates a URI scheme to prevent javascript:, data: (for non-images), etc.
 *
 * Control characters and spaces are stripped before validation so obfuscated
 * schemes such as "java&#9;script:" cannot slip through; the caller keeps the
 * original value when the URI is deemed safe.
 *
 * @param string $uri The URI to check.
 * @return bool True if the URI scheme is safe.
 */
function is_safe_uri(string $uri): bool
{
    $uri = preg_replace('/[\x00-\x20\x7F]+/', '', $uri) ?? $uri;

    // Empty, fragment-only and root-relative references are safe.
    if ($uri === '' || str_starts_with($uri, '#') === true || str_starts_with($uri, '/') === true) {
        return true;
    }

    $parsed = parse_url($uri);
    if ($parsed === false) {
        return false; // Malformed URI
    }

    $scheme = array_key_exists('scheme', $parsed) === true ? strtolower($parsed['scheme']) : '';

    // No scheme means a relative reference (e.g. "image.jpg", "../a/b", "?q=1").
    // These are safe and must NOT be stripped, otherwise every bridge emitting
    // relative href/src loses its links. Guard against scheme-like tricks: a
    // valid relative first segment cannot contain a colon.
    if ($scheme === '') {
        $firstSegment = explode('/', $uri, 2)[0];
        return str_contains($firstSegment, ':') === false;
    }

    // Allow data: ONLY for base64 raster images. SVG (scriptable) and any other
    // data: payload are rejected to avoid XSS via href/src navigation.
    if ($scheme === 'data') {
        return preg_match('/^data:image\/(?:png|jpe?g|gif|webp|avif);base64,/i', $uri) === 1;
    }

    $safeSchemes = ['http', 'https', 'mailto', 'ftp'];
    return in_array($scheme, $safeSchemes, true) === true;
}

/**
 * Sanitizes inline CSS to remove dangerous expressions, imports and loads.
 *
 * CSS comments and escapes are normalised first (browsers strip/decode them
 * before matching function names): fixed point, max 3 passes like
 * break_annoying_html_tags(); still-mutating input is dropped entirely.
 * expression()/behavior/@import/image-set/cross-fade are neutralised, and
 * url() may only carry inline base64 raster images (same policy as
 * is_safe_uri()) — remote CSS loads are tracking pixels / IP leaks.
 *
 * @param string $css The inline style attribute value.
 * @return string Sanitized CSS.
 */
function sanitize_inline_css(string $css): string
{
    for ($pass = 0; $pass < 3; $pass++) {
        $before = $css;
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $css = (string) preg_replace_callback(
            '/\\\\(?:([0-9a-fA-F]{1,6})[ \t\r\n\f]?|(.))/s',
            static function (array $m): string {
                if (($m[1]) !== '') {
                    $code = (int) hexdec($m[1]);
                    if ($code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
                        return "\u{FFFD}";
                    }
                    $char = mb_chr($code, 'UTF-8');
                    return $char === false ? "\u{FFFD}" : $char;
                }
                return $m[2] ?? '';
            },
            $css
        );
        if ($css === $before) {
            break;
        }
        if ($pass === 2) {
            // Still mutating after 3 passes: adversarial nesting, drop the style.
            return '';
        }
    }

    // Remove IE expression() hacks
    $css = (string) preg_replace('/expression\s*\(/i', 'blocked(', $css);
    // Remove behavior: url(...)
    $css = (string) preg_replace('/behavior\s*:\s*url\s*\(/i', 'blocked:', $css);
    $css = (string) preg_replace('/@import/i', 'blocked-import', $css);
    // String-form loaders (image-set("..." 1x), cross-fade) bypass url()
    // filtering entirely; sanitized feed CSS never needs them.
    $css = (string) preg_replace('/(?:image-set|cross-fade)\s*\(/i', 'blocked(', $css);
    // url() allowlist: inline base64 raster images only, everything else
    // (remote loads, javascript:, SVG data URIs) becomes about:blank.
    $css = (string) preg_replace_callback(
        '/url\s*\(([^)]*)\)/i',
        static function (array $m): string {
            $target = trim($m[1]);
            $quote = substr($target, 0, 1);
            if (($quote === '"' || $quote === "'") && strlen($target) >= 2 && str_ends_with($target, $quote) === true) {
                $target = substr($target, 1, -1);
            }
            $target = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $target);
            if (preg_match('/^data:image\/(?:png|jpe?g|gif|webp|avif);base64,/i', $target) === 1) {
                return $m[0];
            }
            return 'url("about:blank")';
        },
        $css
    );

    return trim($css);
}

/**
 * Strip invisible Unicode characters from a string.
 *
 * Space-like characters (NBSP, thin/ideographic spaces, line/paragraph
 * separators) are replaced with a regular space so adjacent words are not
 * glued together. Truly invisible characters (zero-width, bidi marks, soft
 * hyphen) and ASCII control characters are removed outright. Tabs and
 * newlines are preserved.
 *
 * @param string $text The input text.
 * @return string The cleaned text.
 */
function strip_invisible_unicode(string $text): string
{
    // Space-like -> regular space (keeps word boundaries intact).
    $spaceLike = '/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]/u';
    $cleaned = preg_replace($spaceLike, ' ', $text);
    if (is_string($cleaned) === false) {
        return $text;
    }

    // Zero-width / bidi / soft-hyphen / ASCII controls -> removed.
    $invisible = '/[\x{200B}-\x{200D}\x{FEFF}\x{00AD}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}]/u';
    $cleaned = preg_replace($invisible, '', $cleaned);
    if (is_string($cleaned) === false) {
        return $text;
    }

    return normalize_unicode($cleaned, 'NFC');
}

/**
 * Truncate an HTML string to a maximum number of visible characters without breaking tags.
 *
 * Standard mb_substr() can split HTML tags in half (e.g., leaving an unclosed <a>),
 * which breaks the layout in feed readers. This function tokenizes the HTML, counts
 * only the visible text characters, and safely closes any open tags.
 *
 * @param string $html The input HTML.
 * @param int $limit Maximum number of visible characters to keep.
 * @param string $marker Suffix appended when truncation occurs (default '...').
 * @return string The safely truncated HTML.
 */
function truncate_html_preserve_tags(string $html, int $limit, string $marker = '...'): string
{
    if ($limit <= 0 || trim($html) === '') {
        return '';
    }

    // Measure visible characters with entities decoded so "&amp;" counts as one
    // character, consistent with the entity-aware truncation below.
    $plainText = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (mb_strlen($plainText, 'UTF-8') <= $limit) {
        return $html;
    }

    // Quote-aware tag tokenizer: '>' inside a quoted attribute value is legal
    // HTML and must not split the tag (the serializer keeps it unescaped).
    $tokens = preg_split('/(<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    if ($tokens === false) {
        return $html;
    }

    $consumed = 0;
    $output = '';
    $openTags = [];
    $truncated = false;
    $voidElements = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    foreach ($tokens as $token) {
        if ($truncated === true) {
            break;
        }

        if (str_starts_with($token, '<') === true) {
            if (preg_match('/^<\s*\/\s*([a-zA-Z0-9]+)\b/u', $token, $m) === 1) {
                $tag = strtolower($m[1]);
                $output .= $token;
                for ($i = count($openTags) - 1; $i >= 0; $i--) {
                    if ($openTags[$i] === $tag) {
                        unset($openTags[$i]);
                        $openTags = array_values($openTags);
                        break;
                    }
                }
            } elseif (preg_match('/^<\s*([a-zA-Z0-9]+)\b/u', $token, $m) === 1) {
                $tag = strtolower($m[1]);
                $output .= $token;
                $isSelfClosing = in_array($tag, $voidElements, true) === true || str_ends_with(rtrim($token, '>'), '/');
                if ($isSelfClosing === false) {
                    $openTags[] = $tag;
                }
            } else {
                $output .= $token;
            }
        } else {
            // Split text into atomic units: a whole HTML entity counts as one
            // visible character, every other character as one. This prevents
            // cutting an entity in half (e.g. "&am" + marker) and keeps the
            // visible-character count consistent with the early check above.
            $units = [$token];
            if (preg_match_all('/&(?:#[0-9]+|#[xX][0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]*);|./us', $token, $m) !== false) {
                $units = $m[0];
            }
            $textLength = count($units);
            if ($consumed + $textLength <= $limit) {
                $consumed += $textLength;
                $output .= $token;
            } else {
                $remaining = $limit - $consumed;
                $cut = implode('', array_slice($units, 0, $remaining));
                $lastSpace = mb_strrpos($cut, ' ', 0, 'UTF-8');
                if ($lastSpace !== false && $lastSpace > (mb_strlen($cut, 'UTF-8') * 0.5)) {
                    $cut = mb_substr($cut, 0, $lastSpace, 'UTF-8');
                }
                $output .= rtrim($cut) . $marker;
                $truncated = true;
            }
        }
    }

    while ($openTags !== []) {
        $tag = array_pop($openTags);
        $output .= sprintf('</%s>', $tag);
    }

    return $output;
}

/**
 * Render a poll as an ASCII progress bar list.
 *
 * Generates a text-based representation of poll results using block characters,
 * which is safe and readable in RSS feed readers that do not support complex HTML.
 *
 * @param array<int, array{text: string, votes: int, percent?: float}> $options Poll options.
 * @param int $totalVoters Total number of votes. If 0, percent is calculated from sum of votes.
 * @param string $barStyle Character style for the bar ('ascii' uses [#...], 'blocks' uses Unicode blocks).
 * @return string The rendered HTML snippet containing the poll.
 */
function render_ascii_poll(array $options, int $totalVoters = 0, string $barStyle = 'ascii'): string
{
    if ($options === []) {
        return '';
    }

    if ($totalVoters === 0) {
        foreach ($options as $opt) {
            $totalVoters += $opt['votes'];
        }
    }

    $html = '<div class="rss-poll" style="font-family: monospace; line-height: 1.5;">';

    foreach ($options as $opt) {
        $text = e($opt['text']);
        $votes = $opt['votes'];

        $percent = (float) ($opt['percent'] ?? 0.0);
        if ($percent === 0.0 && $totalVoters > 0) {
            $percent = ($votes / $totalVoters) * 100.0;
        }

        $pctInt = clamp((int) round($percent), 0, 100);
        $filled = (int) round($pctInt / 5);

        if ($barStyle === 'blocks') {
            $bar = str_repeat('█', (int) round($pctInt / 10)) . str_repeat('░', 10 - (int) round($pctInt / 10));
        } else {
            $bar = '[' . str_repeat('#', $filled) . str_repeat('.', 20 - $filled) . ']';
        }

        $html .= sprintf(
            '<div style="margin: 4px 0;"><strong>%d%%</strong> %s <span style="color:#666; font-size:0.9em;">(%d)</span><br /><code>%s</code></div>',
            $pctInt,
            $text,
            $votes,
            $bar
        );
    }

    if ($totalVoters > 0) {
        $html .= sprintf('<p style="font-size: 0.85em; color: #888; margin-top: 8px;">Total voters: %d</p>', $totalVoters);
    }

    $html .= '</div>';
    return $html;
}
