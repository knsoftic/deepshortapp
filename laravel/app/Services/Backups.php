<?php

namespace App\Services;

use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Backups (Admin → Backups): a compressed .sql.gz copy of the database every day at the chosen time,
 * and a .zip of the uploaded files (pictures, fonts, chat files, receipts) every day or every week.
 * Kept in storage/app/private/backups (never reachable from the web), newest few kept, and sent
 * off-site when the main admin set that up (OffsiteBackup). Only the main admin can see,
 * download or delete them: they hold every account's data.
 */
class Backups
{
    public const DIR = 'backups';

    public const KEEP = [3, 7, 14, 30];

    /** Rows of these tables are not saved (temporary data); the empty tables still are. */
    public const SKIP_ROWS = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'];

    /** Below this much free disk space no new backup is made. */
    private const MIN_FREE = 50 * 1024 * 1024;

    private const NAME = '/^deepshot-(db-\d{4}-\d{2}-\d{2}-\d{6}(-manual)?\.sql\.gz|files-\d{4}-\d{2}-\d{2}-\d{6}(-manual)?\.zip)$/';

    /** Files backups are big: only this many are kept on the server. */
    public const FILES_KEEP = 2;

    public const FILES_MODES = ['off' => 'Off', 'weekly' => 'Every week (Sunday)', 'daily' => 'Every day'];

    /** Folders of storage/app/private that are not put in the files backup. */
    private const FILES_SKIP = ['backups', 'cache', 'livewire-tmp'];

    public static function filesMode(): string
    {
        $mode = Settings::raw('backup.files');

        return isset(self::FILES_MODES[$mode]) ? $mode : 'weekly';
    }

    /** Today is a files backup day (the database backup runs first, at the same hour). */
    public static function filesDue(): bool
    {
        return self::enabled() && match (self::filesMode()) {
            'daily' => true,
            'weekly' => now()->isSunday(),
            default => false,
        };
    }

    public static function enabled(): bool
    {
        return Settings::raw('backup.enabled') !== '0';
    }

    public static function keep(): int
    {
        $keep = (int) Settings::raw('backup.keep');

        return in_array($keep, self::KEEP, true) ? $keep : 7;
    }

    /** Daily time in server time (UTC), "HH:00". */
    public static function time(): string
    {
        try {
            $time = Settings::raw('backup.time');
        } catch (Throwable) {
            $time = '';
        }

        return preg_match('/^([01]\d|2[0-3]):00$/', $time) ? $time : '22:00';
    }

    public static function dir(): string
    {
        $dir = Storage::disk('local')->path(self::DIR);
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        return $dir;
    }

    /** @return list<array{name: string, size: int, at: int, manual: bool}> newest first */
    public static function list(): array
    {
        $files = [];
        foreach (glob(self::dir().'/deepshot-*') ?: [] as $path) {
            $name = basename($path);
            if (preg_match(self::NAME, $name)) {
                $files[] = ['name' => $name, 'size' => (int) filesize($path), 'at' => (int) filemtime($path), 'manual' => str_contains($name, '-manual'), 'kind' => str_starts_with($name, 'deepshot-files-') ? 'files' : 'db'];
            }
        }
        usort($files, fn ($a, $b) => [$b['at'], $b['name']] <=> [$a['at'], $a['name']]);

        return $files;
    }

    /** Full path of a backup, or null when the name is not one of ours. */
    public static function path(string $name): ?string
    {
        if (! preg_match(self::NAME, $name)) {
            return null;
        }
        $path = self::dir().'/'.$name;

        return is_file($path) ? $path : null;
    }

    public static function delete(string $name): bool
    {
        $path = self::path($name);

        return $path !== null && @unlink($path);
    }

    /** Keep only the newest $keep database backups and the newest FILES_KEEP files backups. Returns how many were deleted. */
    public static function prune(?int $keep = null): int
    {
        $deleted = 0;
        $all = self::list();
        $old = array_merge(
            array_slice(array_values(array_filter($all, fn ($b) => $b['kind'] === 'db')), $keep ?? self::keep()),
            array_slice(array_values(array_filter($all, fn ($b) => $b['kind'] === 'files')), self::FILES_KEEP),
        );
        foreach ($old as $backup) {
            $deleted += self::delete($backup['name']) ? 1 : 0;
        }

        return $deleted;
    }

