<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('registration_verification_codes')) {
            return;
        }

        Schema::create('registration_verification_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('email', 191);
            $table->string('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedTinyInteger('max_attempts')->default(5);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index('email', 'rvc_email_idx');
            $table->index(['email', 'used_at', 'revoked_at'], 'rvc_email_state_idx');
            $table->index(['ip_address', 'created_at'], 'rvc_ip_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_verification_codes');
    }
};
