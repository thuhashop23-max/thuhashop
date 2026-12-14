<?php

namespace App\Console\Commands;

use App\Services\ExamProctoringService;
use Illuminate\Console\Command;

class AutoSubmitExpiredExamsCommand extends Command
{
    protected $signature = 'exams:auto-submit-expired';

    protected $description = 'Automatically grade and submit all expired in-progress online exam attempts based on server-side timer.';

    public function handle(ExamProctoringService $proctoringService): int
    {
        $count = $proctoringService->autoSubmitExpiredSubmissions();
        $this->info("Auto-submitted {$count} expired exam submission(s).");
        return self::SUCCESS;
    }
}
