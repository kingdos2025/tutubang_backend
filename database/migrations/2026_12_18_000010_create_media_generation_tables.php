<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // AI 绘图记录（MiniMax image_generation）
        Schema::create('image_generations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->text('prompt');
            $table->string('model', 64)->default('image-01');
            $table->string('aspect_ratio', 16)->default('1:1');
            $table->unsignedTinyInteger('n')->default(1);
            $table->boolean('prompt_optimizer')->default(true);
            $table->string('status', 16)->default('pending'); // pending / completed / failed
            $table->json('files')->nullable();               // 生成图片的文件名（storage/app/generations/images）
            $table->text('error')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'id']);
        });

        // 语音合成记录（MiniMax t2a_v2）
        Schema::create('voice_generations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->text('text');
            $table->string('model', 64)->default('speech-2.8-hd');
            $table->string('voice_id', 128)->default('female-shaonv');
            $table->string('voice_name', 128)->nullable();
            $table->decimal('speed', 4, 2)->default(1.0);
            $table->decimal('volume', 4, 1)->default(1.0);
            $table->smallInteger('pitch')->default(0);
            $table->string('format', 8)->default('mp3');
            $table->string('status', 16)->default('pending');
            $table->string('file_path', 255)->nullable();    // storage/app/generations/voices 下的文件名
            $table->unsignedInteger('file_size')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_generations');
        Schema::dropIfExists('image_generations');
    }
};
