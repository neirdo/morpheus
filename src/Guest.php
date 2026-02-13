<?php

namespace Morpheus;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Morpheus\Exceptions\TransferFailed;
use Morpheus\Transfer\Transferor;
use SensitiveParameter;
use Stringable;

final readonly class Guest implements Stringable
{
    private function __construct(
        #[SensitiveParameter] public string $id,
    ) {
        if ($id === '') {
            throw new InvalidArgumentException("A guest ID can't be empty.");
        }
    }

    public static function from(#[SensitiveParameter] string $id): self
    {
        return new self($id);
    }

    public static function random(): self
    {
        return new self((string) Str::uuid());
    }

    /**
     * Give this guest's records to the user. If this is the current request's
     * guest, it stops being current once the transfer commits.
     *
     * @throws TransferFailed
     */
    public function transferTo(Authenticatable $user): TransferReport
    {
        return app(Transferor::class)->transfer($this, $user);
    }

    /**
     * Count what transferTo() would change, without writing anything.
     */
    public function previewTransferTo(Authenticatable $user): TransferReport
    {
        return app(Transferor::class)->preview($this, $user);
    }

    public function is(?Guest $guest): bool
    {
        return $guest !== null && $this->id === $guest->id;
    }

    public function __toString(): string
    {
        return $this->id;
    }
}
