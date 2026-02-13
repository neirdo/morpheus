<?php

namespace Morpheus\Exceptions;

use Morpheus\Guest;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

final class TransferFailed extends RuntimeException
{
    /**
     * @param  int|string  $userId  The auth identifier of the user the transfer was for.
     */
    public function __construct(
        public readonly Guest $guest,
        public readonly int|string $userId,
        Throwable $previous,
    ) {
        parent::__construct("Could not transfer a guest to user [{$userId}].", previous: $previous);
    }

    /** @return array{user_id: int|string} */
    public function context(): array
    {
        return ['user_id' => $this->userId];
    }

    public function report(LoggerInterface $logger): void
    {
        $cause = $this->getPrevious();
        $logger->error($this->getMessage(), $this->context() + ['cause' => $cause ? $cause::class : null]);
    }
}
