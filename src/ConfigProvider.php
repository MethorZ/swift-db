<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb;

use MethorZ\SwiftDb\Cache\MappingCache;
use MethorZ\SwiftDb\Connection\Connection;
use MethorZ\SwiftDb\Connection\ConnectionManager;
use MethorZ\SwiftDb\Query\QueryLogger;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * ConfigProvider for Mezzio/Laminas integration
 */
final class ConfigProvider
{
    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        return [
            'dependencies' => $this->getDependencies(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDependencies(): array
    {
        return [
            'factories' => [
                ConnectionManager::class => static function (ContainerInterface $container): ConnectionManager {
                    /** @var array<string, mixed> $config */
                    $config = $container->get('config');
                    /** @var array<string, mixed> $dbConfig */
                    $dbConfig = $config['database'] ?? [];

                    return new ConnectionManager($dbConfig);
                },
                Connection::class => static function (ContainerInterface $container): Connection {
                    /** @var ConnectionManager $manager */
                    $manager = $container->get(ConnectionManager::class);

                    return $manager->getConnection();
                },
                QueryLogger::class => static function (ContainerInterface $container): QueryLogger {
                    $logger = $container->has(LoggerInterface::class)
                        ? $container->get(LoggerInterface::class)
                        : new NullLogger();

                    if (!$logger instanceof LoggerInterface) {
                        $logger = new NullLogger();
                    }

                    return new QueryLogger(
                        $logger,
                        self::logQueryParameters($container),
                        self::maxLoggedQueries($container),
                    );
                },
                MappingCache::class => static function (ContainerInterface $container): MappingCache {
                    /** @var array<string, mixed> $config */
                    $config = $container->get('config');
                    /** @var array<string, mixed> $dbConfig */
                    $dbConfig = $config['database'] ?? [];
                    $cacheDir = $dbConfig['cache_dir'] ?? null;

                    return new MappingCache(is_string($cacheDir) ? $cacheDir : null);
                },
            ],
        ];
    }

    /**
     * Read the opt-in for logging bound query parameters in clear text (config: database.log_query_parameters)
     */
    private static function logQueryParameters(ContainerInterface $container): bool
    {
        if (!$container->has('config')) {
            return false;
        }

        $config = $container->get('config');
        $dbConfig = is_array($config) ? ($config['database'] ?? null) : null;

        return is_array($dbConfig) && ($dbConfig['log_query_parameters'] ?? false) === true;
    }

    /**
     * Read the number of queries the QueryLogger keeps in memory (config: database.max_logged_queries)
     *
     * Anything but a non-negative integer leaves the default.
     */
    private static function maxLoggedQueries(ContainerInterface $container): int
    {
        if (!$container->has('config')) {
            return QueryLogger::DEFAULT_MAX_QUERIES;
        }

        $config = $container->get('config');
        $dbConfig = is_array($config) ? ($config['database'] ?? null) : null;
        $max = is_array($dbConfig) ? ($dbConfig['max_logged_queries'] ?? null) : null;

        return is_int($max) && $max >= 0 ? $max : QueryLogger::DEFAULT_MAX_QUERIES;
    }
}
