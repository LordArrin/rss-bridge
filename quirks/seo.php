<?php

declare(strict_types=1);

/**
 * SEO metadata extraction from HTML pages.
 *
 * This file provides a single function that extracts structured metadata
 * from HTML pages for use in RSS feed items. It scans two sources:
 *
 * 1. HTML <meta> tags (Open Graph, Twitter Cards, Dublin Core, etc.)
 * 2. Embedded JSON-LD structured data (schema.org Article, Person, etc.)
 *
 * The extracted metadata is returned as an associative array suitable
 * for merging into a FeedItem.
 *
 * Loading mechanism: registered in composer.json "files" autoload,
 * so the function is available globally without any require.
 */

/**
 * Extract SEO and social media metadata from an HTML page.
 *
 * Scans the HTML for Open Graph, Twitter Cards, standard meta tags,
 * and JSON-LD structured data. Returns an associative array with
 * keys like 'title', 'author', 'timestamp', 'enclosures', etc.
 *
 * @param string|\Dom\HTMLDocument $html Raw HTML string or parsed DOM object.
 * @return array{
 *     uri?: string,
 *     title?: string,
 *     content?: string,
 *     timestamp?: int,
 *     enclosures?: array<int, string>,
 *     author?: string,
 * } Extracted metadata (only present keys are included).
 */
