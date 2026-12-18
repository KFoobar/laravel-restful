<?php

namespace KFoobar\Restful\Commands;

use App\Models\Request\RequestLog;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class PruneLogsCommand extends Command
{
    protected $signature = 'restful:prune-logs {--days= : Keep logs from this many days}';

    protected $description = 'Delete request logs older than the retention period';

    public function handle(): int
    {
        $days = filter_var($this->option('days') ?? config('restful.log.retention_days'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($days === false) {
            $this->error('Set a positive retention period in days.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        RequestLog::query()->where('created_at', '<', $cutoff)->select('id')->chunkById(500, function (Collection $logs) use ($cutoff): void {
            RequestLog::query()->whereKey($logs->pluck('id'))->where('created_at', '<', $cutoff)->delete();
        });

        return self::SUCCESS;
    }
}
