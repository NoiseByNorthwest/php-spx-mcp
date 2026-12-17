<?php

declare(strict_types=1);

namespace NoiseByNorthwest\SpxMcp\Tests\Tools;

use NoiseByNorthwest\SpxMcp\CallGraphAggregator;
use NoiseByNorthwest\SpxMcp\SpxReportStore;
use NoiseByNorthwest\SpxMcp\SystemClock;
use NoiseByNorthwest\SpxMcp\Tools\SpxToolProvider;
use PhpMcp\Schema\Content\TextContent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

/**
 * @phpstan-import-type CallTreeNode from CallGraphAggregator
 * @phpstan-import-type FlatProfileEntry from CallGraphAggregator
 */
class SpxToolProviderTest extends TestCase
{
    private const GZ_REPORT_KEY = 'spx-full-20261203_000145-claude-spx-25572-1804289383';
    private const ZST_REPORT_KEY = 'spx-full-20261203_000135-claude-spx-25552-1804289383';

    private static string $fixturesDir;

    public static function setUpBeforeClass(): void
    {
        self::$fixturesDir = dirname(__DIR__) . '/profiles';
    }

    public function testFindReportsReturnsEssentialMetadataMostRecentFirst(): void
    {
        self::assertSame(
            [
                [
                    'key'          => self::GZ_REPORT_KEY,
                    'timestamp'    => 1796256105,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 71,
                ],
                [
                    'key'          => self::ZST_REPORT_KEY,
                    'timestamp'    => 1796256095,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 62,
                ],
            ],
            self::decode(self::makeProvider()->findReports()),
        );
    }

    public function testFindReportsMatchesQueryAsSubstringAcrossUrlAndCommand(): void
    {
        self::assertSame(
            [
                [
                    'key'          => self::GZ_REPORT_KEY,
                    'timestamp'    => 1796256105,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 71,
                ],
                [
                    'key'          => self::ZST_REPORT_KEY,
                    'timestamp'    => 1796256095,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 62,
                ],
            ],
            self::decode(self::makeProvider()->findReports(query: 'composer install')),
        );
    }

    public function testFindReportsMatchesQueryWithWildcard(): void
    {
        self::assertSame(
            [
                [
                    'key'          => self::GZ_REPORT_KEY,
                    'timestamp'    => 1796256105,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 71,
                ],
                [
                    'key'          => self::ZST_REPORT_KEY,
                    'timestamp'    => 1796256095,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 62,
                ],
            ],
            self::decode(self::makeProvider()->findReports(query: '*--no-progress')),
        );
    }

    public function testFindReportsReturnsEmptyWhenQueryMatchesNothing(): void
    {
        self::assertSame(
            [],
            self::decode(self::makeProvider()->findReports(query: 'nonexistent-route')),
        );
    }

    public function testFindReportsFiltersBySinceTimestamp(): void
    {
        // 1796256100 sits between ZST (@1796256095) and GZ (@1796256105)
        self::assertSame(
            [
                [
                    'key'          => self::GZ_REPORT_KEY,
                    'timestamp'    => 1796256105,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 71,
                ],
            ],
            self::decode(self::makeProvider()->findReports(since_timestamp: 1796256100)),
        );
    }

    public function testFindReportsFiltersByMinWallTime(): void
    {
        // 66 sits between ZST (62) and GZ (71)
        self::assertSame(
            [
                [
                    'key'          => self::GZ_REPORT_KEY,
                    'timestamp'    => 1796256105,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 71,
                ],
            ],
            self::decode(self::makeProvider()->findReports(min_wall_time_ms: 66)),
        );
    }

    public function testFindReportsRespectsLimit(): void
    {
        self::assertSame(
            [
                [
                    'key'          => self::GZ_REPORT_KEY,
                    'timestamp'    => 1796256105,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 71,
                ],
            ],
            self::decode(self::makeProvider()->findReports(limit: 1)),
        );
    }

