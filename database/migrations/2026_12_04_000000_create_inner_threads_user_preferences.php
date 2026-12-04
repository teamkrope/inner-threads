<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tkit_user_preferences', function (Blueprint $table): void {
            $table->string('workspace', 64);
            $table->string('actor', 192);
            $table->string('theme', 5)->nullable();
            $table->boolean('notifications_muted')->default(false);
            $table->unsignedBigInteger('notification_suppressed_through')->default(0);
            $table->uuid('photo_key')->nullable()->unique();
            $table->string('photo_type', 24)->nullable();
            $table->text('photo')->nullable();
            $table->primary(['workspace', 'actor']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tkit_user_preferences');
    }
};
