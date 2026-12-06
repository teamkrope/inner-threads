<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Throwable;
use TeamKrope\InnerThreads\Support\BodyCipher;
use TeamKrope\InnerThreads\Support\InstallationSchema;

final class Doctor extends Command
{
    protected $signature = 'inner-threads:doctor {--database= : Laravel database connection}';

    protected $description = 'Check Inner Threads migrations, routes, encryption configuration and attachment disk';

    public function handle(BodyCipher $cipher): int
    {
        $checks = [];
        try {
            $connection = DB::connection($this->option('database') ?: null);
            $schema = $connection->getSchemaBuilder();
            $missing = array_filter(InstallationSchema::TABLES, fn (string $table): bool => ! $schema->hasTable($table));
            $checks['Messaging tables'] = $missing === [] ? null : 'Missing '.implode(', ', $missing).'. Check migrate:status.';
            $ledger = InstallationSchema::ledger();
            $applied = $schema->hasTable($ledger) ? $connection->table($ledger)->useWritePdo()->pluck('migration')->all() : [];
            $pending = array_diff(InstallationSchema::migrationNames(), $applied);
            $checks['Migration history'] = $pending === [] ? null : count($pending).' package migrations unrecorded. Run migrate:status before repairing the schema.';
        } catch (Throwable) {
            $checks['Database'] = 'Could not inspect the configured connection. Check the database settings, PDO driver and credentials.';
        }

        $checks['Bootstrap route'] = config('inner-threads.enabled') && ! Route::has('inner-threads.bootstrap')
            ? 'Missing inner-threads.bootstrap. Check package discovery and clear cached routes.' : null;
        if (! config('inner-threads.enabled')) {
            $this->line('Messaging is disabled by configuration.');
        }
        if (config('inner-threads.encryption.enabled')) {
            try {
                $cipher->encrypt('inner-threads-doctor');
                $checks['Encryption keys'] = null;
            } catch (Throwable) {
                $checks['Encryption keys'] = 'Check INNER_THREADS_ENCRYPTION_KEY, previous keys and APP_KEY. Preserve keys for existing data.';
            }
        }
        if (config('inner-threads.features.attachments')) {
            $disk = config('inner-threads.attachments.disk');
            $checks['Attachment disk'] = ! is_string($disk) || $disk === 'public'
                || ! array_key_exists($disk, (array) config('filesystems.disks'))
                || config("filesystems.disks.{$disk}.visibility") === 'public'
                ? 'Configure a private Laravel filesystem disk.' : null;
        }
        if (config('inner-threads.features.link_previews') && (! extension_loaded('curl') || ! extension_loaded('dom'))) {
            $this->warn('Live link previews require the PHP cURL and DOM extensions.');
        }
        foreach ($checks as $name => $problem) {
            $problem ? $this->error("{$name} — {$problem}") : $this->info("{$name} — OK");
        }

        return array_filter($checks) === [] ? self::SUCCESS : self::FAILURE;
    }
}
