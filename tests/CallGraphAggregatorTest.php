<?php

declare(strict_types=1);

namespace NoiseByNorthwest\SpxMcp\Tests;

use NoiseByNorthwest\SpxMcp\CallGraphAggregator;
use NoiseByNorthwest\SpxMcp\SpxReportStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Stringable;

/**
 * Runs the aggregator on small hand-written reports (legacy event format:
 * "fnIdx start metricValue"), whose expected trees can be checked by hand.
 *
 * @phpstan-import-type CallTreeNode from CallGraphAggregator
 */
class CallGraphAggregatorTest extends TestCase
{
    /**
     * main.php allocates 20 MB in alloc(), 100 KB in small(), then frees the 20 MB
     * in release(): a net balance of +100 KB hiding two 20 MB movements.
     */
    private const MEMORY_RELEASE_REPORT = <<<'REPORT'
        [functions]
        main.php:1:main.php
        main.php:2:alloc
        main.php:3:small
        main.php:4:release
        [events]
        0 1 0
        1 1 0
        1 0 20000000
        2 1 20000000
        2 0 20100000
        3 1 20100000
        3 0 100000
        0 0 100000
        REPORT;

    /**
     * main (1000) -> a (985) -> b (982) -> c (981) -> leaf (900) + other (80), and
     * main -> side (15). a and b only add 3 and 1 on top of their single callee.
     */
    private const LINEAR_CHAIN_REPORT = <<<'REPORT'
        [functions]
        main.php:1:main
        main.php:2:a
        main.php:3:b
        main.php:4:c
        main.php:5:leaf
        main.php:6:other
        main.php:7:side
        [events]
        0 1 0
        1 1 0
        2 1 1
        3 1 2
        4 1 2
        4 0 902
        5 1 902
        5 0 982
        3 0 983
        2 0 983
        1 0 985
        6 1 985
        6 0 1000
        0 0 1000
        REPORT;

    /**
     * leaf is only called from c, c only from b, b only from a, and a from both x
     * (600) and y (300).
     */
    private const BRANCHING_CALLERS_REPORT = <<<'REPORT'
        [functions]
        main.php:1:x
        main.php:2:y
        main.php:3:a
        main.php:4:b
        main.php:5:c
        main.php:6:leaf
        [events]
        0 1 0
        2 1 0
        3 1 0
        4 1 0
        5 1 0
        5 0 600
        4 0 600
        3 0 600
        2 0 600
        0 0 600
        1 1 600
        2 1 600
        3 1 600
        4 1 600
        5 1 600
        5 0 900
        4 0 900
        3 0 900
        2 0 900
        1 0 900
        REPORT;

    /** main calls f, and the metric never moves. */
    private const FLAT_REPORT = <<<'REPORT'
        [functions]
        main.php:1:main
        main.php:2:f
        [events]
        0 1 500
        1 1 500
        1 0 500
        0 0 500
        REPORT;

    /** main allocates 200 bytes in alloc() and frees 1200 in release(). */
    private const NET_RELEASE_REPORT = <<<'REPORT'
        [functions]
        main.php:1:main
        main.php:2:alloc
        main.php:3:release
        [events]
        0 1 2000
        1 1 2000
        1 0 2200
        2 1 2200
        2 0 1000
        0 0 1000
        REPORT;

    /** main calls the undefined function 5, which calls leaf. */
    private const UNDEFINED_FUNCTION_REPORT = <<<'REPORT'
        [functions]
        main.php:1:main
        main.php:2:leaf
        [events]
        0 1 0
        5 1 0
        1 1 0
        1 0 100
        5 0 100
        0 0 100
        REPORT;

    /** @var list<string> */
    private array $dirsToRemove = [];

    protected function tearDown(): void
    {
        foreach ($this->dirsToRemove as $dir) {
            $paths = glob($dir . '/*');
            foreach ($paths !== false ? $paths : [] as $path) {
                @unlink($path);
            }
            rmdir($dir);
        }
    }

