<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tkit_receipt_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('membership_id')->constrained('tkit_memberships')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->unsignedBigInteger('after_id');
            $table->unsignedBigInteger('through_id');
            $table->timestamp('recorded_at');
            $table->unique(['membership_id', 'kind', 'through_id'], 'tkit_receipt_event_watermark');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tkit_receipt_events');
    }
};