    /**
     * Zip every uploaded file (pictures, fonts, chat files, receipts, designs). Locked with the
     * off-site password when one is set. Returns the new file's name.
     *
     * @throws RuntimeException when it could not be made
     */
    public static function runFiles(bool $manual = false): string
    {
        @set_time_limit(900);
        $name = 'deepshot-files-'.now()->format('Y-m-d-His').($manual ? '-manual' : '').'.zip';
        $dir = self::dir();
        $part = $dir.'/.'.$name.'.part';
        $root = Storage::disk('local')->path('');

        try {
            if (! class_exists(\ZipArchive::class)) {
                throw new RuntimeException('This server has no zip support (PHP zip extension).');
            }
            $free = self::freeSpace();
            $size = self::filesSize();
            if ($free !== null && $free < $size + self::MIN_FREE) {
                throw new RuntimeException('Not enough free disk space for the files backup. Delete old backups or free some space.');
            }
            $password = OffsiteBackup::password();
            $lock = $password !== '' && OffsiteBackup::canLock();

            $zip = new \ZipArchive;
            if ($zip->open($part, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Cannot write in storage/app/private/backups. Check the folder permissions.');
            }
            $count = 0;
            foreach (self::uploadedFiles() as $path) {
                $inside = str_replace('\\', '/', substr($path, strlen($root)));
                $zip->addFile($path, $inside);
                if (preg_match('/\.(jpe?g|png|webp|gif|mp3|m4a|ogg|webm|zip|gz|woff2?)$/i', $inside)) {
                    $zip->setCompressionName($inside, \ZipArchive::CM_STORE); // already compressed
                }
                if ($lock) {
                    $zip->setEncryptionName($inside, \ZipArchive::EM_AES_256, $password);
                }
                $count++;
            }
            $zip->setArchiveComment('Deep Shot files backup, '.now()->toDateTimeString().' UTC. Restore: unzip into laravel/storage/app/private/');
            if ($count === 0) {
                $zip->addFromString('README.txt', 'No uploaded files yet.');
            }
            if (! $zip->close() || ! @rename($part, $dir.'/'.$name)) {
                throw new RuntimeException('Could not save the files backup.');
            }
            @chmod($dir.'/'.$name, 0600);
        } catch (Throwable $e) {
            @unlink($part);
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'The files could not be read. See storage/logs for details.';
            Log::error('Files backup failed', ['error' => $e->getMessage()]);
            Settings::save(['backup.files_error' => $message, 'backup.files_error_at' => (string) now()->timestamp]);

            throw new RuntimeException($message, 0, $e);
        }

        Settings::save(['backup.files_error' => '', 'backup.files_at' => (string) now()->timestamp]);
        self::prune();
        OffsiteBackup::send($dir.'/'.$name, 'files');

        return $name;
    }

    /** @return \Generator<string> full paths of the files that go in the files backup */
    private static function uploadedFiles(): \Generator
    {
        $root = Storage::disk('local')->path('');
        foreach (scandir($root) ?: [] as $top) {
            if ($top === '.' || $top === '..' || in_array($top, self::FILES_SKIP, true) || str_starts_with($top, '.')) {
                continue;
            }
            $path = $root.$top;
            if (is_file($path)) {
                yield $path;

                continue;
            }
            if (! is_dir($path) || is_link($path)) {
                continue;
            }
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($items as $item) {
                if ($item->isFile() && ! $item->isLink()) {
                    yield $item->getPathname();
                }
            }
        }
    }

    /** Bytes the files backup will hold (before zipping). */
    public static function filesSize(): int
    {
        $size = 0;
        foreach (self::uploadedFiles() as $path) {
            $size += (int) @filesize($path);
        }

        return $size;
    }

    public static function freeSpace(): ?int
    {
        $free = function_exists('disk_free_space') ? @disk_free_space(self::dir()) : false;

        return $free === false ? null : (int) $free;
    }

    /**
     * Make a backup now. Returns the new file's name; the result is also remembered for the Backups page.
     *
     * @throws RuntimeException when it could not be made
     */
    public static function run(bool $manual = false): string
    {
        $name = 'deepshot-db-'.now()->format('Y-m-d-His').($manual ? '-manual' : '').'.sql.gz';
        $dir = self::dir();
        $part = $dir.'/.'.$name.'.part';

        try {
            $free = self::freeSpace();
            if ($free !== null && $free < self::MIN_FREE) {
                throw new RuntimeException('Not enough free disk space (less than 50 MB). Delete old backups or free some space.');
            }

            $out = @gzopen($part, 'wb6');
            if ($out === false) {
                throw new RuntimeException('Cannot write in storage/app/private/backups. Check the folder permissions.');
            }
            try {
                self::dump($out);
            } finally {
                gzclose($out);
            }
            if (! @rename($part, $dir.'/'.$name)) {
                throw new RuntimeException('Could not save the backup file.');
            }
            @chmod($dir.'/'.$name, 0600);
        } catch (Throwable $e) {
            @unlink($part);
            $message = $e instanceof RuntimeException ? $e->getMessage() : 'The database could not be read. See storage/logs for details.';
            Log::error('Database backup failed', ['error' => $e->getMessage()]);
            Settings::save(['backup.last_error' => $message, 'backup.last_error_at' => (string) now()->timestamp]);

            throw new RuntimeException($message, 0, $e);
        }

        Settings::save(['backup.last_error' => '', 'backup.last_at' => (string) now()->timestamp]);
        self::prune();
        OffsiteBackup::send($dir.'/'.$name, 'db');

        return $name;
    }

    /** @param resource $out gzip stream */
    private static function dump($out): void
    {
        $db = DB::connection();
        $pdo = $db->getPdo();
        $driver = $db->getDriverName();
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        $q = fn (string $id) => $mysql ? '`'.str_replace('`', '``', $id).'`' : '"'.str_replace('"', '""', $id).'"';
        $write = function (string $text) use ($out): void {
            if (gzwrite($out, $text) === false) {
                throw new RuntimeException('Writing the backup failed (disk full?).');
            }
        };

        $write("-- Deep Shot database backup\n-- Made: ".now()->toDateTimeString()." UTC\n-- Database: ".$db->getDatabaseName()." ({$driver})\n");
        $write("-- Restore: phpMyAdmin → the (empty) database → Import → choose this file.\n\n");
        if ($mysql) {
            $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET time_zone='+00:00';\n\n");
            $db->statement("SET time_zone='+00:00'");
            // One consistent picture of every table, even while people use the site
            $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->statement('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $tables = array_map(fn ($row) => array_values((array) $row)[0], $db->select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"));
        } else {
            $tables = array_map(fn ($row) => $row->name, $db->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"));
        }

        try {
            foreach ($tables as $table) {
                self::table($db, $pdo, $table, $mysql, $q, $write);
            }
        } finally {
            if ($mysql) {
                $db->statement('COMMIT');
            }
        }

        if ($mysql) {
            $write("SET FOREIGN_KEY_CHECKS=1;\n");
        }
        $write("-- Backup complete\n");
    }

    private static function table($db, \PDO $pdo, string $table, bool $mysql, \Closure $q, \Closure $write): void
    {
        $create = $mysql
            ? array_values((array) $db->selectOne('SHOW CREATE TABLE '.$q($table)))[1]
            : $db->selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table])->sql;

        $write("-- Table {$table}\nDROP TABLE IF EXISTS ".$q($table).";\n".$create.";\n");
        if (in_array($table, self::SKIP_ROWS, true)) {
            $write("\n");

            return;
        }

        // Read in pages of 500 rows, in primary-key order so no row is missed or repeated
        $keys = $mysql
            ? array_map(fn ($k) => $k->Column_name, $db->select('SHOW KEYS FROM '.$q($table)." WHERE Key_name = 'PRIMARY'"))
            : array_map(fn ($c) => $c->name, array_values(array_filter($db->select('PRAGMA table_info('.$q($table).')'), fn ($c) => (int) $c->pk > 0)));
        $order = $keys ? ' ORDER BY '.implode(', ', array_map($q, $keys)) : '';
        $columns = null;
        $offset = 0;
        do {
            $rows = $pdo->query('SELECT * FROM '.$q($table).$order.' LIMIT 500 OFFSET '.$offset)->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows) {
                $columns ??= implode(', ', array_map($q, array_keys($rows[0])));
                $values = array_map(fn ($row) => '('.implode(', ', array_map(
                    fn ($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : $pdo->quote((string) $v)),
                    $row
                )).')', $rows);
                $write('INSERT INTO '.$q($table).' ('.$columns.") VALUES\n".implode(",\n", $values).";\n");
            }
            $offset += 500;
        } while (count($rows) === 500);
        $write("\n");
    }
}
