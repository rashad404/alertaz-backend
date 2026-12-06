<?php

namespace App\Services;

use App\Models\Message;
use App\Models\WhatsAppInboundMessage;
use App\Models\WhatsAppTemplate;
use Illuminate\Support\Facades\Http;

class WhatsAppService
{
    public function connected(): bool
    {
        foreach (['phone_number_id', 'business_account_id', 'access_token', 'app_secret', 'verify_token'] as $key) {
            if (!config("whatsapp.$key")) return false;
        }
        return true;
    }

    public function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/[\s().-]/', '', trim($phone ?? ''));
        if (str_starts_with($digits, '00')) $digits = '+'.substr($digits, 2);
        if (preg_match('/^0\d{9}$/', $digits)) $digits = '+994'.substr($digits, 1);
        elseif (preg_match('/^\d{9}$/', $digits)) $digits = '+994'.$digits;
        elseif (preg_match('/^[1-9]\d{7,14}$/', $digits)) $digits = '+'.$digits;
        return preg_match('/^\+[1-9]\d{7,14}$/', $digits) ? $digits : null;
    }

    public function sendTemplate(string $phone, WhatsAppTemplate $template, array $variables, ?Message $message = null): array
    {
        if (!$this->connected()) return $this->failure('WhatsApp is not connected');
        if ($template->meta_status !== 'APPROVED') return $this->failure('Template is not approved', 132001, true);
        $parameters = [];
        foreach ($template->variables ?? [] as $key) {
            if (!isset($variables[$key]) || !is_scalar($variables[$key]) || (string) $variables[$key] === '') {
                return $this->failure('Missing template variable: '.$key);
            }
            $value = (string) $variables[$key];
            if ($message) $value = app(MessageLinkTracker::class)->rewrite($message, $value);
            $parameters[] = ['type' => 'text', 'text' => $value];
        }
        if ($message) {
            $rendered = $template->body;
            foreach ($parameters as $index => $parameter) $rendered = str_replace('{{'.($index + 1).'}}', $parameter['text'], $rendered);
            $message->update(['content' => $rendered]);
        }
        $components = $parameters ? [['type' => 'body', 'parameters' => $parameters]] : [];
        if ($template->button) {
            if (!$message) return $this->failure('Tracked template buttons require a message record');
            $destination = app(TemplateRenderer::class)->render($template->button['destination'], $variables);
            $code = app(MessageLinkTracker::class)->create($message, $destination);
            $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $code]]];
        }
        return $this->send($phone, [
            'type' => 'template',
            'template' => ['name' => $template->name, 'language' => ['code' => $template->language], 'components' => $components],
        ], $message, (float) config('whatsapp.'.strtolower($template->category).'_usd') * config('whatsapp.usd_azn'));
    }

    public function sendText(string $phone, string $text, ?Message $message = null): array
    {
        if (!$this->connected()) return $this->failure('WhatsApp is not connected');
        $normalized = $this->normalizePhone($phone);
        $open = $normalized && WhatsAppInboundMessage::where('phone', $normalized)
            ->where('phone_number_id', config('whatsapp.phone_number_id'))
            ->where('received_at', '>', now()->subHours(24))->exists();
        if (!$open) return $this->failure('An approved template is required outside the 24-hour customer window');
        if ($message) $text = app(MessageLinkTracker::class)->rewrite($message, $text);
        return $this->send($phone, ['type' => 'text', 'text' => ['body' => $text]], $message, 0);
    }

    private function send(string $phone, array $payload, ?Message $message, float $cost): array
    {
        $phone = $this->normalizePhone($phone);
        if (!$phone) return $this->failure('Invalid phone number', 131026, true);
        $payload += ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => ltrim($phone, '+')];
        if ($message) $payload['biz_opaque_callback_data'] = (string) $message->id;
        try {
            // Never retry an ambiguous POST: Meta may already have accepted it.
            $response = $this->request()->post($this->url(config('whatsapp.phone_number_id').'/messages'), $payload);
            $id = $response->json('messages.0.id');
            if ($response->successful() && $id) return ['success' => true, 'message_id' => $id, 'cost' => round($cost, 4)];
            $code = (int) $response->json('error.code', 0);
            return $this->failure($response->json('error.message', 'Meta did not confirm delivery'), $code, in_array($code, [131026, 132001, 132015, 132016]), $response->serverError() || $response->successful());
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            return $this->failure('Meta response was not received; delivery requires reconciliation', 0, false, true);
        }
    }

    public function submit(WhatsAppTemplate $template): void
    {
        abort_unless($this->connected(), 422, 'WhatsApp is not connected');
        $body = ['type' => 'BODY', 'text' => $template->body];
        if ($template->variables) $body['example'] = ['body_text' => [$template->examples]];
        $components = [$body];
        if ($template->button) $components[] = ['type' => 'BUTTONS', 'buttons' => [[
            'type' => 'URL', 'text' => $template->button['text'],
            'url' => rtrim(config('whatsapp.tracking_url'), '/').'/{{1}}',
            'example' => [rtrim(config('whatsapp.tracking_url'), '/').'/template_preview'],
        ]]];
        $response = $this->request()->post($this->url(config('whatsapp.business_account_id').'/message_templates'), [
            'name' => $template->name, 'language' => $template->language,
            'category' => strtoupper($template->category), 'components' => $components,
        ]);
        if (!$response->successful()) abort(422, $response->json('error.message', 'Template submission failed'));
        $template->update(['meta_id' => $response->json('id'), 'meta_status' => $response->json('status', 'PENDING'), 'synced_at' => now()]);
    }

    public function sync(int $clientId): void
    {
        abort_unless($this->connected(), 422, 'WhatsApp is not connected');
        $after = null;
        do {
            $response = $this->request()->get($this->url(config('whatsapp.business_account_id').'/message_templates'), array_filter([
                'fields' => 'id,name,language,status,category,rejected_reason', 'limit' => 100, 'after' => $after,
            ]));
            abort_unless($response->successful(), 502, 'Could not sync Meta template statuses');
            foreach ($response->json('data', []) as $remote) {
                WhatsAppTemplate::where('client_id', $clientId)->where('name', $remote['name'])->where('language', $remote['language'])->update([
                    'meta_id' => $remote['id'], 'meta_status' => $remote['status'], 'category' => strtolower($remote['category']),
                    'rejection_reason' => $remote['rejected_reason'] ?? null, 'synced_at' => now(),
                ]);
            }
            // Follow a cursor on our fixed Graph host, never a remote pagination URL.
            $after = $response->json('paging.next') ? $response->json('paging.cursors.after') : null;
        } while ($after);
    }

    private function request() { return Http::withToken(config('whatsapp.access_token'))->acceptJson()->connectTimeout(10)->timeout(25); }
    private function url(string $path): string { return 'https://graph.facebook.com/'.config('whatsapp.graph_version').'/'.$path; }
    private function failure(string $error, int $code = 0, bool $fallback = false, bool $unknown = false): array
    {
        return ['success' => false, 'error' => $error, 'error_code' => $code, 'fallback' => $fallback, 'unknown' => $unknown, 'cost' => 0];
    }
}
