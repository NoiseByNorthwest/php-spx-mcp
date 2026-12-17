# php-spx-mcp

An [MCP](https://modelcontextprotocol.io) server that exposes [php-spx](https://github.com/NoiseByNorthwest/php-spx)
profiling reports to LLM agents.

It gives an assistant read access to those profiles so it can list them, read a
report's metadata, walk its call graph, get a flat per-function profile, and
trace a function's callers directly from the conversation, instead of through
the SPX web UI.

> [!IMPORTANT]
> Only the **SPX v0.5** report format is supported.

## How it works

php-spx writes one report per profiled request/command to a data directory: a
`<key>.json` metadata sidecar plus a compressed body (`<key>.txt.gz` or
`<key>.txt.zst`). This server reads that directory and serves the reports over
MCP's stdio transport. It reads the reports; it does not modify them.

## Requirements

- PHP >= 8.3
- `ext-zlib` (to read `.txt.gz` reports)
- `ext-zstd` to read `.txt.zst` reports: php-spx writes them instead of
  `.txt.gz` whenever it is built with Zstandard support
- A directory of php-spx reports to read

## Installation

Install a standalone, runnable copy with Composer:

```bash
composer create-project noisebynorthwest/php-spx-mcp
```

This creates a `php-spx-mcp/` directory with dependencies installed; its
`bin/server.php` is the entry point referenced below.

Alternatively, clone the repository:

```bash
git clone https://github.com/NoiseByNorthwest/php-spx-mcp.git
cd php-spx-mcp
composer install --no-dev
```

## Configuration

The server reads reports from the directory given by the `SPX_DATA_DIR`
environment variable, defaulting to `/tmp/spx`. Set `SPX_MCP_DEBUG=1` to also log
every MCP message to stderr. Point it at the directory where
php-spx stores its reports.

Register the server with your MCP client (stdio transport). For example:

```json
{
  "mcpServers": {
    "php-spx": {
      "command": "php",
      "args": ["/absolute/path/to/php-spx-mcp/bin/server.php"],
      "env": {
        "SPX_DATA_DIR": "/tmp/spx"
      }
    }
  }
}
```

## Tools

Results are returned as compact JSON. Metric values are in the unit given by the
`unit` field of the result: `ns` for times, `bytes` for memory and I/O, `count`
for the others. Metrics able to decrease, such as `zm` when memory is freed,
have negative values; pruning, sorting and relative values then use their
magnitude.

### `find_reports`

Find reports with server-side filters, returning their essential metadata so a
follow-up `get_report_metadata` call is usually unnecessary.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `query` | string | n/a | Matched case-insensitively against the request URI and CLI command line. Plain text matches as a substring; `*`, `?`, `[]` enable wildcards. |
| `within_last_seconds` | int >= 0 | n/a | Only reports whose execution **started** within the last N seconds. |
| `since_timestamp` | int | n/a | Only reports whose execution started at or after this Unix time (seconds). |
| `min_wall_time_ms` | int >= 0 | n/a | Only reports whose recorded wall time is at least this value. |
| `limit` | int 1-200 | 50 | Maximum number of reports to return, most recent first. |

Returns a list of `{ key, timestamp, descriptor, wall_time_ms }`, most recent
first. `descriptor` is the request URI or CLI command line, depending on the
report.

### `get_report_metadata`

Get the full metadata for a report (enabled metrics, URL/command, duration,
memory, etc.).

| Parameter | Type | Description |
|---|---|---|
| `report_key` | string | The report key, as returned by `find_reports`. |

### `get_aggregated_call_graph`

Get the aggregated, pruned call graph for a report.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `report_key` | string | n/a | The report key. |
| `metric` | enum | `wt` | Metric to aggregate (see [Metrics](#metrics)). |
| `pruning_relative_threshold` | number 0-1 | 0.005 | Nodes below this fraction of the (sub)tree's total metric are dropped. |
| `root_stack` | string[] | `[]` | Optional call path to **zoom into**, from the outermost frame inward (see below). |
| `parse_metrics` | string[] | `[]` | Optional metrics to parse and cache with this report; omit to parse all recorded metrics. |

Returns `{ metric, unit, root }`. The root node's value is the sum of the
top-level calls. Each node gives the metric value and call count of a function
at its call path; children are sorted by value descending, and every non-root
node carries its source location (`file`, `lineNumber`).

Linear chains are collapsed: when a kept call has a single kept callee and adds
less than the pruning threshold on top of it, it is replaced by that callee, and
its name goes to the callee's `via` list (outermost first). A call graph such as
`Application::run` → `doRun` → … → `Installer::run` thus takes one node. A
threshold of 0 collapses nothing.

#### Zooming with `root_stack`

The full graph can be large. To focus on a subtree, pass `root_stack`, the path
of calls from the root down to the call you want to re-root on. Each entry is a
function name as shown in the graph:

```json
[
  "/usr/local/bin/composer",
  "phar:///usr/local/bin/composer/bin/composer",
  "Composer\\Autoload\\ClassLoader::loadClass"
]
```

A node with a `via` list is reached through those names first. A function name
uniquely identifies a function, so an entry matching several calls under the
current node is rejected.

The result is re-rooted on the call the path lands on, and pruning then applies
relative to that subtree's own value, so `pruning_relative_threshold: 0.01`
after zooming means "drop calls below 1% of the focused call".

### `get_flat_profile`

Get the flat profile: per-function metric totals aggregated across all call
contexts, sorted by exclusive (self) metric magnitude descending. This surfaces functions
that are cheap individually but expensive across many call sites, which the call
graph spreads across separate nodes.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `report_key` | string | n/a | The report key. |
| `metric` | enum | `wt` | Metric to aggregate (see [Metrics](#metrics)). |
| `limit` | int 1-500 | 50 | Maximum number of functions to return, most expensive first. |
| `parse_metrics` | string[] | `[]` | Optional metrics to parse and cache with this report; omit to parse all recorded metrics. |

Returns `{ metric, unit, functions }`, each function reporting `{ name, file,
lineNumber, calls, exclusive, exclusiveRelative, inclusive, inclusiveRelative }`.
Relative values are fractions of the sum of all exclusive magnitudes. Exclusive is a function's
own metric (excluding callees); inclusive includes callees. Both stay correct
under recursion: inclusive counts only the outermost frame of a recursive chain.

### `get_callers`

Get the inverted (callers) call graph anchored on a function: starting from the
function, walk up through its callers to the entry point, attributing to each
caller path the share of the function's metric flowing through it. The bottom-up
counterpart of `get_aggregated_call_graph`, used to find who is responsible for
a function flagged by `get_flat_profile`.

| Parameter | Type | Default | Description |
|---|---|---|---|
| `report_key` | string | n/a | The report key. |
| `function` | string | n/a | Function to invert around, as shown in `get_flat_profile` or the call graph. A name matching several functions is rejected. |
| `metric` | enum | `wt` | Metric to aggregate (see [Metrics](#metrics)). |
| `pruning_relative_threshold` | number 0-1 | 0.005 | Caller paths below this fraction of the function's total metric are dropped. |
| `parse_metrics` | string[] | `[]` | Optional metrics to parse and cache with this report; omit to parse all recorded metrics. |

Returns `{ metric, unit, root }`. The inverted root's value equals the
function's inclusive total from `get_flat_profile`. On a caller node, `value`
and `calls` are those of the given function through that caller path, not the
caller's own. The part of a node's value not covered by its children comes from
calls made at the top level.

Linear chains of callers are collapsed: when a caller is itself called from a
single kept caller, which adds less than the pruning threshold, the further
caller takes no node and its name goes to the `callerPath` list of the nearest
one (nearest first). The `children` of a node with a `callerPath` are the
callers of the last name in that list. For example, if `leaf` is called from
`c`, `c` only from `b`, `b` only from `a`, and `a` from both `x` and `y`, the
callers of `leaf` are:

```json
{"name": "leaf", "children": [
  {"name": "c", "callerPath": ["b", "a"], "children": [
    {"name": "x", "children": []},
    {"name": "y", "children": []}
  ]}
]}
```

`x` and `y` are the callers of `a`. A threshold of 0 collapses nothing.

## Metrics

The `metric` parameter accepts any of the metrics SPX can emit. Only metrics
actually recorded in the targeted report are valid; the rest are rejected per
report. The server parses a report once into a call tree carrying its recorded
metrics and caches that tree per report, so querying several metrics from one
report does not parse it repeatedly. By default every recorded metric is parsed;
the read tools accept an optional `parse_metrics` list to parse only a subset
(plus the queried metric) when the cached tree is built, or to add missing
metrics to it. A later query for an unparsed metric re-parses the report once
with the union of the old and new metrics.

| Key | Description |
|---|---|
| `wt` | Wall time |
| `ct` | CPU time |
| `it` | Idle time |
| `zm` | Zend Engine memory usage |
| `zmac` | ZE memory allocation count |
| `zmab` | ZE allocated bytes |
| `zmfc` | ZE memory free count |
| `zmfb` | ZE freed bytes |
| `zgr` | ZE GC run count |
| `zgb` | ZE GC root buffer length |
| `zgc` | ZE GC collected cycle count |
| `zif` | ZE included file count |
| `zil` | ZE included line count |
| `zuc` | ZE user class count |
| `zuf` | ZE user function count |
| `zuo` | ZE user opcode count |
| `zo` | ZE object count |
| `ze` | ZE error count |
| `mor` | Process's own RSS |
| `io` | I/O bytes (reads + writes) |
| `ior` | I/O read bytes |
| `iow` | I/O written bytes |

## Dev

### Install dependencies

```shell
composer install 
```

### Apply CS Fixer fixes

```shell
composer cs-fix
```

### QA

```shell
composer phpcs && composer cs-check && composer phpstan && ./vendor/bin/phpunit
```

## License

MIT
