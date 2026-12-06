<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('whatsapp_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('language', 20)->default('az');
            $t->string('category', 20);
            $t->text('body');
            $t->json('variables')->nullable();
            $t->json('examples')->nullable();
            $t->json('button')->nullable();
            $t->string('meta_id')->nullable();
            $t->string('meta_status')->default('DRAFT');
            $t->text('rejection_reason')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
            // One configured WABA. A template cannot be claimed by two projects.
            $t->unique(['name', 'language']);
        });
        Schema::table('campaigns', function (Blueprint $t) {
            $t->string('channel', 20)->default('sms')->change();
            $t->foreignId('whatsapp_template_id')->nullable()->constrained('whatsapp_templates')->nullOnDelete();
            $t->json('fallback_channels')->nullable();
        });
        Schema::create('campaign_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $t->string('event_key', 64)->unique();
            $t->json('payload');
            $t->string('state', 20)->default('ready')->index();
            $t->unsignedTinyInteger('next_channel')->default(0);
            $t->timestamps();
        });
        Schema::table('messages', function (Blueprint $t) {
            $t->string('channel', 20)->change();
            $t->foreignId('campaign_delivery_id')->nullable()->constrained('campaign_deliveries')->nullOnDelete();
        });
        Schema::create('message_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('message_id')->constrained()->cascadeOnDelete();
            $t->string('code', 20)->unique();
            $t->text('destination');
            $t->timestamps();
        });
        Schema::create('whatsapp_inbound_messages', function (Blueprint $t) {
            $t->id();
            $t->string('provider_message_id')->unique();
            $t->string('phone_number_id');
            $t->string('phone', 20)->index();
            $t->json('payload');
            $t->timestamp('received_at')->index();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_inbound_messages');
        Schema::dropIfExists('message_links');
        Schema::table('messages', function (Blueprint $t) {
            $t->dropConstrainedForeignId('campaign_delivery_id');
        });
        Schema::dropIfExists('campaign_deliveries');
        Schema::table('campaigns', function (Blueprint $t) {
            $t->dropConstrainedForeignId('whatsapp_template_id');
            $t->dropColumn('fallback_channels');
        });
        Schema::dropIfExists('whatsapp_templates');
        // Keep channel strings: rolling back must not discard historical messages.
    }
};
