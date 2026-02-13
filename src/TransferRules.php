<?php

namespace Morpheus;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
use Morpheus\Contracts\TransferHandler;
use Morpheus\Transfer\ModelTransfer;
use Morpheus\Transfer\Strategies\HandOver;
use Morpheus\Transfer\Strategies\Move;
use Morpheus\Transfer\Strategies\Strategy;

/**
 * How a model's guest records join the user's. Without rules they are moved as they are.
 *
 * @phpstan-type Handler Closure(Builder<Model>, Guest, Authenticatable, int|string): void
 */
final class TransferRules
{
    private MergeRules|Strategy|null $strategy = null;

    /**
     * A guest record with the same values in these columns as one the user
     * already has is a duplicate: it is merged into that record and deleted.
     *
     * @param  string|list<string>  $columns
     */
    public function uniqueBy(string|array $columns): MergeRules
    {
        $columns = (array) $columns;

        if ($columns === [] || in_array('', $columns, true)) {
            throw new InvalidArgumentException('uniqueBy() needs at least one non-empty column name.');
        }

        return $this->choose(new MergeRules($columns));
    }

    /**
     * The user keeps a single record: every guest record merges into it.
     */
    public function onePerUser(): MergeRules
    {
        return $this->choose(new MergeRules([]));
    }

    /**
     * Hand the records over yourself, with a closure or a TransferHandler
     * class. Both get the records, the guest, the user and the user ID.
     *
     * @param  Handler|class-string<TransferHandler>  $handler
     */
    public function using(Closure|string $handler): void
    {
        if (is_string($handler) && ! is_subclass_of($handler, TransferHandler::class)) {
            throw new InvalidArgumentException("[{$handler}] must implement ".TransferHandler::class.'.');
        }

        $this->choose(new HandOver($handler));
    }

    /**
     * @internal
     */
    public function compile(Model $model, Authenticatable $user): ModelTransfer
    {
        $strategy = $this->strategy instanceof MergeRules
            ? $this->strategy->compile($model)
            : $this->strategy ?? new Move($model->getUserIdColumn());

        return new ModelTransfer(
            model: $model::class,
            connection: $model->getConnectionName(),
            newQuery: $model->newGuestTransferQuery(...),
            guestIdColumn: $model->getGuestIdColumn(),
            userIdColumn: $model->getUserIdColumn(),
            user: $user,
            userId: $model->userIdFor($user),
            strategy: $strategy,
        );
    }

    /**
     * @template TStrategy of MergeRules|Strategy
     *
     * @param  TStrategy  $strategy
     * @return TStrategy
     */
    private function choose(MergeRules|Strategy $strategy): MergeRules|Strategy
    {
        if ($this->strategy !== null) {
            throw new LogicException('Call only one of uniqueBy(), onePerUser() or using() per model.');
        }

        return $this->strategy = $strategy;
    }
}
