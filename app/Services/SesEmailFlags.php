<?php

namespace App\Services;

use Aws\SesV2\SesV2Client;
use Illuminate\Support\Facades\DB;

final class SesEmailFlags
{
    public function sync(SesV2Client $ses, ?array $screen = null): array
    {
        $previous = DB::table('email_delivery_flags')->get()->keyBy('address_hash');
        $flags = $matches = [];
        $token = null;
        do {
            $page = $ses->listSuppressedDestinations(['PageSize' => 1000] + ($token ? ['NextToken' => $token] : []));
            foreach ($page['SuppressedDestinationSummaries'] as $item) {
                $email = $item['EmailAddress'];
                $key = EmailDelivery::key($email);
                $at = $item['LastUpdateTime']->getTimestamp();
                $reason = match ($item['Reason']) {
                    'BOUNCE' => 'bounce',
                    'COMPLAINT' => 'complaint',
                };
                if ($reason === 'bounce') {
                    $old = $previous->get($key);
                    if ($old && (int)$old->reported_at === $at && in_array($old->reason, ['invalid_mailbox', 'bounce'], true)) {
                        $reason = $old->reason;
                    } else {
                        [$reason, $match] = $this->bounce($ses, $email, $at);
                        if ($match) $matches[] = $match;
                    }
                }
                $flags[$key] = ['address_hash' => $key, 'reason' => $reason, 'reported_at' => $at];
            }
            $token = $page['NextToken'];
        } while ($token);

        // A missing scan must not clear holds. Only a complete new scan can release them.
        if ($screen === null) {
            foreach ($previous as $key => $old) {
                if (in_array($old->reason, EmailDelivery::MARKETING_HOLDS, true)) {
                    $flags[$key] ??= (array) $old;
                }
            }
        } else {
            if (($screen['version'] ?? null) !== 1 || !is_int($screen['issued'] ?? null)
                || !is_array($screen['flags'] ?? null) || !is_int($screen['scanned'] ?? null)
                || $screen['scanned'] <= 0 || count($screen['flags']) > $screen['scanned']) {
                throw new \UnexpectedValueException('Invalid marketing scan');
            }
            foreach ($screen['flags'] as $key => $reason) {
                if (!in_array($reason, EmailDelivery::MARKETING_HOLDS, true)) {
                    throw new \UnexpectedValueException('Invalid marketing hold');
                }
                // A confirmed SES reason always takes precedence over a prediction.
                $flags[$key] ??= ['address_hash' => $key, 'reason' => $reason, 'reported_at' => $screen['issued']];
            }
        }

        $snapshot = ['version' => 1, 'issued' => time(), 'count' => count($flags), 'rows' => array_values($flags)];
        DB::transaction(static function () use ($snapshot, $matches) {
            EmailDelivery::replace($snapshot);
            foreach ($matches as [$id, $provider, $reason]) {
                DB::table('messages')->where('id', $id)->where('status', 'sent')
                    ->update(['status' => 'bounced', 'provider_message_id' => $provider, 'error_message' => $reason]);
            }
        });
        return $snapshot;
    }

    private function bounce(SesV2Client $ses, string $email, int $at): array
    {
        // SES insights expire. A suppression alone does not prove the mailbox is missing.
        if ($at < time() - 30 * 86400) return ['bounce', null];
        $entry = $ses->getSuppressedDestination(['EmailAddress' => $email]);
        $provider = $entry['SuppressedDestination']['Attributes']['MessageId'] ?? null;
        if (!$provider) return ['bounce', null];
        $messages = DB::table('messages')->where('channel', 'email')->where('recipient', $email)
            ->where('status', 'sent')->where('is_test', false);
        $id = (clone $messages)->where('provider_message_id', $provider)->value('id');
        $reason = 'bounce';
        try {
            $info = $ses->getMessageInsights(['MessageId' => $provider]);
        } catch (\Aws\Exception\AwsException $e) {
            if ($e->getAwsErrorCode() !== 'NotFoundException') throw $e;
            return [$reason, $id ? [$id, $provider, $reason] : null];
        }
        $sent = null;
        foreach ($info['Insights'] as $recipient) {
            if (strcasecmp($recipient['Destination'], $email) !== 0) continue;
            foreach ($recipient['Events'] as $event) {
                if ($event['Type'] === 'SEND') $sent = $event['Timestamp']->getTimestamp();
                if ($event['Type'] !== 'BOUNCE') continue;
                $bounce = $event['Details']['Bounce'] ?? [];
                if (($bounce['BounceType'] ?? '') === 'PERMANENT'
                    && preg_match('/\b5\.1\.1\b/', $bounce['DiagnosticCode'] ?? '')) {
                    $reason = 'invalid_mailbox';
                }
            }
        }
        // Older sends lack provider IDs. Only reconcile a unique, tightly matched legacy row.
        if (!$id && $sent && !empty($info['Subject'])) {
            $from = $info['FromEmailAddress'] ?? '';
            // Alert historically stored the sender's display name, not the From address.
            $senders = [$from];
            if (preg_match('/^(.+?)\s*<([^<>]+)>$/', $from, $parts)) {
                $senders = [trim($parts[1], ' "'), $parts[2]];
            }
            $ids = $messages->whereNull('provider_message_id')->where('subject', $info['Subject'])
                ->whereIn('sender', $senders)->whereBetween('sent_at', [date('Y-m-d H:i:s', $sent-3), date('Y-m-d H:i:s', $sent+3)])
                ->limit(2)->pluck('id');
            if ($ids->count() === 1) $id = $ids->first();
        }
        return [$reason, $id ? [$id, $provider, $reason] : null];
    }
}
