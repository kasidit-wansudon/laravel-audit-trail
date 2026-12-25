<?php

namespace Audit;

use Illuminate\Console\Command;
use InvalidArgumentException;

class PurgeCommand extends Command
{
    protected $signature = 'audit:purge {--days= : Age in days, "keep_days" of the config by default}';

    protected $description = 'Delete audit logs that are older than a number of days';

    public function handle(): int
    {
        $days = $this->option('days') ?? (string) config('audit.keep_days');

        if (! ctype_digit($days)) {
            $this->error('--days must be a whole number.');

            return self::FAILURE;
        }

        try {
            $this->info(AuditService::purge(now()->subDays((int) $days)).' entries deleted.');
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
