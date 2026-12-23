<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

final class SteamGroupAnnouncementsBridge extends FeedExpander
{
    public const NAME = 'Steam Group Announcements';
    public const URI = 'https://steamcommunity.com/';
    public const DESCRIPTION = 'Returns latest announcements from a steam group';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        [
            'g' => [
                'name' => 'Group name',
                'exampleValue' => 'freegamesfinders',
                'required' => true,
            ],
        ],
    ];

    public function collectData(): void
    {
        $group = trim((string) $this->getInput('g'));
        if ($group === '') {
            throwClientException('Group name is required.');
        }

        $uri = self::URI . 'groups/' . rawurlencode($group) . '/rss';
        $this->collectExpandableDatas($uri, 10);
    }
}
