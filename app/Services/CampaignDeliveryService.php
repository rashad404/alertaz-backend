<?php

namespace App\Services;

use App\Models\{Campaign, CampaignDelivery, Cooldown, Customer, Message, WhatsAppTemplate};
use Illuminate\Support\Facades\DB;

class CampaignDeliveryService
{
    public function deliver(Campaign $campaign, array $variables, ?string $phone, ?string $email, ?int $customerId, ?int $serviceId, bool $test = false): array
    {
        if ($campaign->channel === 'whatsapp' && !app(WhatsAppService::class)->connected()) return ['success' => false, 'error' => 'WhatsApp is not connected'];
        if (!$campaign->isWithinRunWindow(now()->hour)) return ['success' => false, 'deferred' => true];
        $delivery = DB::transaction(function () use ($campaign, $variables, $phone, $email, $customerId, $serviceId, $test) {
            // Serialize claims for a customer across concurrent workers/channels.
            if ($customerId) Customer::whereKey($customerId)->lockForUpdate()->firstOrFail();
            if (!$test && $customerId) {
                if (Cooldown::isInCooldown($campaign->id, $serviceId ? 'service' : 'customer', $serviceId ?? $customerId, $campaign->cooldown_days ?? 0)) return null;
                if (CampaignDelivery::where('campaign_id', $campaign->id)->where('customer_id', $customerId)
                    ->where('service_id', $serviceId)->whereIn('state', ['ready', 'processing', 'accepted', 'unknown', 'fallback'])
                    ->where('payload->test', false)->exists()) return null;
            }
            $eventKey = hash('sha256', implode(':', [$campaign->id, $customerId, $serviceId, $campaign->isOneTime() ? 'once' : ($campaign->run_count ?? 0), $test ? \Illuminate\Support\Str::uuid() : 'live']));
            if (CampaignDelivery::where('event_key', $eventKey)->exists()) return null;
            $channels = $campaign->channel === 'both' ? ['sms', 'email'] : [$campaign->channel];
            if ($campaign->channel === 'whatsapp') $channels = array_merge($channels, array_values(array_intersect($campaign->fallback_channels ?? [], ['sms', 'email'])));
            return CampaignDelivery::create([
                'campaign_id' => $campaign->id, 'customer_id' => $customerId, 'service_id' => $serviceId, 'event_key' => $eventKey,
                'payload' => compact('variables', 'phone', 'email', 'channels', 'test'),
            ]);
        });
        if (!$delivery) return ['success' => false, 'skipped' => true];
        return $this->resume($delivery) + ['delivery_id' => $delivery->id];
    }

