<?php

declare(strict_types=1);

namespace RSSBridge;

use RSSBridge\Logger\Logger;
use RSSBridge\Caches\CacheInterface;

/**
 * Factory for creating and managing bridge instances.
 *
 * This class is responsible for scanning the bridges-v2 directory, resolving
 * bridge class names from short names or FQCNs, and safely instantiating
 * bridge objects.
 *
 * It uses an isolated "sandbox" process to detect fatal compile errors
 * (like signature mismatches) before loading them into the main process,
 * preventing the entire application from crashing.
 *
 * Bridge filtering is controlled by the ENABLED_BRIDGES and DISABLED_BRIDGES
 * environment variables, parsed as comma-separated lists.
 */
final class BridgeFactory
{
    private CacheInterface $cache;
    private Logger $logger;

    /**
     * Array of all available bridge class names (FQCN).
     * Example: ['RSSBridge\Bridges\TelegramBridge', 'RSSBridge\Bridges\YoutubeBridge', ...]
     *
     * @var string[]
     */
    private array $bridgeClassNames = [];

    /**
     * Map from lowercase short name to FQCN for fast lookup.
     * Example: ['telegrambridge' => 'RSSBridge\Bridges\TelegramBridge']
     *
     * @var array<string, string>
     */
    private array $shortNameMap = [];

    /**
     * List of bridge class names that are enabled after applying filters.
     *
     * @var string[]
     */
    private array $enabledBridges = [];

    /**
     * List of enabled bridges from configuration that were not found on disk.
     *
     * @var string[]
     */
    private array $missingEnabledBridges = [];

    /**
     * Per-request memo of sandbox verdicts (L1), keyed by path + mtime + size.
     * The durable cross-worker store is APCu (L2); this array only avoids
     * repeated APCu lookups within one request and acts as a fallback when
     * APCu is unavailable. A changed file gets a new key; negative verdicts
     * expire after SANDBOX_NEGATIVE_TTL so transient failures (OOM, fork
     * pressure, sandbox timeout) do not mark a bridge broken for long.
     *
     * @var array<string, array{ok: bool, checked: int}>
     */
    private static array $sandboxCache = [];

    private const int SANDBOX_NEGATIVE_TTL = 60;
    private const int SANDBOX_POSITIVE_TTL = 86400;

    /**
     * Absolute path of the startup compile-verdict map (root-owned, read-only
     * for the FPM user). Written by docker-entrypoint.php after bridge import.
     */
    private const string VERDICTS_FILE = '/app/bridge-verdicts.json';

    /**
     * Lazily loaded, shape-validated verdict map keyed by realpath.
     *
     * @var array<string, array{ok: bool, php: int, sha256: string}>|null
     */
    private static ?array $verdicts = null;

    /**
     * Gates a bridge file before it is included in the main process.
     *
     * Production (FPM) and the CLI metadata warmup both consume the verdict
     * map produced once at container startup, so no subprocess is spawned per
     * request and exec() can stay disabled in the FPM pool. The legacy
     * isolated-sandbox path is kept only as a CLI fallback for development and
     * CI, where no startup verdict map exists. Under FPM a missing map fails
     * closed rather than silently loading an unverified bridge.
     *
     * @param string $file Absolute path to the bridge PHP file
     * @throws \Exception If the bridge is not verified
     */
    private function verifyBridgeFile(string $file): void
    {
        if (is_file(self::VERDICTS_FILE) === true) {
            $this->loadBridgeFromVerdicts($file);
            return;
        }

        if (PHP_SAPI === 'cli') {
            $this->loadBridgeInSandbox($file);
            return;
        }

        throw new \Exception('Bridge verdict map missing; startup verification did not run: ' . $file);
    }

