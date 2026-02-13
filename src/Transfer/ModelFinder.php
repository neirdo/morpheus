<?php

namespace Morpheus\Transfer;

use Composer\Autoload\ClassLoader;
use Generator;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Morpheus\HasGuestOwnership;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

/**
 * @internal
 */
final class ModelFinder
{
    /**
     * Discovered models by their config entries: scanning directories and
     * autoloading every class is too slow to repeat for each request or job.
     *
     * @var array<string, list<class-string<Model>>>
     */
    private static array $discovered = [];

    /**
     * @param  list<string>  $entries  Model classes, and directories to search.
     */
    public function __construct(
        private readonly array $entries,
    ) {}

    /**
     * Whether the directory exists inside a PSR-4 root, so its classes can be named.
     */
    public static function canSearch(string $directory): bool
    {
        return is_dir($directory) && self::namespaceOf($directory) !== null;
    }

    /**
     * @return list<class-string<Model>>
     */
    public function models(): array
    {
        return self::$discovered[implode(PATH_SEPARATOR, $this->entries)] ??= $this->discover();
    }

    /**
     * @return list<class-string<Model>>
     */
    private function discover(): array
    {
        $models = [];

        foreach ($this->entries as $entry) {
            array_push($models, ...self::modelsIn($entry));
        }

        $models = array_values(array_unique($models));
        self::assertNoSharedTables($models);

        return $models;
    }

    /**
     * A subclass on its parent's table, as with single-table inheritance,
     * would have its records transferred by whichever model comes first.
     *
     * @param  list<class-string<Model>>  $models
     */
    private static function assertNoSharedTables(array $models): void
    {
        foreach ($models as $parent) {
            foreach ($models as $child) {
                if (is_subclass_of($child, $parent) && self::shareTable(new $parent, new $child)) {
                    throw new InvalidArgumentException("[{$child}] extends [{$parent}] and shares its table, so their transfer rules would clash; list only one of them in morpheus.models.");
                }
            }
        }
    }

    private static function shareTable(Model $parent, Model $child): bool
    {
        return $parent->getConnectionName() === $child->getConnectionName() && $parent->getTable() === $child->getTable();
    }

    /**
     * @return list<class-string<Model>>
     */
    private static function modelsIn(string $entry): array
    {
        return match (true) {
            is_dir($entry) => self::inDirectory($entry),
            class_exists($entry) => [self::assertGuestOwned($entry)],
            default => throw new InvalidArgumentException("[{$entry}] in morpheus.models is neither a directory nor a class."),
        };
    }

    /**
     * @return class-string<Model>
     */
    private static function assertGuestOwned(string $class): string
    {
        if (! self::isGuestOwned($class)) {
            throw new InvalidArgumentException("[{$class}] must be an Eloquent model that uses ".HasGuestOwnership::class.'.');
        }

        return $class;
    }

    /**
     * @return list<class-string<Model>>
     */
    private static function inDirectory(string $directory): array
    {
        $namespace = self::namespaceOf($directory) ?? throw new InvalidArgumentException(
            "[{$directory}] in morpheus.models is outside every PSR-4 autoload directory, so its classes can't be named.",
        );
        $models = [];

        foreach (Finder::create()->in($directory)->files()->name('*.php')->sortByName() as $file) {
            $class = $namespace.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

            if (self::isGuestOwned($class) && ! (new ReflectionClass($class))->isAbstract()) {
                $models[] = $class;
            }
        }

        return $models;
    }

    /**
     * @phpstan-assert-if-true class-string<Model> $class
     */
    private static function isGuestOwned(string $class): bool
    {
        return class_exists($class)
            && is_subclass_of($class, Model::class)
            && in_array(HasGuestOwnership::class, class_uses_recursive($class), true);
    }

    /**
     * Named by the deepest PSR-4 root holding the directory: a nested root,
     * such as a module's inside app/, names its classes itself.
     */
    private static function namespaceOf(string $directory): ?string
    {
        $directory = realpath($directory);

        if ($directory === false) {
            return null;
        }

        $namespace = null;
        $deepestRoot = '';

        foreach (self::psr4Roots() as $root => $prefix) {
            if (strlen($root) > strlen($deepestRoot) && str_starts_with($directory.DIRECTORY_SEPARATOR, $root.DIRECTORY_SEPARATOR)) {
                $deepestRoot = $root;
                $namespace = $prefix.str_replace(DIRECTORY_SEPARATOR, '\\', substr($directory.DIRECTORY_SEPARATOR, strlen($root) + 1));
            }
        }

        return $namespace;
    }

    /**
     * @return Generator<string, string> Each root directory with its namespace prefix.
     */
    private static function psr4Roots(): Generator
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            foreach ($loader->getPrefixesPsr4() as $prefix => $roots) {
                foreach (array_filter(array_map(realpath(...), $roots)) as $root) {
                    yield $root => $prefix;
                }
            }
        }
    }
}
