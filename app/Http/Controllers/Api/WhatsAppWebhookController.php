<?php

namespace App\Http\Controllers\Api;

use App\Events\WhatsAppMessageReceived;
use App\Http\Controllers\Controller;
use App\Models\{CampaignDelivery, Message, WhatsAppInboundMessage};
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request)
    {
        $expected = (string) config('whatsapp.verify_token');
        abort_unless($expected !== '' && $request->query('hub_mode') === 'subscribe' && hash_equals($expected, (string) $request->query('hub_verify_token')), 403);
        return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request)
    {
        $secret = (string) config('whatsapp.app_secret');
        $signature = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        abort_unless($secret !== '' && hash_equals($signature, (string) $request->header('X-Hub-Signature-256')), 403);
        abort_unless($request->input('object') === 'whatsapp_business_account', 400);
        foreach ($request->input('entry', []) as $entry) {
            if ((string) ($entry['id'] ?? '') !== (string) config('whatsapp.business_account_id')) continue;
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];
                if ((string) ($value['metadata']['phone_number_id'] ?? '') !== (string) config('whatsapp.phone_number_id')) continue;
                foreach ($value['statuses'] ?? [] as $status) $this->status($status);
                foreach ($value['messages'] ?? [] as $incoming) {
                    $phone = app(WhatsAppService::class)->normalizePhone($incoming['from'] ?? '');
                    if (!$phone || empty($incoming['id']) || !ctype_digit((string) ($incoming['timestamp'] ?? ''))) continue;
                    $received = Carbon::createFromTimestamp((int) $incoming['timestamp'])->min(now());
                    $message = WhatsAppInboundMessage::firstOrCreate(['provider_message_id' => $incoming['id']], [
                        'phone' => $phone, 'phone_number_id' => config('whatsapp.phone_number_id'), 'payload' => $value, 'received_at' => $received,
                    ]);
                    if ($message->wasRecentlyCreated) event(new WhatsAppMessageReceived($message));
                }
            }
        }
        return response()->json(['received' => true]);
    }

    private function status(array $event): void
    {
        if (empty($event['id']) || !in_array($event['status'] ?? '', ['sent', 'delivered', 'read', 'failed'])) return;
        DB::transaction(function () use ($event) {
            $query = Message::where('channel', 'whatsapp');
            // Correlate early callbacks before the send HTTP response has returned.
            if (ctype_digit((string) ($event['biz_opaque_callback_data'] ?? ''))) $query->whereKey((int) $event['biz_opaque_callback_data']);
            else $query->where('provider_message_id', $event['id']);
            $message = $query->lockForUpdate()->first();
            if (!$message || ($message->provider_message_id && $message->provider_message_id !== $event['id'])) return;
            if (!empty($event['recipient_id']) && app(WhatsAppService::class)->normalizePhone($event['recipient_id']) !== $message->recipient) return;
            $at = ctype_digit((string) ($event['timestamp'] ?? '')) ? Carbon::createFromTimestamp((int) $event['timestamp'])->min(now()) : now();
            $changes = ['provider_message_id' => $event['id']];
            $state = null;
            if ($event['status'] === 'read' || $event['status'] === 'delivered') {
                $changes['sent_at'] = $message->sent_at ?? $at;
                $changes['delivered_at'] = $message->delivered_at ?? $at;
                if ($event['status'] === 'read') $changes['opened_at'] = $message->opened_at ?? $at;
                $changes['status'] = ($event['status'] === 'read' || $message->opened_at) ? 'opened' : 'delivered';
                $state = 'delivered';
            } elseif ($event['status'] === 'sent' && !$message->delivered_at && $message->status !== 'failed') {
                $changes += ['status' => 'sent', 'sent_at' => $message->sent_at ?? $at];
            } elseif ($event['status'] === 'failed' && $message->status !== 'failed' && !$message->delivered_at && !$message->opened_at) {
                $code = (int) ($event['errors'][0]['code'] ?? 0);
                $changes += ['status' => 'failed', 'error_code' => $code, 'error_message' => $event['errors'][0]['title'] ?? 'WhatsApp delivery failed', 'cost' => 0];
                $state = in_array($code, [131026, 132001, 132015, 132016]) ? 'fallback' : 'failed';
            }
            $message->update($changes);
            if ($state && $message->campaign_delivery_id) {
                // Duplicate/late failure callbacks cannot restart an already completed fallback.
                CampaignDelivery::whereKey($message->campaign_delivery_id)->whereIn('state', $state === 'delivered' ? ['processing', 'accepted', 'unknown', 'fallback'] : ['processing', 'accepted', 'unknown'])
                    ->where('next_channel', 1)->update(['state' => $state, 'updated_at' => now()]);
            }
        });
    }
}
