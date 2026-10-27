<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Health report for the portfolio monitor.
 *
 * Same envelope as the other projects (project / status / checked_at / took_ms
 * / checks) so one aggregator reads them all alike. Each check returns
 * ok | warning | error | disabled and the project status is the worst of them.
 *
 * alert.az is shared infrastructure, not a standalone site: sayt.az's domain
 * checker, satis.az's agent notifications and kimlik.az's verification codes
 * all send through its API. So "error" here means another project is losing
 * messages, which is why the balance checks matter more than anything visible
 * from outside.
 *
 * The sharpest trap is in checkSendingBalance(): when a client's internal
 * balance is exhausted, EmailService and SmsService return early BEFORE writing
 * a messages row. Nothing fails, nothing is logged, no row appears - every
 * dependent project just stops getting mail. Row counts cannot detect it, so
 * the balance itself has to be watched.
 *
 * Deliberately NOT treated as broken, with reasons:
 *  - The alerts half (weather, crypto, stock, personal alerts) is unused: the
 *    price fetchers are commented out in routes/console.php. Reported disabled.
 *  - No queue worker is needed: API sends and campaigns both run synchronously.
 *    The stale CheckAlerts backlog is reported as a hazard, not a failure.
 *  - "sent" only means SES or QuickSMS accepted the message. Nothing consumes
 *    SES/SNS events and the QuickSMS delivery webhook was never wired, so
 *    delivery, bounces and complaints are invisible here by design.
 */
class MonitoringService
{
    /** Severity ranking used to roll child checks up into one project status. */
    private const SEVERITY = ['ok' => 0, 'disabled' => 0, 'warning' => 1, 'error' => 2];

    /** The client every dependent project bills to; if this one stops, they all stop. */
    private const PRIMARY_CLIENT_ID = 1;

    private const CHECKS = [
        'sending_balance' => 'checkSendingBalance',
        'sms_provider_balance' => 'checkSmsProviderBalance',
        'send_failures' => 'checkSendFailures',
        'stuck_pending' => 'checkStuckPending',
        'send_volume' => 'checkSendVolume',
        'scheduler' => 'checkScheduler',
        'campaigns' => 'checkCampaigns',
        'dns' => 'checkDns',
        'queue_backlog' => 'checkQueueBacklog',
        'alerts_half' => 'checkAlertsHalf',
        'log_rotation' => 'checkLogRotation',
        'storage' => 'checkStorage',
        'app_config' => 'checkAppConfig',
    ];

    private Carbon $now;

    public function report(): array
    {
        $started = microtime(true);
        $this->now = now();

        $checks = [];
        foreach (self::CHECKS as $name => $method) {
            try {
                $checks[$name] = $this->{$method}();
            } catch (\Throwable $e) {
                $checks[$name] = $this->result('error', 'Check failed: ' . class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 160));
            }
        }

        $worst = 'ok';
        foreach ($checks as $check) {
            $worst = $this->worse($worst, $check['status']);
        }

