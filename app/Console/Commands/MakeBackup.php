<?php

namespace App\Console\Commands;

use App\Support\BackupFailed;
use App\Support\Backups;
use Illuminate\Console\Command;

/**
 * Saves a copy of the database, and of the member photos when they've changed (see App\Support\Backups).
 * The scheduler runs it every night. To take an extra copy before anything risky:
 *   php artisan nachal:backup
 */
class MakeBackup extends Command
{
    protected $signature = 'nachal:backup';

    protected $description = 'Save a copy of the database, and of the member photos when they have changed';

    public function handle(): int
    {
        try {
            $this->info(Backups::run());
            $this->line('The copies are in '.Backups::folder().'.');

            return self::SUCCESS;
        } catch (BackupFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
