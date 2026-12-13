<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

final class ZenlessZoneZeroBridge extends HoyoBase
{
    public const NAME = 'Zenless Zone Zero (ZZZ)';
    public const URI = 'https://zenless.hoyoverse.com/en-us/news';
    public const DESCRIPTION = 'Latest news from the Zenless Zone Zero website';
    public const MAINTAINER = 'LordArrin';

    protected const string API_URL = 'https://sg-public-api-static.hoyoverse.com/content_v2_user/app/3e9196a4b9274bd7/getContentList?iPageSize=%u&iPage=1&iChanId=288&sLangKey=%s';
    protected const string ARTICLE_URL_TEMPLATE = '/en-us/news/%u';
    protected const string BANNER_KEY = 'news-banner';

    protected function getApiUrl(int $limit, string $language): string
    {
        return sprintf(self::API_URL, $limit, $language);
    }

    protected function getArticleUrl(int $infoId): string
    {
        return sprintf(self::ARTICLE_URL_TEMPLATE, $infoId);
    }

    protected function getBannerKey(): string
    {
        return self::BANNER_KEY;
    }

    protected function processContentHtml(\Dom\Element $wrapper, string $sContent): void
    {
        $this->alignTextLeft($wrapper);
    }
}
