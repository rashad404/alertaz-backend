<?php

namespace App\Services\Notifications;

use App\Models\{User, PersonalAlert, Client, Message, WhatsAppTemplate};
use App\Services\WhatsAppService;

class WhatsAppChannel implements NotificationChannel
{
    public function __construct(private WhatsAppService $service) {}

    public function send(User $user, string $message, PersonalAlert $alert, array $data = []): array
    {
        return $this->deliver($user, $message, $data);
    }

    public function sendTest(User $user, string $message): array
    {
        return $this->deliver($user, $message, [], true);
    }

    private function deliver(User $user, string $text, array $data, bool $test = false): array
    {
        if (!$this->isConfigured($user)) return ['success' => false, 'error' => 'WhatsApp is not connected'];
        $client = Client::where('user_id', $user->id)->first();
        if (!$client) return ['success' => false, 'error' => 'A messaging project is required'];
        $message = Message::create([
            'client_id' => $client->id, 'channel' => 'whatsapp', 'recipient' => $this->service->normalizePhone($user->whatsapp_number),
            'content' => $text, 'status' => 'pending', 'source' => 'personal', 'is_test' => $test, 'cost' => 0,
        ]);
        $template = isset($data['whatsapp_template_id']) ? WhatsAppTemplate::where('client_id', $client->id)->find($data['whatsapp_template_id']) : null;
        $result = $template ? $this->service->sendTemplate($user->whatsapp_number, $template, $data, $message) : $this->service->sendText($user->whatsapp_number, $text, $message);
        $message->refresh();
        $message->update([
            'status' => $message->status !== 'pending' ? $message->status : ($result['success'] ? 'sent' : (!empty($result['unknown']) ? 'pending' : 'failed')),
            'provider_message_id' => $result['message_id'] ?? $message->provider_message_id, 'cost' => $result['cost'] ?? 0,
            'error_message' => $result['error'] ?? null, 'sent_at' => $message->sent_at ?? ($result['success'] ? now() : null),
        ]);
        return $result;
    }

    public function isConfigured(User $user): bool
    {
        return $this->service->connected() && $this->service->normalizePhone($user->whatsapp_number) !== null;
    }
}
