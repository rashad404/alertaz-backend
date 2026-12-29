<?php

namespace App\Console\Commands;

use App\Services\SesEmailFlags;
use Aws\SesV2\SesV2Client;
use Illuminate\Console\Command;

final class SyncEmailFlags extends Command
{
    protected $signature = 'email:sync-flags {--export : Write the private snapshot to stdout}';
    protected $description = 'Reconcile SES email suppressions and Alert delivery records';

    public function handle(SesEmailFlags $sync): int
    {
        $config = config('services.ses');
        $ses = new SesV2Client([
            'version' => 'latest', 'region' => $config['region'],
            'credentials' => ['key' => $config['key'], 'secret' => $config['secret']],
            'http' => ['connect_timeout' => 5, 'timeout' => 15],
            'retries' => 5,
        ]);
        try {
            $snapshot = $sync->sync($ses);
        } catch (\Throwable $e) {
            $this->error('Email suppression sync failed: '.get_class($e));
            return 1;
        }
        if ($this->option('export')) fwrite(STDOUT, json_encode($snapshot, JSON_THROW_ON_ERROR));
        else $this->info($snapshot['count'].' suppressed addresses');
        return 0;
    }
}
