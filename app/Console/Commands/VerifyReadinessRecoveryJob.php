<?php

namespace App\Console\Commands;

use App\Support\ReadinessTarget;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use RuntimeException;

class VerifyReadinessRecoveryJob extends Command
{
    protected $signature = 'readiness:verify-recovery-job
        {--database= : Exact disposable volume schema}
        {--run-tag= : Exact run tag from preparation}
        {--notification= : Exact notification ID from preparation}';

    protected $description = 'Check the sole queued recovery payload and its saved synthetic message without reserving it';

    public function handle(): int
    {
        $notification = filter_var($this->option('notification'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($notification === false) {
            $this->error('Provide the notification ID from fixture preparation.');

            return self::FAILURE;
        }

        try {
            ReadinessTarget::verify('volume', $this->option('database'));
            ReadinessTarget::verifyCapture();
            $tag = (string) $this->option('run-tag');
            $job = ReadinessTarget::verifiedRecoveryJob($notification, $tag);
        } catch (RuntimeException $error) {
            $this->error($error instanceof QueryException ? 'The connected rehearsal database failed verification.' : $error->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode([
            'job_id' => $job, 'notification_id' => $notification, 'attempt' => 1,
            'subject' => 'Signup readiness '.$tag, 'recipient' => ReadinessTarget::RECOVERY_RECIPIENT,
            'queue' => ReadinessTarget::WINNER_QUEUE,
        ], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
