<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tkit_starred_messages', function (Blueprint $table): void {
            $table->foreignId('membership_id')->constrained('tkit_memberships')->cascadeOnDelete();
            $table->foreignId('message_id')->constrained('tkit_messages')->cascadeOnDelete();
            $table->primary(['membership_id', 'message_id']);
            $table->index('message_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tkit_starred_messages');
    }
};
