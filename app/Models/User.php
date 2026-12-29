<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    public function getEmailDeliveryFlagAttribute(): ?string
    {
        return \App\Services\EmailDelivery::reason($this->email);
    }

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, HasApiTokens;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'phone_verified_at',
        'email_verified_at',
        'google_id',
        'facebook_id',
        'wallet_id',
        'wallet_access_token',
        'wallet_refresh_token',
        'wallet_token_expires_at',
        'avatar',
        'provider',
        'provider_id',
        'telegram_chat_id',
        'whatsapp_number',
        'slack_webhook',
        'push_token',
        'notification_preferences',
        'timezone',
        'locale',
        'is_admin',
        'role',
        'balance',
        'total_spent',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'google_id',
        'facebook_id',
        'provider_id',
        'wallet_access_token',
        'wallet_refresh_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'notification_preferences' => 'array',
            'balance' => 'decimal:2',
            'total_spent' => 'decimal:2',
            'wallet_token_expires_at' => 'datetime',
        ];
    }

    /**
     * Get the user's personal alerts.
     */
    public function personalAlerts()
    {
        return $this->hasMany(PersonalAlert::class);
    }

    /**
     * Get the user's alert history.
     */
    public function alertHistory()
    {
        return $this->hasMany(AlertHistory::class);
    }

    /**
     * Get the user's push subscriptions.
     */
    public function pushSubscriptions()
    {
        return $this->hasMany(\App\Models\PushSubscription::class);
    }

    /**
     * Get the user's notification logs.
     */
    public function notificationLogs()
    {
        return $this->hasMany(\App\Models\NotificationLog::class);
    }

    /**
     * Check if user has a specific notification channel configured.
     */
    public function hasNotificationChannel($channel)
    {
        switch ($channel) {
            case 'email':
                return !empty($this->email) && $this->email_verified_at !== null;
            case 'sms':
                return !empty($this->phone) && $this->phone_verified_at !== null;
            case 'telegram':
                return !empty($this->telegram_chat_id);
            case 'whatsapp':
                return !empty($this->whatsapp_number);
            case 'slack':
                return !empty($this->slack_webhook);
            case 'push':
                // Check if user has any active push subscriptions
                return $this->pushSubscriptions()->exists();
            default:
                return false;
        }
    }

    /**
     * Get available notification channels for this user.
     */
    public function getAvailableNotificationChannels()
    {
        $channels = [];

        if ($this->hasNotificationChannel('email')) {
            $channels[] = 'email';
        }
        if ($this->hasNotificationChannel('sms')) {
            $channels[] = 'sms';
        }
        if ($this->hasNotificationChannel('telegram')) {
            $channels[] = 'telegram';
        }
        if ($this->hasNotificationChannel('whatsapp')) {
            $channels[] = 'whatsapp';
        }
        if ($this->hasNotificationChannel('slack')) {
            $channels[] = 'slack';
        }
        if ($this->hasNotificationChannel('push')) {
            $channels[] = 'push';
        }

        return $channels;
    }

    /**
     * Get the user's clients.
     */
    public function clients()
    {
        return $this->hasMany(Client::class);
    }

    /**
     * Get the user's messages through clients.
     */
    public function messages()
    {
        return $this->hasManyThrough(Message::class, Client::class);
    }

    /**
     * Get the user's allowed senders.
     */
    public function allowedSenders()
    {
        return $this->hasMany(UserAllowedSender::class);
    }

    /**
     * Add credits to user's balance.
     */
    public function addBalance(float $amount): void
    {
        $this->increment('balance', $amount);
    }

    /**
     * Deduct amount from user's balance.
     */
    public function deductBalance(float $amount): bool
    {
        if ($this->balance < $amount) {
            return false;
        }
        $this->decrement('balance', $amount);
        $this->increment('total_spent', $amount);
        return true;
    }

    /**
     * Check if user has enough balance.
     */
    public function hasEnoughBalance(float $amount): bool
    {
        return $this->balance >= $amount;
    }
}
