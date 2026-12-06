<?php

namespace App\Services;

use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MessageLinkTracker
{
    public function create(Message $message, string $destination): string
    {
        $destination = html_entity_decode($destination, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (!filter_var($destination, FILTER_VALIDATE_URL) || !in_array(parse_url($destination, PHP_URL_SCHEME), ['http', 'https'])) {
            throw new \InvalidArgumentException('Message links must use a valid HTTP or HTTPS URL');
        }
        $code = Str::random(16);
        DB::table('message_links')->insert(['message_id' => $message->id, 'code' => $code, 'destination' => $destination, 'created_at' => now(), 'updated_at' => now()]);
        return $code;
    }

    public function rewrite(Message $message, string $content): string
    {
        // Email HTML: rewrite destinations, not image sources or CSS resources.
        if (preg_match('/<\w+\b[^>]*>/', $content)) {
            return preg_replace_callback('/(href\s*=\s*)([\'"])(https?:\/\/[^\'"]+)\2/i', fn($m) => $m[1].$m[2].$this->url($message, $m[3]).$m[2], $content);
        }
        return preg_replace_callback('~https?://[^\s<>"\']+~u', function ($m) use ($message) {
            $url = rtrim($m[0], '.,;!?)');
            return $this->url($message, $url).substr($m[0], strlen($url));
        }, $content);
    }

    private function url(Message $message, string $destination): string
    {
        return rtrim(config('whatsapp.tracking_url'), '/').'/'.$this->create($message, $destination);
    }
}
