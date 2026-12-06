<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tkit_messages', function (Blueprint $table): void {
            $table->json('group_event')->nullable();
            $table->boolean('mention_all')->nullable();
        });

        Schema::create('tkit_group_photos', function (Blueprint $table): void {
            $table->foreignId('conversation_id')->primary()->constrained('tkit_conversations')->cascadeOnDelete();
            $table->uuid('key');
            $table->string('mime_type', 32);
            $table->text('photo');
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $activity = DB::table('tkit_messages')->whereNotNull('group_event');
            DB::table('tkit_conversations')->select('id')->whereIn('last_message_id', (clone $activity)->select('id'))
                ->chunkById(100, function ($conversations): void {
                    foreach ($conversations as $conversation) {
                        $latest = DB::table('tkit_messages')->where('conversation_id', $conversation->id)
                            ->whereNull('group_event')->max('id');
                        DB::table('tkit_conversations')->where('id', $conversation->id)
                            ->update(['last_message_id' => $latest ?? 0]);
                    }
                });
            $activity->delete();
        });

        Schema::dropIfExists('tkit_group_photos');
        Schema::table('tkit_messages', function (Blueprint $table): void {
            $table->dropColumn(['group_event', 'mention_all']);
        });
    }
};
