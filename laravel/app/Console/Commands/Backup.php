<?php

namespace App\Console\Commands;

use App\Services\Backups;
use Illuminate\Console\Command;
use RuntimeException;

/** Make a database backup now, or list the saved ones (the same files as Admin → Backups). */
class Backup extends Command
{
    protected $signature = 'deepshot:backup {--list : Only list the saved backups}';

    protected $description = 'Back up the database now (kept in storage/app/private/backups)';

    public function handle(): int
    {
        if (! $this->option('list')) {
            try {
                $name = Backups::run(manual: true);
                $this->info("Backup saved: {$name}");
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        $rows = array_map(fn ($b) => [$b['name'], number_format($b['size'] / 1024, 1).' KB', date('Y-m-d H:i', $b['at'])], Backups::list());
        $this->table(['Backup', 'Size', 'Made (UTC)'], $rows);
        $this->line('Folder: '.Backups::dir());

        return self::SUCCESS;
    }
}