    public function resume(CampaignDelivery $delivery): array
    {
        $campaign = $delivery->campaign;
        if (!$campaign || !$campaign->isWithinRunWindow(now()->hour)) return ['success' => false, 'deferred' => true];
        if (in_array($campaign->status, ['paused', 'cancelled']) || $campaign->hasEnded()) return ['success' => false, 'deferred' => true];
        $claimed = DB::transaction(function () use ($delivery) {
            $delivery->refresh();
            return CampaignDelivery::whereKey($delivery->id)->whereIn('state', ['ready', 'fallback'])->update(['state' => 'processing', 'updated_at' => now()]);
        });
        if (!$claimed) return ['success' => false, 'skipped' => true];
        $payload = $delivery->payload;
        $renderer = app(TemplateRenderer::class);
        foreach (array_slice($payload['channels'], $delivery->next_channel, null, true) as $index => $channel) {
            $recipient = $channel === 'email' ? ($payload['email'] ?? '') : (app(WhatsAppService::class)->normalizePhone($payload['phone'] ?? '') ?? '');
            if (!$recipient) continue;
            $variables = $payload['variables'];
            $subject = $channel === 'email' ? $renderer->render($campaign->email_subject ?? '', $variables) : null;
            $template = $channel === 'whatsapp' ? WhatsAppTemplate::where('client_id', $campaign->client_id)->find($campaign->whatsapp_template_id) : null;
            $content = $renderer->render($channel === 'email' ? ($campaign->email_body ?? '') : ($channel === 'sms' ? ($campaign->message_template ?? '') : ($template?->body ?? '')), $variables);
            $message = Message::create([
                'client_id' => $campaign->client_id, 'campaign_id' => $campaign->id, 'campaign_delivery_id' => $delivery->id,
                'customer_id' => $delivery->customer_id, 'service_id' => $delivery->service_id, 'channel' => $channel,
                'recipient' => $recipient, 'content' => $content, 'subject' => $subject, 'status' => 'pending',
                'sender' => $channel === 'sms' ? $campaign->sender : ($channel === 'email' ? $campaign->email_sender : config('whatsapp.phone_number_id')),
                'source' => 'campaign', 'is_test' => $payload['test'], 'cost' => 0, 'segments' => 1,
            ]);
            $delivery->update(['next_channel' => $index + 1]);
            try {
                if ($channel === 'whatsapp') {
                    $result = $template ? app(WhatsAppService::class)->sendTemplate($recipient, $template, $variables, $message)
                        : ['success' => false, 'fallback' => true, 'error' => 'Template is not available'];
                } else {
                    $content = app(MessageLinkTracker::class)->rewrite($message, $content);
                    if ($channel === 'sms') $content = $renderer->sanitizeForSMS($content);
                    $message->update(['content' => $content]);
                    if (!$content || ($channel === 'email' && !$subject)) {
                        $result = ['success' => false, 'error' => 'Message content is empty', 'fallback' => true];
                    } elseif ($channel === 'sms' && !$renderer->isSingleSegmentSMS($content)) {
                        $result = ['success' => false, 'error' => 'SMS must fit one GSM-7 segment (160 septets)', 'fallback' => true];
                    } else {
                        $sender = app(MessageSender::class);
                        $result = $channel === 'sms' ? $sender->sendSms(ltrim($recipient, '+'), $content, $campaign->sender ?? 'Alert.az') : $sender->sendEmail($recipient, $subject, $content, $campaign->email_sender);
                        // A provider/network failure is not proof that an SMS/email was not delivered.
                        if (!$result['success']) $result['unknown'] = true;
                    }
                }
            } catch (\InvalidArgumentException $e) {
                $result = ['success' => false, 'error' => $e->getMessage(), 'fallback' => true];
            } catch (\Throwable $e) {
                $result = ['success' => false, 'error' => 'Delivery requires reconciliation', 'unknown' => true];
                report($e);
            }
            DB::transaction(function () use ($message, $result) {
                $current = Message::lockForUpdate()->findOrFail($message->id);
                $changes = ['provider_message_id' => $result['message_id'] ?? $current->provider_message_id, 'cost' => $current->status === 'failed' ? 0 : ($result['cost'] ?? 0)];
                if ($current->status === 'pending') $changes += [
                    'status' => $result['success'] ? 'sent' : (!empty($result['unknown']) ? 'pending' : 'failed'),
                    'sent_at' => $result['success'] ? now() : null, 'error_message' => $result['error'] ?? null, 'error_code' => $result['error_code'] ?? null,
                ];
                $current->update($changes);
            });
            if (!$payload['test']) {
                if ($channel === 'sms') { $result['success'] ? $campaign->incrementSentCount() : $campaign->incrementFailedCount(); $campaign->addCost($result['cost'] ?? 0); }
                if ($channel === 'email') { $result['success'] ? $campaign->incrementEmailSentCount() : $campaign->incrementEmailFailedCount(); $campaign->addEmailCost($result['cost'] ?? 0); }
            }
            if ($result['success'] || !empty($result['unknown'])) {
                // A webhook may already have moved this delivery to fallback/delivered.
                CampaignDelivery::whereKey($delivery->id)->where('state', 'processing')->update(['state' => !empty($result['unknown']) ? 'unknown' : ($channel === 'whatsapp' ? 'accepted' : 'delivered')]);
                $this->recordCooldown($delivery);
                return $result;
            }
            if (empty($result['fallback'])) { $delivery->update(['state' => 'failed']); return $result; }
        }
        $delivery->update(['state' => 'failed']);
        return ['success' => false, 'error' => 'No deliverable channel remains'];
    }

    private function recordCooldown(CampaignDelivery $delivery): void
    {
        if ($delivery->payload['test'] || !$delivery->customer_id) return;
        $campaign = $delivery->campaign;
        if ($delivery->service_id) Cooldown::recordForService($campaign->client_id, $campaign->id, $delivery->service_id);
        else Cooldown::recordForCustomer($campaign->client_id, $campaign->id, $delivery->customer_id);
    }
}