    /**
     * Verifies a bridge against the startup verdict map.
     *
     * A bridge loads only when its file is byte-identical (sha256) to the one
     * checked at startup, under the same PHP version, with a positive verdict.
     * Any mismatch, missing entry or negative verdict fails closed: the file
     * is root-owned and cannot change at runtime, so a mismatch means tampering
     * or a stale map and the bridge must not be included.
     *
     * @param string $file Absolute path to the bridge PHP file
     * @throws \Exception If the bridge is not verified
     */
    private function loadBridgeFromVerdicts(string $file): void
    {
        $real = realpath($file);
        $path = $real !== false ? $real : $file;

        if (self::$verdicts === null) {
            self::$verdicts = self::readVerdictMap();
        }

        $entry = self::$verdicts[$path] ?? null;
        if ($entry === null) {
            throw new \Exception('Bridge not verified at container startup (restart required): ' . $file);
        }
        if ($entry['ok'] !== true) {
            throw new \Exception('Bridge failed startup compile check: ' . $file);
        }
        if ($entry['php'] !== PHP_VERSION_ID) {
            throw new \Exception('Bridge verdict PHP version mismatch (restart required): ' . $file);
        }
        $sha = hash_file('sha256', $path);
        if ($sha === false || $sha !== $entry['sha256']) {
            throw new \Exception('Bridge file changed since startup verification: ' . $file);
        }
    }

    /**
     * Reads and shape-validates the verdict map. Invalid entries are dropped,
     * so a corrupt or hostile map can only ever deny loading, never grant it.
     *
     * @return array<string, array{ok: bool, php: int, sha256: string}>
     */
    private static function readVerdictMap(): array
    {
        $raw = @file_get_contents(self::VERDICTS_FILE);
        if (is_string($raw) === false) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded) === false) {
            return [];
        }

        $map = [];
        foreach ($decoded as $path => $entry) {
            if (is_string($path) === false || is_array($entry) === false) {
                continue;
            }
            if (
                isset($entry['ok'], $entry['php'], $entry['sha256']) === true
                && is_bool($entry['ok']) === true
                && is_int($entry['php']) === true
                && is_string($entry['sha256']) === true
            ) {
                $map[$path] = ['ok' => $entry['ok'], 'php' => $entry['php'], 'sha256' => $entry['sha256']];
            }
        }
        return $map;
    }

    public function __construct(CacheInterface $cache, Logger $logger)
    {
        $this->cache = $cache;
        $this->logger = $logger;

        $this->scanBridges();
        $this->loadEnabledBridges();
    }

    /**
     * Scans the bridges-v2 directory and populates bridgeClassNames and shortNameMap.
     */
    private function scanBridges(): void
    {
        $this->bridgeClassNames = [];
        $this->shortNameMap = [];

        $v2Dir = __DIR__ . '/../bridges-v2/';
        if (is_dir($v2Dir) === false) {
            return;
        }

        $files = scandir($v2Dir);
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            if (preg_match('/^([^.]+Bridge)\.php$/U', $file, $m) !== 1) {
                continue;
            }

            $shortName = $m[1];
            $fqcn = 'RSSBridge\\Bridges\\' . $shortName;

            $this->bridgeClassNames[] = $fqcn;
            $this->shortNameMap[strtolower($shortName)] = $fqcn;
        }

        sort($this->bridgeClassNames);
    }

