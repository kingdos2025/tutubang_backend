<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name', 191);
            $table->string('slug', 191)->unique();
            $table->string('domain', 191)->nullable()->unique();
            $table->enum('status', ['active', 'disabled'])->default('active');
            $table->unsignedBigInteger('owner_user_id')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id')->nullable()->after('id');
            $table->enum('role', ['super_admin', 'admin', 'creator', 'user'])->default('user')->after('email');
            $table->enum('status', ['active', 'banned', 'pending'])->default('active')->after('role');
            $table->string('phone', 32)->nullable()->after('email');
            $table->string('avatar', 512)->nullable()->after('phone');
            $table->unsignedInteger('level')->default(0)->after('avatar');
            $table->string('level_name', 64)->nullable()->after('level');
            $table->unsignedInteger('level_progress')->default(0)->after('level_name');
            $table->unsignedBigInteger('diamonds')->default(0)->after('level_progress');
            $table->unsignedBigInteger('coins')->default(0)->after('diamonds');
            $table->timestamp('vip_until')->nullable()->after('coins');
            $table->string('invite_code', 32)->nullable()->unique()->after('vip_until');
            $table->unsignedBigInteger('invited_by')->nullable()->after('invite_code');
            $table->timestamp('last_login_at')->nullable()->after('invited_by');
            $table->string('timezone', 64)->default('Asia/Shanghai')->after('last_login_at');
            $table->json('preferences')->nullable()->after('timezone');
            $table->softDeletes();

            $table->index('tenant_id');
            $table->index(['tenant_id', 'role']);
        });

        Schema::create('user_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('display_name', 191)->nullable();
            $table->text('bio')->nullable();
            $table->enum('gender', ['unknown', 'male', 'female', 'other'])->default('unknown');
            $table->date('birth_date')->nullable();
            $table->string('country', 64)->nullable();
            $table->json('social_links')->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_profiles');
        Schema::table('users', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropIndex(['tenant_id', 'role']);
            $table->dropIndex(['tenant_id']);
            $table->dropColumn([
                'tenant_id', 'role', 'status', 'phone', 'avatar', 'level', 'level_name',
                'level_progress', 'diamonds', 'coins', 'vip_until', 'invite_code',
                'invited_by', 'last_login_at', 'timezone', 'preferences',
            ]);
        });
        Schema::dropIfExists('tenants');
    }
};
