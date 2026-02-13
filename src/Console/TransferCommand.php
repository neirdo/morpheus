<?php

namespace Morpheus\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Str;
use Morpheus\Exceptions\TransferFailed;
use Morpheus\Guest;
use Morpheus\Identity\Guards;
use Morpheus\TransferCount;
use Morpheus\TransferReport;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'morpheus:transfer')]
final class TransferCommand extends Command
{
    protected $signature = 'morpheus:transfer
        {guest : The guest ID}
        {user : The ID the guard finds the user by}
        {--guard= : The guard whose users the ID belongs to [default: the first of morpheus.guards]}
        {--dry-run : Count what would change without writing anything}';

    protected $description = "Transfer a guest's records to a user";

    public function handle(Guards $guards): int
    {
        $guestId = strtolower(trim($this->stringArgument('guest')));

        if (! Str::isUuid($guestId)) {
            $this->components->error('The guest ID must be a UUID.');

            return self::FAILURE;
        }

        $guard = $this->guardOption() ?? $guards->first();

        if ($guard === null) {
            $this->components->error('No --guard given, and the app defines none of morpheus.guards.');

            return self::FAILURE;
        }

        if (! $guards->includes($guard)) {
            $this->components->error("Guard [{$guard}] isn't in morpheus.guards, or the app doesn't define it.");

            return self::FAILURE;
        }

        $userId = $this->stringArgument('user');
        $user = $guards->retrieveUser($guard, $userId);

        if ($user === null) {
            $this->components->error("User [{$userId}] not found for guard [{$guard}].");

            return self::FAILURE;
        }

        $guest = Guest::from($guestId);

        try {
            $report = $this->option('dry-run') ? $guest->previewTransferTo($user) : $guest->transferTo($user);
        } catch (TransferFailed $e) {
            $this->components->error(self::causeOf($e));

            return self::FAILURE;
        }

        $this->renderReport($report);

        return self::SUCCESS;
    }

    private function renderReport(TransferReport $report): void
    {
        if ($report->isEmpty()) {
            $this->components->info('The guest has nothing to transfer.');

            return;
        }

        if ($report->isPreview()) {
            $this->components->warn('Dry run: nothing was written.');
        }

        $counts = $report->countsByModel();

        $this->table(['Model', 'Moved', 'Merged', 'Handled'], array_map(
            fn (string $model, TransferCount $count) => [$model, $count->moved, $count->merged, $count->handled],
            array_keys($counts),
            $counts,
        ));
    }

    private static function causeOf(TransferFailed $failure): string
    {
        $cause = $failure->getPrevious();

        if ($cause instanceof LockTimeoutException) {
            return 'Another transfer of this guest or user is running; try again.';
        }

        return $failure->getMessage();
    }

    private function guardOption(): ?string
    {
        $guard = $this->option('guard');

        return is_string($guard) && $guard !== '' ? $guard : null;
    }

    private function stringArgument(string $name): string
    {
        $value = $this->argument($name);

        return is_scalar($value) ? (string) $value : '';
    }
}
