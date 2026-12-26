# Writing Bridges for LordArrin's RSS-Bridge Fork

This guide covers bridge development for this fork. It assumes familiarity with the upstream [RSS-Bridge](https://github.com/RSS-Bridge/rss-bridge) project and focuses on what differs here: PHP 8.6 with strict types, the native `\Dom\HTMLDocument` API, PSR-4 namespacing, the `quirks/` utility library, and the FreshRSS-compatible HTTP cache model.

## Guiding principles

1. **Working code comes first.** A correct, tested bridge that uses an older idiom is better than a "modern" rewrite that breaks dates, ordering, or content. Style rules exist to keep new code consistent, not to justify churning code that already works.
2. **Make minimal, targeted changes.** When updating an existing bridge, change what the task asks for and leave the rest alone. Do not rewrite a working algorithm (date parsing, HTML normalization, retry logic) just to match a convention.
3. **Three levels of "rules":**
   - **CI-enforced** — `phpcs` and PHPStan level 8 (plus custom rules). These fail the build; treat them as hard requirements.
   - **House conventions** — strong preferences for new code (see below). Legacy bridges may differ; that is fine.
   - **Judgment calls** — date parsing, HTML cleanup, catch breadth, etc. Choose what is correct for the target site and verify against real data.
4. **Verify against live data.** Selectors, date formats, and pagination differ from what you expect. Run the bridge in Docker against a real page before committing. `bin/test-bridges` only checks that bridges load, not that they parse correctly.

## Key Differences from Upstream

| Feature | Upstream RSS-Bridge | This Fork |
|---|---|---|
| PHP version | 8.2 | 8.6 |
| Strict types | Varies | Required in every file |
| HTML parser | `simple_html_dom` (embedded) | `\Dom\HTMLDocument` (PHP 8.4+) |
| HTML cleanup | Manual | `parseHtmlDocument()` helper; `tidy` only for severe cases |
| HTML escaping | `htmlspecialchars(...)` | `e()` quirks helper |
| Bridge location | `bridges/` (global namespace) | `bridges-v2/` with `RSSBridge\Bridges` namespace |
| HTML utilities | Inline in each bridge | Centralized in `quirks/` |
| Function imports | Implicit global calls | Explicit `use function` imports (convention) |
| Input access | Wrapper helpers | Direct `(int)`/`(string)`/`(bool)` casts of `getInput()` |
| Markdown | Embedded Parsedown | `markdownToHtml()` quirks helper |
| URL joining | Embedded | `urljoin()` (`busybee/urljoin`) |
| Retries / throttling | Manual `sleep()` loops | HTTP client retries + proxy backoff + cache |
| Bridge loading | Direct `include` | Sandboxed loading via `SafeBridgeLoader` |
| Configuration | INI files only | Environment variables (system) + `.bridges` (tokens) |

The legacy `bridges/` directory is not supported. All bridges live in `bridges-v2/`.

## Code Quality (CI-enforced)

Every contribution is checked by two tools. Run them from the project root before submitting:

1. **PHP_CodeSniffer** — PSR-12 plus the project's strict-typing and modernization rules.
   - Configuration: [`phpcs.xml`](https://github.com/LordArrin/rss-bridge/blob/master/phpcs.xml)
   - Check: `vendor/bin/phpcs --standard=phpcs.xml bridges-v2/YourBridge.php`
   - Auto-fix: `vendor/bin/phpcbf --standard=phpcs.xml bridges-v2/YourBridge.php`

2. **PHPStan** — static analysis at **level 8**, with `phpstan-strict-rules` and `phpstan-deprecation-rules`.
   - Configuration: [`phpstan.neon`](https://github.com/LordArrin/rss-bridge/blob/master/phpstan.neon)
   - Check: `vendor/bin/phpstan analyse bridges-v2/YourBridge.php`
   - Custom rules ship with the fork:
     - `ForbidOldDomApiRule` — rejects the legacy DOM API (`DOMDocument`, `DOMNode`, `DOMElement`, `DOMXPath`, …) in favor of `\Dom\*`.
     - `Utf8EncodingRule` — rejects files that are not valid UTF-8 (e.g. raw CP1251/CP1252 bytes) and shows the likely single-byte decoding.
     - `DomTagNameComparisonRule` (`dom.tagNameLowercaseComparison`) — flags comparisons of `\Dom\Element::$tagName` against lowercase literals (in HTML, `tagName` is UPPERCASE). Use `localName`. It exempts `FeedExpander` subclasses and files referencing `\Dom\XMLDocument`, and does not track variable indirection — when in doubt, compare `localName`.
     - `ForbidLanguageConstructsRule` (`php.forbiddenLanguageConstruct`) — rejects the `eval` and `print` language constructs (`print` → `echo`). phpcs cannot detect language constructs, so this is enforced in PHPStan.

Composer shortcuts:

```bash
composer lint        # phpcs on the whole project
composer lint:fix    # phpcbf auto-fix
composer lint:compat # PHPCompatibility
composer stan        # phpstan (level from phpstan.neon)
```

For a load-time smoke test of every registered bridge (instantiation via `SafeBridgeLoader`, reporting broken stubs), run `bin/test-bridges`. It does not fetch live data.

### What phpcs actually enforces

These are the rules that fail the build. Note that many "modern idiom" preferences (below) are **not** phpcs rules — they are conventions.

- `declare(strict_types=1)` in every file (`Generic.PHP.RequireStrictTypes`).
- Explicit comparisons: no implicit truthiness, no `==`/`!=` (`Squiz.Operators.ComparisonOperatorUsage`). The house style writes boolean results explicitly, e.g. `in_array($x, $y, true) === true`.
- Short array syntax `[]` (`Generic.Arrays.DisallowLongArraySyntax`).
- Single-quoted strings unless interpolation or escapes are needed (`Squiz.Strings.DoubleQuoteUsage`, `ContainsVar` excluded).
- One space around `.` concatenation (`Squiz.Strings.ConcatenationSpacing`).
- Max line length 240; comments are ignored, so long URLs in docblocks are fine (`Generic.Files.LineLength`).
- A forbidden-function list (`Generic.PHP.ForbiddenFunctions`), mirroring `phpcs.xml`:
  - Aliases/casts: `sizeof`→`count`, `join`→`implode`, `chop`→`rtrim`, `intval`→`(int)`, `floatval`/`doubleval`→`(float)`, `strval`→`(string)`, `is_null`→`=== null`, `is_double`→`is_float`, `is_long`/`is_integer`→`is_int`.
  - Deprecated: `strftime`/`gmstrftime`→`IntlDateFormatter::format`, `utf8_encode`/`utf8_decode`→`mb_convert_encoding`, `spl_object_hash`→`spl_object_id`, `spl_classes`, `strcoll`→`Collator::compare`, `metaphone`, and the `mb_ereg*`/`mb_split`/`mb_regex_*` family→`preg_*`.
  - Legacy helpers: `returnClientError`→`throwClientException`, `returnServerError`→`throwServerException`.
  - Debug/process: `var_dump`, `print_r`, `var_export`, `debug_print_backtrace`, `phpinfo`, `extract`, `shell_exec`, `exec`, `system`, `passthru`, `popen`, `proc_open`, `pcntl_exec`.
  - `eval` and `print` are language constructs, so phpcs cannot see them — they are rejected by the PHPStan rule `ForbidLanguageConstructsRule` (`print` → `echo`).
- Assorted hygiene: no BOM, lowercase `true`/`false`/`null` and type keywords, uppercase constants, no duplicate class names, no unconditional `if`, no useless overriding methods, no unnecessary string concatenation, cast/operator/semicolon spacing.

Things like "no `?:`", "`match` over `switch`", "ternaries on one line", and the `?->` guidance are **conventions**, not phpcs rules. PHPStan level 8 catches type errors and dead code; it does not enforce these stylistic preferences either.

### CI behavior

`.github/workflows/lint-bridges.yml` runs on pull requests touching `bridges-v2/**`, `lib/**`, `quirks/**`, `rules/**`, `phpcs.xml`, `phpstan.neon`, `phpcompatibility.xml`, `composer.json`, `composer.lock`, or the workflow itself:

- `phpcbf` auto-fixes style issues and commits them back to the PR branch (same-repo PRs; fork PRs get a read-only token, so the auto-commit is skipped).
- `phpcs` errors fail the build; warnings are reported but do not fail. Locally `composer lint` hides warnings (`--warning-severity=0`), so aim for zero warnings too.
- PHPStan level 8 runs on the changed bridge files.
- A separate job runs PHPCompatibility (`phpcompatibility.xml`) across the project, and another rejects executable PHP files in `bridges-v2/`: `git update-index --chmod=-x bridges-v2/YourBridge.php`.

### Notes for generated code

When generating or modifying a bridge, run the checks above and keep these fork-specific facts in mind:

- `getContents()` is typed `string` by default and `Response` when `$returnFull = true` (a literal). No cast or `is_string()` guard is needed in those cases.
- `foreach` over `querySelectorAll()` yields `\Dom\Element`; an extra `instanceof` guard there is semantically redundant (PHPStan may not flag it, but you can omit it).
- Use `saveHtml()`, not `saveHTML()`.
- In HTML documents `tagName` is UPPERCASE — compare via `localName`.
- The legacy `DOM*` API is rejected by a custom rule.
- Files must be valid UTF-8.

## House Conventions

These are preferences for new and updated code. They keep the codebase consistent and avoid known pitfalls. Legacy bridges may still use older patterns; there is no need to rewrite working code solely to match this table.

### Legacy → modern replacements

| Older pattern | Preferred replacement |
|---|---|
| `htmlspecialchars($s, ENT_QUOTES, 'UTF-8')` | `e($s)` |
| Manual invisible-char regex (`\x{200B}...`) | `strip_invisible_unicode($s)` |
| `strip_tags()` / regex tag removal **as a sanitizer** | DOM removal + `break_annoying_html_tags()` / `sanitize_dom_element_attributes()` |
| `html_entity_decode($node->textContent)` | Nothing — `textContent` is already decoded |
| Bare `json_decode($s)` / `json_decode($s, true)` | `Json::decode($s)` or `json_decode($s, true, 512, JSON_THROW_ON_ERROR)` |
| `new \Parsedown()` | `markdownToHtml($md, $options)` |
| Hand-rolled YouTube iframe regex / thumbnail probe | `video_embed_iframe()` / `video_embed_url()` |
| Hand-rolled ASCII poll bar | `render_ascii_poll($options, $total)` |
| Manual SPA `<script>` regex extraction | `extract_spa_json_raw()` / `extract_spa_json_variable()` / `extract_spa_json_object()` |
| Manual URL absolutization (`str_starts_with('http')`, `rtrim`/`ltrim` concat) | `urljoin($base, $href)` |
| `switch` | `match` |
| `usort` comparator with subtraction (`$b - $a`) | `<=>` spaceship |
| `reset($arr)` / `end($arr)` | `array_key_first()` / `array_key_last()` or `$arr[0]` |
| `list($a, $b) = ...` | `[$a, $b] = ...` |
| Out-parameters by reference (`&$result`) | Return an array/tuple |
| Input wrapper methods (`stringInput`, `getInputInt`, ...) | Direct `(int)`/`(string)`/`(bool)` casts of `getInput()` |
| `preg_match('//u', $s)` UTF-8 check | `mb_check_encoding($s, 'UTF-8')` |
| `@mb_convert_encoding(...)` / `@anything` | Explicit checks; charset is handled by `getSimpleHTMLDOM()` |
| `throw new \Exception(...)` / `\RuntimeException` | `throwServerException()` / `throwClientException()` / ... |
| Empty `catch (\Exception $e) {}` | Handle, log, or rethrow (see "Catch breadth" below) |
| `sleep()` / `usleep()` retry loops | Rely on HTTP client retries + proxy backoff + cache |
| `global $container` / `$container['http_client']` | Injected `$this->cache` / `$this->logger`; `getContents()` / `getProtected*()` |
| `getenv('...')` in bridge code | `CONFIGURATION` + `getOption()`; the framework reads system env |
| `uniqid()` / `rand()` as `uid` fallback | Stable natural ID (URL, platform ID) |
| `hash('sha256', $url)` as `uid` | Pass the raw ID — `FeedItem` hashes it |
| String timestamps / `timestamp + $index` hacks | Real Unix `int` timestamps; stable `usort` for ties |
| `'defaultValue' => 'checked'` / `=== 'on'` checkbox checks | `'defaultValue' => true`; `(bool) $this->getInput(...)` |
| `iterator_to_array(querySelectorAll(...))` | Direct `foreach` (NodeList is a static snapshot) |
| `parentNode` + `removeChild`/`insertBefore`/`replaceChild`/`appendChild` | `parentElement` + `remove()`/`before()`/`after()`/`replaceWith()`/`append()` |
| Manual text-node sibling skipping (`nodeType === XML_TEXT_NODE`) | `nextElementSibling` / `previousElementSibling` |
| Hand-rolled document-position machinery | `compareDocumentPosition()` |
| Sentinel-based HTML rewriting (`[[BR]]`, `[[SEP]]`) | DOM traversal/mutation, serialize once at the end |
| Positional magic indexes (`$tables[4]`, `$tds[count-1]`) | Semantic CSS selectors |
| Pairing regex-extracted hrefs with JSON items by index | Extract both from the same DOM node |
| Network calls inside `getName()`/`getURI()`/`getIcon()` | Compute in `collectData()`, store in state |
| Short ternary `?:` | `??` or an explicit `if` |
| `?->prop ?? $x` (property access) | `->prop ?? $x` |
| `->method() ?? $x` (method call on nullable) | `?->method() ?? $x` |
| Untyped `private const X = [...]` | `private const array X = [...]` |
| `align="left"`, `bgcolor`, `hspace` legacy attributes | Inline `style="..."` (feed readers strip `<style>`/classes) |
| `http://` links where HTTPS exists | `https://` |
| Unconditional `tidy` | Only when `parseHtmlDocument()` still fails |
| `C14N()` without guarding `false` | Guard the `false` return, or prefer `outerHTML`/`saveHtml()` |
| `getElementsByTagName*()` (live collection) | `querySelectorAll()` (static snapshot) |
| `nodeValue` | `textContent` |
| `nodeType` comparisons | `instanceof \Dom\Element` / `\Dom\Text` |

### Null-safe operator (`?->`)

The operator behaves differently for properties and methods:

```php
// Property access: ?? already suppresses null, so ?-> is redundant here.
$text = $node->textContent ?? '';           // preferred
$text = $node?->textContent ?? '';          // redundant ?->

// ?-> on a property WITHOUT ?? is fine — it avoids a warning when $node is null.
$author = $post->querySelector('.author-name')?->textContent;

// Method calls on nullable values: use ?->. ?? does NOT protect a method call
// from "Call to a member function on null".
$attr = $node?->getAttribute('href') ?? ''; // preferred
$attr = $node->getAttribute('href') ?? '';  // fatal if $node is null

// querySelector() returns ?\Dom\Element:
$title = $dom->querySelector('h1')->textContent ?? 'Untitled';
$href  = $link?->getAttribute('href') ?? '';
```

Rule of thumb: for a method call on a value that may be `null`, use `?->`. For property access followed by `??`, plain `->` is enough.

### Escaping and text

```php
use function e;
use function strip_invisible_unicode;

$safe = e($userInput);
$title = strip_invisible_unicode(trim($node->textContent ?? ''));
```

`e()` is `htmlspecialchars` with `ENT_QUOTES | ENT_SUBSTITUTE` and UTF-8. Prefer it over calling `htmlspecialchars` directly. Do not `html_entity_decode` a `textContent` or an already-decoded JSON value — a second pass corrupts data (`&amp;lt;` → `<`). Decoding a raw HTML fragment string (not `textContent`) is a different operation and is fine when needed.

### JSON

```php
use RSSBridge\Utils\Json;

$data = Json::decode(getContents($url));
```

`Json::decode()`/`Json::encode()` throw `\JsonException` on invalid input. If you use `json_decode` directly, pass `JSON_THROW_ON_ERROR`; a bare `json_decode` that silently returns `null` hides errors.

### URL handling

```php
use function urljoin;

$absolute = urljoin($baseUrl, $href);
```

`urljoin()` handles absolute, relative, protocol-relative, fragment, and scheme-qualified (e.g. `mailto:`) references. Skip empty strings; there is no need for `str_starts_with($href, 'http')` guards or `rtrim`/`ltrim` concatenation.

### Input access

```php
$username = (string) $this->getInput('username');
$limit = (int) ($this->getInput('limit') ?? 10);
$includeReplies = (bool) $this->getInput('include_replies');
```

`getInput()` returns `mixed|null`. Cast directly rather than writing wrapper methods. Use `??` (not `?:`) so an explicit `0` is preserved. An absent checkbox returns `false` (not `null`), so `(bool)` is always safe. Keep the code fallback consistent with the parameter's `defaultValue`.

### Control flow and comparators

```php
$label = match ($type) {
    'image' => 'Image',
    'video' => 'Video',
    default => 'Other',
};

usort($items, static fn(array $a, array $b): int => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));
```

Prefer `match` over `switch`, `<=>` over subtraction, short destructuring `[$a, $b]` over `list()`, and returned arrays over by-reference out-parameters. Keep ternaries on one line.

## Choosing the right tool (judgment calls)

Some conventions have legitimate exceptions. Pick what is correct for the site and test it.

### Date parsing

Prefer `IntlDateFormatter` / `DateTimeImmutable` for standard, locale-aware formats (ext-intl is required). **However**, ICU's locale data does not always match a site's exact format. For example, modern CLDR renders a full Russian date-time as `5 марта 2024 г. в 14:30`, while a site may emit `5 марта 2024 г., 14:30`; `IntlDateFormatter::parse()` then fails on every value. When a site uses a fixed, non-CLDR format, a small explicit parser (a regex plus a month-name map) is acceptable and often more reliable. Verify against real data, and keep a fallback (e.g. an ISO `datePublished` attribute).

### HTML normalization

Prefer DOM traversal and mutation, serializing once at the end. Regex over serialized HTML is fragile (it breaks on `>` inside attribute values, can split inline tags across block boundaries, etc.). That said, a narrow, well-tested text-normalization pass over a fragment can be the pragmatic choice when a DOM rewrite would change rendering behavior. If you keep such a pass, keep it narrow and test it against real pages. Avoid sentinel-based rewriting (`[[BR]]`, `[[SEP]]`) and positional magic indexes.

### Catch breadth

Avoid empty `catch` blocks — handle, log, or rethrow. In the main flow, catch narrowly (`\JsonException`, `\HttpException`). A broad catch (`\Throwable`) is acceptable at a **best-effort boundary** — e.g. an optional full-text fetch that should degrade to a link on any failure — provided you log and fall back gracefully rather than swallowing silently.

### Retries and throttling

The HTTP client retries transient failures (`HTTP_RETRIES`, default 2) and proxies retry internally with exponential backoff, stale-while-revalidate, and single-flight locks. Do not add `sleep()`/`usleep()` retry loops that duplicate this. If a site genuinely needs pacing beyond what the framework provides, handle it deliberately and document why.

### Other pitfalls

- No side-channel state for filtering (e.g. filling a property while rendering HTML, then filtering on it). Compute item data first, then filter.
- No network calls inside `getName()`/`getURI()`/`getIcon()`; compute in `collectData()` and store in state.
- No `global $container`, no `$container['http_client']`, no `getenv()` in bridge code; use the injected `$this->cache`/`$this->logger`, `getContents()`/`getProtected*()`, and `CONFIGURATION`/`getOption()`.
- No `@` error suppression.
- Prefer the `throw*Exception()` helpers over generic `\Exception`/`\RuntimeException` so the framework maps the correct client status.

## Available PHP Extensions

Required (composer `require`): `apcu`, `curl`, `dom`, `filter`, `iconv`, `intl`, `mbstring`, `memcached`, `sqlite3`, `tidy`, `xml`.

Optional (preinstalled in the Docker image, listed in composer `suggest`):

| Extension | Purpose | Use Case |
|---|---|---|
| `sodium` | Cryptography | HMAC signatures, API authentication |
| `msgpack` | Alternative serialization | JSON-like binary format |
| `zstd` | Compression | Compress large cached objects |
| `brotli` | Compression | Alternative compression codec |
| `gd` | Image processing | Thumbnails, image manipulation |

FFI is intentionally not built (no native-call attack surface). `igbinary` was removed — use `msgpack` for compact binary serialization.

## Minimal Bridge

```php
<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

final class ExampleBridge extends BridgeAbstract
{
    public const NAME = 'Example';
    public const URI = 'https://example.com/';
    public const DESCRIPTION = 'Returns example content';
    public const MAINTAINER = 'yourname';
    public const CACHE_TIMEOUT = 3600;

    public function collectData(): void
    {
        $dom = getSimpleHTMLDOM(self::URI);
        $title = $dom->querySelector('h1')->textContent ?? 'Untitled';

        $this->items[] = [
            'title' => $title,
            'uri' => self::URI,
            'content' => '<p>Hello, world</p>',
            'timestamp' => time(),
            'uid' => 'example-1',
        ];
    }
}
```

Save this as `bridges-v2/ExampleBridge.php` and restart the container. The bridge will appear on the main page.

## Required Constants

Every bridge should define these five constants with explicit `public` visibility:

```php
public const NAME = 'Display Name';
public const URI = 'https://example.com/';
public const DESCRIPTION = 'What this bridge does';
public const MAINTAINER = 'yourname';
public const CACHE_TIMEOUT = 3600;
```

- `NAME` — human-readable name shown on the main page.
- `URI` — canonical URL of the source site.
- `DESCRIPTION` — one-line description shown on the main page.
- `MAINTAINER` — a real GitHub username or name, used in error reports. Avoid leaving `'No maintainer'`.
- `CACHE_TIMEOUT` — default cache TTL in seconds (used as the feed `max-age` and the bridge-cache TTL).

`BridgeAbstract` provides fallbacks (`NAME`/`URI` default to `null`, `DESCRIPTION` to `'No description provided'`, `MAINTAINER` to `'No maintainer'`, `CACHE_TIMEOUT` to `3600`), but defining all five explicitly is the convention.

Private constants should be typed:

```php
private const array CSS = ['img' => 'max-width:100%'];
private const int ARTICLE_CACHE_TTL = 86400;
private const string API_BASE = 'https://api.example.com';
```

### Icons and cache timeout

- The default icon is `rtrim(URI, '/') . '/favicon.ico'`. The `ICON` constant is not read automatically — override `getIcon()` for a custom icon.
- `getCacheTimeout(): int` returns `static::CACHE_TIMEOUT`. Override it only when the TTL genuinely depends on the queried context (e.g. a daily digest vs. a live feed).

## Parameters

Define user-configurable inputs via the `PARAMETERS` constant. The first key is the context name (use `''` for a single default context):

```php
public const PARAMETERS = [
    '' => [
        'username' => [
            'name' => 'Username',
            'type' => 'text',
            'required' => true,
            'exampleValue' => 'alice',
            'title' => 'Enter the username',
            'pattern' => '[A-Za-z0-9_]+',
        ],
        'limit' => [
            'name' => 'Item limit',
            'type' => 'number',
            'defaultValue' => 10,
        ],
        'include_replies' => [
            'name' => 'Include replies',
            'type' => 'checkbox',
            'defaultValue' => true,
        ],
        'category' => [
            'name' => 'Category',
            'type' => 'list',
            'values' => [
                'All' => '',
                'Tech' => 'tech',
                'Design' => 'design',
            ],
            'defaultValue' => '',
        ],
    ],
];
```

Supported parameter types: `text` (default), `number`, `checkbox`, `list`.

> **Gotcha:** `number` is validated via `FILTER_VALIDATE_INT` — only integers are accepted. A value like `"1.5"` becomes `null`, which fails `required` and raises a `ClientException`. Use `text` and parse yourself if you need floats.

Supported parameter keys:

| Key | Applies to | Description |
|---|---|---|
| `name` | all | Label shown in the UI |
| `type` | all | `text`, `number`, `checkbox`, `list` |
| `required` | all | Reject empty input |
| `defaultValue` | all | Prefilled value |
| `exampleValue` | all | Placeholder shown in the UI |
| `title` | all | Tooltip text |
| `pattern` | `text` | Regex **without delimiters**; validated as `/^pattern$/`, invalid input becomes `null` |
| `values` | `list` | `'Label' => 'value'` map; nested arrays create option groups |

`BridgeAbstract` ships a ready-made limit parameter definition you can reuse:

```php
'limit' => self::LIMIT,
```

Access parameter values inside `collectData()` with direct casts (see House Conventions). Keep the code fallback consistent with `defaultValue` — if the parameter declares `defaultValue => 10`, the `??` fallback should also be `10`.

For `list` parameters, `$this->getKey('category')` returns the display label (array key) of the selected value, or `null` when nothing is selected.

### Checkboxes

An absent checkbox is stored as `false` (not `null`); `defaultValue` only controls the initial form state. Use `'defaultValue' => true` (the legacy string `'checked'` still renders but is deprecated) and read with `(bool) $this->getInput(...)`. Avoid `=== 'on'` or `=== true || === 'on'` checks.

### Multiple Contexts

A bridge may define several contexts, each with its own parameter set. The user picks one context on the main page:

```php
public const PARAMETERS = [
    'By user' => [
        'username' => ['name' => 'Username', 'required' => true],
    ],
    'By tag' => [
        'tag' => ['name' => 'Tag name', 'required' => true],
    ],
    'global' => [
        'limit' => ['name' => 'Limit', 'type' => 'number', 'defaultValue' => 20],
    ],
];
```

Parameters under the `'global'` context are appended to every other context. Use `$this->queriedContext` to detect which context the user selected.

### detectParameters

The upstream `?action=detect` endpoint does not exist in this fork's action router, and `detectParameters()` is not called by the framework. Do not add it to new bridges. If you maintain an existing implementation for forward-compatibility, use the canonical signature `public function detectParameters(string $url): ?array` and keep it side-effect-free (no network, no state mutation).

## Configuration (Secrets)

For API tokens, cookies, and other sensitive values, define them in `CONFIGURATION` and set the actual values in `/config/.bridges`:

```php
public const CONFIGURATION = [
    'api_token' => ['required' => true],
    'session_cookie' => ['required' => false],
];
```

In `/config/.bridges` (mounted volume):

```ini
[ExampleBridge]
api_token = "your-token-here"
session_cookie = "abc123"
```

The container copies `/config/.bridges` to `/app/.bridges` at startup with correct permissions for PHP-FPM. Default values are provided in `.bridges.default` (baked into the image).

Access values in the bridge:

```php
$token = $this->getOption('api_token');
$cookie = $this->getOption('session_cookie');
```

`Configuration` lowercases section and key names and coerces the strings `true`/`false`/`null`/`yes`/`no`/`on`/`off` to their PHP counterparts, but **numbers remain strings** — cast with `(int)` / `(float)` when needed.

If a required option is missing, `loadConfiguration()` throws before `collectData()` runs. Options may also declare a `defaultValue`.

## Fetching and Parsing HTML

Use `getSimpleHTMLDOM()` for one-off HTML fetching. It returns a native `\Dom\HTMLDocument`, handles charset automatically (Content-Type charset, BOM, UTF-8 detection), and throws if the response is empty:

```php
$dom = getSimpleHTMLDOM('https://example.com/posts');
$dom = getSimpleHTMLDOM($url, $headers, $curlOptions);
```

There is no need to hand-roll charset conversion (`@mb_convert_encoding(..., 'windows-1251')`); `getSimpleHTMLDOM()` handles it. If you parse a raw string yourself, pass an encoding hint: `parseHtmlDocument($html, $encoding)`.

When you need the raw HTTP response (for JSON APIs, binary data, or custom parsing), use `getContents()`:

```php
$html = getContents($url);
$json = getContents($url, ['Accept: application/json']);
$response = getContents($url, [], [], true);
```

Headers accept both a list of strings (`['Accept: application/json']`) and an associative map (`['Accept' => 'application/json']`).

> **PHPStan note:** `getContents()` has a conditional return type: `string` by default, `RSSBridge\Http\Response` when the fourth argument `$returnFull` is `true`. With a literal argument PHPStan resolves the type, so no cast or `is_string()` guard is needed. If `$returnFull` is a variable, narrow explicitly. With `$returnFull = true` the result is a `Response` (no `__toString()`); read the body via `getBody()`:
>
> ```php
> $html = getContents($url);
>
> $response = getContents($url, [], [], true);
> $html = $response->getBody();
> ```

`RSSBridge\Http\Response` API (final class, no `__toString()`): `getBody(): string`, `getCode(): int`, `getStatusLine(): string`, `getHeader(string $name, bool $all = false): string|array|null`, `getHeaders(): array`, `withBody(string $body): self`, `withHeader(string $name, string $value): self`, `withoutHeader(string $name): self`.

### How getContents() Caching Works

Responses are cached for up to **24 hours** (86400 seconds) of *storage horizon*, but freshness is computed per RFC 9111 and is almost never that long:

- **Storage horizon** (86400 s) caps how long the response body is kept in the cache backend, regardless of freshness directives.
- **Freshness** (how long a cached response can be served without revalidation) is computed in this order:
  1. `s-maxage` if present (overrides `max-age`).
  2. `max-age`.
  3. `Expires` header.
  4. Heuristic: 10% of `(Date − Last-Modified)`, clamped to **[60, 86400]** seconds.
  5. A floor of **60 seconds** when no validator is present.
- Successful responses are served with `public, max-age=<full TTL>, stale-while-revalidate=max(120, TTL/4)` and an RFC-9111 `Age` header (current-age model, verified against FreshRSS 1.30.4).
- `no-store` and `private` both forbid storage and delete any already-stored entry for that key. `no-cache` is stored but revalidated on every use.
- `must-revalidate` while fresh is RFC-compliant. The fork's deliberate divergence is **stale-first serving**: on a transient upstream failure a stale body is served even though `must-revalidate` forbids stale reuse (RFC 9111 §4.2.4).
- Cached responses are revalidated with `ETag` (`If-None-Match`) and `Last-Modified` (`If-Modified-Since`).
- The cache key is a hash of **(url, POST body, headers, identity-curl-options)** — specifically `UA`, `Cookie`, `Cookiefile`, `Referer`, `CUSTOMREQUEST`, `POST`, `HTTPHEADER`, and `PROXY`.
- Non-2xx responses (except redirects and 304) throw `HttpException::fromResponse()`; Cloudflare challenge pages are detected and thrown as `CloudFlareException`.
- A 304 without any stored response is retried once without validators; a second 304 raises `HttpException` with status 502.
- Global settings apply via environment variables: `HTTP_TIMEOUT` (60 s default), `HTTP_RETRIES` (2 default; `0` disables retries), `HTTP_MAX_FILESIZE` (40 MB default — set by `.env.default`, not hardcoded in `HttpClient`).
- **SSRF protection is on by default** (`HTTP_SSRF_CHECK=true`): requests to internal/reserved IP ranges are blocked, with DNS pinning against rebinding.

For sitemaps there is a dedicated helper returning a list of `{loc, lastmod, changefreq, priority}` entries (values are nullable), plus a key per sitemap-news namespace prefix (default `news`):

```php
$urls = get_sitemap('https://example.com/sitemap.xml');
```

### Caching HTML Manually

`getSimpleHTMLDOMCached()` does not exist in this fork. For longer-lived caching (e.g. full article pages), use the bridge-level cache helpers with an `is_string()` guard (`loadCacheValue()` returns `mixed`):

```php
$cacheKey = 'article_' . md5($articleUrl);
$cachedHtml = $this->loadCacheValue($cacheKey);

if (is_string($cachedHtml) === false || $cachedHtml === '') {
    $articleDom = getSimpleHTMLDOM($articleUrl);
    $cachedHtml = $articleDom->saveHtml();
    $this->saveCacheValue($cacheKey, $cachedHtml, 86400);
}

$dom = parseHtmlDocument($cachedHtml);
```

`loadCacheValue(string $key, mixed $default = null)` accepts a default; `saveCacheValue(string $key, mixed $value, int $ttl = 86400)`. Narrow `mixed` with `is_string()`/`is_array()` before use.

If you only need a fragment (e.g. a `<div>` from a larger page), use `parseHtmlFragment()` instead — it tolerates unbalanced wrappers better than `parseHtmlDocument()`:

```php
$fragment = parseHtmlFragment($html);
if ($fragment === null) {
    return '';
}

$body = $fragment->querySelector('body');
if ($body === null) {
    return '';
}

foreach ($body->querySelectorAll('img[src]') as $img) { ... }
$clean = $body->innerHTML;
```

`parseHtmlFragment(string $html, string $wrapperId = 'rss-bridge-temp-wrapper'): ?\Dom\HTMLDocument` returns `null` for empty input or parse failure. Access the fragment root via `$fragment->querySelector('body')` with a null check; do not reference the internal wrapper id. Note: `Dom\HTMLDocument::$body` is nullable (`?DomHTMLElement`), so direct access without a null check may fail PHPStan level 8.

### Parsing XML and Atom Feeds

Use `\Dom\XMLDocument` for XML. Restore the previous libxml state in `finally` and catch parse failures (the new DOM API throws on fatal errors):

```php
$feedXml = getContents(self::URI . 'atom.xml');
if ($feedXml === '') {
    throwServerException('Failed to fetch Atom feed');
}

$previous = libxml_use_internal_errors(true);
try {
    $xml = \Dom\XMLDocument::createFromString($feedXml, LIBXML_NOERROR | LIBXML_NOWARNING);
} catch (\Throwable $e) {
    throwServerException('Failed to parse Atom feed: ' . $e->getMessage());
} finally {
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
}

foreach ($xml->querySelectorAll('entry') as $entry) {
    // ...
}
```

For HTML, use the `parseHtmlDocument()` helper instead — it handles malformed markup, control characters and invalid UTF-8, and restores the libxml state. Note: `\Dom\HTMLDocument::createFromString()` accepts `LIBXML_NOERROR` but **rejects** `LIBXML_NOWARNING`.

If your goal is to *expand* an existing feed, prefer `FeedExpander` instead of manual XML parsing.

### Selectors

`\Dom\HTMLDocument` uses standard CSS selectors:

```php
$title = $dom->querySelector('h1.title');
$author = $dom->querySelector('article .author a');

foreach ($dom->querySelectorAll('article.post') as $post) {
    // ...
}
```

> **PHPStan note:** `foreach` over `querySelectorAll()` yields items already typed `\Dom\Element` — call Element methods directly. An extra `instanceof \Dom\Element` guard inside such a loop is semantically redundant (with `treatPhpDocTypesAsCertain: false` PHPStan may not flag it, but you can omit it). Narrow when using `->item($i)` (returns `?\Dom\Node`) or when nodes pass through `mixed` containers:
>
> ```php
> foreach ($node->querySelectorAll('p, div') as $element) {
>     $style = $element->getAttribute('style') ?? '';
> }
>
> $first = $node->querySelectorAll('p')->item(0);
> if ($first instanceof \Dom\Element === true) {
>     $style = $first->getAttribute('style') ?? '';
> }
> ```
>
> `querySelector()` (singular) returns `?\Dom\Element` and needs only a null check (or `?->`).

`querySelectorAll()` returns a **static** `\Dom\NodeList` snapshot — it is safe to remove/replace nodes during `foreach`, and `iterator_to_array()` is unnecessary there. `\Dom\NodeList` also supports `->length` and `->item(0)`. By contrast, `childNodes` and `children` are **live**; if you must mutate while iterating them, snapshot with `iterator_to_array()` or loop via `firstChild`/`firstElementChild`. (So `iterator_to_array()` is fine on live collections — the convention only discourages it on the already-static `querySelectorAll()`.)

### Accessing Data

| Property / Method | Available on | Type | Description |
|---|---|---|---|
| `$node->textContent` | `\Dom\Node` | `?string` | Plain text, HTML stripped (already entity-decoded) |
| `$node->innerHTML` | `\Dom\Element` | `string` | Inner HTML |
| `$node->outerHTML` | `\Dom\Element` | `string` | Element with its inner HTML (preserves attribute order) |
| `$node->C14N()` | `\Dom\Node` | `string\|false` | Canonical serialization (may reorder attributes; guard `false`) |
| `$node->getAttribute('href')` | `\Dom\Element` | `?string` | Attribute value |
| `$node->tagName` | `\Dom\Element` | `string` | Tag name (**UPPERCASE** in HTML; original case in XML) |
| `$node->localName` | `\Dom\Element` | `string` | Tag name (always **lowercase**, preferred for comparisons) |
| `$node->parentElement` | `\Dom\Node` | `?\Dom\Element` | Parent element |
| `$node->childNodes` | `\Dom\Node` | `\Dom\NodeList` | Children (live) |

To serialize a single element use `$node->outerHTML` or `$node->C14N()` (guard `false`). For the whole document use `$dom->saveHtml()`; for a single node use `$dom->saveHtml($node)`.

For optional elements, use `?->` when calling methods, and `->prop ?? $x` for properties:

```php
$author = $post->querySelector('.author-name')?->textContent;
$date = $post->querySelector('time')?->getAttribute('datetime');
```

### Mutating the Tree

Use the modern DOM mutation API rather than the legacy `parentNode` + `removeChild`/`insertBefore`/`replaceChild`/`appendChild` style:

```php
foreach ($node->querySelectorAll('script, style, .ads') as $junk) {
    $junk->remove();
}

$img->replaceWith($link);
$parent->append($newNode);
$node->before($separator);
$node->after($footer);
```

| Legacy | Modern |
|---|---|
| `$node->parentNode->removeChild($node)` | `$node->remove()` |
| `$parent->replaceChild($new, $old)` | `$old->replaceWith($new)` |
| `$parent->insertBefore($new, $ref)` | `$ref->before($new)` |
| `$parent->appendChild($new)` | `$parent->append($new)` |
| `$node->parentNode` | `$node->parentElement` |
| manual text-node sibling skipping | `$node->nextElementSibling` / `previousElementSibling` |
| `$node->nodeType === XML_TEXT_NODE` | `$node instanceof \Dom\Text` |

Element-only navigation: `parentElement`, `children`, `firstElementChild`, `lastElementChild`, `nextElementSibling`, `previousElementSibling`. Relationship checks: `contains()`, `isSameNode()`.

### Traversing the Tree

In PHP 8.4+ `\Dom\HTMLDocument`, `tagName` is **UPPERCASE** for HTML documents, so comparing it to a lowercase string always fails. Use `localName` (the `DomTagNameComparisonRule` enforces this):

```php
$current = $node;
while ($current !== null) {
    if ($current->localName === 'article') {
        break;
    }
    $current = $current->parentElement;
}
```

To compare document order, use the native API instead of hand-rolled position/weight machinery:

```php
$pos = $heading->compareDocumentPosition($table);
if (($pos & \Dom\Node::DOCUMENT_POSITION_FOLLOWING) !== 0) {
    // $table comes after $heading in document order
}
```

## HTML Cleanup with Tidy

The native parser is forgiving, and `parseHtmlDocument()` additionally strips control characters and repairs invalid UTF-8. Reach for `tidy` only when a site is so malformed that the native parser still fails:

```php
$html = getContents($url);
$tidy = new \tidy();
$tidy->parseString($html, [
    'clean' => true,
    'output-xhtml' => true,
    'wrap' => 0,
    'drop-empty-elements' => false,
], 'utf8');
$tidy->cleanRepair();

$dom = parseHtmlDocument((string) $tidy);
```

There is no `tidy_html()` helper in this fork — use the `\tidy` class directly. Avoid running `tidy` unconditionally; it adds ~5-10ms per request.

## Utility Functions (`quirks/`)

The `quirks/` directory contains battle-tested helpers, loaded globally via Composer `files` autoload. House style imports each function explicitly with `use function` (they still resolve to the global namespace):

```php
use function e;
use function urljoin;
use function strip_invisible_unicode;
use function break_annoying_html_tags;
```

### HTML Generation & Sanitization (`quirks/html.php`)

```php
$safe = e($userInput);
$trusted = raw($safeHtml);
$short = truncate($longText, 200, '...');

$div = html_tag('div', 'Hello', ['class' => 'greeting']);
$input = html_input(['type' => 'text', 'name' => 'q', 'value' => 'search']);
$option = html_option('United States', 'us', true);

$clean = break_annoying_html_tags($html);
$preview = break_annoying_html_tags($html, true);

sanitize_dom_element_attributes($element, ['a' => ['href', 'title']]);

$ok = is_safe_uri($uri);
$css = sanitize_inline_css($rawCss);
$cleanText = strip_invisible_unicode($rawText);
$summary = truncate_html_preserve_tags($articleHtml, 250, '...');
$pollHtml = render_ascii_poll($pollOptions, $totalVoters, 'ascii');
```

- `e()` — `htmlspecialchars` with `ENT_QUOTES | ENT_SUBSTITUTE`, UTF-8.
- `raw()` — semantic no-op marker for already-safe HTML.
- `break_annoying_html_tags($html, $allowVideoEmbeds = false)` — neutralizes dangerous tags, strips `on*` handlers and `javascript:` URLs; pass `true` to keep trusted video iframes.
- `sanitize_dom_element_attributes($element, $allowedAttributes = [])` — DOM-level whitelist sanitization with URI/CSS validation.
- `is_safe_uri()` — allows http/https/mailto/ftp, anchors/relative; `data:` only for base64 raster images (SVG rejected).
- `strip_invisible_unicode()` — replaces space-like invisibles with a space, removes zero-width/bidi/control chars, NFC-normalizes.
- `truncate_html_preserve_tags()` — truncates to visible characters without breaking tags.
- `render_ascii_poll(array $options, int $totalVoters = 0, string $barStyle = 'ascii')` — ASCII (`[#...]`) or Unicode-block (`█░`) poll bars.
- `srcset`/`imagesrcset` candidate lists are filtered per URL through `is_safe_uri()`, keeping safe candidates with their order and descriptors.

`html_tag()` only allows these attributes: `type`, `id`, `name`, `value`, `placeholder`, `title`, `pattern`, `class`, `for`, `oncontextmenu`, `data-for`, `formtarget`, `tabindex`, `role`, `aria-label` (string), and `checked`, `required`, `selected` (boolean). Anything else throws. Never pass untrusted input into `oncontextmenu`.

### String Extraction (`quirks/extract.php`)

```php
$data = extractFromDelimiters($html, 'window.data = ', ';');
if ($data === false) {
    $data = '';
}

$clean = stripWithDelimiters($html, '<script>', '</script>');
$clean = stripRecursiveHTMLSection($html, 'div', '<div class="ads">');
$imageUrl = extract_css_background_image($element->getAttribute('style') ?? '');

$raw = extract_spa_json_raw($html, 'ytInitialData');
$arr = extract_spa_json_variable($html, 'ytInitialData');
$obj = extract_spa_json_object($html, 'ytInitialData');
```

- `extractFromDelimiters()` returns `string|false` (`false` = start not found; `''` = start found, end missing). Guard before string functions.
- `extract_css_background_image()` returns `?string`.
- The three SPA helpers share one O(n) brace scanner that ignores braces inside JSON strings:
  - `extract_spa_json_raw(string $html, string $variableName): ?string` — raw JSON substring.
  - `extract_spa_json_variable(...): ?array` — decoded associative array.
  - `extract_spa_json_object(...): ?object` — decoded `stdClass` for `->` navigation.

For SPA sites (YouTube, Twitter, Boosty, etc.), prefer the `extract_spa_json_*` helpers over parsing `<script>` tags with regex. For CSS-heavy layouts, prefer `extract_css_background_image()` over a brittle `url(...)` regex.

### Srcset Parsing (`quirks/srcset.php`)

```php
$entries = parseSrcset('image-320w.jpg 320w, image-1024w.jpg 1024w');
$largest = parseSrcsetLargestImageUrl($srcset);
```

### JSON Path Traversal (`quirks/json_path.php`)

```php
$title = read_json_path($data, 'response', 'items', '0', 'title');
```

Path segments are strings — use `'0'`, not `0`, for numeric indexes.

### SEO Metadata (`quirks/seo.php`)

Extract Open Graph, Twitter Cards, and JSON-LD metadata. Accepts a raw HTML string **or** a parsed `\Dom\HTMLDocument`:

```php
$metadata = html_find_seo_metadata($html);
```

Returns an array containing **only the keys that were found**, among: `uri`, `title`, `content`, `timestamp` (int), `enclosures` (list of strings), `author`.

### Media Processing (`quirks/media.php`)

```php
$html = markdownToHtml($markdown, ['breaksEnabled' => true]);
$embed = handleYoutube('https://www.youtube.com/watch?v=dQw4w9WgXcQ');
$richText = render_draftjs_to_html($draftJsonString);
```

- `markdownToHtml(string $string, array $config = [])` — supported options: `breaksEnabled`, `markupEscaped`, `urlsLinked`; an unknown option throws `\InvalidArgumentException`. It does **not** enable Parsedown safe mode — sanitize the output with `break_annoying_html_tags()` if the markdown is untrusted. Prefer it over instantiating `\Parsedown` directly.
- `handleYoutube()` — legacy wrapper around `video_embed_youtube()`; iframe vs. thumbnail is controlled by `[youtube] iframe/nocookie` in `.bridges`. Returns `''` if no valid video ID.
- `render_draftjs_to_html()` — renders Draft.js/React editor payloads (Boosty, Medium) with UTF-16LE offset ranges and surrogate-pair handling; returns escaped plain text on parse failure.

### Video Embeds (`quirks/video_embed.php`)

Single source of truth for video players. The HTML sanitizer keeps an `<iframe>` only for a trusted provider (`video_embed_provider()`) with `srcdoc` absent.

| Function | Returns | Purpose |
|---|---|---|
| `video_embed_iframe(string $url, array $options = [])` | `string` | Ready `<iframe>`, or `''` if unsupported |
| `video_embed_url(string $url, array $options = [])` | `?string` | Player URL, or `null` |
| `video_embed_provider(string $url)` | `?string` | Provider key or `null` |
| `video_embed_host(string $url)` | `string` | Lowercased host, `''` otherwise |
| `video_embed_hosts()` | `list<string>` | All trusted hosts |
| `is_allowed_video_embed(string $attributes)` | `bool` | Iframe attribute check (sanitizer) |
| `video_embed_youtube_id(string $text)` | `?string` | 11-char YouTube ID |
| `video_embed_youtube(string $text, bool $useIframe = false, bool $useNocookie = false)` | `string` | Legacy renderer |

```php
$player = video_embed_iframe('https://vk.com/video-124242569_456239659');
$player = video_embed_iframe('https://www.youtube.com/watch?v=dQw4w9WgXcQ', ['nocookie' => true]);

if ($player !== '') {
    $item['content'] = $text . $player;
}
```

**Supported providers:** `youtube`, `vk`, `rutube`, `vimeo`, `dzen`, `ok`, `coub`, `twitch`.

**Options:** `width` (640, clamped 1–3840), `height` (360, clamped 1–2160), `title` ('Video player'), `lazy` (true), `nocookie` (false, YouTube), `parent` (DOMAIN env, Twitch — required).

Always check the return value: `video_embed_iframe()` returns `''` and `video_embed_url()` returns `null` for unsupported URLs. Prefer these helpers over hand-rolled YouTube iframe regexes or thumbnail-availability probes (`CURLOPT_RANGE`); for images, `media_embed_url_to_data_uri()` is available.

**Interaction with the HTML preview:** `break_annoying_html_tags($html, true)` keeps `<iframe>` only when `video_embed_provider()` matches the `src` host (exact/subdomain match, http(s)/protocol-relative scheme) and `srcdoc` is absent. (`is_allowed_video_embed()` is an equivalent standalone helper for checking an iframe attribute string.) Atom/MRSS/JSON never call the sanitizer.

**Adding a provider:** add hosts to `VIDEO_EMBED_PROVIDERS`, write `video_embed_<name>_url(): ?string`, add a `match` arm in `video_embed_url()`.

### Text Filtering (`quirks/filter.php`)

```php
$rules = 'Семь*, -*Земля*';

if ($filter === '' || matches_keyword_rules($itemTitle, $filter) === true) {
    // Keep the item
}
```

Syntax: commas = OR, `+` = AND, `*` = wildcard glob, leading `-` = exclusion (checked first), `\` escapes the next character. Case-insensitive; whitespace collapsed. Empty haystack or empty rules never match.

Lower-level helpers: `matches_keyword_rule()`, `matches_keyword_pattern()`, `split_keyword_rules()`, `keyword_normalize_text()`.

Delegate keyword filtering to `matches_keyword_rules()`. A literal plus must be escaped as `\+`.

### Binary Embedding (`quirks/media_embed.php`)

```php
$dataUri = media_embed_url_to_data_uri(
    $imageUrl,
    $this->cache,
    604800,
    media_embed_parse_size('2m'),
    null,
    $this->logger,
    1,
    []
);

$media = media_embed_fetch_binary($url);
$mime = media_embed_mime_from_url($url);
$bytes = media_embed_parse_size('1.5MB');
```

`media_embed_url_to_data_uri()` returns the data URI, or the **original URL** as fallback on fetch failure or size overflow. Second parameter is `?CacheInterface`; `media_embed_fetch_binary()` returns `array{body: string, type: string}|null`.

SVG is never inlined as a `data:` URI (it is scriptable): a fetched SVG falls back to the original URL, and `is_safe_uri()` / `FeedItem::setEnclosures()` reject `data:image/svg+xml` downstream.

## Working with JSON APIs

For JSON-based sites, skip HTML entirely. Import `Json` explicitly:

```php
use RSSBridge\Utils\Json;
```

```php
public function collectData(): void
{
    $url = 'https://api.example.com/posts';
    $data = Json::decode(getContents($url, ['Accept: application/json']));

    if (is_array($data) === false || isset($data['items']) === false || is_array($data['items']) === false) {
        throwServerException('Invalid JSON response');
    }

    foreach ($data['items'] as $entry) {
        if (is_array($entry) === false) {
            continue;
        }

        $item = ['title' => 'Untitled', 'uri' => self::URI, 'content' => ''];

        if (isset($entry['title']) === true && is_string($entry['title']) === true) {
            $item['title'] = $entry['title'];
        }
        if (isset($entry['url']) === true && is_string($entry['url']) === true) {
            $item['uri'] = $entry['url'];
        }
        if (isset($entry['body']) === true && is_string($entry['body']) === true) {
            $item['content'] = $entry['body'];
        }
        if (isset($entry['date']) === true && is_string($entry['date']) === true) {
            $timestamp = strtotime($entry['date']);
            if ($timestamp !== false) {
                $item['timestamp'] = $timestamp;
            }
        }

        $this->items[] = $item;
    }
}
```

- `Json::decode(string $json, bool $assoc = true): mixed` and `Json::encode(mixed $value, bool $pretty = true, bool $asciiSafe = false): string` throw `\JsonException`.
- An equally valid pattern: `json_decode(getContents($url, $headers), true, 512, JSON_THROW_ON_ERROR)`.
- For deeply nested payloads, combine with `read_json_path()`.

## APCu In-Memory Cache

```php
$config = apcu_fetch($cacheKey, $success);
if ($success === false) {
    $config = $this->fetchConfigFromAPI();
    apcu_store($cacheKey, $config, 300);
}
```

- **APCu**: in-memory, local to the container, ~1 µs access, lost on restart. Use for hot, rarely-changing data.
- **Memcached (`CACHE_TYPE=memcached`)**: default `CACHE_MEMCACHED_TYPE=internal` (unix-socket under S6, not shared/persistent). Use `external` with `CACHE_MEMCACHED_HOST`/`PORT` for a shared instance. Pick a backend via `CACHE_TYPE` (`memcached`, `sqlite`, `file`, `array`, `null`); there is no automatic fallback chain.

## Advanced Compression with Zstd

The bridge cache is JSON-based and corrupts raw binary, so store compressed payloads **base64-encoded**:

```php
$cached = $this->loadCacheValue($cacheKey);
$html = '';
if (is_string($cached) === true && $cached !== '') {
    $compressed = base64_decode($cached, true);
    if ($compressed !== false) {
        $uncompressed = zstd_uncompress($compressed);
        $html = is_string($uncompressed) ? $uncompressed : '';
    }
}
if ($html === '') {
    $html = getContents($url);
    $compressed = zstd_compress($html, 3);
    if ($compressed !== false) {
        $this->saveCacheValue($cacheKey, base64_encode($compressed), 86400);
    }
}
```

Levels 1–22; 3–5 is optimal. Use for full HTML pages (>50KB), large JSON responses, and binary data. Always `base64_decode($s, true)` (strict).

## Error Handling

All exception classes and helper functions live in the **global namespace** (`lib/exceptions.php`) — no imports needed:

| Class | Extends | Default code |
|---|---|---|
| `HttpException` | `\Exception` | — (carries `?Response $response` and `?int $retryAfter`) |
| `CloudFlareException` (final) | `HttpException` | — |
| `ClientException` | `HttpException` | 400 |
| `ServerException` | `HttpException` | 500 |
| `RateLimitException` | `ClientException` | 429 |
| `ServiceUnavailableException` | `ServerException` | 503 (`retryAfter` default 600) |

Use the helper functions inside `collectData()` (all return `never`):

```php
throwClientException('Invalid user ID');
throwServerException('Failed to fetch data from API');
throwRateLimitException('API rate limit exceeded');
throwServiceUnavailableException('Upstream temporarily unavailable');
throw new \HttpException('Not Found', 404);
```

Guidelines:
- Prefer the `throw*Exception()` helpers over generic `\Exception`/`\RuntimeException` so the framework maps the correct client status.
- Avoid empty `catch` blocks; catch narrowly in the main flow, handle/log/rethrow (see "Catch breadth" above).
- Do not add `sleep()`/`usleep()` retry loops; the HTTP client and proxies already retry with backoff and stale-while-revalidate.

`getContents()` throws `HttpException::fromResponse()` automatically on non-2xx; Cloudflare pages raise `CloudFlareException`. `Retry-After` is parsed into `HttpException::$retryAfter` and used only to size the server-side backoff window (floored 120 s, capped 3600 s) — never forwarded to the client.

### What the client actually sees

| Bridge exception / condition | HTTP status to client |
|---|---|
| `ClientException` (most 4xx) | **passthrough** |
| `RateLimitException`, `CloudFlareException`, `ServiceUnavailableException`, unhandled upstream 429 | **502** (stale-first applies) |
| 408 / 504 / cURL errno 28 (timeout) | **504** |
| Other 5xx (`ServerException`, `HttpException` ≥ 500) | **502** |
| Bridge instantiation failure (broken stub) | **500** + backoff 600 s |

Only `MaintenanceMiddleware` may raise a true 503 to the client.

### Stale-first serving

When a bridge call fails temporarily **and a stale cached response exists**, the framework serves the stale body with HTTP 200, `public, max-age≥60, must-revalidate`, and `x-feed-stale: 1` **regardless of `ERROR_OUTPUT`**. Constant 4xx responses are negatively cached for 60–180 s.

## Feed Item Structure

Every item must include at least `title`, `uri`, and `content`:

```php
$this->items[] = [
    'title' => 'Item Title',
    'uri' => 'https://example.com/post/123',
    'content' => '<p>HTML body</p>',
    'timestamp' => 1700000000,
    'author' => 'Alice',
    'uid' => 'unique-id',
    'categories' => ['news', 'tech'],
    'enclosures' => ['https://example.com/image.jpg'],
];
```

Rules:
- `timestamp` must be a real Unix **int**. Do not emit string timestamps, and do not add an index/offset to force ordering — use a stable `usort` with `<=>` for ties.
- `uid` must be a **stable natural identifier** (URL, platform ID). No `uniqid()`/`rand()` fallbacks, and no need to pre-hash with `md5`/`sha1`/`sha256` — `FeedItem` hashes it.
- Emit `https://` links where available; use inline `style="..."` rather than legacy `align`/`bgcolor`/`hspace` attributes (feed readers strip `<style>` blocks and classes).

### The `uid` chain

1. If the bridge supplies a `uid`, `FeedItem::setUid()` **sha1-hashes it** unless it is already a 40-character hex string.
2. In `AtomFormat`, the entry ID is `urn:sha1:<uid>` if set; otherwise the `uri`; last resort `urn:sha1:<sha1(title . content)>`.
3. RSS/MRSS use similar deterministic fallbacks.

Custom keys beyond the documented set are stored in a `misc` bag and round-trip via `toArray()`. `AtomFormat` additionally supports a single podcast-style `enclosure` (`url`, `length`, `type`).

### Enclosures and data: URIs

`FeedItem::setEnclosures()` accepts a flat list of URL strings. `data:` URIs are accepted **only** for base64 raster images (png/jpeg/gif/webp/avif) under `FeedItem::MAX_DATA_URI_LENGTH` (2 MiB of base64 text ≈ 1.5 MiB of binary); anything else is silently dropped.

## Caching

Two layers coexist:

### Upstream HTTP cache (`getContents()`)

Stored automatically for up to 86400 s storage horizon, freshness per RFC 9111 (see above). The cache key incorporates URL, POST body, headers, and identity curl options.

### Bridge-level cache (`loadCacheValue` / `saveCacheValue`)

```php
$cacheKey = 'example_' . md5($url);
$cached = $this->loadCacheValue($cacheKey);

if (is_array($cached) === true) {
    // narrow mixed before use
}

$this->saveCacheValue($cacheKey, $processedData, 3600);
```

Keys are auto-prefixed with the bridge short name. Values must be JSON-serializable (scalars/arrays; `Response` only as the top-level value). Raw binary must be base64-encoded first.

The feed `max-age` and bridge-cache TTL are driven by `CACHE_TIMEOUT`, applied unconditionally by `DisplayAction`. `?_cache_timeout=<seconds>` overrides only when `CACHE_CUSTOM_TIMEOUT=true`, clamped to 86400; `_cache_timeout=0` bypasses cache for one request; `CACHE_TIMEOUT=0` disables caching.

Alternatively, access the cache backend and logger directly:

```php
if ($this->cache !== null) {
    $this->cache->set($cacheKey, $data, $ttl);
}
if ($this->logger !== null) {
    $this->logger->warning('Upstream returned unexpected payload');
}
```

Both are injected by `BridgeFactory`. Do not define your own constructor unless you forward `($cache, $logger)` to `parent::__construct()`.

## Proxy Profiles

For Cloudflare-protected sites or sites requiring specific IPs:

```php
$html = getProtectedContents($url, 'flaresolverr');
$dom = getProtectedSimpleHTMLDOM($url, 'tgws');

$binary = getProtectedBinary($url, 'direct');
if ($binary !== null) {
    $bytes = $binary['body'];
    $mime = $binary['type'];
}
```

All three accept an optional third parameter `array $options = []`.

**Options** (passed to the proxy):

| Key | Default | Applies to | Notes |
|---|---|---|---|
| `cache_ttl` | 3600 (HTML) / 86400 (binary) | all | Proxy-level cache TTL |
| `use_cache` | true | all | Disable to force a fresh fetch |
| `cookies` | `[]` | all | List of `{name, value, domain}`; merged with any `Cookie` header into a single credential set |
| `headers` | `[]` | all | Extra request headers; a `Cookie` header is folded into `cookies` (structured entries win on name conflicts) |
| `session_id` | — | Trawl/FlareSolverr | Reuse a proxy session |
| `max_tier` | 4 | Trawl | Escalation tier cap |
| `timeout` | proxy default | Trawl/Direct/CF | Max scrape timeout (ms) for Trawl; curl timeout for Direct/CF; ignored by FlareSolverr HTML and TgWS |

**Credential channels.** `cookies` and a `Cookie` header in `headers` are equivalent inputs: pick either one. curl-based profiles (`direct`, `cf`, `tgws`, and the Trawl/FlareSolverr binary paths) send exactly one merged `Cookie` header, filtered by the domain of the current URL (including redirect hops). Browser-based profiles (`trawl`, `flaresolverr` HTML) inject the merged set into the browser cookie jar, because their upstream APIs do not accept arbitrary request headers. Trawl still strips `Authorization`, `User-Agent`, `Host`, `Content-Length` and `sec-*` from forwarded headers — the scraper owns its fingerprint.

**Failure behavior:** an unconfigured profile makes `getProtectedContents()`/`getProtectedSimpleHTMLDOM()` throw `ServerException` (mapped to **502**, see the error table). A network/fetch failure throws `ServiceUnavailableException` (→ 502). **`getProtectedBinary()` returns `null` on failure** (it logs a warning) — it does not throw. Proxies already retry internally with exponential backoff, stale-while-revalidate, and single-flight locks; do not add manual retry/sleep loops in bridges. Trawl binary fetch requires the forward proxy (`PROXY_PROFILE_TRAWL_USE_FORWARD_PROXY=true`).

### Configuring Proxy Profiles

Proxy profiles are configured via environment variables (processed by `/bin/load-env`). The profile name defines the proxy type (`flaresolverr` → `FlareSolverrProxy`).

**Available types:** `direct` (curl-impersonate, always available), `tgws` (SOCKS5 for Telegram), `flaresolverr` (Cloudflare bypass), `trawl` (advanced scraping with CAPTCHA solving).

```bash
PROXY_PROFILE_FLARESOLVERR_URL=http://flaresolverr:8191
PROXY_PROFILE_FLARESOLVERR_SESSION_NAME=rss_bridge_session

PROXY_PROFILE_TRAWL_URL=http://trawl:8191
PROXY_PROFILE_TRAWL_TIMEOUT=180000
PROXY_PROFILE_TRAWL_TWOCAPTCHA_API_KEY=your_key_here
PROXY_PROFILE_TRAWL_USE_FORWARD_PROXY=true
PROXY_PROFILE_TRAWL_FORWARD_PROXY_PORT=8192

PROXY_PROFILE_TGWS_SOCKS_URL=socks5h://user:pass@192.168.1.1:14444
PROXY_PROFILE_TGWS_CONNECT_TIMEOUT=5
PROXY_PROFILE_TGWS_REQUEST_TIMEOUT=20
PROXY_PROFILE_TGWS_RETRIES=1
PROXY_PROFILE_TGWS_BUDGET_SECONDS=45
PROXY_PROFILE_TGWS_FALLBACK_DIRECT=true

PROXY_PROFILE_CF_PROXY_URL=socks5h://warp:1080
PROXY_PROFILE_CF_CONNECT_TIMEOUT=5
PROXY_PROFILE_CF_REQUEST_TIMEOUT=30
PROXY_PROFILE_CF_FALLBACK_DIRECT=false
```

The system falls back to `DirectProxy` when using `safeFromProfile()`.

## Relative URLs

Use `urljoin()` from `busybee/urljoin`, imported explicitly:

```php
use function urljoin;

$absolute = urljoin('https://example.com/posts/', '/img/photo.jpg');
```

For processing many URLs inside a document, combine selectors with `urljoin()`:

```php
$dom = getSimpleHTMLDOM($articleUrl);
foreach ($dom->querySelectorAll('img[src]') as $img) {
    $src = $img->getAttribute('src') ?? '';
    if ($src !== '') {
        $img->setAttribute('src', urljoin($articleUrl, $src));
    }
}
$html = $dom->saveHtml();
```

`urljoin()` already handles absolute and protocol-relative references; only skip empty strings.

## Expanding Existing Feeds (FeedExpander)

If a site already publishes an RSS/Atom feed and you only need to enrich its items, extend `RSSBridge\FeedExpander`:

```php
<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

final class MyBlogExpanderBridge extends FeedExpander
{
    public const NAME = 'My Blog (expanded)';
    public const URI = 'https://blog.example.com/';
    public const DESCRIPTION = 'Full-text version of the official feed';
    public const MAINTAINER = 'yourname';
    public const CACHE_TIMEOUT = 3600;

    public function collectData(): void
    {
        $this->collectExpandableDatas(self::URI . 'feed.xml', 10);
    }

    protected function parseItem(array $item): array
    {
        $uri = (string) ($item['uri'] ?? '');
        if ($uri === '') {
            return $item;
        }
        $dom = getSimpleHTMLDOM($uri);
        $article = $dom->querySelector('article');
        if ($article !== null) {
            $item['content'] = $article->innerHTML;
        }
        return $item;
    }
}
```

- `collectExpandableDatas(string $url, int $maxItems = -1, array $headers = []): void` fetches and parses the feed (`-1` = up to 999 items). It sends an `Accept` header for RSS/Atom, producing a separate upstream-cache entry.
- `parseItem(array $item): array|false` is called per item; return `false` or `[]` to drop it. An override that never drops items may narrow the return type to `array`.
- `getName()`, `getURI()`, `getIcon()` are taken from the parsed feed.
- Custom keys survive the `misc` bag round-trip.

## Namespaced Core Classes

Core classes live in the `RSSBridge` namespace tree. Import them explicitly:

```php
use RSSBridge\BridgeAbstract;
use RSSBridge\FeedExpander;
use RSSBridge\Configuration;
use RSSBridge\Paths;
use RSSBridge\Utils\Json;
use RSSBridge\Utils\Url;
use RSSBridge\Http\Response;
use RSSBridge\Caches\CacheInterface;
use RSSBridge\Logger\Logger;
use RSSBridge\GithubClient;
use RSSBridge\VKClient;
```

`GithubClient` and `VKClient` are shared API clients in the classmap — reuse them instead of re-implementing GitHub/VK API logic.

**Exceptions are the opposite:** `HttpException`, `ClientException`, `ServerException`, `RateLimitException`, `ServiceUnavailableException`, `CloudFlareException` and the `throw*Exception()` helpers are in the **global namespace** — do not import them. The same applies to `getContents()`, `getSimpleHTMLDOM()`, `getProtected*()`, `get_sitemap()`, `parseHtmlDocument()`, `parseHtmlFragment()`, and all `quirks/` functions (though quirks are imported via `use function` per house style).

`RSSBridge\FeedItem` and `RSSBridge\FeedParser` are framework internals — bridges work with plain arrays and `FeedExpander`.

> **Custom-base-class note.** The Docker image runs Composer with `--classmap-authoritative`. Built-in abstract bases (`GelbooruBase`, `HoyoBase`, etc.) are in the classmap; a base class dropped into `/config/bridges-v2/` at runtime is not, and its subclasses register as `BrokenBridgeStub`. For shared logic, use a separate non-bridge file (no `*Bridge.php` suffix) under `bridges-v2/` loaded via `BridgeFactory`'s direct `require`, or inherit only from `BridgeAbstract`/`FeedExpander`/built-in bases.

## Running Quality Checks

Run these in a development checkout (`composer install` pulls the dev tools):

```bash
vendor/bin/phpcs --standard=phpcs.xml bridges-v2/YourBridge.php
vendor/bin/phpcbf --standard=phpcs.xml bridges-v2/YourBridge.php
vendor/bin/phpstan analyse bridges-v2/YourBridge.php

Or composer lint, composer lint:fix, composer stan.

(!) Not available in the runtime container. The image bakes vendor with composer install --no-dev, so phpcs/phpstan are not shipped — docker exec rss-bridge php /app/vendor/bin/phpcs … will fail. Run lint and static analysis in a dev checkout (or the builder stage). The container exposes PHP as php (there is no php86 binary) and is meant for running the app, not linting.

```

Or `composer lint`, `composer lint:fix`, `composer stan`. From inside the Docker container (PHP exposed as `php86`):

```bash
docker exec rss-bridge php /app/vendor/bin/phpcs --standard=phpcs.xml bridges-v2/YourBridge.php
```

## Testing Your Bridge

1. Place the file in `bridges-v2/` (the only directory `BridgeFactory` scans, non-recursively), named `*Bridge.php`. For Docker, drop it into `/config/bridges-v2/`; the entrypoint copies it at startup.
2. Enable via `ENABLED_BRIDGES` / `DISABLED_BRIDGES` env vars (`ENABLED_BRIDGES=*` enables all, the default). `.bridges` holds tokens only, not enablement.
3. To test without rebuilding, bind-mount the file:

   ```yaml
   volumes:
     - /home/user/rssbridge/config:/config
     - ./MyBridge.php:/app/bridges-v2/MyBridge.php
   ```

4. `docker restart rss-bridge`.
5. Open `http://localhost:3000/`, find the bridge, fill parameters, click **Generate feed**.
6. Inspect the feed.

If loading fails: `docker logs rss-bridge | grep -i "YourBridge"`.

Bridges load in two stages: `BridgeFactory::loadBridgeInSandbox()` runs each file in an isolated PHP CLI subprocess (30 s timeout, verdict written to a file, memoized in APCu keyed by path+mtime+size); `SafeBridgeLoader` wraps instantiation and returns a `BrokenBridgeStub` on any `Throwable`. This protects loading only — runtime fatals inside `collectData()` still crash unless handled.

Ensure the file is not executable in git:

```bash
git update-index --chmod=-x bridges-v2/YourBridge.php
```

## Performance Optimization Tips

1. **Efficient serialization** — `msgpack_pack()` + base64 before `saveCacheValue()`.
2. **Compress large objects** — `zstd_compress($html, 3)` + base64 for >50KB payloads.
3. **APCu for hot data** — use the `$success` flag.
4. **Clean malformed HTML** — `parseHtmlDocument()`; `tidy` only for severe cases.
5. **Batch API requests** — parallel/batch endpoints when available.
6. **Appropriate TTLs** — static 24-48 h, frequent 15-60 min, real-time 1-5 min.
7. **No sleep-based throttling** — rely on the HTTP cache, client retries, and proxy backoff.

## Checklist Before Committing

- [ ] File in `bridges-v2/`, named `*Bridge.php`, not executable in git, valid UTF-8
- [ ] `declare(strict_types=1)`, `namespace RSSBridge\Bridges;`, concrete bridge `final`
- [ ] All five required constants with `public const`; real `MAINTAINER`
- [ ] Private constants typed (`private const array ...`)
- [ ] Explicit `use function` imports for quirks and `urljoin`
- [ ] No legacy `DOM*`/`simple_html_dom`; compare tags via `localName`, not `tagName`
- [ ] Modern DOM mutation (`remove()`/`replaceWith()`/`append()`/`parentElement`); no `iterator_to_array(querySelectorAll(...))`
- [ ] `e()` instead of `htmlspecialchars`; no `html_entity_decode` on `textContent`/JSON; no `strip_tags` as a sanitizer
- [ ] `Json::decode`/`JSON_THROW_ON_ERROR`; no bare `json_decode`
- [ ] `urljoin()` for relative URLs; `markdownToHtml()` instead of `new \Parsedown`
- [ ] `video_embed_*` for players; `render_ascii_poll()` for polls; `strip_invisible_unicode()` for invisible chars
- [ ] `extract_spa_json_*` for SPA payloads; `match` instead of `switch`; `<=>` comparators
- [ ] Direct `getInput()` casts; checkbox `(bool)`; `defaultValue` consistent with code fallback
- [ ] `throw*Exception()` helpers; no empty catch; no `sleep()`/retry loops
- [ ] No `global $container`, no `getenv()`, no `@`, no network in `getName()`/`getURI()`/`getIcon()`
- [ ] Stable `uid` (no `uniqid`/pre-hash); int `timestamp` (no index hacks)
- [ ] `getContents()` typed correctly; `getProtectedBinary()` null-checked
- [ ] `loadCacheValue()` mixed narrowed; binary base64-wrapped; `Response` top-level only
- [ ] No `?:`; `->prop ?? $x` for properties; `?->method() ?? $x` for methods on nullable
- [ ] `phpcs` and PHPStan level 8 (all custom rules) pass
- [ ] Tested with real data in Docker; enabled via `ENABLED_BRIDGES`

## Full Reference Example

```php
<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function html_find_seo_metadata;
use function strip_invisible_unicode;
use function truncate_html_preserve_tags;
use function urljoin;

final class BlogBridge extends BridgeAbstract
{
    public const NAME = 'Example Blog';
    public const URI = 'https://blog.example.com/';
    public const DESCRIPTION = 'Latest posts from Example Blog';
    public const MAINTAINER = 'yourname';
    public const CACHE_TIMEOUT = 1800;

    private const int ARTICLE_CACHE_TTL = 86400;

    public const PARAMETERS = [
        '' => [
            'category' => [
                'name' => 'Category',
                'type' => 'list',
                'values' => [
                    'All' => '',
                    'Tech' => 'tech',
                    'Design' => 'design',
                ],
                'defaultValue' => '',
            ],
            'limit' => [
                'name' => 'Posts per feed',
                'type' => 'number',
                'defaultValue' => 20,
            ],
        ],
    ];

    public function collectData(): void
    {
        $category = (string) $this->getInput('category');
        $limit = (int) ($this->getInput('limit') ?? 20);

        $url = $category !== '' ? self::URI . 'category/' . rawurlencode($category) . '/' : self::URI;

        $html = getContents($url);
        if ($html === '') {
            throwServerException('Empty response from ' . $url);
        }

        $dom = parseHtmlDocument($html);

        $count = 0;
        foreach ($dom->querySelectorAll('article.post') as $post) {
            if ($count >= $limit) {
                break;
            }

            $link = $post->querySelector('a.post-title');
            if ($link === null) {
                continue;
            }

            $uri = $link->getAttribute('href');
            $title = strip_invisible_unicode(trim($link->textContent ?? ''));
            if ($uri === null || $uri === '') {
                continue;
            }

            $articleUrl = urljoin(self::URI, $uri);

            $cacheKey = 'article_' . md5($articleUrl);
            $articleHtml = $this->loadCacheValue($cacheKey);
            if (is_string($articleHtml) === false || $articleHtml === '') {
                $articleDom = getSimpleHTMLDOM($articleUrl);
                $articleHtml = $articleDom->querySelector('.entry-content')->innerHTML ?? '';
                $articleHtml = break_annoying_html_tags($articleHtml);
                $this->saveCacheValue($cacheKey, $articleHtml, self::ARTICLE_CACHE_TTL);
            }

            $metadata = html_find_seo_metadata($articleHtml);

            $dateStr = $post->querySelector('time')?->getAttribute('datetime');
            $timestamp = $dateStr !== null ? strtotime($dateStr) : false;

            $authorName = $post->querySelector('.author-name')?->textContent;
            $author = $authorName !== null && trim($authorName) !== '' ? trim($authorName) : (string) ($metadata['author'] ?? '');

            $this->items[] = [
                'title' => $title,
                'uri' => $articleUrl,
                'content' => $articleHtml !== '' ? $articleHtml : truncate_html_preserve_tags($metadata['content'] ?? '', 300),
                'timestamp' => $timestamp !== false ? $timestamp : (int) ($metadata['timestamp'] ?? time()),
                'author' => $author !== '' ? $author : null,
                'uid' => $articleUrl,
                'enclosures' => $metadata['enclosures'] ?? [],
            ];

            $count++;
        }

        if ($this->items === []) {
            throwServerException('No posts found. The site may have changed its layout.');
        }
    }
}
