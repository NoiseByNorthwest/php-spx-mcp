# Test profiles

Two SPX full reports of the same `composer install`, read by
`tests/Tools/SpxToolProviderTest.php`:

| Report | Compression | SPX build |
|---|---|---|
| `spx-full-20261203_000135-claude-spx-25552-1804289383` | Zstandard (`.txt.zst`) | `--with-spx-zstd` |
| `spx-full-20261203_000145-claude-spx-25572-1804289383` | gzip (`.txt.gz`) | `--without-spx-zstd` |

## Provenance

- SPX: commit `ef1155c0daffd99ebc4ef596633b0d7d699f9e12` (merge of php-spx PR #358)
- PHP 8.4.27 (NTS), Linux x86-64
- Composer 2.11.3, the official `composer.phar` installed as `/usr/local/bin/composer`
- Profiled command: `/usr/local/bin/composer install --no-interaction --no-progress`
- SPX parameters: `SPX_ENABLED=1 SPX_REPORT=full SPX_AUTO_START=1 SPX_BUILTINS=1`,
  other parameters at their default (metrics `wt,zm`)

The installed project is `project/`: six `spx-fixture/*` packages (no PHP code) served
by a `path` repository, with Packagist disabled, so the install runs offline. Its lock
file is created before profiling, so the profile covers an install from the lock file.

## Regenerating

```sh
tests/profiles/generate.sh <php-spx repository> [<commit>]
```

The script builds both SPX variants from the given commit (`HEAD` by default) with
`git archive`, installs `project/` in a temporary directory, profiles the install with
each build, 10 s apart, and replaces the `spx-full-*` files. It needs Composer at
`/usr/local/bin/composer`, `phpize`, `libzstd` headers, and a PHP configuration that
does not load SPX.

Then update this file and `tests/Tools/SpxToolProviderTest.php`: the report keys, the
metadata, and the expected results. The `find_reports` tests filter on the gap between
the two timestamps and between the two wall times, so the two `wall_time_ms` must
differ: regenerate otherwise.
