<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function urljoin;

final class AlpinePackagesBridge extends BridgeAbstract
{
    public const NAME = 'Alpine Packages';
    public const URI = 'https://pkgs.alpinelinux.org';
    public const DESCRIPTION = 'Get Alpine package versions';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const array CSS = [
        'table' => 'border-collapse: collapse; border: 1px solid #ccc;',
        'th' => 'text-align: left; padding: 5px 10px 5px 5px; border: 1px solid #ccc;',
        'td' => 'padding: 5px; border: 1px solid #ccc;',
    ];

    public const PARAMETERS = [
        '' => [
            'package' => [
                'type' => 'text',
                'name' => 'Package Name',
                'required' => true,
                'exampleValue' => 'curl',
                'title' => 'Name of the package. Use * and ? as wildcards. For example: curl-dev, curl-* or curl-???.',
            ],
            'branch' => [
                'type' => 'text',
                'name' => 'Package branch',
                'required' => true,
                'exampleValue' => 'v3.24',
                'title' => 'Name of the branch. For example: edge, v3.24, v3.23, etc.',
            ],
            'repository' => [
                'type' => 'list',
                'name' => 'Repository name',
                'values' => [
                    'All' => 'all',
                    'Community' => 'community',
                    'Main' => 'main',
                    'Testing' => 'testing',
                ],
                'defaultValue' => 'all',
            ],
            'architecture' => [
                'type' => 'list',
                'name' => 'Architecture',
                'values' => [
                    'All' => 'all',
                    'aarch64' => 'aarch64',
                    'armhf' => 'armhf',
                    'armv7' => 'armv7',
                    'loongarch64' => 'loongarch64',
                    'ppc64le' => 'ppc64le',
                    'riscv64' => 'riscv64',
                    's390x' => 's390x',
                    'x86' => 'x86',
                    'x86_64' => 'x86_64',
                ],
                'defaultValue' => 'x86_64',
            ],
        ],
    ];

    public function getURI(): string
    {
        $package = strtolower(trim((string) $this->getInput('package')));
        $branch = strtolower(trim((string) $this->getInput('branch')));

        if ($package === '' || $branch === '') {
            return parent::getURI();
        }

        $repository = strtolower((string) $this->getInput('repository'));
        $architecture = strtolower(trim((string) $this->getInput('architecture')));

        return self::URI . '/packages?name=' . urlencode($package)
            . '&branch=' . $branch
            . '&repo=' . ($repository !== 'all' ? $repository : '')
            . '&arch=' . ($architecture !== 'all' ? $architecture : '')
            . '&origin=&flagged=&maintainer=';
    }

    public function getName(): string
    {
        $package = strtolower(trim((string) $this->getInput('package')));
        if ($package === '') {
            return parent::getName();
        }

        $parts = [];

        $branch = strtolower(trim((string) $this->getInput('branch')));
        if ($branch !== '') {
            $parts[] = 'branch ' . $branch;
        }

        $repository = strtolower((string) $this->getInput('repository'));
        if ($repository !== '' && $repository !== 'all') {
            $parts[] = 'repo ' . $repository;
        }

        $architecture = strtolower(trim((string) $this->getInput('architecture')));
        if ($architecture !== '' && $architecture !== 'all') {
            $parts[] = 'arch ' . $architecture;
        }

        return $package . ' (' . implode(', ', $parts) . ') - Alpine packages';
    }

    public function collectData(): void
    {
        $dom = getSimpleHTMLDOM($this->getURI());

        $table = $dom->querySelector('table.pure-table.pure-table-striped');
        if ($table === null) {
            throwServerException('Table not found. The site layout may have changed.');
        }

        $tbody = $table->querySelector('tbody');
        if ($tbody === null) {
            throwServerException('Table body not found. The site layout may have changed.');
        }

        foreach ($tbody->querySelectorAll('tr') as $tr) {
            $data = $this->getElementData($tr);
            if ($data['package'] === '' || $data['version'] === '') {
                continue;
            }

            $item = [
                'title' => $data['package'] . '-' . $data['version'],
                'uri' => $data['package_href'],
                'uid' => $data['package'] . $data['version'] . $data['arch'] . $data['branch'] . $data['repo'],
                'author' => $data['maintainer'],
                'categories' => [
                    'arch: ' . $data['arch'],
                    'branch: ' . $data['branch'],
                    'repo: ' . $data['repo'],
                ],
                'content' => $this->generateContent($data),
            ];

            $time = strtotime($data['bdate']);
            if ($time !== false) {
                $item['timestamp'] = $time;
            }

            $this->items[] = $item;
        }

        if ($this->items === []) {
            throwServerException('No packages found. Check your input parameters or the site status.');
        }
    }

    /**
     * @param array<string, string> $data
     */
    private function generateContent(array $data): string
    {
        $rows = [
            ['Package', $data['package'], $data['package_href']],
            ['Version', $data['version'], ''],
            ['Branch', $data['branch'], ''],
            ['Repository', $data['repo'], $data['repo_href']],
            ['Architecture', $data['arch'], $data['arch_href']],
            ['Maintainer', $data['maintainer'], $data['maintainer_href']],
            ['Build Date', $data['bdate'], ''],
        ];

        $content = '<table style="' . self::CSS['table'] . '">';
        foreach ($rows as [$label, $value, $href]) {
            $content .= '<tr><th style="' . self::CSS['th'] . '">' . e($label) . '</th><td style="' . self::CSS['td'] . '">';
            $content .= $href !== '' ? '<a href="' . e($href) . '">' . e($value) . '</a>' : e($value);
            $content .= '</td></tr>';
        }

        return $content . '</table>';
    }

    /**
     * @return array<string, string>
     */
    private function getElementData(\Dom\Element $tr): array
    {
        $data = [];

        foreach (['package', 'repo', 'arch', 'maintainer'] as $class) {
            $a = $tr->querySelector('td.' . $class . ' a');
            $href = $a?->getAttribute('href') ?? '';

            $data[$class] = trim($a->textContent ?? '');
            $data[$class . '_href'] = $href !== '' ? urljoin(self::URI, $href) : '';
        }

        foreach (['branch', 'bdate'] as $class) {
            $data[$class] = trim($tr->querySelector('td.' . $class)->textContent ?? '');
        }

        $version = $tr->querySelector('td.version');
        $strong = $version?->querySelector('strong[class*="hint--right"]') ?? $version?->querySelector('strong');

        $versionText = trim($strong->textContent ?? '');
        if ($versionText === '') {
            $versionText = trim($version->textContent ?? '');
        }
        $data['version'] = $versionText;

        return $data;
    }
}
