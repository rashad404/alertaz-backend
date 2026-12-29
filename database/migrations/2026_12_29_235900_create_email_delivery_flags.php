<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('email_delivery_flags', function (Blueprint $table) {
            $table->char('address_hash', 64)->primary();
            $table->string('reason', 24);
            $table->unsignedBigInteger('reported_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_delivery_flags');
    }
};
