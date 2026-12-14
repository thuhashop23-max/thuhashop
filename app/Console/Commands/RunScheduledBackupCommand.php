<?php

namespace App\Console\Commands;

use App\Services\ScheduledBackupRunner;
use Illuminate\Console\Command;

class RunScheduledBackupCommand extends Command
{
    protected $signature = 'backup:run-scheduled {--force : Run immediately regardless of next_scheduled_run_at or enabled flag}';

    protected $description = 'Run scheduled full website & database backup and automatically upload to Google Drive when due.';

    public function handle(ScheduledBackupRunner $runner): int
    {
        $result = $runner->run((bool) $this->option('force'));

        if ($result['success']) {
            $this->info($result['message']);
            return self::SUCCESS;
        }

        $this->error($result['message']);
        return self::FAILURE;
    }
}
