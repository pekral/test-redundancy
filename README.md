<div align="left">
    <picture>
        <img alt="pekral/test-redundancy — a coverage circle with a check mark in a frame" src="assets/logo.svg" width="120">
    </picture>

<h1>test-redundancy</h1>

[![Latest Version on Packagist](https://img.shields.io/packagist/v/pekral/test-redundancy.svg?style=flat-square)](https://packagist.org/packages/pekral/test-redundancy)
[![MIT Licensed](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE)
![Checks](https://github.com/pekral/test-redundancy/workflows/Checks/badge.svg)
[![Total Downloads](https://img.shields.io/packagist/dt/pekral/test-redundancy.svg?style=flat-square)](https://packagist.org/packages/pekral/test-redundancy)

</div>

`test-redundancy` finds the tests in a PHPUnit or Pest suite whose covered lines other tests already cover, and shows
what each of them asserts beyond those tests. It runs the tests once with per-test coverage and gives every candidate an
action: delete it, merge it into a dataset, review it, or keep it as the only test of an error path. The `slow` command
ranks the slowest tests, names the cause of each slow test and proposes a fix. The JSON output is built for AI agents;
`--format=text` is built for people.

## Requirements

| | Version |
| --- | --- |
| PHP | `^8.4` with `ext-libxml`, `ext-simplexml` and `ext-zlib` |
| `phpunit/php-code-coverage` | `^10.1`, `^11`, `^12`, `^13` or `^14.5.1` — the one your PHPUnit or Pest installs |
| Coverage driver | `pcov` (the tool limits `pcov.directory` to the `source` directories) or `xdebug` |
| Test runner | `vendor/bin/pest` or `vendor/bin/phpunit` |

## Installation

```bash
composer require --dev pekral/test-redundancy
```

The tool keeps its local state (the coverage map, the baseline, the file durations and the runner cache) in
`.test-redundancy/`. Add it to `.gitignore`:

```bash
echo ".test-redundancy/" >> .gitignore
```

## Configuration

Optional. Without a `test-redundancy.json` in the project root, the tool reads `src/` and `app/`, runs 2 parallel
processes, and picks `vendor/bin/pest` when it exists, otherwise `vendor/bin/phpunit`. The keys `source`, `ignore`,
`env`, `processes`, `map` and `runner` are described in [Configuration](docs/usage.md#configuration).

## Quick start

1. Analyse a test folder and read the report:

   ```bash
   vendor/bin/test-redundancy tests/Unit/Billing --format=text
   ```

   > [!WARNING]
   > The tests always run in parallel, on the test tokens 1…`processes`. Never start the tool next to another run of
   > the same suite.

2. Act on each candidate, from the top: the report puts the slowest candidates first. Follow its `steps`, see
   [How to read a candidate](docs/report.md#how-to-read-a-candidate).

3. Verify that every source line the analysed tests covered is still covered:

   ```bash
   vendor/bin/test-redundancy verify
   ```

   `verify` exits with `1` and lists the lost lines when a change dropped coverage.

Without a path, `analyse` takes the test files the branch changes against `origin/HEAD`, or against `--base`.
`vendor/bin/test-redundancy analyse --help` lists every option.

## Slow tests

`slow` runs the whole suite once with per-test coverage, runs the files with failed tests again, and reads the time of every test from the JUnit log of the runner.
It works for PHPUnit and Pest. A run of several test files splits into parallel groups, and a run of one test file is
one process. The report lists the slowest tests and files, marks each test that takes at least the threshold, and gives
each slow test one cause, the evidence for it, a fix and the step that confirms it. A slow test that other tests cover
also carries a separate `redundancy` entry: redundancy says nothing about the cause of the time.
The run times a test, never a single cause. When several causes match one test, the report therefore keeps the fixed order
below, says so in `causeOrder`, and lists the other matching causes as `alsoMatched`, in JSON and in the text report.
A slow test with no proven cause that ran while another process ran carries `contention: affected`, and the report
proposes no fix of its body, because the run has no time of the test alone. The file that needs more seconds in one
process than the even share of the run carries `holdsWallTime`, and the report proposes splitting it. Both markers are in
the JSON and in the text report.

By default every time includes the overhead of the coverage driver. `--durations=plain` takes the times and the wall time
from a run without the coverage driver, so the report ranks the tests by the times of a normal run. The `redundancy`
entries then come from a second run with per-test coverage. `summary.durationsFrom` in the JSON and `Durations from` in the
text report name the run the times come from.

```bash
vendor/bin/test-redundancy slow --format=text
vendor/bin/test-redundancy slow tests/Feature --threshold=0.5 --top=50
vendor/bin/test-redundancy slow --durations=plain
```

| Cause | The tool proves it from |
| --- | --- |
| `storage-reset` | the `DatabaseMigrations` trait, or a `migrate:fresh`, `migrate:refresh`, `migrate:reset` or `db:wipe` command |
| `network` | a DNS, socket or cURL call, or a read of an `http://`, `https://` or `ftp://` URL |
| `real-wait` | `sleep()`, `usleep()`, `time_nanosleep()` or `time_sleep_until()` |
| `heavy-setup` | an object or a container call in `setUp()` or `beforeEach()`, and the fastest test of the file taking at least half of the time of the slow test |
| `single-record-writes` | a record write (`create()`, `save()`, `insert()`) in a loop |
| `external-resource` | a connection, a process or a folder created in `setUp()` or `beforeEach()`, or a process started in a function of `tests/Pest.php`, and the same shared cost |
| `unclassified` | nothing: the tool never guesses, and `confirmWith` names the step that settles it |

No fix changes an assertion. A test is never deleted unless the action of its `redundancy` entry is `delete`; any other
action keeps the recommendation not to delete the test before a review.
The tool also follows a call of a test, or of its `beforeEach()` hook, to a function declared in `tests/Pest.php` and
proves the cost there, such as a process that a helper starts. A function it cannot read stays `unclassified`, and an open
point says so.
The tool reports and proposes; it never edits your tests. See [Finding slow tests](docs/usage.md#finding-slow-tests) and
[The slow report](docs/report.md#the-slow-report).

## What it does

- **Finds candidates**: test cases whose covered lines other test cases already cover, every dataset row separately.
- **Compares contracts, not only lines**: `differsBy` lists the literals, calls and keys a candidate has and its
  covering test lacks.
- **Says what to do**: every candidate has an `action` and numbered `steps`; a test of an error path that no covering
  test asserts is marked `keep`.
- **Starts where it pays**: files and candidates are ordered by the time each candidate took, so the slowest redundant
  tests come first.
- **Proves nothing was lost**: `verify` fails when a source line the last analysis covered is no longer covered.
- **Finds slow tests**: `slow` ranks the slowest tests and files of one run, names one proven cause for each slow test
  and proposes a fix that keeps the assertions.
- **Compares across files**: `map` builds a per-test coverage map, and `analyse --across` compares with every mapped
  test.

## Documentation

- [Usage](docs/usage.md): commands, options, how the tool runs your tests, configuration, `verify`, `--across` and `slow`.
- [Reading the report](docs/report.md): the actions, the JSON fields, error paths, input combinations, failed tests,
  skipped files and the slow report.
- [Reference](docs/reference.md): the exact rules for `delete` and `merge-into-dataset`, how `differsBy` names a
  difference, how `slow` proves a cause, and how the analysis works.
- [Development](docs/development.md): the Composer scripts and the CI matrix.

## Testing

Contributing needs PHP 8.4+ with `pcov`.

```bash
composer install
composer test
```

`composer check` runs the full quality gate: Composer normalize, PHPCS, Pint, Rector, PHPStan, the security audit and
the tests with 100% coverage.

## Changelog

See [CHANGELOG](CHANGELOG.md).

## Contributing

See [CONTRIBUTING](CONTRIBUTING.md).

## Security

See [the security policy](SECURITY.md).

## License

MIT. See [LICENSE](LICENSE).