        return [
            'project' => 'alert.az',
            'status' => $worst,
            'checked_at' => $this->now->toIso8601String(),
            'took_ms' => (int) round((microtime(true) - $started) * 1000),
            'checks' => $checks,
        ];
    }

    /**
     * The invisible outage. Every send is billed against users.balance (0.01 AZN
     * per email, 0.05 per SMS segment) and an exhausted balance makes the
     * services return before a messages row exists. At roughly 0.3 AZN a day,
     * 10 AZN is about a month of warning and 3 AZN about ten days.
     */
    private function checkSendingBalance(): array
    {
        $client = DB::table('users')->where('id', self::PRIMARY_CLIENT_ID)->first(['name', 'balance']);
        if (!$client) {
            return $this->result('error', 'Billing client #' . self::PRIMARY_CLIENT_ID . ' not found');
        }

        $balance = round((float) $client->balance, 2);
        // Spend over the last week, so "days left" reflects real traffic.
        $spent = (float) DB::table('messages')
            ->where('client_id', self::PRIMARY_CLIENT_ID)
            ->where('created_at', '>', $this->now->copy()->subDays(7))
            ->sum('cost');
        $perDay = $spent > 0 ? $spent / 7 : 0.0;
        $daysLeft = $perDay > 0 ? (int) floor($balance / $perDay) : null;
        $data = [
            'client' => $client->name,
            'balance_azn' => $balance,
            'spend_per_day_azn' => round($perDay, 3),
            'days_left' => $daysLeft,
        ];

        if ($balance <= 0) {
            return $this->result('error', "Sending balance exhausted ({$balance} AZN): sayt.az, satis.az and kimlik.az send nothing and no failure is recorded", $data);
        }
        if ($balance < 3 || ($daysLeft !== null && $daysLeft < 10)) {
            return $this->result('error', "Sending balance critical: {$balance} AZN"
                . ($daysLeft !== null ? ", about {$daysLeft} days left" : ''), $data);
        }
        if ($balance < 10 || ($daysLeft !== null && $daysLeft < 30)) {
            return $this->result('warning', "Sending balance low: {$balance} AZN"
                . ($daysLeft !== null ? ", about {$daysLeft} days left" : ''), $data);
        }

        return $this->result('ok', "Balance {$balance} AZN"
            . ($daysLeft !== null ? " (~{$daysLeft} days at current volume)" : ' (no recent spend)'), $data);
    }

    /** QuickSMS credits, cached: it is an outbound API call and changes slowly. */
    private function checkSmsProviderBalance(): array
    {
        $result = Cache::remember('monitoring:quicksms_balance', 1800, function () {
            try {
                return app(QuickSmsService::class)->checkBalance();
            } catch (\Throwable $e) {
                return ['success' => false, 'error_message' => class_basename($e)];
            }
        });

        if (empty($result['success'])) {
            return $this->result('warning', 'Could not read QuickSMS balance: ' . ($result['error_message'] ?? 'unknown'),
                ['error' => $result['error_message'] ?? null]);
        }

        $credits = (int) $result['balance'];
        $status = $credits <= 0 ? 'error' : ($credits < 200 ? 'warning' : 'ok');

        return $this->result($status, "QuickSMS balance {$credits}" . ($credits < 200 ? ' - running low' : ''), ['credits' => $credits]);
    }

    /** A failed row means SES or QuickSMS rejected the message outright. */
    private function checkSendFailures(): array
    {
        $window = $this->now->copy()->subHour();
        $rows = DB::table('messages')->where('created_at', '>', $window)
            ->selectRaw("SUM(status = 'failed') AS failed, COUNT(*) AS total")->first();
        $failed = (int) $rows->failed;
        $total = (int) $rows->total;
        $data = ['failed_1h' => $failed, 'total_1h' => $total];

        if ($failed > 0 && $total > 0 && $failed === $total) {
            $last = DB::table('messages')->where('status', 'failed')->orderByDesc('id')->value('error_message');
            return $this->result('error', "All {$total} send(s) in the last hour failed: " . mb_substr((string) $last, 0, 90), $data + ['last_error' => $last]);
        }
        if ($failed > 0) {
            return $this->result('warning', "{$failed} of {$total} send(s) failed in the last hour", $data);
        }

        return $this->result('ok', "{$total} send(s) in the last hour, none failed", $data);
    }

    /**
     * A row stuck in pending means the send neither succeeded nor was recorded
     * as failed. A string error code from QuickSMS used to cause exactly this.
     */
    private function checkStuckPending(): array
    {
        $stuck = DB::table('messages')->where('status', 'pending')
            ->where('created_at', '<', $this->now->copy()->subMinutes(5))->count();

        if ($stuck > 0) {
            return $this->result('warning', "{$stuck} message(s) stuck pending for over 5 min: neither sent nor marked failed", ['stuck' => $stuck]);
        }

        return $this->result('ok', 'No messages stuck pending', ['stuck' => 0]);
    }

    /**
     * Roughly 40 messages a day flow through here. Silence does not prove the
     * API is down, but combined with a healthy balance it means the callers
     * stopped reaching us - which is what the Oct 19-21 DNS failures looked like.
     */
    private function checkSendVolume(): array
    {
        $last = DB::table('messages')->max('created_at');
        $hours = $last ? (int) Carbon::parse($last)->diffInHours($this->now) : null;
        $data = [
            'sent_24h' => DB::table('messages')->where('created_at', '>', $this->now->copy()->subDay())->count(),
            'hours_since_last' => $hours,
        ];

        if ($hours === null) {
            return $this->result('warning', 'No message has ever been sent', $data);
        }
        if ($hours > 24) {
            return $this->result('error', "No message sent for {$hours}h: dependent projects may not be reaching the API", $data);
        }
        if ($hours > 8) {
            return $this->result('warning', "No message sent for {$hours}h", $data);
        }

        return $this->result('ok', "{$data['sent_24h']} message(s) in 24h, last {$hours}h ago", $data);
    }

    /**
     * scheduler.log is appended every minute by cron, so its mtime is the
     * cheapest proof the scheduler is alive. Without it the automated campaigns
     * stop silently.
     */
    private function checkScheduler(): array
    {
        $file = storage_path('logs/scheduler.log');
        if (!is_file($file)) {
            return $this->result('warning', 'storage/logs/scheduler.log missing: cannot confirm the scheduler is running');
        }

        $minutes = (int) floor(($this->now->timestamp - filemtime($file)) / 60);
        $status = $minutes > 30 ? 'error' : ($minutes > 10 ? 'warning' : 'ok');

        return $this->result($status, "Scheduler last ran {$minutes}m ago", ['minutes_since' => $minutes]);
    }

    /** Active campaigns should never fall far behind their next_run_at. */
    private function checkCampaigns(): array
    {
        $active = DB::table('campaigns')->where('status', 'active')->get(['id', 'next_run_at']);
        if ($active->isEmpty()) {
            return $this->result('disabled', 'No active campaigns', ['active' => 0]);
        }

        $overdue = $active->filter(fn($c) => $c->next_run_at && Carbon::parse($c->next_run_at)->lt($this->now->copy()->subMinutes(30)));
        $data = ['active' => $active->count(), 'overdue' => $overdue->count(), 'overdue_ids' => $overdue->pluck('id')->values()];

        if ($overdue->isNotEmpty()) {
            return $this->result('warning', $overdue->count() . ' of ' . $active->count() . ' active campaign(s) overdue by 30+ min: #' . $overdue->pluck('id')->implode(', #'), $data);
        }

        return $this->result('ok', $active->count() . ' active campaign(s), none overdue', $data);
    }

    /**
     * api.alert.az is served by nameservers on this same box, and callers resolve
     * it through public DNS, so the name can fail while the service is fine.
     * That is what cost satis.az 12 agent notifications on 2026-10-19..21.
     */
    private function checkDns(): array
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'api.alert.az';
        $ips = @gethostbynamel($host);

        if (!$ips) {
            return $this->result('error', "{$host} does not resolve from this server: callers using public DNS may be failing too", ['host' => $host]);
        }

        return $this->result('ok', "{$host} resolves to " . implode(', ', array_slice($ips, 0, 2)), ['host' => $host, 'ips' => $ips]);
    }

    /**
     * No worker is needed - sends and campaigns are synchronous - but
     * alerts:check still dispatches CheckAlerts every minute and nothing drains
     * it, so the table grows about 1440 rows a day.
     *
     * The hazard is start-queue.sh: its guard is `pgrep -f "queue:work"`, which
     * matches ANY account's worker on this shared box. It currently matches
     * ureb.com's worker, so alert.az never starts its own. If that worker is
     * ever down for a minute, this one starts with --tries=100 and works through
     * the whole stale backlog.
     */
    private function checkQueueBacklog(): array
    {
        $pending = DB::table('jobs')->count();
        $oldest = DB::table('jobs')->min('created_at');
        $days = $oldest ? (int) floor(($this->now->timestamp - (int) $oldest) / 86400) : 0;
        $sizeMb = (float) DB::table('information_schema.TABLES')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', 'jobs')
            ->selectRaw('ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 1) AS mb')->value('mb');
        $data = ['pending' => $pending, 'oldest_days' => $days, 'table_mb' => $sizeMb];

        if ($pending > 100000) {
            return $this->result('error', "{$pending} undrained jobs ({$sizeMb} MB, oldest {$days}d): clear them before any worker starts and replays them", $data);
        }
        if ($pending > 1000) {
            return $this->result('warning', "{$pending} undrained CheckAlerts jobs ({$sizeMb} MB, oldest {$days}d); no worker is needed, but start-queue.sh would replay these if one ever started", $data);
        }

        return $this->result('ok', "{$pending} queued job(s)", $data);
    }

    /** Price fetchers are commented out and the alerts are unused. */
    private function checkAlertsHalf(): array
    {
        $recent = DB::table('alert_history')->where('created_at', '>', $this->now->copy()->subDays(7))->count();
        if ($recent > 0) {
            return $this->result('warning', "Alerts are supposed to be off but {$recent} fired in the last 7 days", ['recent' => $recent]);
        }

        return $this->result('disabled', 'Alerts half unused (price fetchers commented out, CheckAlerts not processed); the email/SMS API is the live half',
            ['personal_alerts' => DB::table('personal_alerts')->count()]);
    }

    /** Nothing in storage/logs is rotated, and two files are appended every minute. */
    private function checkLogRotation(): array
    {
        $dir = storage_path('logs');
        $total = 0;
        $biggest = ['name' => null, 'mb' => 0.0];
        foreach (glob($dir . '/*.log') ?: [] as $file) {
            $mb = filesize($file) / 1048576;
            $total += $mb;
            if ($mb > $biggest['mb']) {
                $biggest = ['name' => basename($file), 'mb' => round($mb, 1)];
            }
        }
        $total = (int) round($total);
        $data = ['total_mb' => $total, 'largest' => $biggest];
        $detail = $biggest['name'] ? " (largest {$biggest['name']} at {$biggest['mb']} MB)" : '';

        if ($total > 5000) {
            return $this->result('error', "storage/logs is {$total} MB and never rotated{$detail}", $data);
        }
        if ($total > 300) {
            return $this->result('warning', "storage/logs is {$total} MB and never rotated{$detail}", $data);
        }

        return $this->result('ok', "storage/logs is {$total} MB", $data);
    }

    private function checkStorage(): array
    {
        $paths = ['logs' => storage_path('logs'), 'framework/cache' => storage_path('framework/cache')];
        $unwritable = array_keys(array_filter($paths, fn($p) => is_dir($p) && !is_writable($p)));

        if ($unwritable) {
            return $this->result('error', 'Not writable: storage/' . implode(', storage/', $unwritable), ['unwritable' => $unwritable]);
        }

        return $this->result('ok', 'Logging and cache writable');
    }

    /**
     * APP_DEBUG on a public API leaks environment variables on any error.
     *
     * APP_ENV is reported but NOT called wrong: routes/console.php branches on
     * it, so flipping it to production also switches the scheduler branch. That
     * is a deliberate change for someone who knows, not a config tidy-up.
     */
    private function checkAppConfig(): array
    {
        $debug = (bool) config('app.debug');
        $env = (string) config('app.env');
        $data = ['env' => $env, 'debug' => $debug];

        if ($debug) {
            return $this->result('warning', "APP_DEBUG is on (APP_ENV={$env}): error pages on this API expose environment variables, including the SES and QuickSMS credentials", $data);
        }
        if ($env !== 'production') {
            return $this->result('ok', "APP_ENV={$env} (routes/console.php branches on this; debug is off)", $data);
        }

        return $this->result('ok', 'Production config', $data);
    }

    private function result(string $status, string $message, array $data = []): array
    {
        return ['status' => $status, 'message' => $message, 'data' => $data];
    }

    private function worse(string $a, string $b): string
    {
        return (self::SEVERITY[$b] ?? 2) > (self::SEVERITY[$a] ?? 2) ? $b : $a;
    }
}
