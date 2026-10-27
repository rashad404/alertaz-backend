<?php

/*
|--------------------------------------------------------------------------
| Verification test mode
|--------------------------------------------------------------------------
|
| These were read with env() directly inside VerificationService and
| LoginAlertService, with a default of TRUE. In test mode verifyCode()
| auto-accepts the mock code below, and that path covers phone OTP, email
| verification and password reset. POST /api/auth/otp/verify is public and
| issues a Sanctum token, so test mode there means anyone can log in as any
| user with a phone number on file.
|
| Because env() returns null once `php artisan config:cache` has run, those
| true defaults would have taken effect after a single cache command, letting
| 123456 log into any account. They live here now, defaulting to FALSE, so
| test mode can only ever be switched on deliberately.
|
*/

return [

    'sms_test_mode' => (bool) env('SMS_TEST_MODE', false),

    'email_test_mode' => (bool) env('EMAIL_TEST_MODE', false),

    'mock_code' => (string) env('VERIFICATION_MOCK_CODE', '123456'),

];
