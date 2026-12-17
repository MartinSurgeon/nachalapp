<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * The app's own backup (php artisan nachal:backup), which the scheduler runs every night:
 *
 *   database  a complete copy every night, each kept for 30 days     nachal-database-2026-12-17-020000.sql.gz
 *   photos    a copy of the member photos whenever they've changed,  nachal-photos-2026-12-17-020000.tar.gz
 *             the newest 4 kept
 *
 * The copies go in storage/app/backups, or the folder NACHAL_BACKUP_PATH names. A copy is kept only once it's
 * complete, and old copies are deleted only after a new one has worked, so a backup that fails never removes
 * the good ones. What happened last is noted in status.json in the same folder: administrators see it on the
 * Settings page (Backups), and on Home when something is wrong.
 */
final class Backups
{
    private const DATABASE = 'nachal-database-';

    private const PHOTOS = 'nachal-photos-';

    public static function folder(): string
    {
        return rtrim((string) (config('nachal.backup.path') ?: storage_path('app/backups')), '/\\');
    }

    /**
     * Makes the copies and says in one sentence what was saved. When something fails, it notes why for the
     * Settings page, and throws BackupFailed with the same words.
     */
    public static function run(): string
    {
        $folder = self::folder();
        $status = self::readStatus();
        $stamp = now()->format('Y-m-d-His');
        $part = 'database';

        try {
            File::ensureDirectoryExists($folder, 0700);
            $database = self::copyDatabase($folder, $stamp);
            $status = [...$status, 'last_at' => now()->toIso8601String(), 'file' => $database['file'], 'size' => $database['size']];

            $part = 'photos';
            $photos = self::copyPhotos($folder, $stamp, $status);
            $status['photos'] = $photos['count'];
            if ($photos['changed']) {
                $status = [
                    ...$status,
                    'photos_at' => now()->toIso8601String(),
                    'photos_file' => $photos['file'],
                    'photos_size' => $photos['size'],
                    'photos_fingerprint' => $photos['fingerprint'],
                ];
            }
        } catch (Throwable $e) {
            $message = $e instanceof BackupFailed
                ? $e->getMessage()
                : ($part === 'database' ? "The database couldn't be copied." : "The photos couldn't be copied.");
            self::writeStatus([...$status, 'failed_at' => now()->toIso8601String(), 'failed_part' => $part, 'error' => $message]);
            if (! $e instanceof BackupFailed) {
                report($e);
            }

            throw $e instanceof BackupFailed ? $e : new BackupFailed($message, 0, $e);
        }

        self::writeStatus([...$status, 'failed_at' => null, 'failed_part' => null, 'error' => null]);
        self::removeOld($folder);

        $saved = 'Saved a copy of the database ('.self::size($database['size']).')';
        if ($photos['changed']) {
            return $saved.' and of '.self::photos($photos['count']).' ('.self::size($photos['size']).').';
        }

        return match ($photos['count']) {
            0 => $saved.'.',
            1 => $saved.". The photo hasn't changed since its last copy.",
            default => $saved.". The {$photos['count']} photos haven't changed since their last copy.",
        };
    }

    /**
     * What administrators' phones are told on every sync, or null if it can't be read. "since" is when the app
     * first looked: if there's still no backup a day and a half later, the timer that runs it is missing.
     *
     * @return array<string, mixed>|null
     */
    public static function status(): ?array
    {
        try {
            $status = self::readStatus();
            if (empty($status['since'])) {
                $status['since'] = now()->toIso8601String();
                self::writeStatus($status);
            }
        } catch (Throwable) {
            return null;
        }

        return [
            'last_at' => $status['last_at'] ?? null,
            'size' => $status['size'] ?? null,
            'photos' => $status['photos'] ?? null,
            'photos_at' => $status['photos_at'] ?? null,
            'failed_at' => $status['failed_at'] ?? null,
            'failed_part' => $status['failed_part'] ?? null,
            'error' => $status['error'] ?? null,
            'since' => $status['since'],
            'time' => (string) config('nachal.backup.time'),
            'keep_days' => (int) config('nachal.backup.keep_days'),
        ];
    }

