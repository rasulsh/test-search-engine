<?php

declare(strict_types=1);

namespace App;

/**
 * The owner's category priority factors (M50): `<paths.storage>/category_priority.json`, a JSON object
 * from category id to factor, `{"12": 1.25, "40": 0.8}`. Only the panel's category priority page writes
 * it; a category not listed is 1.0 (only factors other than 1.0 are stored). The Ranker multiplies a
 * candidate's score by the largest factor among its categories, after the relevance floor.
 *
 * Saved like {@see SettingsStore}: an exclusive lock, a refused save when the file changed since the form
 * loaded it (a stale version hash), the previous content kept as a timestamped backup (the newest
 * `admin.settings_backups` stay) and an atomic replace. A missing, corrupt or invalid file is no factor at
 * all for the search (never an error) and is reported on the page.
 */
final class CategoryPriority
{
    public const FILE = 'category_priority.json';
    public const MIN = 0.5;
    public const MAX = 3.0;
    public const STEP = 0.05;
    /** A file larger than this is not ours (some thousand categories fit in a few dozen KB). */
    private const MAX_BYTES = 1048576;
    private const LOCK = '.category_priority.lock';
    private const BACKUPS = 'backups';
    private const BACKUP_PATTERN = '/^category_priority-\d{8}-\d{6}-\d{6}\.json$/';

    private readonly string $dir;

    public function __construct(private readonly string $file, private readonly int $keepBackups = 20)
    {
        if ($file === '' || $file[0] !== '/') {
            throw new SettingsStoreException('io', 'the category priority path must be a non-empty absolute path');
        }
        $this->dir = dirname($file);
    }

    /** @param array<string, mixed> $config the loaded server config */
    public static function fromConfig(array $config): self
    {
        return new self(
            rtrim((string) $config['paths']['storage'], '/') . '/' . self::FILE,
            (int) $config['admin']['settings_backups']
        );
    }

    public function path(): string
    {
        return $this->file;
    }

    public function writable(): bool
    {
        return is_dir($this->dir) ? is_writable($this->dir) : is_writable(dirname($this->dir));
    }

    /** True for a factor the page accepts: MIN..MAX on the STEP grid. */
    public static function validFactor(float $factor): bool
    {
        if ($factor < self::MIN - 1e-9 || $factor > self::MAX + 1e-9) {
            return false;
        }
        $steps = $factor / self::STEP;

        return abs($steps - round($steps)) < 1e-6;
    }

    /**
     * The file's factors, or null when it is not an object of positive-integer id => valid factor.
     *
     * @return array<int, float>|null
     */
    public static function parse(string $json): ?array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return null;
        }
        $factors = [];
        foreach ($data as $id => $factor) {
            $id = (string) $id;
            if (!ctype_digit($id) || (int) $id < 1 || !(is_int($factor) || is_float($factor))) {
                return null;
            }
            if (!self::validFactor((float) $factor)) {
                return null;
            }
            $factors[(int) $id] = round((float) $factor, 2);
        }
        ksort($factors);

        return $factors;
    }

    /**
     * @return array{factors: array<int, float>, version: string, exists: bool, problem: ?string}
     *         problem: 'unreadable' | 'invalid' (the factors are then empty)
     */
    public function read(): array
    {
        clearstatcache(true, $this->file);
        if (!is_file($this->file)) {
            return ['factors' => [], 'version' => '', 'exists' => false, 'problem' => null];
        }
        $size = @filesize($this->file);
        $raw = $size !== false && $size <= self::MAX_BYTES ? @file_get_contents($this->file) : false;
        if ($raw === false) {
            return ['factors' => [], 'version' => '', 'exists' => true, 'problem' => 'unreadable'];
        }
        $factors = self::parse($raw);

        return [
            'factors' => $factors ?? [],
            'version' => sha1($raw),
            'exists' => true,
            'problem' => $factors === null ? 'invalid' : null,
        ];
    }

    /**
     * What the search uses: the factors and a short version for the result-cache key ('' = no factor).
     *
     * @return array{factors: array<int, float>, version: string}
     */
    public function runtime(): array
    {
        $state = $this->read();

        return $state['factors'] === []
            ? ['factors' => [], 'version' => '']
            : ['factors' => $state['factors'], 'version' => substr($state['version'], 0, 8)];
    }

    /**
     * @param array<int, float> $factors already validated; entries of 1.0 are dropped
     * @return string the new version
     * @throws SettingsStoreException stale, busy, io
     */
    public function save(array $factors, string $expectedVersion): string
    {
        $this->ensureDirectory();
        $handle = @fopen($this->dir . '/' . self::LOCK, 'c');
        if ($handle === false) {
            throw new SettingsStoreException('io', 'cannot open the lock file');
        }
        try {
            $locked = false;
            for ($attempt = 0; $attempt < 30 && !$locked; $attempt++) {
                $locked = flock($handle, LOCK_EX | LOCK_NB);
                if (!$locked) {
                    usleep(100_000);
                }
            }
            if (!$locked) {
                throw new SettingsStoreException('busy');
            }
            $exists = is_file($this->file);
            $current = $exists ? (string) file_get_contents($this->file) : '';
            if (!hash_equals($exists ? sha1($current) : '', $expectedVersion)) {
                throw new SettingsStoreException('stale');
            }
            $next = self::encode($factors);
            if ($exists && $next === $current) {
                return sha1($current);
            }
            if ($exists) {
                $this->backUp($current);
            }
            $temp = tempnam($this->dir, 'category_priority.tmp');
            if ($temp === false || file_put_contents($temp, $next) === false) {
                throw new SettingsStoreException('io', 'cannot write the temporary file');
            }
            @chmod($temp, 0644);
            if (!@rename($temp, $this->file)) {
                @unlink($temp);
                throw new SettingsStoreException('io', 'cannot replace the category priority file');
            }

            return sha1($next);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return list<string> backup file names, newest first */
    public function backups(): array
    {
        $names = [];
        foreach (glob($this->dir . '/' . self::BACKUPS . '/category_priority-*.json') ?: [] as $file) {
            if (preg_match(self::BACKUP_PATTERN, basename($file)) === 1) {
                $names[] = basename($file);
            }
        }
        rsort($names);

        return $names;
    }

    /** @param array<int, float> $factors */
    public static function encode(array $factors): string
    {
        $kept = [];
        ksort($factors);
        foreach ($factors as $id => $factor) {
            if (abs($factor - 1.0) > 1e-9) {
                $kept[(string) $id] = round($factor, 2);
            }
        }

        return (string) json_encode(
            (object) $kept,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        ) . "\n";
    }

    private function ensureDirectory(): void
    {
        foreach ([$this->dir, $this->dir . '/' . self::BACKUPS] as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new SettingsStoreException('io', "cannot create {$dir}");
            }
        }
        $deny = $this->dir . '/.htaccess';
        if (!is_file($deny)) {
            @file_put_contents($deny, "# Not web-accessible (admin panel storage).\nRequire all denied\n");
        }
    }

    private function backUp(string $content): void
    {
        $stamp = microtime(true);
        $micro = (int) (($stamp - floor($stamp)) * 1_000_000);
        $name = sprintf('category_priority-%s-%06d.json', gmdate('Ymd-His', (int) $stamp), $micro);
        if (file_put_contents($this->dir . '/' . self::BACKUPS . '/' . $name, $content) === false) {
            throw new SettingsStoreException('io', 'cannot write the backup');
        }
        foreach (array_slice($this->backups(), max(1, $this->keepBackups)) as $old) {
            SafePath::removeFile($this->dir . '/' . self::BACKUPS . '/' . $old, $this->dir);
        }
    }
}
