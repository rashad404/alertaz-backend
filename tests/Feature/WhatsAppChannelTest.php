<?php

namespace Tests\Feature;

use App\Models\{Campaign, CampaignDelivery, Client, Customer, Message, User, WhatsAppInboundMessage, WhatsAppTemplate};
use App\Services\{CampaignDeliveryService, CampaignExecutor, MessageLinkTracker, MessageSender, TemplateRenderer, WhatsAppService};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Tests\TestCase;

class WhatsAppChannelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Isolated SQLite only. Historical migrations rebuild the old campaign schema.
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('email'); $t->string('password')->nullable(); $t->timestamps(); });
        Schema::create('clients', function (Blueprint $t) { $t->id(); $t->foreignId('user_id'); $t->string('name'); $t->string('status')->default('active'); $t->string('api_token')->nullable(); $t->timestamps(); });
        foreach (['2026_01_24_200001_create_service_types_table.php', '2026_01_24_200002_create_customers_table.php', '2026_01_24_200003_create_services_table.php', '2026_01_24_200004_create_campaigns_table.php', '2026_01_24_200005_create_messages_table.php', '2026_01_24_200006_create_cooldowns_table.php', '2026_01_25_221009_add_is_test_to_messages_table.php', '2026_01_26_015711_add_source_to_messages_table.php', '2026_12_06_000001_add_whatsapp_channel.php'] as $file) (require database_path('migrations/'.$file))->up();
        config(['whatsapp.phone_number_id' => '100', 'whatsapp.business_account_id' => '200', 'whatsapp.access_token' => 'test-token', 'whatsapp.app_secret' => 'test-secret', 'whatsapp.verify_token' => 'verify-test']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setTime(12, 0));
        User::forceCreate(['id' => 1, 'name' => 'Owner', 'email' => 'owner@alert.az']);
        Client::create(['id' => 1, 'user_id' => 1, 'name' => 'Project']);
    }

    private function template(string $status = 'APPROVED'): WhatsAppTemplate
    {
        return WhatsAppTemplate::create(['client_id' => 1, 'name' => 'renewal', 'language' => 'az', 'category' => 'utility', 'body' => 'Salam {{1}}', 'variables' => ['name'], 'examples' => ['Rashad'], 'meta_status' => $status]);
    }

    private function campaign(string $status = 'APPROVED'): Campaign
    {
        return Campaign::create(['client_id' => 1, 'name' => 'Renewal', 'channel' => 'whatsapp', 'whatsapp_template_id' => $this->template($status)->id, 'fallback_channels' => ['sms', 'email'], 'message_template' => 'Salam {{name}} https://sayt.az/dashboard', 'email_subject' => 'Renewal', 'email_body' => 'Renew https://sayt.az/dashboard', 'campaign_type' => 'automated', 'target_type' => 'customer', 'status' => 'active', 'run_start_hour' => 9, 'run_end_hour' => 18, 'cooldown_days' => 7, 'check_interval_minutes' => 60]);
    }

    private function customer(): Customer
    {
        return Customer::create(['client_id' => 1, 'external_id' => '123', 'name' => 'Rashad', 'phone' => '0501234567', 'email' => 'customer@alert.az']);
    }

    private function deliver(Campaign $campaign, Customer $customer): array
    {
        return app(CampaignDeliveryService::class)->deliver($campaign, ['name' => $customer->name], $customer->phone, $customer->email, $customer->id, null);
    }

    private function webhook(array $value, bool $signed = true)
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '200', 'changes' => [['value' => $value + ['metadata' => ['phone_number_id' => '100']]]]]]]);
        return $this->call('POST', '/api/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $signed ? 'sha256='.hash_hmac('sha256', $body, 'test-secret') : 'invalid'], $body);
    }

    public function test_approved_template_send_has_normalized_phone_variables_button_and_cost(): void
    {
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $template = $this->template(); $template->update(['button' => ['text' => 'Renew', 'destination' => 'https://sayt.az/dashboard']]);
        $message = Message::create(['client_id' => 1, 'channel' => 'whatsapp', 'recipient' => '+994501234567', 'content' => 'Salam', 'status' => 'pending']);
        $result = app(WhatsAppService::class)->sendTemplate('050 123-45-67', $template, ['name' => 'Rashad'], $message);
        $this->assertTrue($result['success']); $this->assertSame(0.036, $result['cost']);
        Http::assertSent(fn($request) => $request['to'] === '994501234567' && $request['template']['components'][0]['parameters'][0]['text'] === 'Rashad' && $request['template']['components'][1]['sub_type'] === 'url');
        $this->assertSame(1, DB::table('message_links')->count());
    }

    public function test_disconnected_channel_never_sends_or_falls_back(): void
    {
        $campaign = $this->campaign(); config(['whatsapp.access_token' => null]);
        $this->mock(MessageSender::class)->shouldNotReceive('sendSms');
        $this->assertFalse($this->deliver($campaign, $this->customer())['success']); Http::assertNothingSent();
    }

    public function test_unapproved_template_falls_back_once_and_applies_cooldown(): void
    {
        $campaign = $this->campaign('PENDING'); $customer = $this->customer();
        $this->mock(MessageSender::class, function ($mock) { $mock->shouldReceive('sendSms')->once()->andReturn(['success' => true, 'message_id' => 'sms1', 'cost' => 0.05]); $mock->shouldNotReceive('sendEmail'); });
        $this->assertTrue($this->deliver($campaign, $customer)['success']);
        $this->assertFalse($this->deliver($campaign, $customer)['success']);
        $campaign->update(['run_count' => 1]);
        $this->assertFalse($this->deliver($campaign, $customer)['success']);
        Http::assertNothingSent(); $this->assertSame(1, Message::whereNotNull('sent_at')->count());
    }

    public function test_accepted_whatsapp_never_sends_fallback_and_blocks_duplicate_execution(): void
    {
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $this->mock(MessageSender::class)->shouldNotReceive('sendSms');
        $campaign = $this->campaign(); $customer = $this->customer();
        $this->assertTrue($this->deliver($campaign, $customer)['success']);
        $this->assertFalse($this->deliver($campaign, $customer)['success']); Http::assertSentCount(1);
    }

    public function test_undeliverable_webhook_queues_fallback_once_and_respects_quiet_hours(): void
    {
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.1']]])]);
        $campaign = $this->campaign(); $this->deliver($campaign, $this->customer());
        $event = ['statuses' => [['id' => 'wamid.1', 'status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'Undeliverable']]]]];
        $this->webhook($event)->assertOk();
        $delivery = CampaignDelivery::first(); $this->assertSame('fallback', $delivery->state);
        $this->travelTo(now()->setTime(22, 0));
        $this->assertTrue(app(CampaignDeliveryService::class)->resume($delivery)['deferred']);
        $this->travelTo(now()->addDay()->setTime(10, 0));
        $this->mock(MessageSender::class)->shouldReceive('sendSms')->once()->andReturn(['success' => true, 'cost' => 0.05]);
        $this->assertTrue(app(CampaignDeliveryService::class)->resume($delivery)['success']);
        $this->webhook($event)->assertOk();
        $this->assertFalse(app(CampaignDeliveryService::class)->resume($delivery)['success']);
        $this->assertSame('delivered', $delivery->fresh()->state);
    }

    public function test_bad_signature_and_token_are_rejected_and_statuses_are_monotonic(): void
    {
        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-test&hub.challenge=123')->assertOk()->assertSee('123');
        $this->get('/api/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=wrong')->assertForbidden();
        $message = Message::create(['client_id' => 1, 'channel' => 'whatsapp', 'recipient' => '+994501234567', 'content' => 'Salam', 'status' => 'sent', 'provider_message_id' => 'wamid.1']);
        $read = ['statuses' => [['id' => 'wamid.1', 'status' => 'read']]];
        $this->webhook($read, false)->assertForbidden(); $this->assertNull($message->fresh()->opened_at);
        $this->webhook($read)->assertOk();
        $this->webhook(['statuses' => [['id' => 'wamid.1', 'status' => 'sent']]])->assertOk();
        $this->webhook(['statuses' => [['id' => 'wamid.1', 'status' => 'failed', 'errors' => [['code' => 131026]]]]])->assertOk();
        $this->assertSame('opened', $message->fresh()->status); $this->assertNotNull($message->fresh()->delivered_at);
    }

    public function test_inbound_is_idempotent_and_opens_only_a_real_24_hour_window(): void
    {
        Http::fake(['*' => Http::response(['messages' => [['id' => 'outgoing1']]])]);
        $service = app(WhatsAppService::class);
        $this->assertFalse($service->sendText('0501234567', 'Salam')['success']);
        $incoming = ['messages' => [['id' => 'incoming1', 'from' => '994501234567', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Salam']]]];
        $this->webhook($incoming)->assertOk(); $this->webhook($incoming)->assertOk();
        $this->assertSame(1, WhatsAppInboundMessage::count());
        $this->assertTrue($service->sendText('0501234567', 'Salam')['success']);
        $this->travel(24)->hours(); $this->assertFalse($service->sendText('0501234567', 'Salam')['success']);
        Http::assertSentCount(1);
    }

    public function test_click_redirect_records_once_without_changing_delivery_status(): void
    {
        $message = Message::create(['client_id' => 1, 'channel' => 'sms', 'recipient' => '+994501234567', 'content' => 'Salam', 'status' => 'delivered']);
        $code = app(MessageLinkTracker::class)->create($message, 'https://sayt.az/dashboard');
        $this->head('/api/r/'.$code)->assertRedirect('https://sayt.az/dashboard'); $this->assertNull($message->fresh()->clicked_at);
        $this->get('/api/r/'.$code)->assertRedirect('https://sayt.az/dashboard');
        $at = $message->fresh()->clicked_at; $this->travel(1)->hour();
        $this->get('/api/r/'.$code)->assertRedirect(); $this->assertTrue($at->equalTo($message->fresh()->clicked_at));
        $this->assertSame('delivered', $message->fresh()->status);
    }

    public function test_long_sms_falls_back_to_email_without_sending_paid_segments(): void
    {
        $campaign = $this->campaign('PENDING'); $campaign->update(['message_template' => str_repeat('a', 161)]);
        $this->mock(MessageSender::class, function ($mock) { $mock->shouldNotReceive('sendSms'); $mock->shouldReceive('sendEmail')->once()->andReturn(['success' => true, 'cost' => 0.01]); });
        $this->assertTrue($this->deliver($campaign, $this->customer())['success']);
        $renderer = app(TemplateRenderer::class);
        $this->assertTrue($renderer->isSingleSegmentSMS(str_repeat('a', 160)));
        $this->assertFalse($renderer->isSingleSegmentSMS(str_repeat('^', 81)));
        $this->assertSame('Salam, gununuz xeyir!', $renderer->sanitizeForSMS('Salam, gününüz xeyir!'));
    }

    public function test_meta_unknown_failure_does_not_trigger_fallback(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'Server error']], 500)]);
        $this->mock(MessageSender::class)->shouldNotReceive('sendSms');
        $this->assertTrue($this->deliver($this->campaign(), $this->customer())['unknown']);
        $this->assertSame('unknown', CampaignDelivery::first()->state);
    }

    public function test_template_sync_and_submission_use_meta_and_enforce_project_ownership(): void
    {
        $template = $this->template('DRAFT');
        Http::fake(['*' => Http::response(['data' => [['id' => 'meta1', 'name' => 'renewal', 'language' => 'az', 'status' => 'APPROVED', 'category' => 'UTILITY']]])]);
        app(WhatsAppService::class)->sync(1); $this->assertSame('APPROVED', $template->fresh()->meta_status);
        Http::fake(['*' => Http::response(['id' => 'meta2', 'status' => 'PENDING'])]);
        app(WhatsAppService::class)->submit($template);
        Http::assertSent(fn($r) => $r->method() === 'POST' && $r['components'][0]['example']['body_text'] === [['Rashad']]);
        User::forceCreate(['id' => 2, 'name' => 'Other', 'email' => 'other@alert.az']);
        $this->actingAs(User::find(2))->getJson('/api/projects/1/whatsapp/templates')->assertNotFound();
    }
    public function test_existing_domain_email_campaign_targets_only_domain_services(): void
    {
        $customer = $this->customer();
        foreach ([1 => 'domain', 2 => 'hosting'] as $id => $key) {
            \App\Models\ServiceType::create(['id' => $id, 'client_id' => 1, 'key' => $key, 'label' => ['en' => $key], 'fields' => []]);
            \App\Models\Service::create(['client_id' => 1, 'service_type_id' => $id, 'customer_id' => $customer->id, 'external_id' => $key, 'name' => $key, 'status' => 'active', 'expiry_at' => now()->addDay()]);
        }
        $campaign = Campaign::create(['client_id' => 1, 'name' => 'Domains', 'channel' => 'email', 'campaign_type' => 'automated', 'status' => 'active', 'target_type' => 'service', 'service_type_id' => 1, 'email_subject' => 'Renew {{service_name}}', 'email_body' => 'https://sayt.az/dashboard', 'cooldown_days' => 7, 'check_interval_minutes' => 1440, 'run_start_hour' => 9, 'run_end_hour' => 18]);
        $this->mock(MessageSender::class)->shouldReceive('sendEmail')->once()->withArgs(fn($email, $subject, $body, $sender) => $subject === 'Renew domain' && str_contains($body, 'https://alert.az/r/'))->andReturn(['success' => true, 'cost' => 0.01]);
        $result = app(CampaignExecutor::class)->execute($campaign);
        $this->assertSame(1, $result['sent']);
        $this->assertSame(1, Message::first()->service->service_type_id);
        $this->assertSame('active', $campaign->fresh()->status);
        $this->assertNotNull($campaign->fresh()->next_run_at);
        $this->assertSame(1.0, $campaign->channelStats()['email']['sent']);
    }

    public function test_cross_channel_cap_for_legacy_both_sends_only_first_successful_channel(): void
    {
        $campaign = Campaign::create(['client_id' => 1, 'name' => 'Both', 'channel' => 'both', 'message_template' => 'Salam', 'email_subject' => 'Salam', 'email_body' => 'Salam', 'campaign_type' => 'one_time', 'status' => 'draft', 'target_type' => 'customer']);
        $this->mock(MessageSender::class, function ($mock) { $mock->shouldReceive('sendSms')->once()->andReturn(['success' => true, 'cost' => 0.05]); $mock->shouldNotReceive('sendEmail'); });
        $customer = $this->customer();
        $this->assertTrue($this->deliver($campaign, $customer)['success']);
        $this->assertFalse($this->deliver($campaign, $customer)['success']);
    }

    public function test_synchronous_undeliverable_error_falls_back_but_authentication_error_does_not(): void
    {
        Http::fake(['*' => Http::sequence()->push(['error' => ['code' => 131026, 'message' => 'Undeliverable']], 400)->push(['error' => ['code' => 190, 'message' => 'Invalid token']], 401)]);
        $this->mock(MessageSender::class)->shouldReceive('sendSms')->once()->andReturn(['success' => true, 'cost' => 0.05]);
        $campaign = $this->campaign();
        $this->assertTrue($this->deliver($campaign, $this->customer())['success']);
        $result = app(WhatsAppService::class)->sendTemplate('0501234567', WhatsAppTemplate::first(), ['name' => 'Rashad']);
        $this->assertFalse($result['success']); $this->assertFalse($result['fallback']);
    }

    public function test_test_send_keeps_channel_response_and_does_not_increment_counters(): void
    {
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.test']]])]);
        $campaign = $this->campaign(); $this->customer();
        $result = app(CampaignExecutor::class)->testSendToCustom($campaign, '0501234567', null);
        $this->assertSame('sent', $result['whatsapp']['status']);
        $this->assertTrue(Message::first()->is_test);
        $this->assertSame(0, \App\Models\Cooldown::count());
        $this->assertSame(0.0, $campaign->channelStats()['whatsapp']['sent']);
    }

}
