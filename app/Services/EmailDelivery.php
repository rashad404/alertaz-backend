<?php

namespace App\Services;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;

final class EmailDelivery
{
    public const MARKETING_HOLDS = [
        'suspect_format', 'suspect_sample', 'suspect_typo', 'suspect_disposable',
        'suspect_domain', 'dns_pending',
    ];

    public static function key(string $address): string
    {
        return hash('sha256', strtolower(trim($address)));
    }

    public static function reason(?string $address): ?string
    {
        if (!$address) return null;
        return DB::table('email_delivery_flags')->where('address_hash', self::key($address))->value('reason');
    }

    public static function blocked(?string $address, bool $marketing = false): bool
    {
        $reason = self::reason($address);
        return $reason !== null && ($marketing || in_array($reason, ['invalid_mailbox', 'bounce'], true));
    }

    public static function guard(MessageSending $event): ?bool
    {
        foreach (['getTo', 'getCc', 'getBcc'] as $method) {
            foreach ($event->message->$method() ?? [] as $key => $value) {
                // SwiftMailer uses address keys, Symfony Mailer uses Address objects.
                $address = is_object($value) ? $value->getAddress() : $key;
                if (self::blocked($address)) return false;
            }
        }
        return null;
    }

    // Only the local CLI imports a complete snapshot. No address or AWS key crosses apps.
    public static function replace(array $snapshot): void
    {
        $rows = $snapshot['rows'] ?? null;
        if (($snapshot['version'] ?? null) !== 1 || !is_array($rows) || !array_is_list($rows)
            || count($rows) !== ($snapshot['count'] ?? null) || abs(time() - ($snapshot['issued'] ?? 0)) > 600) {
            throw new \UnexpectedValueException('Incomplete or stale email flags');
        }
        $seen = [];
        foreach ($rows as $row) {
            $key = $row['address_hash'] ?? '';
            if (!preg_match('/^[a-f0-9]{64}$/D', $key) || isset($seen[$key]) || count($row) !== 3
                || !is_int($row['reported_at'] ?? null) || $row['reported_at'] <= 0
                || !in_array($row['reason'] ?? '', ['invalid_mailbox', 'bounce', 'complaint', ...self::MARKETING_HOLDS], true)) {
                throw new \UnexpectedValueException('Invalid email flag');
            }
            $seen[$key] = true;
        }
        DB::transaction(static function () use ($rows) {
            DB::table('email_delivery_flags')->delete();
            foreach (array_chunk($rows, 500) as $batch) DB::table('email_delivery_flags')->insert($batch);
        });
    }
}
