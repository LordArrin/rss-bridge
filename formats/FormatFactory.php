<?php

declare(strict_types=1);

namespace RSSBridge\Formats;

/**
 * Factory for creating format instances.
 *
 * Maps format names to PSR-4 classes and handles both
 * built-in formats and user-provided custom formats.
 */
final class FormatFactory
{
    /**
     * Built-in format map: short name => PSR-4 class.
     *
     * @var array<string, class-string<FormatInterface>>
     */
    private const array BUILTIN_FORMATS = [
        'Atom'      => AtomFormat::class,
        'Html'      => HtmlFormat::class,
        'Json'      => JsonFormat::class,
        'Mrss'      => MrssFormat::class,
        'Plaintext' => PlaintextFormat::class,
        'Sfeed'     => SfeedFormat::class,
    ];

    /**
     * List of all available format names (built-in + custom).
     *
     * @var string[]
     */
    private array $formatNames = [];

    public function __construct()
    {
        // Start with built-in formats
        $this->formatNames = array_keys(self::BUILTIN_FORMATS);

        // Scan formats directory for any additional (custom) formats
        // that aren't in the built-in list
        $formatsDir = __DIR__;
        if (is_dir($formatsDir) === true) {
            $iterator = new \FilesystemIterator(
                $formatsDir,
                \FilesystemIterator::CURRENT_AS_FILEINFO | \FilesystemIterator::SKIP_DOTS
            );
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo === false) {
                    continue;
                }
                if ($file->isFile() === false) {
                    continue;
                }
                if ((bool) preg_match('/^([A-Z][a-zA-Z0-9]*)Format\.php$/', $file->getFilename(), $m) === true) {
                    $name = $m[1];
                    if (in_array($name, $this->formatNames, true) === false) {
                        $this->formatNames[] = $name;
                    }
                }
            }
        }

        sort($this->formatNames);
    }

    /**
     * Create a format instance by name.
     *
     * @throws \InvalidArgumentException if name is invalid or unknown
     */
    public function create(string $name): FormatInterface
    {
        if ((bool) preg_match('/^[a-zA-Z0-9-]+$/', $name) === false) {
            throw new \InvalidArgumentException(sprintf('Format name invalid: %s', $name));
        }

        $normalizedName = $this->normalizeName($name);

        if ($normalizedName === null) {
            throw new \InvalidArgumentException(sprintf('Unknown format: %s', $name));
        }

        // Try built-in formats first (PSR-4)
        if (isset(self::BUILTIN_FORMATS[$normalizedName]) === true) {
            $className = self::BUILTIN_FORMATS[$normalizedName];
            // PHPStan already knows $className is class-string<FormatInterface>,
            // so the instantiation is strictly typed. No assert needed.
            return new $className();
        }

        // Fallback: try to instantiate custom format from same namespace
        $customClassName = __NAMESPACE__ . '\\' . $normalizedName . 'Format';
        if (class_exists($customClassName) === true) {
            $instance = new $customClassName();
            if ($instance instanceof FormatInterface) {
                return $instance;
            }
        }

        throw new \InvalidArgumentException(sprintf('Unknown format: %s', $name));
    }

    /**
     * Get list of all available format names.
     *
     * @return string[]
     */
    public function getFormatNames(): array
    {
        return $this->formatNames;
    }

    /**
     * Normalize a format name to its canonical form.
     *
     * Strips 'Format' suffix and '.php' extension, then
     * matches case-insensitively against known formats.
     *
     * @return string|null The canonical name, or null if not found
     */
    private function normalizeName(string $name): ?string
    {
        // Strip .php extension
        if ((bool) preg_match('/^(.+)\.php$/i', $name, $matches) === true) {
            $name = $matches[1];
        }

        // Strip 'Format' suffix
        if ((bool) preg_match('/^(.+)Format$/i', $name, $matches) === true) {
            $name = $matches[1];
        }

        // Capitalize first letter
        $name = ucfirst(strtolower($name));

        // Case-insensitive lookup
        $nameLower = strtolower($name);
        foreach ($this->formatNames as $known) {
            if (strtolower($known) === $nameLower) {
                return $known;
            }
        }

        return null;
    }
}
