<?php

declare(strict_types=1);

namespace App;

/**
 * The owner's intent map edited in the panel (M51): `<paths.storage>/intent_map.json`, the same shape as the
 * bundle's file ({@see IntentMap::parse()}), `{"کامیونی": {"category_ids": [12], "tags": ["truck simulator"]}}`.
 * Only the panel's intent page writes it; {@see IntentMap::fromDirectory()} merges it over the bundle's file,
 * its entry winning per key. Nothing is seeded into it.
 *
 * Saved like {@see CategoryPriority}: an exclusive lock, a refused save when the file changed since the form
 * loaded it (a stale version hash), the previous content kept as a timestamped backup (the newest
 * `admin.settings_backups` stay) and an atomic replace. A missing, corrupt or invalid file is no panel entry
 * at all for the search (never an error) and is reported on the page.
 */
final class IntentStore
{
    public const FILE = 'intent_map.json';
    /** A file larger than this is not ours. */
    private const MAX_BYTES = 1048576;
    private const LOCK = '.intent_map.lock';
    private const BACKUPS = 'backups';
    private const BACKUP_PATTERN = '/^intent_map-\d{8}-\d{6}-\d{6}\.json$/';

    private readonly string $dir;

    public function __construct(private readonly string $file, private readonly int $keepBackups = 20)
    {
        if ($file === '' || $file[0] !== '/') {
            throw new SettingsStoreException('io', 'the intent map path must be a non-empty absolute path');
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

    /**
     * @return array{
     *     entries: array<string, array{category_ids?: list<int>, category?: list<string>, tags?: list<string>}>,
     *     version: string, exists: bool, problem: ?string
     * } problem: 'unreadable' | 'invalid' (the entries are then empty)
     */
    public function read(): array
    {
        clearstatcache(true, $this->file);
        if (!is_file($this->file)) {
            return ['entries' => [], 'version' => '', 'exists' => false, 'problem' => null];
        }
        $size = @filesize($this->file);
        $raw = $size !== false && $size <= self::MAX_BYTES ? @file_get_contents($this->file) : false;
        if ($raw === false) {
            return ['entries' => [], 'version' => '', 'exists' => true, 'problem' => 'unreadable'];
        }
        $entries = IntentMap::parse($raw);

        return [
            'entries' => $entries ?? [],
            'version' => sha1($raw),
            'exists' => true,
            'problem' => $entries === null ? 'invalid' : null,
        ];
    }

    /** A short version of the file for the result-cache key: '' when there is no valid panel entry. */
    public function cacheVersion(): string
    {
        $state = $this->read();

        return $state['entries'] === [] ? '' : substr($state['version'], 0, 8);
    }

    /**
     * @param array<string, array{category_ids?: list<int>, category?: list<string>, tags?: list<string>}> $entries
     *        already validated, keyed by the normalized key
     * @return string the new version
     * @throws SettingsStoreException stale, busy, io
     */
    public function save(array $entries, string $expectedVersion): string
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
            $next = self::encode($entries);
            if ($exists && $next === $current) {
                return sha1($current);
            }
            if ($exists) {
                $this->backUp($current);
            }
            $temp = tempnam($this->dir, 'intent_map.tmp');
            if ($temp === false || file_put_contents($temp, $next) === false) {
                throw new SettingsStoreException('io', 'cannot write the temporary file');
            }
            @chmod($temp, 0644);
            if (!@rename($temp, $this->file)) {
                @unlink($temp);
                throw new SettingsStoreException('io', 'cannot replace the intent map file');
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
        foreach (glob($this->dir . '/' . self::BACKUPS . '/intent_map-*.json') ?: [] as $file) {
            if (preg_match(self::BACKUP_PATTERN, basename($file)) === 1) {
                $names[] = basename($file);
            }
        }
        rsort($names);

        return $names;
    }

    /**
     * Keys sorted, each entry's fields in a fixed order (category_ids, category, tags), empty fields left out.
     *
     * @param array<string, array{category_ids?: list<int>, category?: list<string>, tags?: list<string>}> $entries
     */
    public static function encode(array $entries): string
    {
        ksort($entries, SORT_STRING);
        $out = [];
        foreach ($entries as $key => $entry) {
            $clean = [];
            foreach (['category_ids', 'category', 'tags'] as $field) {
                if (($entry[$field] ?? []) !== []) {
                    $clean[$field] = array_values($entry[$field]);
                }
            }
            if ($clean !== []) {
                $out[(string) $key] = $clean;
            }
        }

        return (string) json_encode(
            (object) $out,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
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
        $name = sprintf('intent_map-%s-%06d.json', gmdate('Ymd-His', (int) $stamp), $micro);
        if (file_put_contents($this->dir . '/' . self::BACKUPS . '/' . $name, $content) === false) {
            throw new SettingsStoreException('io', 'cannot write the backup');
        }
        foreach (array_slice($this->backups(), max(1, $this->keepBackups)) as $old) {
            SafePath::removeFile($this->dir . '/' . self::BACKUPS . '/' . $old, $this->dir);
        }
    }
}