/**
 * Loads the list of enabled bridges from environment variables.
 *
 * Reads ENABLED_BRIDGES and DISABLED_BRIDGES (comma-separated lists).
 * The special value '*' in ENABLED_BRIDGES enables all discovered bridges.
 * Bridges listed in ENABLED_BRIDGES but not found on disk are logged
 * and stored in {@see getMissingEnabledBridges()}.
 *
 * An empty resulting set is logged as an error but does not throw, so the
 * frontpage and health endpoints stay reachable and can report the problem.
 */
    private function loadEnabledBridges(): void
    {
        $enabledRaw = getenv('ENABLED_BRIDGES');
        $disabledRaw = getenv('DISABLED_BRIDGES');

        if ($enabledRaw === false || trim($enabledRaw) === '') {
            $enabledRaw = '*';
        }

        $enabledList = $this->parseBridgeList($enabledRaw);
        $disabledList = $this->parseBridgeList($disabledRaw === false ? '' : $disabledRaw);

        $resolvedEnabled = [];

        if (in_array('*', $enabledList, true) === true) {
            $resolvedEnabled = $this->bridgeClassNames;
        } else {
            foreach ($enabledList as $bridgeName) {
                $bridgeClassName = $this->createBridgeClassName($bridgeName);
                if ($bridgeClassName !== null) {
                    $resolvedEnabled[] = $bridgeClassName;
                } else {
                    $this->missingEnabledBridges[] = $bridgeName;
                    $this->logger->info(sprintf('Bridge listed in ENABLED_BRIDGES not found: %s', $bridgeName));
                }
            }
        }

        $resolvedDisabled = [];
        foreach ($disabledList as $bridgeName) {
            $bridgeClassName = $this->createBridgeClassName($bridgeName);
            if ($bridgeClassName !== null) {
                $resolvedDisabled[] = $bridgeClassName;
            } else {
                $this->logger->info(sprintf('Bridge listed in DISABLED_BRIDGES not found (ignored): %s', $bridgeName));
            }
        }

        $this->enabledBridges = array_values(array_diff($resolvedEnabled, $resolvedDisabled));

        if ($this->enabledBridges === []) {
            $this->logger->error('No bridges are enabled after applying ENABLED_BRIDGES and DISABLED_BRIDGES filters');
        }
    }

    /**
     * Parses a comma-separated string of bridge names into an array.
     *
     * @param string $raw The raw string from environment variable
     * @return string[] Array of trimmed, non-empty strings
     */
    private function parseBridgeList(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $parts = explode(',', $raw);
        $list = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part !== '') {
                $list[] = $part;
            }
        }
        return $list;
    }

    /**
     * Creates a bridge instance by class name or short name.
     *
     * The bridge file is loaded inside an isolated subprocess (sandbox) first
     * to catch fatal compile errors like signature mismatches. Only if the
     * sandbox check passes, the file is included in the main process.
     *
     * @param string $name Bridge class name (FQCN) or short name
     *
     * @throws \Exception If the bridge cannot be found, loaded, or instantiated
     */
    public function create(string $name): BridgeAbstract
    {
        $resolved = $this->createBridgeClassName($name);
        if ($resolved === null) {
            throw new \Exception(sprintf('Bridge class not found: %s', $name));
        }

        if (class_exists($resolved, false) === false) {
            $file = $this->getBridgeFilePath($resolved);
            if ($file !== null && is_readable($file) === true) {
                $this->verifyBridgeFile($file);
                include_once $file;
            }
        }

        if (class_exists($resolved, false) === false) {
            throw new \Exception(sprintf('Bridge class does not exist after include: %s', $resolved));
        }

        try {
            $reflection = new \ReflectionClass($resolved);
            if ($reflection->isSubclassOf(BridgeAbstract::class) === false) {
                throw new \Exception(sprintf('Class %s does not extend BridgeAbstract', $resolved));
            }
            $constructor = $reflection->getConstructor();

            if ($constructor !== null && count($constructor->getParameters()) >= 2) {
                $instance = new $resolved($this->cache, $this->logger);
            } else {
                $instance = new $resolved();
            }
            assert($instance instanceof BridgeAbstract);
            return $instance;
        } catch (\Throwable $e) {
            throw new \Exception(sprintf('Cannot instantiate bridge %s: %s', $resolved, $e->getMessage()), $e->getCode(), $e);
        }
    }

