<?php

namespace App\Services;

use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Database backups (Admin → Backups): a compressed .sql.gz file made every day at the chosen time,
 * kept in storage/app/private/backups (never reachable from the web), newest few kept.
 * Only the main admin can see, download or delete them: they hold every account's data.
 * Uploaded files (pictures, fonts, chat files) stay in storage and are not inside.
 */
class Backups
{
    public const DIR = 'backups';

    public const KEEP = [3, 7, 14, 30];

    /** Rows of these tables are not saved (temporary data); the empty tables still are. */
    public const SKIP_ROWS = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'];

    /** Below this much free disk space no new backup is made. */
    private const MIN_FREE = 50 * 1024 * 1024;

    private const NAME = '/^deepshot-db-\d{4}-\d{2}-\d{2}-\d{6}(-manual)?\.sql\.gz$/';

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
        foreach (glob(self::dir().'/deepshot-db-*.sql.gz') ?: [] as $path) {
            $name = basename($path);
            if (preg_match(self::NAME, $name)) {
                $files[] = ['name' => $name, 'size' => (int) filesize($path), 'at' => (int) filemtime($path), 'manual' => str_contains($name, '-manual')];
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

    /** Keep only the newest $keep backups. Returns how many were deleted. */
    public static function prune(?int $keep = null): int
    {
        $deleted = 0;
        foreach (array_slice(self::list(), $keep ?? self::keep()) as $old) {
            $deleted += self::delete($old['name']) ? 1 : 0;
        }

        return $deleted;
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
