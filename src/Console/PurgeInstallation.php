<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use TeamKrope\InnerThreads\Support\InstallationSchema;

final class PurgeInstallation extends Command
{
    protected $signature = 'inner-threads:purge
                            {--database= : Laravel database connection}
                            {--execute : Apply the purge instead of previewing it}
                            {--force : Skip interactive confirmation when applying}';

    protected $description = 'Preview or permanently remove this installation’s Inner Threads schema and stored attachments';

    public function handle(): int
    {
        try {
            return $this->purge(DB::connection($this->option('database') ?: null));
        } catch (Throwable $exception) {
            if ($exception instanceof RuntimeException && $exception::class === RuntimeException::class) {
                $this->error($exception->getMessage());
            } else {
                $this->error('Cleanup stopped after a database or storage error. Check the application logs and rerun the purge after resolving it.');
                report($exception);
            }

            return self::FAILURE;
        }
    }

    private function purge(Connection $connection): int
    {
        $schema = $connection->getSchemaBuilder();
        $ledger = InstallationSchema::ledger();
        $migrations = [...InstallationSchema::migrationNames(), '2026_11_30_000000_create_unknown017_messages_tables'];
        $tables = array_values(array_filter(InstallationSchema::ownedTables(), fn (string $table): bool => $schema->hasTable($table)));
        $attachments = array_intersect(InstallationSchema::ATTACHMENTS, $tables);
        $migrationRows = $connection->table($ledger)->whereIn('migration', $migrations)->useWritePdo();
        $tracked = $schema->hasTable($ledger) ? $migrationRows->count() : 0;
        if ($tables !== [] && $tracked === 0) {
            throw new RuntimeException('Inner Threads tables exist without a recognized migration record. Verify their ownership before removing them.');
        }
        $this->line('Connection '.$connection->getName().' | Database '.$connection->getDatabaseName().' | All workspaces');
        $this->line('Tables '.($tables === [] ? 'none' : implode(', ', $tables)));
        $this->line('Attachment records '.array_sum(array_map(
            fn (string $table): int => $connection->table($table)->useWritePdo()->count(), $attachments,
        )).' | Migration records '.$tracked);
        $this->guardHostForeignKeys($connection, $tables);

        if (! $this->option('execute')) {
            $this->info('Preview only. Add --execute to permanently remove the listed data.');

            return self::SUCCESS;
        }
        if ($tables === [] && $tracked === 0) {
            $this->info('No Inner Threads data to purge.');

            return self::SUCCESS;
        }
        if (config('inner-threads.enabled') || app('router')->has('inner-threads.bootstrap')) {
            throw new RuntimeException('Disable Inner Threads and clear cached routes and configuration before applying the purge.');
        }
        if (! $this->option('force') && ! $this->confirm('Permanently remove Inner Threads data for every workspace on this connection?')) {
            return self::SUCCESS;
        }

        // Keep attachment records available until all file cleanup succeeds. Retrying then
        // also works if a storage deletion succeeds but a later file or table fails.
        foreach ($attachments as $table) {
            foreach ($connection->table($table)->select('id', 'disk', 'path')->useWritePdo()->lazyById(200) as $file) {
                $this->deleteAttachment($file);
            }
        }
        foreach ($tables as $table) {
            $schema->dropIfExists($table);
        }
        if ($tracked) {
            $migrationRows->delete();
        }

        $this->info('Inner Threads data purged. Remove the Composer package before the next migration run if you are uninstalling.');

        return self::SUCCESS;
    }

    private function guardHostForeignKeys(Connection $connection, array $tables): void
    {
        if ($tables === []) {
            return;
        }
        $schema = $connection->getSchemaBuilder();
        $prefix = $connection->getTablePrefix();
        $physical = array_map(fn (string $table): string => $prefix.$table, $tables);
        $connection->setTablePrefix('');
        try {
            foreach ($schema->getTableListing() as $table) {
                $name = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
                if (in_array($name, $physical, true)) {
                    continue;
                }
                foreach ($schema->getForeignKeys($table) as $key) {
                    if (in_array($key['foreign_table'], $physical, true)) {
                        throw new RuntimeException("Host table {$table} references an Inner Threads table. Remove the dependency before purging.");
                    }
                }
            }
        } finally {
            $connection->setTablePrefix($prefix);
        }
    }

    private function deleteAttachment(object $file): void
    {
        $path = $file->path;
        if (! is_string($path) || $path === '' || str_starts_with($path, '/')
            || str_contains($path, '\\') || str_contains($path, "\0") || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
            throw new RuntimeException("Attachment {$file->id} has an invalid stored path. Correct it before retrying.");
        }
        if (! array_key_exists($file->disk, (array) config('filesystems.disks'))) {
            throw new RuntimeException("Attachment {$file->id} refers to a disk that is no longer configured. Restore the disk configuration before retrying.");
        }
        try {
            if (Storage::disk($file->disk)->delete($path)) {
                return;
            }
        } catch (Throwable $exception) {
            report($exception);
        }
        throw new RuntimeException("Could not delete attachment {$file->id}. Check storage permissions and rerun the purge.");
    }
}
