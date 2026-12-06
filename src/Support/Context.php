<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use InvalidArgumentException;
use TeamKrope\InnerThreads\Contracts\UserDirectory;

final class Context
{
    public const ID_PATTERN = '/\A[!-~]{1,96}\z/';

    public readonly string $id;
    public readonly string $actor;
    public readonly string $workspace;
    public readonly string $workspaceKey;

    public function __construct(
        public readonly Request $request,
        public readonly Authenticatable $viewer,
        UserDirectory $directory,
    ) {
        $workspace = $directory->workspace($request, $viewer);
        if ($workspace === '') {
            throw new InvalidArgumentException('The Inner Threads workspace identifier cannot be empty.');
        }

        $this->id = (string) $viewer->getAuthIdentifier();
        $this->actor = self::encode($this->id);
        $this->workspaceKey = $workspace;
        $this->workspace = hash('sha256', $workspace);
    }

    public static function fromRequest(Request $request, ?Authenticatable $viewer = null): self
    {
        $viewer ??= $request->user();
        abort_unless($viewer instanceof Authenticatable, 401);

        return new self($request, $viewer, app(UserDirectory::class));
    }

    public static function encode(string $id): string
    {
        if (! preg_match(self::ID_PATTERN, $id)) {
            throw new InvalidArgumentException('Inner Threads user IDs must be 1–96 printable ASCII characters without spaces.');
        }

        // Hex preserves case-sensitive identity even on databases with case-insensitive collations.
        return bin2hex($id);
    }

    public static function decode(string $actor): string
    {
        return hex2bin($actor);
    }
}
