<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Console;

use Illuminate\Console\Command;
use Throwable;
use TeamKrope\InnerThreads\Models\Message;
use TeamKrope\InnerThreads\Support\BodyCipher;

final class ReencryptBodies extends Command
{
    protected $signature = 'inner-threads:reencrypt {--dry-run : Check readability and count rows without writing} {--force : Run without interactive confirmation}';

    protected $description = 'Encrypt plaintext message bodies and rotate existing ciphertext to the current Inner Threads key';

    public function handle(BodyCipher $cipher): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! $this->option('force') && ! $this->confirm('Re-encrypt all stored Inner Threads message bodies with the current key?')) {
            return self::SUCCESS;
        }

        $eligible = $updated = $skipped = $failed = 0;
        Message::query()->whereNotNull('body')->select('id', 'body', 'encrypted')->chunkById(250,
            function ($messages) use ($cipher, $dryRun, &$eligible, &$updated, &$skipped, &$failed): void {
                foreach ($messages as $message) {
                    try {
                        if (! $cipher->needsRotation($message)) {
                            continue;
                        }

                        $encoded = $cipher->encrypt($cipher->read($message));
                        $eligible++;
                        if ($dryRun) {
                            continue;
                        }

                        // A concurrent edit or deletion takes precedence over the backfill.
                        $changed = Message::query()->whereKey($message->id)
                            ->where('body', $message->body)->where('encrypted', $message->encrypted)
                            ->toBase()->update(['body' => $encoded, 'encrypted' => true]);
                        $updated += $changed;
                        $skipped += 1 - $changed;
                    } catch (Throwable) {
                        $failed++;
                        $this->error("Could not process message {$message->id}.");
                    }
                }
            },
        );

        $this->line("Candidates {$eligible} | Updated {$updated} | Concurrent changes {$skipped} | Failed {$failed}");

        return $failed || $skipped ? self::FAILURE : self::SUCCESS;
    }
}
