<?php

namespace Morpheus;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * @phpstan-import-type CountArray from TransferCount
 *
 * @phpstan-type ReportArray array{guest_id: string, user_id: int|string, preview: bool, models: array<class-string, CountArray>}
 *
 * @implements Arrayable<string, mixed>
 */
final readonly class TransferReport implements Arrayable, JsonSerializable
{
    /** @var array<class-string, TransferCount> */
    private array $counts;

    /**
     * @param  int|string  $userId  The auth identifier of the user, whatever their records store.
     * @param  array<class-string, TransferCount>  $counts
     */
    private function __construct(
        public Guest $guest,
        public int|string $userId,
        private bool $preview,
        array $counts,
    ) {
        $this->counts = array_filter($counts, fn (TransferCount $count) => ! $count->isEmpty());
    }

    /**
     * @param  array<class-string, TransferCount>  $counts
     */
    public static function transferred(Guest $guest, int|string $userId, array $counts): self
    {
        return new self($guest, $userId, false, $counts);
    }

    /**
     * @param  array<class-string, TransferCount>  $counts
     */
    public static function previewed(Guest $guest, int|string $userId, array $counts): self
    {
        return new self($guest, $userId, true, $counts);
    }

    public function isPreview(): bool
    {
        return $this->preview;
    }

    /**
     * Records given to the user as they are.
     */
    public function moved(): int
    {
        return array_sum(array_column($this->counts, 'moved'));
    }

    /**
     * Records merged into one of the user's and deleted.
     */
    public function merged(): int
    {
        return array_sum(array_column($this->counts, 'merged'));
    }

    /**
     * Records passed to a handler.
     */
    public function handled(): int
    {
        return array_sum(array_column($this->counts, 'handled'));
    }

    /**
     * @param  class-string  $model
     */
    public function forModel(string $model): TransferCount
    {
        return $this->counts[$model] ?? new TransferCount;
    }

    /**
     * Models with nothing to transfer are left out.
     *
     * @return array<class-string, TransferCount>
     */
    public function countsByModel(): array
    {
        return $this->counts;
    }

    public function isEmpty(): bool
    {
        return $this->counts === [];
    }

    /**
     * @return ReportArray
     */
    public function toArray(): array
    {
        return [
            'guest_id' => $this->guest->id,
            'user_id' => $this->userId,
            'preview' => $this->preview,
            'models' => array_map(fn (TransferCount $count) => $count->toArray(), $this->counts),
        ];
    }

    /**
     * @return ReportArray
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
