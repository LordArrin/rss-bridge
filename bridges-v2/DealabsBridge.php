<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

final class DealabsBridge extends PepperBase
{
    public const NAME = 'Dealabs';
    public const URI = 'https://www.dealabs.com/';
    public const DESCRIPTION = 'Returns deals from Dealabs by keyword, group or discussion';
    public const MAINTAINER = 'No maintainer';

    protected const array LANG = [
        'bridge-uri' => self::URI,
        'bridge-name' => self::NAME,
        'context-keyword' => 'By keyword',
        'context-group' => 'By group',
        'context-talk' => 'Discussion',
        'uri-group' => 'groupe/',
        'uri-deal' => 'bons-plans/',
        'uri-merchant' => 'search/bons-plans?merchant-id=',
        'image-host' => 'https://static-pepper.dealabs.com/',
        'thread-error' => 'Could not determine the discussion ID. Check the URL you entered.',
        'group-heading-trim' => '/\s*\d+\s*bons plans.*$/iu',
        'currency' => '€',
        'price' => 'Prix',
        'shipping' => 'Livraison',
        'origin' => 'Origine',
        'discount' => 'Réduction',
        'title-keyword' => 'Search',
        'title-group' => 'Group',
        'title-talk' => 'Discussion',
        'deal-type' => 'Type de deal',
        'localdeal' => 'Deal Local',
        'context-hot' => '-hot',
        'context-new' => '-nouveaux',
    ];

    protected const array SELECTORS = [
        'cards' => 'article[id]',
        'no-results' => '#content-list h2',
        'vue-payload' => '[data-vue3]',
        'deal-link' => 'a[href*="/bons-plans/"]',
        'description' => '[class*="overflow--wrap-break"]',
        'description-inner' => 'a, div, p, span, h1, h2, h3, h4, h5, h6',
        'card-image' => 'img.thread-image',
        'card-image-fallback' => 'img[src]',
        'card-temperature' => '.cept-vote-temp, [class*="vote-temp"]',
        'comment-link' => 'a[href]',
        'comment-quote-link' => 'a[href][class*="userHtml-quote-source"]',
        'group-heading' => 'h1',
        'page-title' => 'title',
    ];

    public const PARAMETERS = [
        self::LANG['context-keyword'] => [
            'q' => [
                'name' => 'Keyword(s)',
                'type' => 'text',
                'exampleValue' => 'lampe',
                'required' => true,
            ],
            'hide_expired' => [
                'name' => 'Hide expired deals',
                'type' => 'checkbox',
                'defaultValue' => false,
            ],
            'hide_local' => [
                'name' => 'Hide local deals',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Hide deals available only in physical stores',
            ],
            'priceFrom' => [
                'name' => 'Minimum price',
                'type' => 'text',
                'title' => 'Minimum price in euros',
            ],
            'priceTo' => [
                'name' => 'Maximum price',
                'type' => 'text',
                'title' => 'Maximum price in euros',
            ],
        ],
        self::LANG['context-group'] => [
            'group' => [
                'name' => 'Group',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'abonnements-internet',
                'title' => 'Group name from the URL: the part after "https://www.dealabs.com/groupe/" and before any "?"',
            ],
            'subgroups' => [
                'name' => 'Category',
                'type' => 'text',
                'exampleValue' => '1071,1070',
                'title' => 'Category numbers from the URL after "groups=", comma-separated',
            ],
            'order' => [
                'name' => 'Sort by',
                'type' => 'list',
                'title' => 'Order of the deals in the feed',
                'values' => [
                    'Hottest first' => '-hot',
                    'Newest first' => '-nouveaux',
                ],
                'defaultValue' => '-hot',
            ],
        ],
        self::LANG['context-talk'] => [
            'url' => [
                'name' => 'Discussion URL',
                'type' => 'text',
                'required' => true,
                'title' => 'URL of the discussion to watch',
                'exampleValue' => 'https://www.dealabs.com/discussions/jeux-steam-gratuits-gleam-woobox-etc-1071415',
            ],
            'only_with_url' => [
                'name' => 'Exclude comments without URL',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Keep only comments that contain a link outside of quoted text',
            ],
        ],
        'global' => [
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'defaultValue' => 'trawl',
                'values' => [
                    'No proxy' => '',
                    'FlareSolverr' => 'flaresolverr',
                    'Trawl' => 'trawl',
                ],
                'title' => 'Dealabs is behind Cloudflare and may answer 403 to plain requests. Configure the profile on the server first',
            ],
        ],
    ];

    protected function getProxyProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['flaresolverr', 'trawl'], true) === true ? $profile : '';
    }
}
