<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tkit_link_previews', function (Blueprint $table): void {
            $table->foreignId('message_id')->primary()->constrained('tkit_messages')->cascadeOnDelete();
            $table->text('body');
            $table->boolean('encrypted');
            $table->string('image_type', 24)->nullable();
            $table->mediumText('image')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tkit_link_previews');
    }
};
