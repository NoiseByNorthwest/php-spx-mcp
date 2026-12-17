<?php

declare(strict_types=1);

namespace NoiseByNorthwest\SpxMcp\Tools;

use NoiseByNorthwest\SpxMcp\CallGraphAggregator;
use NoiseByNorthwest\SpxMcp\ReportFilter;
use NoiseByNorthwest\SpxMcp\SpxReportStore;
use NoiseByNorthwest\SpxMcp\SystemClock;
use PhpMcp\Schema\Content\TextContent;
use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Server\Attributes\Schema;
use Psr\Clock\ClockInterface;

/**
 * Every tool returns its result as compact JSON: the MCP library would otherwise
 * pretty-print it, and the indentation of a deep call graph costs the client more
 * tokens than its content.
 */
class SpxToolProvider
{
    /**
     * Static set of metrics SPX can emit, advertised to the client for input
     * validation. Intentionally distinct from the per-report validation in
     * {@see CallGraphAggregator}, which rejects metrics not actually recorded
     * in the targeted report.
     *
     * @var list<string>
     */
    private const METRICS = [
        'wt', 'ct', 'it',                          // wall / CPU / idle time
        'zm', 'zmac', 'zmab', 'zmfc', 'zmfb',      // ZE memory usage + alloc/free count/bytes
        'zgr', 'zgb', 'zgc',                        // ZE GC runs / root buffer / collected
        'zif', 'zil', 'zuc', 'zuf', 'zuo',         // ZE incl. file/line + class/func/opcode
        'zo', 'ze',                                // ZE object count / error count
        'mor',                                     // process own RSS
        'io', 'ior', 'iow',                        // I/O total / read / written bytes
    ];

