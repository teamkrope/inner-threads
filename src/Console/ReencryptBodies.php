<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Console;

use Illuminate\Console\Command;
use Throwable;
use TeamKrope\InnerThreads\Models\LinkPreview;
use TeamKrope\InnerThreads\Models\Message;
use TeamKrope\InnerThreads\Support\BodyCipher;

final class ReencryptBodies extends Command
{
    protected $signature = 'inner-threads:reencrypt {--dry-run : Check readability and count rows without writing} {--force : Run without interactive confirmation}';

    protected $description = 'Encrypt message bodies and link metadata using the current Inner Threads key';

    public function handle(BodyCipher $cipher): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! $this->option('force') && ! $this->confirm('Re-encrypt all stored Inner Threads message bodies with the current key?')) {
            return self::SUCCESS;
        }

        $eligible = $updated = $skipped = $failed = 0;
        foreach ([new Message(), new LinkPreview()] as $model) {
            $model->newQuery()->whereNotNull('body')->select($model->getKeyName(), 'body', 'encrypted')->chunkById(250,
                function ($records) use ($cipher, $dryRun, &$eligible, &$updated, &$skipped, &$failed): void {
                    foreach ($records as $record) {
                        try {
                            if (! $cipher->needsRotation($record)) {
                                continue;
                            }

                            $encoded = $cipher->encrypt($cipher->read($record));
                            $eligible++;
                            if ($dryRun) {
                                continue;
                            }

                            // A concurrent edit or deletion takes precedence over the backfill.
                            $changed = $record->newQuery()->whereKey($record->getKey())
                                ->where('body', $record->body)->where('encrypted', $record->encrypted)
                                ->toBase()->update(['body' => $encoded, 'encrypted' => true]);
                            $updated += $changed;
                            $skipped += 1 - $changed;
                        } catch (Throwable) {
                            $failed++;
                            $this->error('Could not process '.$record->getTable().' row '.$record->getKey().'.');
                        }
                    }
                },
            );
        }

        $this->line("Candidates {$eligible} | Updated {$updated} | Concurrent changes {$skipped} | Failed {$failed}");

        return $failed || $skipped ? self::FAILURE : self::SUCCESS;
    }
}
