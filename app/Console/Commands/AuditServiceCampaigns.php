<?php

namespace App\Console\Commands;

use App\Models\{Campaign, Message};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class AuditServiceCampaigns extends Command
{
    protected $signature = 'campaigns:audit-service-targets';
    protected $description = 'Read-only audit of Sayt domain reminders and protected SMS drafts';

    public function handle(): int
    {
        $report = ['checked_at' => now()->toIso8601String(), 'campaigns' => [], 'ok' => true];
        foreach ([4, 5] as $id) {
            $campaign = Campaign::where('client_id', 1)->find($id);
            $wrong = Message::where('campaign_id', $id)->where('is_test', false)->where('created_at', '>=', today())
                ->whereHas('service', fn($query) => $query->where('service_type_id', '!=', 1))->count();
            $ranToday = $campaign?->last_run_at?->isToday() ?? false;
            $ok = $campaign && (int) $campaign->service_type_id === 1 && $campaign->channel === 'email' && $wrong === 0;
            $report['campaigns'][$id] = ['service_type_id' => $campaign?->service_type_id, 'last_run_at' => $campaign?->last_run_at?->toIso8601String(), 'next_run_at' => $campaign?->next_run_at?->toIso8601String(), 'ran_today' => $ranToday, 'wrong_service_messages_today' => $wrong, 'ok' => (bool) $ok];
            $report['ok'] = $report['ok'] && $ok;
        }
        $report['sms_drafts'] = Campaign::where('client_id', 1)->whereIn('id', [6, 7, 8])->get(['id', 'status', 'sender'])->map(fn($campaign) => $campaign->only(['id', 'status', 'sender']))->all();
        // This report never changes status, schedules, recipients or sends a message.
        $report['runs_pending'] = collect($report['campaigns'])->contains(fn($row) => !$row['ran_today']);
        file_put_contents(storage_path('logs/service-campaign-audit.json'), json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL, LOCK_EX);
        Log::log($report['ok'] && !$report['runs_pending'] ? 'info' : 'warning', 'Service campaign target audit', $report);
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