    /** @return array{file: string, size: int} */
    private static function copyDatabase(string $folder, string $stamp): array
    {
        $connection = config('nachal.backup.connection') ?: config('database.default');
        $config = (array) config("database.connections.{$connection}");
        $driver = (string) ($config['driver'] ?? '');
        $target = $folder.'/'.self::DATABASE.$stamp.($driver === 'sqlite' ? '.sqlite' : '.sql').'.gz';
        $plain = "{$target}.plain.part";

        try {
            match ($driver) {
                'mysql', 'mariadb' => self::dumpMysql($config, $plain),
                'sqlite' => self::copySqlite($connection, $config, $plain),
                default => throw new BackupFailed("The app can't back up a {$driver} database."),
            };
            self::compress($plain, $target);
        } finally {
            if (is_file($plain)) {
                @unlink($plain);
            }
        }

        return ['file' => basename($target), 'size' => (int) filesize($target)];
    }

    private static function dumpMysql(array $config, string $into): void
    {
        $tool = self::dumpTool();

        // The login goes in a file only this account can read, never on the command line,
        // where other programs on the server could see it.
        $login = @tempnam(storage_path('app'), 'backup-login-');
        if ($login === false) {
            throw new BackupFailed("The app couldn't write to its storage folder.");
        }

        try {
            @chmod($login, 0600);
            file_put_contents($login, self::loginFile($config));
            $result = Process::timeout(1800)->run([
                $tool,
                "--defaults-extra-file={$login}", // has to come first
                '--single-transaction',           // a consistent copy, without stopping the app
                '--no-tablespaces',
                '--default-character-set=utf8mb4',
                "--result-file={$into}",
                (string) ($config['database'] ?? ''),
            ]);
        } finally {
            @unlink($login);
        }

        if ($result->failed()) {
            throw new BackupFailed("The database didn't allow the copy: ".self::firstLine($result->errorOutput()."\n".$result->output()));
        }
        // The copy ends with this line only when it's complete.
        if (! self::endsWith($into, '-- Dump completed')) {
            throw new BackupFailed('The copy of the database stopped before the end.');
        }
    }

    /** The login, quoted so that any symbols in the password are read exactly. */
    private static function loginFile(array $config): string
    {
        $quote = fn ($value) => '"'.addcslashes((string) $value, '\\"').'"';
        $lines = ['[client]', 'user='.$quote($config['username'] ?? ''), 'password='.$quote($config['password'] ?? '')];

        if (! empty($config['unix_socket'])) {
            $lines[] = 'socket='.$quote($config['unix_socket']);
        } else {
            if (! empty($config['host'])) {
                $lines[] = 'host='.$quote($config['host']);
            }
            if (! empty($config['port'])) {
                $lines[] = 'port='.(int) $config['port'];
            }
        }

        return implode("\n", $lines)."\n";
    }

    /** MariaDB's copier, or MySQL's older one. */
    private static function dumpTool(): string
    {
        if ($tool = config('nachal.backup.dump_tool')) {
            return (string) $tool;
        }

        $finder = new ExecutableFinder;
        foreach (['mariadb-dump', 'mysqldump'] as $name) {
            if ($found = $finder->find($name, null, ['/usr/bin', '/usr/local/bin'])) {
                return $found;
            }
        }

        throw new BackupFailed('The server has no program for copying the database (mariadb-dump or mysqldump).');
    }

    private static function copySqlite(string $connection, array $config, string $into): void
    {
        $file = (string) ($config['database'] ?? '');
        if ($file === '' || $file === ':memory:' || ! is_file($file)) {
            throw new BackupFailed("There's no database file to copy.");
        }

        DB::connection($connection)->statement('VACUUM INTO ?', [$into]);
    }

    private static function compress(string $from, string $to): void
    {
        $part = "{$to}.part";
        $in = @fopen($from, 'rb');
        $out = @gzopen($part, 'wb6');
        $ok = $in && $out;

        while ($ok && ! feof($in)) {
            $chunk = (string) fread($in, 1 << 20);
            $ok = $chunk === '' || gzwrite($out, $chunk) === strlen($chunk);
        }
        if ($in) {
            fclose($in);
        }
        if ($out) {
            $ok = gzclose($out) && $ok;
        }

        if (! $ok || ! @rename($part, $to)) {
            @unlink($part);
            throw new BackupFailed("The copy couldn't be saved. The server may be out of space.");
        }
        @chmod($to, 0600);
    }

