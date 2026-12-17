<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

final class YandereBridge extends MoebooruBase
{
    public const NAME = 'Yande.re';
    public const URI = 'https://yande.re/';
    public const DESCRIPTION = 'Returns latest posts from yande.re';
    public const MAINTAINER = 'No maintainer';

    public const PARAMETERS = [
        '' => parent::PARAMETERS[''] + [
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'defaultValue' => 'direct',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                ],
                'title' => 'Server-side profile used for every request. Configure PROXY_PROFILE_CF_PROXY_URL first',
            ],
        ],
    ];

    protected static function getBaseApiUrl(): string
    {
        return 'https://yande.re/post.json';
    }

    protected static function getPostUrlTemplate(): string
    {
        return 'https://yande.re/post/show/';
    }

    protected static function getBaseCategory(): string
    {
        return 'yande.re';
    }
}
