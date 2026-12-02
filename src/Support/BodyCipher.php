<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use RuntimeException;
use TeamKrope\InnerThreads\Models\LinkPreview;
use TeamKrope\InnerThreads\Models\Message;

final class BodyCipher
{
    /** @var list<Encrypter>|null */
    private ?array $encrypters = null;

    private array $configuredKeys = [];

    /** @return array{body: ?string, encrypted: bool} */
    public function store(?string $plain): array
    {
        if ($plain === null || ! config('inner-threads.encryption.enabled')) {
            return ['body' => $plain, 'encrypted' => false];
        }

        return ['body' => $this->encrypt($plain), 'encrypted' => true];
    }

    public function read(Message|LinkPreview $message): ?string
    {
        if ($message->body === null || ! $message->encrypted) {
            return $message->body;
        }

        return $this->decrypt($message->body);
    }

    public function encrypt(string $plain): string
    {
        return $this->encrypters()[0]->encryptString($plain);
    }

    public function needsRotation(Message|LinkPreview $message): bool
    {
        if (! $message->encrypted) {
            return true;
        }

        try {
            $this->encrypters()[0]->decryptString($message->body);

            return false;
        } catch (DecryptException) {
            return true;
        }
    }

    private function decrypt(string $payload): string
    {
        foreach ($this->encrypters() as $encrypter) {
            try {
                return $encrypter->decryptString($payload);
            } catch (DecryptException) {
                continue;
            }
        }

        throw new DecryptException('The Inner Threads body could not be decrypted using the configured keys.');
    }

    /** @return list<Encrypter> */
    private function encrypters(): array
    {
        $primary = config('inner-threads.encryption.key') ?: config('app.key');
        $keys = [$primary, ...config('inner-threads.encryption.previous_keys', [])];
        if ($this->encrypters !== null && $this->configuredKeys === $keys) {
            return $this->encrypters;
        }

        $encrypters = [];
        foreach (array_unique($keys) as $key) {
            $decoded = is_string($key) && str_starts_with($key, 'base64:')
                ? base64_decode(substr($key, 7), true)
                : $key;

            if (! is_string($decoded) || strlen($decoded) !== 32) {
                throw new RuntimeException('Each Inner Threads encryption key must contain 32 bytes. Use php artisan key:generate --show to create one.');
            }

            $encrypters[] = new Encrypter($decoded, 'AES-256-CBC');
        }

        $this->configuredKeys = $keys;

        return $this->encrypters = $encrypters;
    }
}