    /** @return array{changed: bool, count: int, file?: string, size?: int, fingerprint?: string} */
    private static function copyPhotos(string $folder, string $stamp, array $status): array
    {
        $root = rtrim(Storage::disk(MemberPhoto::DISK)->path(''), '/\\');
        $files = is_dir($root) ? File::allFiles($root) : [];
        if ($files === []) {
            return ['changed' => false, 'count' => 0];
        }

        usort($files, fn (SplFileInfo $a, SplFileInfo $b) => strcmp($a->getRelativePathname(), $b->getRelativePathname()));
        $fingerprint = sha1(implode("\n", array_map(
            fn (SplFileInfo $f) => $f->getRelativePathname().'|'.$f->getSize().'|'.$f->getMTime(),
            $files,
        )));

        // The same photos as last time, and that copy is still there: nothing to do.
        $last = $status['photos_file'] ?? null;
        if (($status['photos_fingerprint'] ?? null) === $fingerprint && $last && is_file("{$folder}/{$last}")) {
            return ['changed' => false, 'count' => count($files)];
        }

        $target = $folder.'/'.self::PHOTOS.$stamp.'.tar.gz';
        $part = "{$target}.part";
        // Run inside the backup folder and name the copy without its folder: tar reads "C:/…" as another computer.
        $result = Process::path($folder)->timeout(3600)->run(['tar', '-czf', basename($part), '-C', dirname($root), basename($root)]);

        if ($result->failed() || ! is_file($part) || ! @rename($part, $target)) {
            @unlink($part);
            throw new BackupFailed("The photos couldn't be copied: ".self::firstLine($result->errorOutput()."\n".$result->output()));
        }
        @chmod($target, 0600);

        return ['changed' => true, 'count' => count($files), 'file' => basename($target), 'size' => (int) filesize($target), 'fingerprint' => $fingerprint];
    }

    /** Called only after a new copy has worked. The newest copy of each kind is always kept. */
    private static function removeOld(string $folder): void
    {
        $keepFrom = now()->subDays(max(1, (int) config('nachal.backup.keep_days')))->format('Y-m-d-His');
        foreach (array_slice(self::copies($folder, self::DATABASE), 0, -1) as $name) {
            if (substr($name, strlen(self::DATABASE), 17) < $keepFrom) {
                @unlink("{$folder}/{$name}");
            }
        }

        $keepPhotos = max(1, (int) config('nachal.backup.keep_photo_copies'));
        foreach (array_slice(self::copies($folder, self::PHOTOS), 0, -$keepPhotos) as $name) {
            @unlink("{$folder}/{$name}");
        }

        // Pieces left behind by a copy that was interrupted.
        foreach (glob("{$folder}/*.part") ?: [] as $piece) {
            if (filemtime($piece) < time() - 86400) {
                @unlink($piece);
            }
        }
    }

    /** @return list<string> the copies of one kind, oldest first */
    private static function copies(string $folder, string $prefix): array
    {
        $kind = $prefix === self::PHOTOS ? '\.tar\.gz' : '\.(sql|sqlite)\.gz';
        $names = array_filter(
            array_map('basename', glob("{$folder}/{$prefix}*") ?: []),
            fn (string $name) => preg_match('/^'.preg_quote($prefix, '/').'\d{4}-\d{2}-\d{2}-\d{6}'.$kind.'$/', $name) === 1,
        );
        sort($names);

        return array_values($names);
    }

    /** @return array<string, mixed> */
    private static function readStatus(): array
    {
        $file = self::folder().'/status.json';
        $status = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($status) ? $status : [];
    }

    private static function writeStatus(array $status): void
    {
        File::ensureDirectoryExists(self::folder(), 0700);
        $json = json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (@file_put_contents(self::folder().'/status.json', $json, LOCK_EX) === false) {
            throw new BackupFailed("The app couldn't write to its backup folder.");
        }
    }

    private static function endsWith(string $file, string $marker): bool
    {
        $size = is_file($file) ? (int) filesize($file) : 0;
        $handle = $size ? @fopen($file, 'rb') : false;
        if (! $handle) {
            return false;
        }
        fseek($handle, max(0, $size - 512));
        $tail = (string) fread($handle, 512);
        fclose($handle);

        return str_contains($tail, $marker);
    }

    private static function firstLine(string $text): string
    {
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (trim($line) !== '') {
                return mb_strimwidth(trim($line), 0, 240, '…');
            }
        }

        return 'no reason was given.';
    }

    private static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
    }

    private static function photos(int $count): string
    {
        return $count === 1 ? '1 photo' : "{$count} photos";
    }
}
