<?php

namespace Tests\Feature;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BrowserIdleTest extends TestCase
{
    public function test_idle_window_uses_last_successful_request_and_preserves_other_checks(): void
    {
        $this->travelTo(now()->startOfSecond());
        $check = Sanctum::$accessTokenAuthenticationCallback;
        $token = new PersonalAccessToken();
        $user = new User();
        $user->role = 'user';
        $user->is_admin = false;
        $token->setRelation('tokenable', $user);
        $token->name = 'auth-token';
        $token->created_at = now()->subDays(60);
        $this->assertFalse($check($token, true));
        $token->last_used_at = now()->subDays(30);
        $this->assertFalse($check($token, true));
        $token->last_used_at = now()->subDays(29);
        $this->assertTrue($check($token, true));
        $this->assertFalse($check($token, false));
        $user->role = 'admin';
        $user->is_admin = true;
        $this->assertFalse($check($token, true));
        $token->last_used_at = now()->subMinutes(119);
        $this->assertTrue($check($token, true));
        $token->name = 'integration';
        $token->last_used_at = now()->subDays(90);
        $this->assertTrue($check($token, true));
        $this->assertFalse($check($token, false));
    }
}
