<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['conversations', 'memberships', 'messages', 'attachments', 'reactions', 'hidden_messages'];

    public function up(): void
    {
        $this->renameTables('inner_threads_', 'tkit_');
    }

    public function down(): void
    {
        $this->renameTables('tkit_', 'inner_threads_');
    }

    private function renameTables(string $from, string $to): void
    {
        $pending = [];
        foreach (self::TABLES as $table) {
            $source = $from.$table;
            $target = $to.$table;
            $sourceExists = Schema::hasTable($source);
            $targetExists = Schema::hasTable($target);

            if ($sourceExists === $targetExists) {
                throw new RuntimeException("Expected exactly one of {$source} and {$target} during the Inner Threads prefix migration.");
            }

            if ($sourceExists) {
                $pending[$source] = $target;
            }
        }

        foreach ($pending as $source => $target) {
            Schema::rename($source, $target);
        }
    }
};
