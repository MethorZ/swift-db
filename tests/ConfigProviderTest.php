<?php

declare(strict_types=1);

namespace MethorZ\SwiftDb\Tests;

use MethorZ\SwiftDb\Cache\MappingCache;
use MethorZ\SwiftDb\ConfigProvider;
use MethorZ\SwiftDb\Connection\ConnectionManager;
use MethorZ\SwiftDb\Query\QueryLogger;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class ConfigProviderTest extends TestCase
{
    public function testInvokeReturnsArrayWithDependencies(): void
    {
        $configProvider = new ConfigProvider();
        $config = $configProvider();

        $this->assertArrayHasKey('dependencies', $config);
    }

    public function testGetDependenciesReturnsFactories(): void
    {
        $configProvider = new ConfigProvider();
        $dependencies = $configProvider->getDependencies();

        $this->assertArrayHasKey('factories', $dependencies);

        /** @var array<string, callable> $factories */
        $factories = $dependencies['factories'];
        $this->assertArrayHasKey(ConnectionManager::class, $factories);
        $this->assertArrayHasKey(QueryLogger::class, $factories);
        $this->assertArrayHasKey(MappingCache::class, $factories);
    }

    public function testConnectionManagerFactoryCreatesInstance(): void
    {
        $configProvider = new ConfigProvider();
        $dependencies = $configProvider->getDependencies();

        /** @var array<string, callable> $factories */
        $factories = $dependencies['factories'];
        $factory = $factories[ConnectionManager::class];

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')
            ->willReturnMap([['config', [
                'database' => [
                    'connections' => [
                        'default' => [
                            'dsn' => 'mysql:host=localhost;dbname=test',
                            'username' => 'root',
                            'password' => '',
                        ],
                    ],
                ],
            ]]]);

        $result = $factory($container);

        $this->assertInstanceOf(ConnectionManager::class, $result);
    }

    public function testConnectionManagerFactoryHandlesEmptyConfig(): void
    {
        $configProvider = new ConfigProvider();
        $dependencies = $configProvider->getDependencies();

        /** @var array<string, callable> $factories */
        $factories = $dependencies['factories'];
        $factory = $factories[ConnectionManager::class];

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')
            ->willReturnMap([['config', []]]);

        $result = $factory($container);

        $this->assertInstanceOf(ConnectionManager::class, $result);
    }

    public function testQueryLoggerFactoryCreatesInstanceWithLogger(): void
    {
        $configProvider = new ConfigProvider();
        $dependencies = $configProvider->getDependencies();

        /** @var array<string, callable> $factories */
        $factories = $dependencies['factories'];
        $factory = $factories[QueryLogger::class];

        $logger = new NullLogger();
        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')
            ->willReturnMap([[LoggerInterface::class, true], ['config', false]]);
        $container->method('get')
            ->willReturnMap([[LoggerInterface::class, $logger]]);

        $result = $factory($container);

        $this->assertInstanceOf(QueryLogger::class, $result);
    }

    public function testQueryLoggerFactoryCreatesInstanceWithoutLogger(): void
    {
        $configProvider = new ConfigProvider();
        $dependencies = $configProvider->getDependencies();

        /** @var array<string, callable> $factories */
        $factories = $dependencies['factories'];
        $factory = $factories[QueryLogger::class];

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')
            ->willReturnMap([[LoggerInterface::class, false], ['config', false]]);

        $result = $factory($container);

        $this->assertInstanceOf(QueryLogger::class, $result);
    }

    public function testQueryLoggerFactoryHandlesInvalidLogger(): void
    {
        $configProvider = new ConfigProvider();
        $dependencies = $configProvider->getDependencies();

        /** @var array<string, callable> $factories */
        $factories = $dependencies['factories'];
        $factory = $factories[QueryLogger::class];

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')
            ->willReturnMap([[LoggerInterface::class, true], ['config', false]]);
        $container->method('get')
            ->willReturnMap([[LoggerInterface::class, 'not a logger']]);

        $result = $factory($container);

        $this->assertInstanceOf(QueryLogger::class, $result);
    }

    public function testQueryLoggerFactoryRedactsParametersByDefault(): void
    {
        $result = $this->createQueryLoggerFromConfig(['database' => []]);

        $result->log('SELECT * FROM user WHERE user_password = ?', ['secret'], 0.001);

        $this->assertSame(['[REDACTED]'], $result->getQueries()[0]['params']);
    }

    public function testQueryLoggerFactoryLogsParametersWhenOptedIn(): void
    {
        $result = $this->createQueryLoggerFromConfig(['database' => ['log_query_parameters' => true]]);

        $result->log('SELECT * FROM user WHERE user_id = ?', [7], 0.001);

        $this->assertSame([7], $result->getQueries()[0]['params']);
    }

    public function testQueryLoggerFactoryIgnoresNonBooleanOptIn(): void
    {
        $result = $this->createQueryLoggerFromConfig(['database' => ['log_query_parameters' => 'yes']]);

        $result->log('SELECT * FROM user WHERE user_id = ?', [7], 0.001);

        $this->assertSame(['[REDACTED]'], $result->getQueries()[0]['params']);
    }

    public function testQueryLoggerFactoryUsesTheConfiguredCap(): void
    {
        $result = $this->createQueryLoggerFromConfig(['database' => ['max_logged_queries' => 2]]);

        foreach (['a', 'b', 'c'] as $sql) {
            $result->log($sql, [], 0.001);
        }

        $this->assertSame(['b', 'c'], array_column($result->getQueries(), 'sql'));
    }

    public function testQueryLoggerFactoryIgnoresAnInvalidCap(): void
    {
        $result = $this->createQueryLoggerFromConfig(['database' => ['max_logged_queries' => 'many']]);

        foreach (range(1, QueryLogger::DEFAULT_MAX_QUERIES + 1) as $i) {
            $result->log('SELECT ' . $i, [], 0.0);
        }

        $this->assertSame(QueryLogger::DEFAULT_MAX_QUERIES, $result->getQueryCount());
    }

    public function testMappingCacheFactoryCreatesInstanceWithCacheDir(): void
    {
        $configProvider = new ConfigProvider();
        $dependencies = $configProvider->getDependencies();

        /** @var array<string, callable> $factories */
        $factories = $dependencies['factories'];
        $factory = $factories[MappingCache::class];

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')
            ->willReturnMap([['config', [
                'database' => [
                    'cache_dir' => '/tmp/cache',
                ],
            ]]]);

        $result = $factory($container);

        $this->assertInstanceOf(MappingCache::class, $result);
    }

    public function testMappingCacheFactoryCreatesInstanceWithoutCacheDir(): void
    {
        $configProvider = new ConfigProvider();
        $dependencies = $configProvider->getDependencies();

        /** @var array<string, callable> $factories */
        $factories = $dependencies['factories'];
        $factory = $factories[MappingCache::class];

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')
            ->willReturnMap([['config', []]]);

        $result = $factory($container);

        $this->assertInstanceOf(MappingCache::class, $result);
    }

    public function testMappingCacheFactoryHandlesNonStringCacheDir(): void
    {
        $configProvider = new ConfigProvider();
        $dependencies = $configProvider->getDependencies();

        /** @var array<string, callable> $factories */
        $factories = $dependencies['factories'];
        $factory = $factories[MappingCache::class];

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')
            ->willReturnMap([['config', [
                'database' => [
                    'cache_dir' => 12345, // Not a string
                ],
            ]]]);

        $result = $factory($container);

        $this->assertInstanceOf(MappingCache::class, $result);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createQueryLoggerFromConfig(array $config): QueryLogger
    {
        $dependencies = new ConfigProvider()->getDependencies();

        /** @var array<string, callable> $factories */
        $factories = $dependencies['factories'];
        $factory = $factories[QueryLogger::class];

        $container = $this->createStub(ContainerInterface::class);
        $container->method('has')
            ->willReturnMap([[LoggerInterface::class, false], ['config', true]]);
        $container->method('get')
            ->willReturnMap([['config', $config]]);

        $result = $factory($container);
        $this->assertInstanceOf(QueryLogger::class, $result);

        return $result;
    }
}
