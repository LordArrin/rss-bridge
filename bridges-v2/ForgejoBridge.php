<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

final class ForgejoBridge extends ForgejoBase
{
    public const NAME = 'Forgejo Releases';
    public const URI = 'https://forgejo.org/';
    public const DESCRIPTION = 'Returns releases with changelogs and downloads from any public Forgejo or Gitea instance (Codeberg, LibreWolf, etc.)';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 1800;

    public const PARAMETERS = [
        '' => [
            'url' => [
                'name' => 'Repository URL',
                'exampleValue' => 'https://librewolf.dev/librewolf/bsys6',
                'required' => true,
                'title' => 'Repository URL on any Forgejo/Gitea instance, with or without /releases',
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
                'title' => 'Maximum number of releases to return (max 50)',
            ],
            'include_prereleases' => [
                'name' => 'Include pre-releases',
                'type' => 'checkbox',
                'defaultValue' => true,
            ],
            'downloads_mode' => [
                'name' => 'Download links',
                'type' => 'list',
                'values' => ['Inline' => 'inline', 'Enclosures' => 'enclosures', 'Hide' => 'hide'],
                'defaultValue' => 'inline',
            ],
            'downloads_filter' => [
                'name' => 'Filter downloads',
                'type' => 'text',
                'exampleValue' => '*windows-x86_64-setup.exe, *linux-x86_64-deb.deb',
                'title' => 'Comma-separated patterns (OR). + joins with AND, * is a wildcard, -prefix excludes. Empty shows all.',
            ],
            'embed_images' => [
                'name' => 'Embed images',
                'type' => 'list',
                'values' => [
                    'Auto (follow proxy)' => 'auto',
                    'Always embed' => 'on',
                    'Never embed' => 'off',
                ],
                'defaultValue' => 'auto',
                'title' => 'Download changelog images server-side and embed them as data URIs, so readers need no direct access to the instance. Auto enables this whenever a proxy profile is selected',
            ],
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                ],
                'defaultValue' => self::DEFAULT_PROXY_PROFILE,
                'title' => 'Server-side profile used for every request. Configure PROXY_PROFILE_CF_PROXY_URL first',
            ],
        ],
    ];

    public function getIcon(): string
    {
        $repo = $this->repoFromUrl(trim((string) $this->getInput('url')));

        return $repo !== null ? $repo[0] . '/assets/img/favicon.png' : parent::getIcon();
    }

    public function getURI(): string
    {
        $repo = $this->repoFromUrl(trim((string) $this->getInput('url')));
        if ($repo !== null) {
            return sprintf('%s/%s/%s/releases', $repo[0], rawurlencode($repo[1]), rawurlencode($repo[2]));
        }

        return parent::getURI();
    }

    public function getName(): string
    {
        $repo = $this->repoFromUrl(trim((string) $this->getInput('url')));
        if ($repo !== null) {
            $host = (string) parse_url($repo[0], PHP_URL_HOST);

            return sprintf('%s/%s releases (%s)', $repo[1], $repo[2], $host);
        }

        return parent::getName();
    }

    public function collectData(): void
    {
        $repo = $this->repoFromUrl(trim((string) $this->getInput('url')));
        if ($repo === null) {
            throwClientException('Provide a valid repository URL, e.g. https://librewolf.dev/librewolf/bsys6');
        }

        [$host, $owner, $repoName] = $repo;
        $this->assertForgejoInstance($host);

        $limit = clamp((int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT), 1, self::MAX_LIMIT);
        $this->collectReleases(
            $host,
            $owner,
            $repoName,
            $limit,
            (bool) $this->getInput('include_prereleases'),
            $this->downloadsMode(),
            trim((string) $this->getInput('downloads_filter'))
        );
    }
}