    public function testFindReportsResolvesWithinLastSecondsAgainstInjectedClock(): void
    {
        // freeze "now" 100s after the most recent report (GZ @1796256105)
        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('@1796256205');
            }
        };
        $toolProvider = self::makeProvider(clock: $clock);

        // 105s reaches back to GZ (100s ago) but not ZST (110s ago)
        self::assertSame(
            [
                [
                    'key'          => self::GZ_REPORT_KEY,
                    'timestamp'    => 1796256105,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 71,
                ],
            ],
            self::decode($toolProvider->findReports(within_last_seconds: 105)),
        );

        self::assertSame(
            [
                [
                    'key'          => self::GZ_REPORT_KEY,
                    'timestamp'    => 1796256105,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 71,
                ],
                [
                    'key'          => self::ZST_REPORT_KEY,
                    'timestamp'    => 1796256095,
                    'descriptor'   => '/usr/local/bin/composer install '
                        . '--no-interaction --no-progress',
                    'wall_time_ms' => 62,
                ],
            ],
            self::decode($toolProvider->findReports(within_last_seconds: 1000)),
        );
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function findReportsReturnsEmptyWhenNoCompleteReportDataProvider(): array
    {
        return [
            'empty directory'          => [[]],
            'json without report file' => [['orphan.json' => '{}']],
            'unreadable metadata'      => [
                ['broken.json' => 'not valid json', 'broken.txt.gz' => ''],
            ],
        ];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('findReportsReturnsEmptyWhenNoCompleteReportDataProvider')]
    public function testFindReportsReturnsEmptyWhenNoCompleteReport(array $files): void
    {
        self::withTempDir($files, function (string $dir): void {
            self::assertSame([], self::decode(self::makeProvider($dir)->findReports()));
        });
    }

    public function testGetReportMetadataReturnsFullSidecarJson(): void
    {
        $metadata = self::makeStore()->getReportMetadata(
            self::GZ_REPORT_KEY,
        );

        self::assertSame(
            [
                'key'                   => self::GZ_REPORT_KEY,
                'exec_ts'               => 1796256105,
                'host_name'             => 'claude-spx',
                'process_pid'           => 25572,
                'process_tid'           => 0,
                'process_pwd'           => '/tmp/tmp.grw2wS5ItK/project',
                'cli'                   => 1,
                'cli_command_line'      => '/usr/local/bin/composer install'
                    . ' --no-interaction --no-progress',
                'http_request_uri'      => 'n/a',
                'http_method'           => 'n/a',
                'http_host'             => 'n/a',
                'custom_metadata_str'   => null,
                'wall_time_ms'          => 71,
                'peak_memory_usage'     => 17782624,
                'called_function_count' => 1589,
                'call_count'            => 89417,
                'recorded_call_count'   => 89417,
                'sampling_period_us'    => 0,
                'enabled_metrics'       => ['wt', 'zm'],
            ],
            $metadata,
        );
    }

    /**
     * @return array<string, array{string, class-string<\Throwable>, string}>
     */
    public static function getReportMetadataRejectsInvalidKeyDataProvider(): array
    {
        return [
            'path traversal' => [
                '../etc/passwd',
                \InvalidArgumentException::class,
                '/Invalid report key/',
            ],
            'slash in key' => [
                'sub/dir', \InvalidArgumentException::class, '/Invalid report key/',
            ],
            'unknown report' => [
                'does-not-exist', \RuntimeException::class, '/Cannot read metadata/',
            ],
        ];
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('getReportMetadataRejectsInvalidKeyDataProvider')]
    public function testGetReportMetadataRejectsInvalidKey(
        string $key,
        string $exception,
        string $messagePattern,
    ): void {
        $this->expectException($exception);
        $this->expectExceptionMessageMatches($messagePattern);

        self::makeStore()->getReportMetadata($key);
    }

    /**
     * @return array<string, array{
     *     string,
     *     float,
     *     array{metric: string, root: CallTreeNode},
     * }>
     */
    public static function getAggregatedCallGraphResultDataProvider(): array
    {
        // phpcs:disable Generic.Files.LineLength -- wide, deeply-nested call-graph fixture literals
        return [
            'gz, thr = 0.0005' => [
                self::GZ_REPORT_KEY,
                0.0005,
                [
                    'metric' => 'wt',
                    'unit' => 'ns',
                    'root' => [
                        'name' => 'root',
                        'value' => 71782043,
                        'calls' => 0,
                        'children' => [
                            [
                                'name' => '/usr/local/bin/composer',
                                'value' => 70773325,
                                'calls' => 1,
                                'file' => '/usr/local/bin/composer',
                                'lineNumber' => 1,
                                'children' => [
                                    [
                                        'name' => 'phar:///usr/local/bin/composer/bin/composer',
                                        'value' => 61637184,
                                        'calls' => 1,
                                        'file' => 'phar:///usr/local/bin/composer/bin/composer',
                                        'lineNumber' => 1,
                                        'children' => [
                                            [
                                                'name' => 'Composer\\Console\\Application::run',
                                                'value' => 57105683,
                                                'calls' => 1,
                                                'file' => 'phar:///usr/local/bin/composer/src/Composer/Console/Application.php',
                                                'lineNumber' => 136,
                                                'children' => [
                                                    [
                                                        'name' => 'Symfony\\Component\\Console\\Application::run',
                                                        'value' => 56007218,
                                                        'calls' => 1,
                                                        'file' => 'phar:///usr/local/bin/composer/vendor/symfony/console/Application.php',
                                                        'lineNumber' => 137,
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => 'Composer\\Factory::createOutput',
                                                        'value' => 613352,
                                                        'calls' => 1,
                                                        'file' => 'phar:///usr/local/bin/composer/src/Composer/Factory.php',
                                                        'lineNumber' => 261,
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 480021,
                                                        'calls' => 1,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'via' => [
                                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                                            '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                            [
                                                'name' => '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                'value' => 2241466,
                                                'calls' => 4,
                                                'file' => 'phar:///usr/local/bin/composer/vendor/composer/ClassLoader.php',
                                                'lineNumber' => 575,
                                                'via' => [
                                                    'Composer\\Autoload\\ClassLoader::loadClass',
                                                ],
                                                'children' => [
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 1528560,
                                                        'calls' => 4,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 670420,
                                                        'calls' => 1,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'via' => [
                                                            'phar:///usr/local/bin/composer/src/Composer/Console/Application.php',
                                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                                            '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                            [
                                                'name' => 'phar:///usr/local/bin/composer/vendor/autoload.php',
                                                'value' => 1402535,
                                                'calls' => 1,
                                                'file' => 'phar:///usr/local/bin/composer/vendor/autoload.php',
                                                'lineNumber' => 1,
                                                'via' => [
                                                    'phar:///usr/local/bin/composer/src/bootstrap.php',
                                                    'includeIfExists',
                                                ],
                                                'children' => [
                                                    [
                                                        'name' => 'ComposerAutoloaderInitComposerPhar1795511658::getLoader',
                                                        'value' => 1332933,
                                                        'calls' => 1,
                                                        'file' => 'phar:///usr/local/bin/composer/vendor/composer/autoload_real.php',
                                                        'lineNumber' => 19,
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 59510,
                                                        'calls' => 1,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                            [
                                                'name' => 'Composer\\Console\\Application::__construct',
                                                'value' => 506430,
                                                'calls' => 1,
                                                'file' => 'phar:///usr/local/bin/composer/src/Composer/Console/Application.php',
                                                'lineNumber' => 92,
                                                'children' => [
                                                    [
                                                        'name' => '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                        'value' => 395706,
                                                        'calls' => 3,
                                                        'file' => 'phar:///usr/local/bin/composer/vendor/composer/ClassLoader.php',
                                                        'lineNumber' => 575,
                                                        'via' => [
                                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 71400,
                                                        'calls' => 1,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'via' => [
                                                            'Symfony\\Component\\Console\\Application::__construct',
                                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                                            '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                            [
                                                'name' => 'Composer\\XdebugHandler\\XdebugHandler::__construct',
                                                'value' => 220556,
                                                'calls' => 1,
                                                'file' => 'phar:///usr/local/bin/composer/vendor/composer/xdebug-handler/src/XdebugHandler.php',
                                                'lineNumber' => 84,
                                                'children' => [
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 116170,
                                                        'calls' => 1,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'via' => [
                                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                                            '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 61160,
                                                        'calls' => 1,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'via' => [
                                                            'Composer\\XdebugHandler\\Status::__construct',
                                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                                            '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                            [
                                                'name' => '::zend_compile_file',
                                                'value' => 41520,
                                                'calls' => 1,
                                                'file' => '',
                                                'lineNumber' => 0,
                                                'children' => [],
                                            ],
                                        ],
                                    ],
                                    [
                                        'name' => 'Phar::mapPhar',
                                        'value' => 8939571,
                                        'calls' => 1,
                                        'file' => '',
                                        'lineNumber' => 0,
                                        'children' => [],
                                    ],
                                    [
                                        'name' => '::zend_compile_file',
                                        'value' => 171190,
                                        'calls' => 1,
                                        'file' => '',
                                        'lineNumber' => 0,
                                        'children' => [],
                                    ],
                                ],
                            ],
                            [
                                'name' => '::zend_compile_file',
                                'value' => 770730,
                                'calls' => 1,
                                'file' => '',
                                'lineNumber' => 0,
                                'children' => [],
                            ],
                            [
                                'name' => '::php_request_shutdown',
                                'value' => 237988,
                                'calls' => 1,
                                'file' => '',
                                'lineNumber' => 0,
                                'children' => [],
                            ],
                        ],
                    ],
                ],
            ],
            'gz, thr = 0.001' => [
                self::GZ_REPORT_KEY,
                0.001,
                [
                    'metric' => 'wt',
                    'unit' => 'ns',
                    'root' => [
                        'name' => 'root',
                        'value' => 71782043,
                        'calls' => 0,
                        'children' => [
                            [
                                'name' => '/usr/local/bin/composer',
                                'value' => 70773325,
                                'calls' => 1,
                                'file' => '/usr/local/bin/composer',
                                'lineNumber' => 1,
                                'children' => [
                                    [
                                        'name' => 'phar:///usr/local/bin/composer/bin/composer',
                                        'value' => 61637184,
                                        'calls' => 1,
                                        'file' => 'phar:///usr/local/bin/composer/bin/composer',
                                        'lineNumber' => 1,
                                        'children' => [
                                            [
                                                'name' => 'Composer\\Console\\Application::run',
                                                'value' => 57105683,
                                                'calls' => 1,
                                                'file' => 'phar:///usr/local/bin/composer/src/Composer/Console/Application.php',
                                                'lineNumber' => 136,
                                                'children' => [
                                                    [
                                                        'name' => 'Symfony\\Component\\Console\\Application::run',
                                                        'value' => 56007218,
                                                        'calls' => 1,
                                                        'file' => 'phar:///usr/local/bin/composer/vendor/symfony/console/Application.php',
                                                        'lineNumber' => 137,
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => 'Composer\\Factory::createOutput',
                                                        'value' => 613352,
                                                        'calls' => 1,
                                                        'file' => 'phar:///usr/local/bin/composer/src/Composer/Factory.php',
                                                        'lineNumber' => 261,
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 480021,
                                                        'calls' => 1,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'via' => [
                                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                                            '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                            [
                                                'name' => '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                'value' => 2241466,
                                                'calls' => 4,
                                                'file' => 'phar:///usr/local/bin/composer/vendor/composer/ClassLoader.php',
                                                'lineNumber' => 575,
                                                'via' => [
                                                    'Composer\\Autoload\\ClassLoader::loadClass',
                                                ],
                                                'children' => [
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 1528560,
                                                        'calls' => 4,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 670420,
                                                        'calls' => 1,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'via' => [
                                                            'phar:///usr/local/bin/composer/src/Composer/Console/Application.php',
                                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                                            '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                            [
                                                'name' => 'ComposerAutoloaderInitComposerPhar1795511658::getLoader',
                                                'value' => 1332933,
                                                'calls' => 1,
                                                'file' => 'phar:///usr/local/bin/composer/vendor/composer/autoload_real.php',
                                                'lineNumber' => 19,
                                                'via' => [
                                                    'phar:///usr/local/bin/composer/src/bootstrap.php',
                                                    'includeIfExists',
                                                    'phar:///usr/local/bin/composer/vendor/autoload.php',
                                                ],
                                                'children' => [
                                                    [
                                                        'name' => '{closure:ComposerAutoloaderInitComposerPhar1795511658::getLoader():35}',
                                                        'value' => 894117,
                                                        'calls' => 11,
                                                        'file' => 'phar:///usr/local/bin/composer/vendor/composer/autoload_real.php',
                                                        'lineNumber' => 35,
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 265920,
                                                        'calls' => 1,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'via' => [
                                                            'ComposerAutoloaderInitComposerPhar1795511658::loadClassLoader',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 98390,
                                                        'calls' => 1,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                            [
                                                'name' => 'Composer\\Console\\Application::__construct',
                                                'value' => 506430,
                                                'calls' => 1,
                                                'file' => 'phar:///usr/local/bin/composer/src/Composer/Console/Application.php',
                                                'lineNumber' => 92,
                                                'children' => [
                                                    [
                                                        'name' => '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                        'value' => 395706,
                                                        'calls' => 3,
                                                        'file' => 'phar:///usr/local/bin/composer/vendor/composer/ClassLoader.php',
                                                        'lineNumber' => 575,
                                                        'via' => [
                                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                        'value' => 72116,
                                                        'calls' => 1,
                                                        'file' => 'phar:///usr/local/bin/composer/vendor/composer/ClassLoader.php',
                                                        'lineNumber' => 575,
                                                        'via' => [
                                                            'Symfony\\Component\\Console\\Application::__construct',
                                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                            [
                                                'name' => 'Composer\\XdebugHandler\\XdebugHandler::__construct',
                                                'value' => 220556,
                                                'calls' => 1,
                                                'file' => 'phar:///usr/local/bin/composer/vendor/composer/xdebug-handler/src/XdebugHandler.php',
                                                'lineNumber' => 84,
                                                'children' => [
                                                    [
                                                        'name' => '::zend_compile_file',
                                                        'value' => 116170,
                                                        'calls' => 1,
                                                        'file' => '',
                                                        'lineNumber' => 0,
                                                        'via' => [
                                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                                            '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                        ],
                                                        'children' => [],
                                                    ],
                                                    [
                                                        'name' => 'Composer\\XdebugHandler\\Status::__construct',
                                                        'value' => 80226,
                                                        'calls' => 1,
                                                        'file' => 'phar:///usr/local/bin/composer/vendor/composer/xdebug-handler/src/Status.php',
                                                        'lineNumber' => 56,
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                    [
                                        'name' => 'Phar::mapPhar',
                                        'value' => 8939571,
                                        'calls' => 1,
                                        'file' => '',
                                        'lineNumber' => 0,
                                        'children' => [],
                                    ],
                                    [
                                        'name' => '::zend_compile_file',
                                        'value' => 171190,
                                        'calls' => 1,
                                        'file' => '',
                                        'lineNumber' => 0,
                                        'children' => [],
                                    ],
                                ],
                            ],
                            [
                                'name' => '::zend_compile_file',
                                'value' => 770730,
                                'calls' => 1,
                                'file' => '',
                                'lineNumber' => 0,
                                'children' => [],
                            ],
                            [
                                'name' => '::php_request_shutdown',
                                'value' => 237988,
                                'calls' => 1,
                                'file' => '',
                                'lineNumber' => 0,
                                'children' => [],
                            ],
                        ],
                    ],
                ],
            ],
            'gz, thr = 0.01' => [
                self::GZ_REPORT_KEY,
                0.01,
                [
                    'metric' => 'wt',
                    'unit' => 'ns',
                    'root' => [
                        'name' => 'root',
                        'value' => 71782043,
                        'calls' => 0,
                        'children' => [
                            [
                                'name' => '/usr/local/bin/composer',
                                'value' => 70773325,
                                'calls' => 1,
                                'file' => '/usr/local/bin/composer',
                                'lineNumber' => 1,
                                'children' => [
                                    [
                                        'name' => 'phar:///usr/local/bin/composer/bin/composer',
                                        'value' => 61637184,
                                        'calls' => 1,
                                        'file' => 'phar:///usr/local/bin/composer/bin/composer',
                                        'lineNumber' => 1,
                                        'children' => [
                                            [
                                                'name' => 'Composer\\Console\\Application::run',
                                                'value' => 57105683,
                                                'calls' => 1,
                                                'file' => 'phar:///usr/local/bin/composer/src/Composer/Console/Application.php',
                                                'lineNumber' => 136,
                                                'children' => [
                                                    [
                                                        'name' => 'Symfony\\Component\\Console\\Application::run',
                                                        'value' => 56007218,
                                                        'calls' => 1,
                                                        'file' => 'phar:///usr/local/bin/composer/vendor/symfony/console/Application.php',
                                                        'lineNumber' => 137,
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                            [
                                                'name' => '::zend_compile_file',
                                                'value' => 1528560,
                                                'calls' => 4,
                                                'file' => '',
                                                'lineNumber' => 0,
                                                'via' => [
                                                    'Composer\\Autoload\\ClassLoader::loadClass',
                                                    '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                ],
                                                'children' => [],
                                            ],
                                            [
                                                'name' => '{closure:ComposerAutoloaderInitComposerPhar1795511658::getLoader():35}',
                                                'value' => 894117,
                                                'calls' => 11,
                                                'file' => 'phar:///usr/local/bin/composer/vendor/composer/autoload_real.php',
                                                'lineNumber' => 35,
                                                'via' => [
                                                    'phar:///usr/local/bin/composer/src/bootstrap.php',
                                                    'includeIfExists',
                                                    'phar:///usr/local/bin/composer/vendor/autoload.php',
                                                    'ComposerAutoloaderInitComposerPhar1795511658::getLoader',
                                                ],
                                                'children' => [],
                                            ],
                                        ],
                                    ],
                                    [
                                        'name' => 'Phar::mapPhar',
                                        'value' => 8939571,
                                        'calls' => 1,
                                        'file' => '',
                                        'lineNumber' => 0,
                                        'children' => [],
                                    ],
                                ],
                            ],
                            [
                                'name' => '::zend_compile_file',
                                'value' => 770730,
                                'calls' => 1,
                                'file' => '',
                                'lineNumber' => 0,
                                'children' => [],
                            ],
                        ],
                    ],
                ],
            ],
            'zst, thr = 0.01' => [
                self::ZST_REPORT_KEY,
                0.01,
                [
                    'metric' => 'wt',
                    'unit' => 'ns',
                    'root' => [
                        'name' => 'root',
                        'value' => 62546266,
                        'calls' => 0,
                        'children' => [
                            [
                                'name' => '/usr/local/bin/composer',
                                'value' => 61723202,
                                'calls' => 1,
                                'file' => '/usr/local/bin/composer',
                                'lineNumber' => 1,
                                'children' => [
                                    [
                                        'name' => 'phar:///usr/local/bin/composer/bin/composer',
                                        'value' => 54838496,
                                        'calls' => 1,
                                        'file' => 'phar:///usr/local/bin/composer/bin/composer',
                                        'lineNumber' => 1,
                                        'children' => [
                                            [
                                                'name' => 'Composer\\Console\\Application::run',
                                                'value' => 51560246,
                                                'calls' => 1,
                                                'file' => 'phar:///usr/local/bin/composer/src/Composer/Console/Application.php',
                                                'lineNumber' => 136,
                                                'children' => [
                                                    [
                                                        'name' => 'Symfony\\Component\\Console\\Application::run',
                                                        'value' => 50575176,
                                                        'calls' => 1,
                                                        'file' => 'phar:///usr/local/bin/composer/vendor/symfony/console/Application.php',
                                                        'lineNumber' => 137,
                                                        'children' => [],
                                                    ],
                                                ],
                                            ],
                                            [
                                                'name' => '::zend_compile_file',
                                                'value' => 1053632,
                                                'calls' => 4,
                                                'file' => '',
                                                'lineNumber' => 0,
                                                'via' => [
                                                    'Composer\\Autoload\\ClassLoader::loadClass',
                                                    '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                                ],
                                                'children' => [],
                                            ],
                                            [
                                                'name' => 'ComposerAutoloaderInitComposerPhar1795511658::getLoader',
                                                'value' => 869923,
                                                'calls' => 1,
                                                'file' => 'phar:///usr/local/bin/composer/vendor/composer/autoload_real.php',
                                                'lineNumber' => 19,
                                                'via' => [
                                                    'phar:///usr/local/bin/composer/src/bootstrap.php',
                                                    'includeIfExists',
                                                    'phar:///usr/local/bin/composer/vendor/autoload.php',
                                                ],
                                                'children' => [],
                                            ],
                                        ],
                                    ],
                                    [
                                        'name' => 'Phar::mapPhar',
                                        'value' => 6736618,
                                        'calls' => 1,
                                        'file' => '',
                                        'lineNumber' => 0,
                                        'children' => [],
                                    ],
                                ],
                            ],
                            [
                                'name' => '::zend_compile_file',
                                'value' => 680029,
                                'calls' => 1,
                                'file' => '',
                                'lineNumber' => 0,
                                'children' => [],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        // phpcs:enable Generic.Files.LineLength
    }

    /**
     * @param array{metric: string, root: CallTreeNode} $expectedResult
     */
    #[DataProvider('getAggregatedCallGraphResultDataProvider')]
    public function testGetAggregatedCallGraphResult(
        string $reportKey,
        float $pruningRelativeThreshold,
        array $expectedResult,
    ): void {
        self::skipIfUnreadable($reportKey);

        $result = self::makeAggregator()->getAggregatedCallGraph(
            $reportKey,
            'wt',
            $pruningRelativeThreshold,
        );
        $result['root'] = self::truncateToDepth($result['root'], 4);

        self::assertSame($expectedResult, $result);
    }

    /**
     * @return array<string, array{
     *     string,
     *     float,
     *     list<string>,
     *     array{metric: string, root: CallTreeNode},
     * }>
     */
    public static function getAggregatedCallGraphResultWithCustomRootStackDataProvider(): array
    {
        // phpcs:disable Generic.Files.LineLength -- wide, deeply-nested call-graph fixture literals
        return [
            'gz, thr = 0.01' => [
                self::GZ_REPORT_KEY,
                0.01,
                [
                    '/usr/local/bin/composer',
                    'phar:///usr/local/bin/composer/bin/composer',
                    'Composer\Autoload\ClassLoader::loadClass',
                ],
                [
                    'metric' => 'wt',
                    'unit' => 'ns',
                    'root' => [
                        'name' => 'Composer\\Autoload\\ClassLoader::loadClass',
                        'value' => 2269074,
                        'calls' => 4,
                        'file' => 'phar:///usr/local/bin/composer/vendor/composer/ClassLoader.php',
                        'lineNumber' => 423,
                        'children' => [
                            [
                                'name' => '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                'value' => 2241466,
                                'calls' => 4,
                                'file' => 'phar:///usr/local/bin/composer/vendor/composer/ClassLoader.php',
                                'lineNumber' => 575,
                                'children' => [
                                    [
                                        'name' => '::zend_compile_file',
                                        'value' => 1528560,
                                        'calls' => 4,
                                        'file' => '',
                                        'lineNumber' => 0,
                                        'children' => [],
                                    ],
                                    [
                                        'name' => '::zend_compile_file',
                                        'value' => 670420,
                                        'calls' => 1,
                                        'file' => '',
                                        'lineNumber' => 0,
                                        'via' => [
                                            'phar:///usr/local/bin/composer/src/Composer/Console/Application.php',
                                            'Composer\\Autoload\\ClassLoader::loadClass',
                                            '{closure:Composer\\Autoload\\ClassLoader::initializeIncludeClosure():575}',
                                        ],
                                        'children' => [],
                                    ],
                                ],
                            ],
                            [
                                'name' => 'Composer\\Autoload\\ClassLoader::findFile',
                                'value' => 24880,
                                'calls' => 4,
                                'file' => 'phar:///usr/local/bin/composer/vendor/composer/ClassLoader.php',
                                'lineNumber' => 442,
                                'children' => [],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        // phpcs:enable Generic.Files.LineLength
    }

    /**
     * @param list<string> $rootStack
     * @param array{metric: string, root: CallTreeNode} $expectedResult
     */
    #[DataProvider('getAggregatedCallGraphResultWithCustomRootStackDataProvider')]
    public function testGetAggregatedCallGraphResultWithCustomRootStack(
        string $reportKey,
        float $pruningRelativeThreshold,
        array $rootStack,
        array $expectedResult,
    ): void {
        $result = self::makeAggregator()->getAggregatedCallGraph(
            $reportKey,
            'wt',
            $pruningRelativeThreshold,
            $rootStack,
        );
        $result['root'] = self::truncateToDepth($result['root'], 4);

        self::assertSame($expectedResult, $result);
    }

    public function testGetAggregatedCallGraphIncludesSourceLocationForEveryFunction(): void
    {
        $result = self::makeAggregator()->getAggregatedCallGraph(
            self::GZ_REPORT_KEY,
            'wt',
            0.0,
        );

        $collectUnresolvedNames = function (
            array $node,
            bool $isRoot,
        ) use (&$collectUnresolvedNames): array {
            $unresolved = [];
            if (!$isRoot && !array_key_exists('file', $node)) {
                $name = $node['name'] ?? '';
                $unresolved[] = is_string($name) ? $name : '';
            }

            $children = $node['children'] ?? [];
            if (is_array($children)) {
                foreach ($children as $child) {
                    if (is_array($child)) {
                        $unresolved = array_merge(
                            $unresolved,
                            $collectUnresolvedNames($child, false),
                        );
                    }
                }
            }

            return $unresolved;
        };

        self::assertSame(
            [],
            $collectUnresolvedNames($result['root'], true),
            'every non-root node in the call graph should carry its source location',
        );
    }

    public function testGetAggregatedCallGraphSortsChildrenByValueDesc(): void
    {
        $result = self::makeAggregator()->getAggregatedCallGraph(
            self::GZ_REPORT_KEY,
            'wt',
            0.0,
        );
        $values = array_column($result['root']['children'], 'value');

        $sorted = $values;
        rsort($sorted);

        self::assertSame($sorted, $values);
    }

    public function testGetAggregatedCallGraphPruningIsMonotonicInThreshold(): void
    {
        $aggregator = self::makeAggregator();

        $countNodes = function (array $tree) use (&$countNodes): int {
            $children = $tree['children'] ?? [];
            if (!is_array($children)) {
                return 0;
            }

            $n = 0;
            foreach ($children as $child) {
                if (is_array($child)) {
                    $n += 1 + $countNodes($child);
                }
            }

            return $n;
        };

        [$loose, $strict, $maxed] = array_map(
            fn(float $t): int => $countNodes(
                $aggregator->getAggregatedCallGraph(
                    self::GZ_REPORT_KEY,
                    'wt',
                    $t,
                )['root'],
            ),
            [0.0, 0.5, 1.0],
        );

        self::assertGreaterThan(
            0,
            $loose,
            'fixture should yield a non-empty tree at threshold 0',
        );
        self::assertGreaterThanOrEqual($strict, $loose);
        self::assertGreaterThanOrEqual($maxed, $strict);
    }

    /**
     * @return array<string, array{string, string, class-string<\Throwable>, string}>
     */
    public static function getAggregatedCallGraphRejectsInvalidArgsDataProvider(): array
    {
        return [
            'path traversal in key' => [
                '../etc/passwd', 'wt',
                \InvalidArgumentException::class, '/Invalid report key/',
            ],
            'unknown report' => [
                'does-not-exist', 'wt',
                \RuntimeException::class, '/Cannot read metadata/',
            ],
            'metric not enabled in report' => [
                self::GZ_REPORT_KEY, 'ct',
                \InvalidArgumentException::class, "/Metric 'ct' not recorded/",
            ],
        ];
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('getAggregatedCallGraphRejectsInvalidArgsDataProvider')]
    public function testGetAggregatedCallGraphRejectsInvalidArgs(
        string $reportKey,
        string $metric,
        string $exception,
        string $messagePattern,
    ): void {
        $this->expectException($exception);
        $this->expectExceptionMessageMatches($messagePattern);

        self::makeAggregator()->getAggregatedCallGraph(
            $reportKey,
            $metric,
            0.0,
        );
    }

    public function testGetAggregatedCallGraphThrowsWhenMetadataMissingEnabledMetrics(): void
    {
        $files = ['r.json' => (string) json_encode(['key' => 'r'])];
        self::withTempDir($files, function (string $dir): void {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessageMatches("/missing 'enabled_metrics'/");

            self::makeAggregator($dir)->getAggregatedCallGraph('r', 'wt', 0.0);
        });
    }

    /**
     * @return array<string, array{string, int, list<FlatProfileEntry>}>
     */
    public static function getFlatProfileResultDataProvider(): array
    {
        // phpcs:disable Generic.Files.LineLength -- wide flat-profile fixture literals
        return [
            'gz, wt, limit 5' => [
                self::GZ_REPORT_KEY,
                5,
                [
                    [
                        'name' => '::zend_compile_file',
                        'file' => '',
                        'lineNumber' => 0,
                        'calls' => 333,
                        'exclusive' => 39676279,
                        'exclusiveRelative' => 0.5527326520923903,
                        'inclusive' => 39676279,
                        'inclusiveRelative' => 0.5527326520923903,
                    ],
                    [
                        'name' => 'Phar::mapPhar',
                        'file' => '',
                        'lineNumber' => 0,
                        'calls' => 1,
                        'exclusive' => 8939571,
                        'exclusiveRelative' => 0.1245377064567527,
                        'inclusive' => 8939571,
                        'inclusiveRelative' => 0.1245377064567527,
                    ],
                    [
                        'name' => 'stream_select',
                        'file' => '',
                        'lineNumber' => 0,
                        'calls' => 63,
                        'exclusive' => 2838070,
                        'exclusiveRelative' => 0.039537325511897176,
                        'inclusive' => 2838070,
                        'inclusiveRelative' => 0.039537325511897176,
                    ],
                    [
                        'name' => 'rename',
                        'file' => '',
                        'lineNumber' => 0,
                        'calls' => 22,
                        'exclusive' => 2737260,
                        'exclusiveRelative' => 0.0381329352802065,
                        'inclusive' => 2737260,
                        'inclusiveRelative' => 0.0381329352802065,
                    ],
                    [
                        'name' => 'stream_get_contents',
                        'file' => '',
                        'lineNumber' => 0,
                        'calls' => 20,
                        'exclusive' => 1615590,
                        'exclusiveRelative' => 0.02250688239675764,
                        'inclusive' => 1615590,
                        'inclusiveRelative' => 0.02250688239675764,
                    ],
                ],
            ],
            'zst, wt, limit 5' => [
                self::ZST_REPORT_KEY,
                5,
                [
                    [
                        'name' => '::zend_compile_file',
                        'file' => '',
                        'lineNumber' => 0,
                        'calls' => 333,
                        'exclusive' => 33990702,
                        'exclusiveRelative' => 0.543448940660982,
                        'inclusive' => 33990702,
                        'inclusiveRelative' => 0.543448940660982,
                    ],
                    [
                        'name' => 'Phar::mapPhar',
                        'file' => '',
                        'lineNumber' => 0,
                        'calls' => 1,
                        'exclusive' => 6736618,
                        'exclusiveRelative' => 0.10770615787039949,
                        'inclusive' => 6736618,
                        'inclusiveRelative' => 0.10770615787039949,
                    ],
                    [
                        'name' => 'rename',
                        'file' => '',
                        'lineNumber' => 0,
                        'calls' => 22,
                        'exclusive' => 2747097,
                        'exclusiveRelative' => 0.043921039187215426,
                        'inclusive' => 2747097,
                        'inclusiveRelative' => 0.043921039187215426,
                    ],
                    [
                        'name' => 'stream_select',
                        'file' => '',
                        'lineNumber' => 0,
                        'calls' => 63,
                        'exclusive' => 2724295,
                        'exclusiveRelative' => 0.04355647705652005,
                        'inclusive' => 2724295,
                        'inclusiveRelative' => 0.04355647705652005,
                    ],
                    [
                        'name' => 'stream_get_contents',
                        'file' => '',
                        'lineNumber' => 0,
                        'calls' => 20,
                        'exclusive' => 1383560,
                        'exclusiveRelative' => 0.02212058510415314,
                        'inclusive' => 1383560,
                        'inclusiveRelative' => 0.02212058510415314,
                    ],
                ],
            ],
        ];
        // phpcs:enable Generic.Files.LineLength
    }

    /**
     * @param list<FlatProfileEntry> $expectedResult
     */
    #[DataProvider('getFlatProfileResultDataProvider')]
    public function testGetFlatProfileResult(
        string $reportKey,
        int $limit,
        array $expectedResult,
    ): void {
        self::skipIfUnreadable($reportKey);

        $profile = self::makeAggregator()->getFlatProfile($reportKey, 'wt', $limit);

        self::assertSame('wt', $profile['metric']);
        self::assertSame('ns', $profile['unit']);
        self::assertSame($expectedResult, $profile['functions']);
    }

    public function testGetFlatProfileSortsByExclusiveDesc(): void
    {
        $entries = self::makeAggregator()->getFlatProfile(
            self::GZ_REPORT_KEY,
            'wt',
            200,
        )['functions'];
        $exclusives = array_column($entries, 'exclusive');

        $sorted = $exclusives;
        rsort($sorted);

        self::assertNotEmpty($entries);
        self::assertSame($sorted, $exclusives);
    }

    public function testGetFlatProfileRespectsLimit(): void
    {
        self::assertCount(
            5,
            self::makeAggregator()->getFlatProfile(self::GZ_REPORT_KEY, 'wt', 5)['functions'],
        );
    }

    public function testGetFlatProfileEntriesAreWellFormed(): void
    {
        $entries = self::makeAggregator()->getFlatProfile(
            self::GZ_REPORT_KEY,
            'wt',
            200,
        )['functions'];

        foreach ($entries as $entry) {
            self::assertGreaterThanOrEqual(1, $entry['calls']);
            self::assertGreaterThanOrEqual(0, $entry['exclusive']);
            // Self metric can never exceed the function's inclusive metric.
            self::assertLessThanOrEqual($entry['inclusive'], $entry['exclusive']);
            // Relatives are shares of the whole-program total, so within [0, 1] and
            // ordered the same way as the absolute values they mirror.
            self::assertGreaterThanOrEqual(0.0, $entry['exclusiveRelative']);
            self::assertLessThanOrEqual(
                $entry['inclusiveRelative'],
                $entry['exclusiveRelative'],
            );
            self::assertLessThanOrEqual(1.0, $entry['inclusiveRelative']);

            if ($entry['inclusive'] > 0) {
                // exclusiveRelative and inclusiveRelative share the same denominator,
                // so their ratio reproduces the absolute exclusive/inclusive ratio.
                self::assertEqualsWithDelta(
                    $entry['exclusive'] / $entry['inclusive'],
                    $entry['exclusiveRelative'] / $entry['inclusiveRelative'],
                    1e-9,
                );
            }
        }
    }

    public function testGetFlatProfileReportsEntryPointInclusiveMetric(): void
    {
        $entries = self::makeAggregator()->getFlatProfile(
            self::GZ_REPORT_KEY,
            'wt',
            500,
        )['functions'];

        $findEntryByName = function (string $name) use ($entries): ?array {
            foreach ($entries as $entry) {
                if ($entry['name'] === $name) {
                    return $entry;
                }
            }

            return null;
        };

        $composer = $findEntryByName('/usr/local/bin/composer');

        if ($composer === null) {
            self::fail('flat profile should list the entry point');
        }

        // The entry point is invoked once and is its own outermost frame, so its
        // inclusive metric equals the wall time of that single top-level call.
        self::assertSame(1, $composer['calls']);
        self::assertSame(70773325, $composer['inclusive']);
        self::assertSame('/usr/local/bin/composer', $composer['file']);
        self::assertSame(1, $composer['lineNumber']);
    }

    /**
     * @return array<string, array{string, string, class-string<\Throwable>, string}>
     */
    public static function getFlatProfileRejectsInvalidArgsDataProvider(): array
    {
        return [
            'path traversal in key' => [
                '../etc/passwd', 'wt',
                \InvalidArgumentException::class, '/Invalid report key/',
            ],
            'unknown report' => [
                'does-not-exist', 'wt',
                \RuntimeException::class, '/Cannot read metadata/',
            ],
            'metric not enabled in report' => [
                self::GZ_REPORT_KEY, 'ct',
                \InvalidArgumentException::class, "/Metric 'ct' not recorded/",
            ],
        ];
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('getFlatProfileRejectsInvalidArgsDataProvider')]
    public function testGetFlatProfileRejectsInvalidArgs(
        string $reportKey,
        string $metric,
        string $exception,
        string $messagePattern,
    ): void {
        $this->expectException($exception);
        $this->expectExceptionMessageMatches($messagePattern);

        self::makeAggregator()->getFlatProfile($reportKey, $metric, 50);
    }

    /**
     * @return array<string, array{
     *     string,
     *     string,
     *     float,
     *     array{metric: string, root: CallTreeNode},
     * }>
     */
    public static function getCallersResultDataProvider(): array
    {
        // phpcs:disable Generic.Files.LineLength -- wide, deeply-nested call-graph fixture literals
        return [
            'gz, composer, thr = 0.01' => [
                self::GZ_REPORT_KEY,
                '/usr/local/bin/composer',
                0.01,
                [
                    'metric' => 'wt',
                    'unit' => 'ns',
                    'root' => [
                        'name' => '/usr/local/bin/composer',
                        'value' => 70773325,
                        'calls' => 1,
                        'file' => '/usr/local/bin/composer',
                        'lineNumber' => 1,
                        'children' => [],
                    ],
                ],
            ],
            'gz, symfony console run, thr = 0.0' => [
                self::GZ_REPORT_KEY,
                "Symfony\\Component\\Console\\Application::run",
                0.0,
                [
                    'metric' => 'wt',
                    'unit' => 'ns',
                    'root' => [
                        'name' => 'Symfony\\Component\\Console\\Application::run',
                        'value' => 56007218,
                        'calls' => 1,
                        'file' => 'phar:///usr/local/bin/composer/vendor/symfony/console/Application.php',
                        'lineNumber' => 137,
                        'children' => [
                            [
                                'name' => 'Composer\\Console\\Application::run',
                                'value' => 56007218,
                                'calls' => 1,
                                'file' => 'phar:///usr/local/bin/composer/src/Composer/Console/Application.php',
                                'lineNumber' => 136,
                                'children' => [
                                    [
                                        'name' => 'phar:///usr/local/bin/composer/bin/composer',
                                        'value' => 56007218,
                                        'calls' => 1,
                                        'file' => 'phar:///usr/local/bin/composer/bin/composer',
                                        'lineNumber' => 1,
                                        'children' => [
                                            [
                                                'name' => '/usr/local/bin/composer',
                                                'value' => 56007218,
                                                'calls' => 1,
                                                'file' => '/usr/local/bin/composer',
                                                'lineNumber' => 1,
                                                'children' => [],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        // phpcs:enable Generic.Files.LineLength
    }

    /**
     * @param array{metric: string, root: CallTreeNode} $expectedResult
     */
    #[DataProvider('getCallersResultDataProvider')]
    public function testGetCallersResult(
        string $reportKey,
        string $function,
        float $pruningRelativeThreshold,
        array $expectedResult,
    ): void {
        $result = self::makeAggregator()->getCallers(
            $reportKey,
            $function,
            'wt',
            $pruningRelativeThreshold,
        );
        $result['root'] = self::truncateToDepth($result['root'], 4);

        self::assertSame($expectedResult, $result);
    }

    public function testGetCallersOnEntryPointReturnsRootWithNoCallers(): void
    {
        $result = self::makeAggregator()->getCallers(
            self::GZ_REPORT_KEY,
            '/usr/local/bin/composer',
            'wt',
            0.0,
        );

        self::assertSame(
            [
                'metric' => 'wt',
                'unit' => 'ns',
                'root' => [
                    'name' => '/usr/local/bin/composer',
                    'value' => 70773325,
                    'calls' => 1,
                    'file' => '/usr/local/bin/composer',
                    'lineNumber' => 1,
                    'children' => [],
                ],
            ],
            $result,
        );
    }

    public function testGetCallersRootValueMatchesFlatProfileInclusive(): void
    {
        $aggregator = self::makeAggregator();
        $profile = $aggregator->getFlatProfile(
            self::GZ_REPORT_KEY,
            'wt',
            1,
        )['functions'];
        if ($profile === []) {
            self::fail('flat profile should not be empty');
        }

        $top = $profile[0];

        $callers = $aggregator->getCallers(
            self::GZ_REPORT_KEY,
            $top['name'],
            'wt',
            0.0,
        );

        // Both views attribute a function's metric only at the outermost recursive
        // frame, so the inverted root carries exactly its flat-profile inclusive total.
        self::assertSame($top['name'], $callers['root']['name']);
        self::assertSame($top['inclusive'], $callers['root']['value']);
    }

    public function testGetCallersChainReachesEntryPointAndDecreasesUpward(): void
    {
        $result = self::makeAggregator()->getCallers(
            self::GZ_REPORT_KEY,
            "Symfony\\Component\\Console\\Application::run",
            'wt',
            0.0,
        );

        self::assertGreaterThan(0, $result['root']['value']);
        self::assertNotEmpty($result['root']['children']);

        $collectNames = function (array $node) use (&$collectNames): array {
            $name = $node['name'] ?? '';
            $names = [is_string($name) ? $name : ''];

            $children = $node['children'] ?? [];
            if (is_array($children)) {
                foreach ($children as $child) {
                    if (is_array($child)) {
                        $names = array_merge($names, $collectNames($child));
                    }
                }
            }

            return $names;
        };

        self::assertContains(
            '/usr/local/bin/composer',
            $collectNames($result['root']),
            'walking up the callers should reach the entry point',
        );
        // A caller can only account for a share of the value of the function it calls.
        $assertCallerValuesNonIncreasing = function (
            array $node,
        ) use (&$assertCallerValuesNonIncreasing): void {
            $parentValue = $node['value'] ?? 0;
            $children = $node['children'] ?? [];
            if (!is_array($children)) {
                return;
            }

            foreach ($children as $child) {
                if (!is_array($child)) {
                    continue;
                }

                self::assertLessThanOrEqual($parentValue, $child['value'] ?? 0);
                $assertCallerValuesNonIncreasing($child);
            }
        };
        $assertCallerValuesNonIncreasing($result['root']);
    }

    /**
     * @return array<string, array{string, string, string, class-string<\Throwable>, string}>
     */
    public static function getCallersRejectsInvalidArgsDataProvider(): array
    {
        return [
            'path traversal in key' => [
                '../etc/passwd', 'main', 'wt',
                \InvalidArgumentException::class, '/Invalid report key/',
            ],
            'unknown report' => [
                'does-not-exist', 'main', 'wt',
                \RuntimeException::class, '/Cannot read metadata/',
            ],
            'metric not enabled in report' => [
                self::GZ_REPORT_KEY, 'main', 'ct',
                \InvalidArgumentException::class, "/Metric 'ct' not recorded/",
            ],
            'unknown function' => [
                self::GZ_REPORT_KEY, 'No\\Such\\Function::nope', 'wt',
                \InvalidArgumentException::class, '/not found/',
            ],
        ];
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('getCallersRejectsInvalidArgsDataProvider')]
    public function testGetCallersRejectsInvalidArgs(
        string $reportKey,
        string $function,
        string $metric,
        string $exception,
        string $messagePattern,
    ): void {
        $this->expectException($exception);
        $this->expectExceptionMessageMatches($messagePattern);

        self::makeAggregator()->getCallers($reportKey, $function, $metric, 0.0);
    }

    public function testToolsReturnCompactJson(): void
    {
        $content = self::makeProvider()->getAggregatedCallGraph(
            self::GZ_REPORT_KEY,
            'wt',
            0.0005,
        );

        self::assertStringNotContainsString("\n", $content->text);
        self::assertSame(
            self::makeAggregator()->getAggregatedCallGraph(self::GZ_REPORT_KEY, 'wt', 0.0005),
            self::decode($content),
        );
    }

    public function testReadToolAcceptsParseMetricsHint(): void
    {
        $provider = self::makeProvider();

        self::assertSame(
            self::makeAggregator()->getFlatProfile(self::GZ_REPORT_KEY, 'wt', 50),
            self::decode($provider->getFlatProfile(self::GZ_REPORT_KEY, 'wt', 50, ['wt'])),
        );
        self::assertSame(
            self::makeAggregator()->getAggregatedCallGraph(self::GZ_REPORT_KEY, 'wt', 0.0005),
            self::decode($provider->getAggregatedCallGraph(
                self::GZ_REPORT_KEY,
                'wt',
                0.0005,
                parse_metrics: ['wt'],
            )),
        );
    }

    private static function skipIfUnreadable(string $reportKey): void
    {
        if ($reportKey === self::ZST_REPORT_KEY && !extension_loaded('zstd')) {
            self::markTestSkipped("PHP extension 'zstd' is required to read the .txt.zst fixture");
        }
    }

    private static function makeStore(?string $dataDir = null): SpxReportStore
    {
        return new SpxReportStore($dataDir ?? self::$fixturesDir, new NullLogger());
    }

    private static function makeAggregator(?string $dataDir = null): CallGraphAggregator
    {
        return new CallGraphAggregator(self::makeStore($dataDir), new NullLogger());
    }

    private static function decode(TextContent $content): mixed
    {
        return json_decode($content->text, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function makeProvider(
        ?string $dataDir = null,
        ?ClockInterface $clock = null,
    ): SpxToolProvider {
        $reportStore = new SpxReportStore(
            $dataDir ?? self::$fixturesDir,
            new NullLogger(),
        );

        return new SpxToolProvider(
            $reportStore,
            new CallGraphAggregator($reportStore),
            $clock ?? new SystemClock(),
        );
    }

    /**
     * @param array<string, string> $files relative path => content, written before $body runs
     */
    private static function withTempDir(array $files, callable $body): void
    {
        $dir = sys_get_temp_dir() . '/spx-mcp-tests-' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            foreach ($files as $name => $content) {
                file_put_contents($dir . '/' . $name, $content);
            }

            $body($dir);
        } finally {
            foreach (array_keys($files) as $name) {
                @unlink($dir . '/' . $name);
            }

            rmdir($dir);
        }
    }

    /**
     * Return a copy of a call-graph node with descendants deeper than $maxDepth
     * levels below it removed. Depth 0 keeps the node itself but drops all of its
     * children.
     *
     * @param array<array-key, mixed> $node
     * @return array<array-key, mixed>
     */
    private static function truncateToDepth(array $node, int $maxDepth): array
    {
        $children = $node['children'] ?? [];
        if ($maxDepth <= 0 || !is_array($children)) {
            $node['children'] = [];

            return $node;
        }

        $truncated = [];
        foreach ($children as $child) {
            if (is_array($child)) {
                $truncated[] = self::truncateToDepth($child, $maxDepth - 1);
            }
        }

        $node['children'] = $truncated;

        return $node;
    }

}
