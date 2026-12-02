<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tkit_memberships', function (Blueprint $table): void {
            $table->unsignedBigInteger('notification_suppressed_through')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('tkit_memberships', function (Blueprint $table): void {
            $table->dropColumn('notification_suppressed_through');
        });
    }
};