    public function testCallGraphKeepsNegativeValuesByMagnitude(): void
    {
        $graph = $this->aggregate(self::MEMORY_RELEASE_REPORT, 'zm')
            ->getAggregatedCallGraph('r', 'zm', 0.01, ['main.php']);

        // small() is below 1% of the 40.1 MB moved under main.php, release() is not.
        self::assertSame(100000, $graph['root']['value']);
        self::assertSame(
            [['alloc', 20000000], ['release', -20000000]],
            self::childNamesAndValues($graph['root']),
        );
    }

    public function testCallGraphZoomsOnNegativeCall(): void
    {
        $graph = $this->aggregate(self::MEMORY_RELEASE_REPORT, 'zm')
            ->getAggregatedCallGraph('r', 'zm', 0.005, ['main.php', 'release']);

        self::assertSame('release', $graph['root']['name']);
        self::assertSame(-20000000, $graph['root']['value']);
        self::assertSame('bytes', $graph['unit']);
    }

    public function testCallersOfNegativeFunction(): void
    {
        $callers = $this->aggregate(self::MEMORY_RELEASE_REPORT, 'zm')
            ->getCallers('r', 'release', 'zm', 0.005);

        self::assertSame(-20000000, $callers['root']['value']);
        self::assertSame(
            [['main.php', -20000000]],
            self::childNamesAndValues($callers['root']),
        );
    }

    public function testFlatProfileRanksByMagnitude(): void
    {
        $profile = $this->aggregate(self::MEMORY_RELEASE_REPORT, 'zm')
            ->getFlatProfile('r', 'zm', 2);

        self::assertSame(
            [['alloc', 20000000], ['release', -20000000]],
            array_map(
                fn(array $entry): array => [$entry['name'], $entry['exclusive']],
                $profile['functions'],
            ),
        );
        // Relative to the 40.1 MB moved in total, not to the 100 KB net balance.
        self::assertEqualsWithDelta(
            -20000000 / 40100000,
            $profile['functions'][1]['exclusiveRelative'],
            1e-12,
        );
    }

    public function testCallGraphCollapsesLinearChain(): void
    {
        $graph = $this->aggregate(self::LINEAR_CHAIN_REPORT, 'wt')
            ->getAggregatedCallGraph('r', 'wt', 0.01);

        self::assertSame(
            [
                'name' => 'root',
                'value' => 1000,
                'calls' => 0,
                'children' => [
                    [
                        'name' => 'main',
                        'value' => 1000,
                        'calls' => 1,
                        'file' => 'main.php',
                        'lineNumber' => 1,
                        'children' => [
                            [
                                'name' => 'c',
                                'value' => 981,
                                'calls' => 1,
                                'file' => 'main.php',
                                'lineNumber' => 4,
                                'via' => ['a', 'b'],
                                'children' => [
                                    [
                                        'name' => 'leaf',
                                        'value' => 900,
                                        'calls' => 1,
                                        'file' => 'main.php',
                                        'lineNumber' => 5,
                                        'children' => [],
                                    ],
                                    [
                                        'name' => 'other',
                                        'value' => 80,
                                        'calls' => 1,
                                        'file' => 'main.php',
                                        'lineNumber' => 6,
                                        'children' => [],
                                    ],
                                ],
                            ],
                            [
                                'name' => 'side',
                                'value' => 15,
                                'calls' => 1,
                                'file' => 'main.php',
                                'lineNumber' => 7,
                                'children' => [],
                            ],
                        ],
                    ],
                ],
            ],
            $graph['root'],
        );
    }

    public function testCallGraphKeepsChainLinkAboveThreshold(): void
    {
        // At 0.2%, a's own 3 is significant but b's own 1 is not.
        $graph = $this->aggregate(self::LINEAR_CHAIN_REPORT, 'wt')
            ->getAggregatedCallGraph('r', 'wt', 0.002, ['main', 'a']);

        $children = $graph['root']['children'];
        self::assertCount(1, $children);
        self::assertSame('c', $children[0]['name'] ?? null);
        self::assertSame(['b'], $children[0]['via'] ?? null);
    }