/**
 * Loads a bridge file inside an isolated PHP subprocess to detect
 * fatal compile errors (e.g. signature mismatches with parent classes).
 *
 * The verdict is written to a dedicated result file, NOT parsed from stdout:
 * the new Dom\* parser and PHP 8.5 deprecations legitimately emit warnings,
 * and those must not mark an otherwise working bridge as broken.
 *
 * @param string $file Absolute path to the bridge PHP file
 *
 * @throws \Exception If the sandbox check fails
 */
    private function loadBridgeInSandbox(string $file): void
    {
        $real = realpath($file);
        $mtime = @filemtime($file);
        $size = @filesize($file);
        $cacheKey = ($real !== false ? $real : $file)
        . '|' . ($mtime === false ? 0 : $mtime)
        . '|' . ($size === false ? 0 : $size)
        . '|' . PHP_VERSION_ID;

        if (isset(self::$sandboxCache[$cacheKey]) === true) {
            $entry = self::$sandboxCache[$cacheKey];
            if ($entry['ok'] === true) {
                return;
            }
            if ((time() - $entry['checked']) < self::SANDBOX_NEGATIVE_TTL) {
                throw new \Exception('Bridge compatibility error (cached): ' . $file);
            }
        }

        // Shared verdict cache across FPM workers. APCu is container-local and
        // bound to the file identity (path + mtime + size), so a changed file
        // gets a fresh key and a container restart (new image) clears it.
        $apcuKey = 'rssbridge_sandbox_' . md5($cacheKey);
        $stored = apcu_fetch($apcuKey, $success);
        if (
                $success === true && is_array($stored) === true
                && isset($stored['ok'], $stored['checked']) === true
                && is_bool($stored['ok']) === true && is_int($stored['checked']) === true
        ) {
            $ok = $stored['ok'];
            $checked = $stored['checked'];
            self::$sandboxCache[$cacheKey] = ['ok' => $ok, 'checked' => $checked];
            if ($ok === true) {
                return;
            }
            if ((time() - $checked) < self::SANDBOX_NEGATIVE_TTL) {
                throw new \Exception('Bridge compatibility error (cached): ' . $file);
            }
        }

        $tmpBase = tempnam(sys_get_temp_dir(), 'rssbridge_sandbox_');
        if ($tmpBase === false) {
            throw new \Exception('Unable to create sandbox temp file');
        }
        $testScript = $tmpBase . '.php';
        $resultFile = $tmpBase . '.result';
        if (@rename($tmpBase, $testScript) === false) {
            @unlink($tmpBase);
            throw new \Exception('Unable to prepare sandbox script');
        }

        try {
            $vendorPath = realpath(__DIR__ . '/../vendor/autoload.php');

            $code = "<?php\n";
            $code .= "set_time_limit(30);\n";
            if ($vendorPath !== false) {
                $code .= "require '" . addslashes($vendorPath) . "';\n";
            }
            $code .= "try {\n";
            $code .= "    require '" . addslashes($file) . "';\n";
            $code .= "    \$written = file_put_contents('" . addslashes($resultFile) . "', 'SANDBOX_SUCCESS');\n";
            $code .= "    exit(\$written === false ? 3 : 0);\n";
            $code .= "} catch (\\Throwable \$e) {\n";
            $code .= "    \$written = file_put_contents('" . addslashes($resultFile) . "', 'SANDBOX_EXCEPTION: ' . \$e->getMessage());\n";
            $code .= "    exit(\$written === false ? 3 : 0);\n";
            $code .= "}\n";

            if (file_put_contents($testScript, $code) === false) {
                throw new \Exception('Unable to write sandbox script');
            }

            $phpBinary = self::getPhpCliBinary();
            $cmd = escapeshellarg($phpBinary) . ' ' . escapeshellarg($testScript) . ' 2>&1';

            $timeoutBin = is_executable('/usr/bin/timeout') === true ? '/usr/bin/timeout' : (is_executable('/bin/timeout') === true ? '/bin/timeout' : null);
            if ($timeoutBin !== null) {
                $cmd = $timeoutBin . ' 30 ' . $cmd;
            }

            $output = [];
            $returnVar = 0;

            // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found
            exec($cmd, $output, $returnVar);

            $result = is_file($resultFile) === true ? (string) file_get_contents($resultFile) : '';
            $stdout = trim(implode("\n", $output));

            if ($result === 'SANDBOX_SUCCESS' && $returnVar === 0) {
                if ($stdout !== '') {
                    $this->logger->debug(sprintf('[sandbox] %s emitted output: %s', basename($file), $stdout));
                }
                $this->rememberSandboxVerdict($cacheKey, $apcuKey, true);
                return;
            }

            if ($returnVar === 3) {
                throw new \Exception('Sandbox verdict write failed: ' . $file);
            }

            $this->rememberSandboxVerdict($cacheKey, $apcuKey, false);
            $detail = $result !== '' ? $result : ($stdout !== '' ? $stdout : 'no result (fatal compile error?)');
            throw new \Exception('Bridge compatibility error: ' . $detail);
        } finally {
            @unlink($testScript);
            @unlink($resultFile);
        }
    }

    /**
     * Stores a sandbox verdict in the per-request memo and, when available, in
     * APCu so other FPM workers skip the subprocess for an unchanged file.
     */
    private function rememberSandboxVerdict(string $cacheKey, string $apcuKey, bool $ok): void
    {
        $entry = ['ok' => $ok, 'checked' => time()];
        self::$sandboxCache[$cacheKey] = $entry;
        apcu_store($apcuKey, $entry, $ok === true ? self::SANDBOX_POSITIVE_TTL : self::SANDBOX_NEGATIVE_TTL);
    }

    /**
     * Resolves the path to the PHP CLI binary.
     *
     * When running under PHP-FPM, PHP_BINARY points to the FPM executable
     * which cannot execute scripts from the command line. This method
     * detects the FPM environment and returns the corresponding CLI
     * binary path by stripping the "-fpm" suffix.
     *
     * Falls back to the original PHP_BINARY if a CLI version cannot be found
     * or if the application is already running in CLI mode.
     *
     * @return string Absolute path to the PHP CLI executable
     */
    private static function getPhpCliBinary(): string
    {
        $binary = PHP_BINARY;
        $basename = basename($binary);

        if (str_contains($basename, 'fpm') === false) {
            return $binary;
        }

        $cliName = str_replace(['fpm-', '-fpm'], '', $basename);
        $dir = dirname($binary);
        $prefixBin = dirname($binary, 2) . '/bin';

        $candidates = [
        $prefixBin . '/' . $cliName,
        $prefixBin . '/php',
        PHP_BINDIR . '/' . $cliName,
        PHP_BINDIR . '/php',
        $dir . '/' . $cliName,
        '/usr/bin/' . $cliName,
        '/usr/local/bin/' . $cliName,
        '/usr/bin/php',
        '/usr/local/bin/php',
        ];

        foreach ($candidates as $candidate) {
            if (is_executable($candidate) === true) {
                return $candidate;
            }
        }

        return $binary;
    }

    /**
     * Resolves the filesystem path to a bridge file by its class name.
     *
     * @param string $className Full class name (FQCN)
     * @return string|null Absolute path to the file, or null if not found
     */
    private function getBridgeFilePath(string $className): ?string
    {
        $shortName = $this->getShortClassName($className);

        $v2File = __DIR__ . '/../bridges-v2/' . $shortName . '.php';
        if (file_exists($v2File) === true) {
            return $v2File;
        }

        return null;
    }

    /**
     * Checks whether a bridge is enabled in the configuration.
     *
     * @param string $bridgeName Full class name (FQCN)
     */
    public function isEnabled(string $bridgeName): bool
    {
        return in_array($bridgeName, $this->enabledBridges, true);
    }

    /**
     * Resolves a bridge class name from a short name or FQCN.
     *
     * @param string $bridgeName Any accepted bridge name format
     * @return string|null The full class name, or null if not found
     */
    public function createBridgeClassName(string $bridgeName): ?string
    {
        $name = self::normalizeBridgeName($bridgeName);
        $nameLower = strtolower($name);

        if (isset($this->shortNameMap[$nameLower]) === true) {
            return $this->shortNameMap[$nameLower];
        }

        if (class_exists($bridgeName, false) === true) {
            return $bridgeName;
        }

        return null;
    }

    /**
     * Normalizes a bridge name to its canonical short form (e.g. 'TelegramBridge').
     *
     * Strips any namespace prefix and the `.php` extension, and appends
     * the 'Bridge' suffix if it is missing.
     *
     * @param string $name Raw bridge name from input
     * @return string Canonical short name
     */
    public static function normalizeBridgeName(string $name): string
    {
        $pos = strrpos($name, '\\');
        if ($pos !== false) {
            $name = substr($name, $pos + 1);
        }

        if (preg_match('/(.+)(?:\.php)$/i', $name, $matches) === 1) {
            $name = $matches[1];
        }

        if (preg_match('/Bridge$/i', $name) === 0) {
            $name = sprintf('%sBridge', $name);
        }

        return $name;
    }

    /**
     * Extracts the short class name from a FQCN.
     *
     * Example: 'RSSBridge\Bridges\TelegramBridge' -> 'TelegramBridge'
     *
     * @param string $className Full class name
     */
    public function getShortClassName(string $className): string
    {
        $pos = strrpos($className, '\\');
        return $pos === false ? $className : substr($className, $pos + 1);
    }

    /**
     * Returns all discovered bridge class names, sorted alphabetically.
     *
     * @return string[]
     */
    public function getBridgeClassNames(): array
    {
        return $this->bridgeClassNames;
    }

    /**
     * Returns the list of bridge names from configuration that were not found
     * during the filesystem scan.
     *
     * @return string[]
     */
    public function getMissingEnabledBridges(): array
    {
        return $this->missingEnabledBridges;
    }
}
