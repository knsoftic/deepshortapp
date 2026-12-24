<?php

namespace App\Console\Commands;

use App\Services\PhotoUploads;
use Illuminate\Console\Command;

class Cleanup extends Command
{
    protected $signature = 'deepshot:cleanup';

    protected $description = 'Delete user photo uploads older than a day';

    public function handle(): int
    {
        $this->info(PhotoUploads::prune().' old upload(s) deleted.');

        return self::SUCCESS;
    }
}