    public function __construct(
        private readonly SpxReportStore $reportStore,
        private readonly CallGraphAggregator $callGraphAggregator,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    #[McpTool(
        name: 'find_reports',
        description: 'Find SPX profiling reports with server-side filters, returning '
        . 'their essential metadata: key, timestamp, descriptor (the request URI '
        . 'or CLI command line) and wall time, so a follow-up get_report_metadata '
        . 'call is usually unnecessary',
    )]
    public function findReports(
        #[Schema(
            description: 'Pattern matched case-insensitively against the request URI '
            . 'and CLI command line. Plain text matches as a substring; * ? and [] '
            . 'enable wildcard matching.',
        )]
        ?string $query = null,
        #[Schema(
            description: 'Only reports whose execution started within the last N seconds',
            minimum: 0,
        )]
        ?int $within_last_seconds = null,
        #[Schema(
            description: 'Only reports whose execution started at or after this '
            . 'Unix time (seconds)',
        )]
        ?int $since_timestamp = null,
        #[Schema(
            description: 'Only reports whose recorded wall time is >= this value '
            . '(same unit as wall_time_ms from get_report_metadata)',
            minimum: 0,
        )]
        ?int $min_wall_time_ms = null,
        #[Schema(
            description: 'Maximum number of reports to return, most recent first',
            type: 'integer',
            minimum: 1,
            maximum: 200,
        )]
        int $limit = 50,
    ): TextContent {
        $since = $since_timestamp;
        if ($within_last_seconds !== null) {
            $relativeSince = max(
                0,
                $this->clock->now()->getTimestamp() - $within_last_seconds,
            );
            $since = $since === null ? $relativeSince : max($since, $relativeSince);
        }

        return self::toJson($this->reportStore->findReports(
            new ReportFilter(
                query: $query,
                since: $since,
                minWallTime: $min_wall_time_ms,
                limit: $limit,
            ),
        ));
    }

    #[McpTool(
        name: 'get_report_metadata',
        description: 'Get the metadata for a SPX profiling report '
        . '(enabled metrics, URL, duration, memory, etc.)',
    )]
    public function getReportMetadata(
        #[Schema(description: 'The report key')]
        string $report_key,
    ): TextContent {
        return self::toJson($this->reportStore->getReportMetadata($report_key));
    }

    /**
     * @param list<string> $root_stack
     * @param list<string> $parse_metrics
     */
    #[McpTool(
        name: 'get_aggregated_call_graph',
        description: 'Get the aggregated and pruned call graph for a SPX report. '
        . 'Each node gives the metric value (in the returned unit) and the call count '
        . 'of a function at this call path. Linear chains of calls adding nothing '
        . 'above the pruning threshold are collapsed: the names of the skipped calls '
        . 'are listed, outermost first, in the "via" field of the node they lead to. '
        . 'Metrics able to decrease (e.g. zm when memory is freed) have negative '
        . 'values, pruned by magnitude.',
    )]
    public function getAggregatedCallGraph(
        #[Schema(description: 'The report key')]
        string $report_key,
        #[Schema(
            description: 'Metric to use (e.g. wt, ct, zm)',
            enum: self::METRICS,
        )]
        string $metric = 'wt',
        #[Schema(
            description: 'Relative pruning threshold: nodes below this fraction '
            . 'of total metric are dropped',
            type: 'number',
            minimum: 0,
            maximum: 1,
        )]
        float  $pruning_relative_threshold = 0.005,
        #[Schema(
            description: 'Optional call path to zoom into, from the outermost frame '
            . 'inward. Each entry is a function name as shown in the graph (e.g. '
            . '"Composer\\\\Autoload\\\\ClassLoader::loadClass"); a node with a "via" '
            . 'list is reached through those names first. The result is re-rooted on '
            . 'the call this path lands on, and pruning is relative to that subtree.',
            type: 'array',
            items: ['type' => 'string'],
        )]
        array $root_stack = [],
        #[Schema(
            description: 'Optional metrics recorded in the report to parse and '
            . 'cache with this call, so later metric queries on the same report '
            . 'avoid re-parsing. Omit to parse all recorded metrics.',
            type: 'array',
            items: ['type' => 'string'],
        )]
        array $parse_metrics = [],
    ): TextContent {
        return self::toJson($this->callGraphAggregator->getAggregatedCallGraph(
            $report_key,
            $metric,
            $pruning_relative_threshold,
            $root_stack,
            $parse_metrics,
        ));
    }

    /**
     * @param list<string> $parse_metrics
     */
    #[McpTool(
        name: 'get_flat_profile',
        description: 'Get the flat profile for a SPX report: per-function metric '
        . 'totals aggregated across all call contexts, sorted by exclusive '
        . 'metric magnitude descending. Catches functions that are individually cheap but '
        . 'collectively expensive across many call sites, which the call graph '
        . 'spreads across separate nodes. Each entry reports call count plus '
        . 'exclusive and inclusive metric, in the returned unit and relative to '
        . 'the sum of all exclusive magnitudes.',
    )]
    public function getFlatProfile(
        #[Schema(description: 'The report key')]
        string $report_key,
        #[Schema(
            description: 'Metric to use (e.g. wt, ct, zm)',
            enum: self::METRICS,
        )]
        string $metric = 'wt',
        #[Schema(
            description: 'Maximum number of functions to return, most expensive first',
            type: 'integer',
            minimum: 1,
            maximum: 500,
        )]
        int $limit = 50,
        #[Schema(
            description: 'Optional metrics recorded in the report to parse and '
            . 'cache with this call, so later metric queries on the same report '
            . 'avoid re-parsing. Omit to parse all recorded metrics.',
            type: 'array',
            items: ['type' => 'string'],
        )]
        array $parse_metrics = [],
    ): TextContent {
        return self::toJson($this->callGraphAggregator->getFlatProfile(
            $report_key,
            $metric,
            $limit,
            $parse_metrics,
        ));
    }

    /**
     * @param list<string> $parse_metrics
     */
    #[McpTool(
        name: 'get_callers',
        description: 'Get the inverted (callers) call graph anchored on a function: '
        . 'starting from the given function, walk up through its callers to the '
        . 'entry point, attributing to each caller path the share of the function '
        . 'metric flowing through it. The bottom-up counterpart of '
        . 'get_aggregated_call_graph, used to find who is responsible for a '
        . 'function flagged by get_flat_profile. On a caller node, "value" and '
        . '"calls" are the metric and the number of calls of the given function '
        . 'flowing through that caller path, not the caller\'s own. The part of a '
        . 'node not covered by its children comes from calls made at the top level. '
        . 'A linear chain of callers adding nothing above the pruning threshold is '
        . 'collapsed into its nearest caller, the further ones being listed, nearest '
        . 'first, in its "callerPath" field.',
    )]
    public function getCallers(
        #[Schema(description: 'The report key')]
        string $report_key,
        #[Schema(
            description: 'Function to invert around, as shown in get_flat_profile or '
            . 'the call graph (e.g. "Composer\\\\Autoload\\\\ClassLoader::loadClass").',
        )]
        string $function,
        #[Schema(
            description: 'Metric to use (e.g. wt, ct, zm)',
            enum: self::METRICS,
        )]
        string $metric = 'wt',
        #[Schema(
            description: 'Relative pruning threshold: caller paths below this fraction '
            . 'of the function total metric are dropped',
            type: 'number',
            minimum: 0,
            maximum: 1,
        )]
        float $pruning_relative_threshold = 0.005,
        #[Schema(
            description: 'Optional metrics recorded in the report to parse and '
            . 'cache with this call, so later metric queries on the same report '
            . 'avoid re-parsing. Omit to parse all recorded metrics.',
            type: 'array',
            items: ['type' => 'string'],
        )]
        array $parse_metrics = [],
    ): TextContent {
        return self::toJson($this->callGraphAggregator->getCallers(
            $report_key,
            $function,
            $metric,
            $pruning_relative_threshold,
            $parse_metrics,
        ));
    }

    /**
     * @param array<array-key, mixed> $result
     */
    private static function toJson(array $result): TextContent
    {
        return TextContent::make(json_encode(
            $result,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        ));
    }
}