    public function testCallGraphDoesNotCollapseWithoutPruning(): void
    {
        $graph = $this->aggregate(self::LINEAR_CHAIN_REPORT, 'wt')
            ->getAggregatedCallGraph('r', 'wt', 0.0, ['main']);

        self::assertSame(
            [['a', 985], ['side', 15]],
            self::childNamesAndValues($graph['root']),
        );
    }

    public function testCallGraphZoomsThroughCollapsedChain(): void
    {
        $graph = $this->aggregate(self::LINEAR_CHAIN_REPORT, 'wt')
            ->getAggregatedCallGraph('r', 'wt', 0.01, ['main', 'a', 'b', 'c']);

        self::assertSame('c', $graph['root']['name']);
        self::assertSame(
            [['leaf', 900], ['other', 80]],
            self::childNamesAndValues($graph['root']),
        );
    }

    public function testCallersCollapseLinearChain(): void
    {
        $callers = $this->aggregate(self::LINEAR_CHAIN_REPORT, 'wt')
            ->getCallers('r', 'leaf', 'wt', 0.01);

        self::assertSame(
            [
                'name' => 'leaf',
                'value' => 900,
                'calls' => 1,
                'file' => 'main.php',
                'lineNumber' => 5,
                'children' => [
                    [
                        'name' => 'c',
                        'value' => 900,
                        'calls' => 1,
                        'file' => 'main.php',
                        'lineNumber' => 4,
                        'callerPath' => ['b', 'a', 'main'],
                        'children' => [],
                    ],
                ],
            ],
            $callers['root'],
        );
    }

    public function testCachedCallTreeIsNotAlteredByPruning(): void
    {
        $aggregator = $this->aggregate(self::LINEAR_CHAIN_REPORT, 'wt');

        $pruned = $aggregator->getAggregatedCallGraph('r', 'wt', 0.5);
        $full = $aggregator->getAggregatedCallGraph('r', 'wt', 0.0);

        self::assertSame(
            $this->aggregate(self::LINEAR_CHAIN_REPORT, 'wt')
                ->getAggregatedCallGraph('r', 'wt', 0.0),
            $full,
        );
        self::assertSame($pruned, $aggregator->getAggregatedCallGraph('r', 'wt', 0.5));
    }

    public function testCallersCollapsedChainKeepsBranchesOfItsFurthestCaller(): void
    {
        $callers = $this->aggregate(self::BRANCHING_CALLERS_REPORT, 'wt')
            ->getCallers('r', 'leaf', 'wt', 0.01);

        self::assertSame(
            [
                'name' => 'leaf',
                'value' => 900,
                'calls' => 2,
                'file' => 'main.php',
                'lineNumber' => 6,
                'children' => [
                    [
                        'name' => 'c',
                        'value' => 900,
                        'calls' => 2,
                        'file' => 'main.php',
                        'lineNumber' => 5,
                        'callerPath' => ['b', 'a'],
                        'children' => [
                            [
                                'name' => 'x',
                                'value' => 600,
                                'calls' => 1,
                                'file' => 'main.php',
                                'lineNumber' => 1,
                                'children' => [],
                            ],
                            [
                                'name' => 'y',
                                'value' => 300,
                                'calls' => 1,
                                'file' => 'main.php',
                                'lineNumber' => 2,
                                'children' => [],
                            ],
                        ],
                    ],
                ],
            ],
            $callers['root'],
        );
    }

    public function testCallGraphRejectsMetricAtZeroEverywhere(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches("/Metric 'zm' is 0 everywhere under the requested/");

        $this->aggregate(self::FLAT_REPORT, 'zm')->getAggregatedCallGraph('r', 'zm', 0.01);
    }