function html_find_seo_metadata(string|\Dom\HTMLDocument $html): array
{
    if (is_string($html) === true) {
        $html = parseHtmlDocument($html);
    }

    // Working buffer. We build the final strictly-typed array at the end
    // to satisfy PHPStan strict rules without relying on @var assertions
    // on dynamically mutated arrays.
    $item = [];

    // == First source of metadata: Meta tags ==
    static $meta_mappings = [
        'uri' => [
            'og:url',
            'twitter:url',
            'canonical',
        ],
        'title' => [
            'og:title',
            'twitter:title',
        ],
        'content' => [
            'og:description',
            'twitter:description',
            'description',
        ],
        'timestamp' => [
            'article:published_time',
            'og:article:published_time',
            'releaseDate',
            'releasedate',
            'article:modified_time',
            'og:article:modified_time',
            'lastModified',
            'lastmodified',
            'time',
        ],
        'enclosures' => [
            'og:image:secure_url',
            'og:image:url',
            'og:image',
            'twitter:image',
            'thumbnailImg',
            'thumbnailimg',
        ],
        'author' => [
            'article:author',
            'og:article:author',
            'author',
            'article:author:username',
            'profile:first_name',
            'profile:last_name',
            'article:author:first_name',
            'article:author:last_name',
            'twitter:creator',
        ],
    ];

    $author_first_name = null;
    $author_last_name = null;

    // For each Entry property, look for corresponding HTML tags using a list of candidates
    foreach ($meta_mappings as $property => $field_list) {
        foreach ($field_list as $field) {
            // Look for HTML meta tag
            if ($field === 'canonical') {
                $elements = $html->querySelectorAll('link[rel="canonical"]');
            } elseif ($field === 'time') {
                $elements = $html->querySelectorAll('time[datetime]');
            } else {
                $elements = $html->querySelectorAll("meta[property=\"$field\"], meta[name=\"$field\"]");
            }

            // Found something? Extract the value and populate Entry field
            if ($elements->length > 0) {
                // Enclosures: collect EVERY matching tag (multiple og:image),
                // not just the first; other properties keep first-match wins.
                if ($property === 'enclosures') {
                    $images = [];
                    foreach ($elements as $imageElement) {
                        $imageValue = $imageElement->getAttribute('content') ?? '';
                        if ($imageValue !== '') {
                            $images[] = $imageValue;
                        }
                    }
                    if ($images !== []) {
                        $item['enclosures'] = $images;
                        break;
                    }
                    continue;
                }
                $element = $elements->item(0);
                if ($element !== null) {
                    if ($field === 'canonical') {
                        $field_value = $element->getAttribute('href') ?? '';
                    } elseif ($field === 'time') {
                        $field_value = $element->getAttribute('datetime') ?? '';
                    } else {
                        $field_value = $element->getAttribute('content') ?? '';
                    }

                    if ($field_value !== '') {
                        if ($field === 'article:author:first_name' || $field === 'profile:first_name') {
                            $author_first_name = $field_value;
                        } elseif ($field === 'article:author:last_name' || $field === 'profile:last_name') {
                            $author_last_name = $field_value;
                        } else {
                            $item[$property] = $field_value;
                            break;
                        }
                    }
                }
            }
        }
    }

    // Populate author from first name and last name if all we have is nothing or Twitter @username
    $authorNotSet = isset($item['author']) === false;
    $authorIsTwitterHandle = (
        isset($item['author']) === true
        && is_string($item['author']) === true
        && str_starts_with($item['author'], '@') === true
    );
    $authorMissing = $authorNotSet || $authorIsTwitterHandle;
    $hasFirstName = is_string($author_first_name) === true;
    $hasLastName = is_string($author_last_name) === true;
    $hasNameParts = $hasFirstName || $hasLastName;

    if ($authorMissing === true && $hasNameParts === true) {
        $author = '';
        if (is_string($author_first_name) === true) {
            $author = $author_first_name;
        }
        if (is_string($author_last_name) === true) {
            $author = $author . ' ' . $author_last_name;
        }
        $item['author'] = trim($author);
    }

    // == Second source of metadata: Embedded JSON ==
    static $ldjson_article_types = ['webpage', 'article', 'newsarticle', 'blogposting'];
    static $ldjson_article_mappings = [
        'uri' => ['url', 'mainEntityOfPage'],
        'title' => ['headline'],
        'content' => ['description'],
        'timestamp' => ['dateModified', 'datePublished'],
        'enclosures' => ['image'],
        'author' => [['author', 'name'], ['author', '@id'], 'author'],
    ];

    $ldjson_author_types = ['person', 'organization'];
    $ldjson_author_mappings = [];
    $ldjson_author_id = null;

    $ldjson_is_of_type = function (array $json, array $allowed_types): bool {
        if (isset($json['@type']) === true) {
            $json_types = $json['@type'];
            if (is_array($json_types) === false) {
                $json_types = [$json_types];
            }
            foreach ($json_types as $item_type) {
                if (is_string($item_type) === true && in_array(strtolower($item_type), $allowed_types, true) === true) {
                    return true;
                }
            }
        }
        return false;
    };

    // Normalize a JSON-LD "image" value into a list of URL strings. Handles a
    // plain string, a list of strings, an object like {"url": "..."} /
    // {"@id": "..."}, and a list of such objects.
    $ldjson_extract_images = static function (mixed $value): array {
        if (is_string($value) === true) {
            return $value !== '' ? [$value] : [];
        }
        if (is_array($value) === false) {
            return [];
        }
        if (array_is_list($value) === false) {
            $value = [$value];
        }
        $urls = [];
        foreach ($value as $candidate) {
            if (is_string($candidate) === true && $candidate !== '') {
                $urls[] = $candidate;
            } elseif (is_array($candidate) === true) {
                foreach (['url', 'contentUrl', '@id'] as $key) {
                    if (isset($candidate[$key]) === true && is_string($candidate[$key]) === true && $candidate[$key] !== '') {
                        $urls[] = $candidate[$key];
                        break;
                    }
                }
            }
        }
        return $urls;
    };

    // type may carry parameters ("application/ld+json; charset=UTF-8"):
    // match the MIME essence, not the whole attribute value.
    $ldjson_scripts = [];
    foreach ($html->querySelectorAll('script') as $scriptNode) {
        $scriptType = strtolower(trim(explode(';', $scriptNode->getAttribute('type') ?? '')[0]));
        if ($scriptType === 'application/ld+json') {
            $ldjson_scripts[] = $scriptNode;
        }
    }
    foreach ($ldjson_scripts as $html_ldjson_node) {
        $json_raw = json_decode($html_ldjson_node->textContent ?? '', true);
        if (is_array($json_raw) === true) {
            $json_items = [$json_raw];
            if (isset($json_raw['@graph']) === true && is_array($json_raw['@graph']) === true) {
                foreach ($json_raw['@graph'] as $json_raw_sub_item) {
                    $json_items[] = $json_raw_sub_item;
                }
            }

            foreach ($json_items as $json) {
                if (is_array($json) === false) {
                    continue;
                }

                if ($ldjson_is_of_type($json, $ldjson_article_types) === true) {
                    foreach ($ldjson_article_mappings as $property => $field_list) {
                        $fieldAlreadySet = isset($item[$property]) === true;
                        $isAuthorField = $property === 'author';
                        $authorIsHandle = (
                            isset($item['author']) === true
                            && is_string($item['author']) === true
                            && str_starts_with($item['author'], '@') === true
                        );
                        $shouldSkipField = $fieldAlreadySet === true && ($isAuthorField === false || $authorIsHandle === false);

                        if ($shouldSkipField === true) {
                            continue;
                        }

                        foreach ($field_list as $field) {
                            $json_root = $json;
                            if (is_array($field) === true) {
                                $json_navigate_ok = true;
                                while (count($field) > 1) {
                                    $sub_field = array_shift($field);
                                    if (
                                        (is_string($sub_field) === true || is_int($sub_field) === true)
                                        && is_array($json_root) === true
                                        && array_key_exists($sub_field, $json_root) === true
                                    ) {
                                        $json_root = $json_root[$sub_field];
                                        if (
                                            is_array($json_root) === true
                                            && array_is_list($json_root) === true
                                            && count($json_root) >= 1
                                        ) {
                                            $json_root = $json_root[0];
                                        }
                                    } else {
                                        $json_navigate_ok = false;
                                        break;
                                    }
                                }
                                if ($json_navigate_ok === false) {
                                    continue;
                                }
                                $field = $field[0];
                            }

                            if (
                                is_array($json_root) === true
                                && array_key_exists($field, $json_root) === true
                            ) {
                                $field_value = $json_root[$field];

                                if ($property === 'enclosures') {
                                    $images = $ldjson_extract_images($field_value);
                                    if (count($images) > 0) {
                                        $item['enclosures'] = $images;
                                        break;
                                    }
                                    continue;
                                }

                                if (is_array($field_value) === true && isset($field_value[0]) === true) {
                                    $field_value = $field_value[0];
                                }

                                // A single author object (Person/Organization) -> its name.
                                if (
                                    $property === 'author'
                                    && is_array($field_value) === true
                                    && isset($field_value['name']) === true
                                    && is_string($field_value['name']) === true
                                ) {
                                    $field_value = $field_value['name'];
                                }

                                if ($property === 'timestamp' && is_int($field_value) === true) {
                                    $item['timestamp'] = $field_value;
                                    break;
                                }

                                $stringValue = is_string($field_value) === true ? $field_value : '';
                                if ($stringValue !== '') {
                                    if ($property === 'author' && $field === '@id') {
                                        $ldjson_author_id = $stringValue;
                                    } else {
                                        $item[$property] = $stringValue;
                                    }
                                    break;
                                }
                            }
                        }
                    }
                } elseif ($ldjson_is_of_type($json, $ldjson_author_types) === true) {
                    $authorId = $json['@id'] ?? null;
                    $authorName = $json['name'] ?? null;
                    if (is_string($authorId) === true && is_string($authorName) === true) {
                        $ldjson_author_mappings[$authorId] = $authorName;
                    }
                }
            }
        }
    }

    $authorStillNotSet = isset($item['author']) === false;
    $authorStillIsHandle = (
        isset($item['author']) === true
        && is_string($item['author']) === true
        && str_starts_with($item['author'], '@') === true
    );
    $authorStillMissing = $authorStillNotSet || $authorStillIsHandle;

    if (
        $authorStillMissing === true
        && $ldjson_author_id !== null
        && isset($ldjson_author_mappings[$ldjson_author_id]) === true
    ) {
        $item['author'] = $ldjson_author_mappings[$ldjson_author_id];
    }

    $result = [];

    if (isset($item['uri']) === true && is_string($item['uri']) === true) {
        $result['uri'] = $item['uri'];
    }
    if (isset($item['title']) === true && is_string($item['title']) === true) {
        $result['title'] = $item['title'];
    }
    if (isset($item['content']) === true && is_string($item['content']) === true) {
        $result['content'] = $item['content'];
    }
    if (isset($item['author']) === true && is_string($item['author']) === true) {
        $result['author'] = $item['author'];
    }
    if (isset($item['timestamp']) === true && is_int($item['timestamp']) === true) {
        $result['timestamp'] = $item['timestamp'];
    } elseif (isset($item['timestamp']) === true && is_string($item['timestamp']) === true) {
        $parsed = strtotime($item['timestamp']);
        if ($parsed !== false) {
            $result['timestamp'] = $parsed;
        }
    }

    if (isset($item['enclosures']) === true && is_array($item['enclosures']) === true) {
        $enclosures = [];
        foreach ($item['enclosures'] as $enclosure) {
            if (is_string($enclosure) === true && $enclosure !== '') {
                $enclosures[] = $enclosure;
            }
        }
        if ($enclosures !== []) {
            $result['enclosures'] = $enclosures;
        }
    }

    return $result;
}