    public function testFlatProfileRejectsMetricAtZeroEverywhere(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches("/Metric 'zm' is 0 everywhere in report 'r'/");

        $this->aggregate(self::FLAT_REPORT, 'zm')->getFlatProfile('r', 'zm', 10);
    }

    public function testCallersRejectFunctionAtZero(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches("/Function 'f' has a value of 0 for metric 'zm'/");

        $this->aggregate(self::FLAT_REPORT, 'zm')->getCallers('r', 'f', 'zm', 0.01);
    }

    public function testNegativeNetTotalIsAggregated(): void
    {
        $aggregator = $this->aggregate(self::NET_RELEASE_REPORT, 'zm');

        $graph = $aggregator->getAggregatedCallGraph('r', 'zm', 0.01);
        self::assertSame(-1000, $graph['root']['value']);
        self::assertSame([['main', -1000]], self::childNamesAndValues($graph['root']));

        $profile = $aggregator->getFlatProfile('r', 'zm', 10);
        self::assertSame(
            [['release', -1200], ['alloc', 200], ['main', 0]],
            array_map(
                fn(array $entry): array => [$entry['name'], $entry['exclusive']],
                $profile['functions'],
            ),
        );

        $callers = $aggregator->getCallers('r', 'main', 'zm', 0.01);
        self::assertSame(-1000, $callers['root']['value']);
    }

    public function testCallTreeCacheReReadsReportAfterBodyRewrite(): void
    {
        $report = "[functions]\nmain.php:1:main\n[events]\n0 1 0 0 0\n0 0 %d %1\$d %1\$d";
        $aggregator = $this->aggregate(sprintf($report, 10), 'wt', ['wt', 'zm', 'ct']);
        $dir = $this->dirsToRemove[count($this->dirsToRemove) - 1];
        $rootValue = fn(string $metric): mixed
            => $aggregator->getAggregatedCallGraph('r', $metric, 0.0)['root']['value'];

        self::assertSame(10, $rootValue('wt'));
        self::assertSame(10, $rootValue('zm'));

        self::writeEvents($dir, sprintf($report, 20));
        // The fingerprint uses mtime and size, so make the rewrite visible within
        // the same second (the new body has the same size as the old one).
        touch($dir . '/r.txt.gz', time() + 1);

        self::assertSame(20, $rootValue('wt'), 're-read after body rewrite');
        self::assertSame(20, $rootValue('zm'), 're-read after body rewrite');
        self::assertSame(20, $rootValue('ct'), 'new metric reads the rewritten body');
    }

    public function testCallTreeCacheReReadsReportAfterSidecarRewrite(): void
    {
        $report = "[functions]\nmain.php:1:main\n[events]\n0 1 0 0\n0 0 10 20";
        $aggregator = $this->aggregate($report, 'wt', ['wt', 'zm']);
        $dir = $this->dirsToRemove[count($this->dirsToRemove) - 1];
        $rootValue = fn(): mixed
            => $aggregator->getAggregatedCallGraph('r', 'wt', 0.0)['root']['value'];

        self::assertSame(10, $rootValue());

        file_put_contents(
            $dir . '/r.json',
            json_encode(['key' => 'r', 'enabled_metrics' => ['zm', 'wt']]),
        );
        touch($dir . '/r.json', time() + 1);

        self::assertSame(20, $rootValue(), 're-read after a metadata rewrite');
    }

    public function testCallTreeCacheKeepsFourReportsAcrossAlternatingCalls(): void
    {
        $report = "[functions]\nmain.php:1:main\n[events]\n0 1 0\n0 0 10\n";
        $dir = sys_get_temp_dir() . '/spx-mcp-tests-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $reportKeys = ['r1', 'r2', 'r3', 'r4'];
        foreach ($reportKeys as $reportKey) {
            file_put_contents(
                $dir . '/' . $reportKey . '.json',
                json_encode(['enabled_metrics' => ['wt']]),
            );
            file_put_contents($dir . '/' . $reportKey . '.txt.gz', gzencode($report . "\n"));
        }
        $this->dirsToRemove[] = $dir;

        $store = new CountingReportStore($dir, new NullLogger());
        $aggregator = new CallGraphAggregator($store, new NullLogger());
        $rootValue = fn(string $reportKey): mixed
            => $aggregator->getAggregatedCallGraph($reportKey, 'wt', 0.0)['root']['value'];

        foreach ($reportKeys as $reportKey) {
            self::assertSame(10, $rootValue($reportKey));
        }
        self::assertSame(4, $store->bodyReads, 'warming parses each report once');

        for ($round = 0; $round < 3; $round++) {
            foreach ($reportKeys as $reportKey) {
                self::assertSame(10, $rootValue($reportKey));
            }
        }
        self::assertSame(4, $store->bodyReads, 'alternating calls stay cached');
    }

    public function testMetricWithoutUnitIsCounted(): void
    {
        $aggregator = $this->aggregate(self::LINEAR_CHAIN_REPORT, 'zmac');

        self::assertSame('count', $aggregator->getAggregatedCallGraph('r', 'zmac', 0.01)['unit']);
        self::assertSame('count', $aggregator->getFlatProfile('r', 'zmac', 10)['unit']);
        self::assertSame('count', $aggregator->getCallers('r', 'leaf', 'zmac', 0.01)['unit']);
    }

    public function testUndefinedFunctionIsNamedByIndexAndReported(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $warnings = [];

            /**
             * @param array<array-key, mixed> $context
             */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->warnings[] = (string) $message;
            }
        };

        $graph = $this->aggregate(self::UNDEFINED_FUNCTION_REPORT, 'wt', [], $logger)
            ->getAggregatedCallGraph('r', 'wt', 0.01);

        self::assertSame(
            [
                [
                    'name' => 'leaf',
                    'value' => 100,
                    'calls' => 1,
                    'file' => 'main.php',
                    'lineNumber' => 2,
                    'via' => ['main', 'fn#5'],
                    'children' => [],
                ],
            ],
            $graph['root']['children'],
        );
        self::assertSame(
            ["report 'r' references undefined function index 5; file likely corrupted"],
            $logger->warnings,
        );
    }

    /**
     * Writes the report as 'r' in a fresh directory removed at the end of the test.
     *
     * @param list<string> $metrics the metrics of the event columns, in order
     */
    private function aggregate(
        string $report,
        string $metric,
        array $metrics = [],
        LoggerInterface $logger = new NullLogger(),
    ): CallGraphAggregator {
        $dir = sys_get_temp_dir() . '/spx-mcp-tests-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents(
            $dir . '/r.json',
            json_encode([
                'key' => 'r',
                'enabled_metrics' => $metrics !== [] ? $metrics : [$metric],
            ]),
        );
        self::writeEvents($dir, $report);
        $this->dirsToRemove[] = $dir;

        $reportStore = new SpxReportStore($dir, new NullLogger());

        return new CallGraphAggregator($reportStore, $logger);
    }

    private static function writeEvents(string $dir, string $report): void
    {
        file_put_contents($dir . '/r.txt.gz', gzencode($report . "\n"));
    }

    /**
     * @param CallTreeNode $node
     * @return list<array{mixed, mixed}>
     */
    private static function childNamesAndValues(array $node): array
    {
        return array_map(
            fn(array $child): array => [$child['name'] ?? null, $child['value'] ?? null],
            $node['children'],
        );
    }
}

/** Counts body streams so a test can tell a cache hit from a re-parse. */
final class CountingReportStore extends SpxReportStore
{
    public int $bodyReads = 0;

    public function streamReportLines(string $key): \Generator
    {
        ++$this->bodyReads;

        return parent::streamReportLines($key);
    }
}
