# Changelog

All notable changes to `pekral/test-redundancy` are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

## [0.3.0] - 2026-12-08

### Added

- The `slow` command runs the suite once, runs the files with failed tests again, and reports the slowest tests and
  files from the JUnit log, the wall time, and for each listed test at or above `--threshold` (default `1` second) one
  cause the tool proves, with the evidence, a fix that keeps the assertions and the step that confirms it:
  `storage-reset`, `network`, `real-wait`, `heavy-setup`, `single-record-writes` or `external-resource`; or
  `unclassified` with no fix when nothing proves a cause. A slow test that other tests cover also carries a
  separate `redundancy` entry with the action, the covering tests, the steps and a recommendation, because redundancy is
  not a cause of the time. The run times a test, never a single cause, so when several causes match one test, the
  cause is the first in the fixed order and `causeOrder` says so. `alsoMatched` lists the other causes in JSON and in
  the text report. A slow test with no proven cause carries a `contention` status from the schedule of the run:
  `affected` when another process was still running when the test started, with no fix of the test body, because the run
  has no time of the test alone; `alone`; or `unproven` when the run recorded no schedule. A file that needs more
  seconds in one process than the even share of the run carries `holdsWallTime`, the evidence and a fix that splits it.
  The report follows a call of a test, or of its `beforeEach()` hook, to a function declared in `tests/Pest.php`, and from
  there to the other functions of that file, and names the cost it proves there, such as a process that the function
  starts. A function it cannot read stays `unclassified`, its `evidence` names the call and `openPoints` says so.
  `--top` limits the list, JSON is the default
  and `--format=text` is for people. By default the times come from the run with per-test coverage, so they include the
  overhead of the coverage driver. `--durations=plain` takes the times, the wall time and the failed tests from a run
  without the coverage driver and keeps the `redundancy` entries, which come from a second run with per-test coverage.
  `summary.durationsFrom` in the JSON and `Durations from` in the text report name the run the times come from.
  README *Slow tests* lists the causes (#232, #244, #238, #242, #241, #237).

### Fixed

- Tests that swap two calls between argument positions are reported as `review` (#216).
- Dataset rows that swap their values between two statements that call the same method are reported as `review`
  instead of `delete` (#217).
- A static call of a class that the `autoload` section of `composer.json` declares, whose method name starts with `assert`,
  such as `Validator::assertFields($answer)`, is no longer read as a test assertion. A static `assert*` call of any other
  class, such as a facade fake, stays an assertion. A dataset row that omits an array key its sibling row sets is `keep` with the
  key in `coveringDiffersBy` instead of `delete` (#215).
- A test is measured by its own time when the first run has no `.test-redundancy/durations.json`. The tool now reads the output
  of every concurrent group while it waits for the first one, so a group no longer stops on a full output pipe and the wait
  is no longer added to one fast test of the `slow` report (#243).
- The tool waits until every concurrent group has ended before it reads the JUnit and the coverage of the first group,
  so a group that writes more than a pipe holds while the tool processes another group's result no longer stops. The
  analysis result and the order of the output do not change (#247).
- The run with per-test coverage, which `analyse`, `slow`, `map` and `verify` start, writes only its own coverage data.
  It no longer writes the coverage reports that `phpunit.xml` configures, such as `<html>` or `<clover>`, into the
  project, and the creation of those reports no longer counts into the wall time of `slow`. The analysis result does not
  change (#255).

### Changed

- `symfony/process` requires `^6.4.33`, `~7.3.11`, `^7.4.5` or `^8.1.10`, the versions with the fix of
  [GHSA-r39x-jcww-82v6](https://github.com/advisories/GHSA-r39x-jcww-82v6) (incorrect argument escaping under MSYS2/Git
  Bash on Windows). `symfony/process` 7.0 to 7.2 no longer install: they get no fix.
- `Pekral\TestRedundancy\Fingerprint\OrderTokens::withoutImplied()` takes a third required parameter,
  `array $coveringDifference`, the difference of the covering test (#217). Code that calls it directly passes that list
  as the third argument; the CLI and its JSON report do not change.
- The README is shortened to the install path and a first run. Commands and options, configuration, the report fields
  and the analysis rules moved unchanged to `docs/usage.md`, `docs/report.md`, `docs/reference.md` and
  `docs/development.md`.
- `docs/` is excluded from the Composer dist archive, so the reference pages stay out of installed packages (#225).

## [0.2.6] - 2026-11-08

### Changed

- A test that passes another combination of literal input values than one test of the same file is `merge-into-dataset`
  instead of `keep`, also when the covering test is a row of a dataset that no other test uses, when the two tests
  differ in values and not only in array keys, and when one test passes fewer arguments. The step says to unify the two
  tests into one test with a dataset and one row for each combination. A covering test that makes an assertion the
  candidate lacks keeps the candidate `review`. A dataset row and a test that more than one test or a test of another
  file covers stay `keep`. README *Other combinations of input values* lists the rules (#221).

## [0.2.5] - 2026-11-08

### Changed

- A candidate whose `differsBy` holds only literal input values, such as another value under the same key, against a
  covering test that passes only literal input values in their place, passes another combination of input values. It
  is `keep` with a step that says so, instead of `review` or `review-dataset-row` with a step that offers to delete it.
  A candidate that differs only in data from one test of the same file stays `merge-into-dataset`. A value in an
  assertion, a call, a closure, a cast or an omitted argument keeps the candidate `review`. README *Other combinations
  of input values* lists the rules (#219).

## [0.2.4] - 2026-11-08

### Changed

- A candidate whose covering test passes only literal array keys or argument values that the candidate lacks passes
  another combination of input values, and is never `delete` or `review` with a step that offers to delete it. A
  dataset row is `keep`. A test that one plain test of the same file covers, and that differs from it only in the keys
  and values of the same arrays, is `merge-into-dataset` with whole arrays as row values. Every other such candidate is
  `keep`. README *Other combinations of input values* lists the rules (#212).

### Fixed

- The analysis reads the rows of more datasets that a test file declares statically, so those rows get a computed
  `differsBy` instead of `null` (#213):
  - a variable that the file writes once, such as `->with($providers)` for `$providers = [...]`;
  - a local variable that a dataset closure or function assigns once before its rows, such as `$threshold = [...]`
    followed by `return ['one' => [$threshold]]` or `yield 'one' => [$threshold]`;
  - `yield from` a literal array or a function of the same file, and `return` of such a function;
  - a spread of a function or a variable of the same file inside a dataset array, such as `[...rows(), 'two' => [2]]`;
  - a named dataset that a `describe()` block declares. A name that two blocks declare stays unresolved.
- A function or a variable that reads itself, directly or through another one, no longer recurses without end (#213).
- A dataset row that holds a class name, such as `->with([ShouldNotHappen::class])`, is named the way Pest prints it,
  `('App\Exceptions\ShouldNotHappen')`, with the name resolved from the `namespace` and `use` imports of the test
  file and shortened like every other long string (#214).
- `->with(Level::cases())` for an enum that the project declares gets one row for each case, in the order of the
  declaration, named the way Pest prints an enum case (#214).

## [0.2.3] - 2026-11-08

### Changed

- The minimum versions of the runtime dependencies are raised (#210): `nikic/php-parser` `^5.9`,
  `phpunit/php-code-coverage` `^14.5.1` on the 14 line, `symfony/console`, `symfony/filesystem` and `symfony/finder`
  `^8.1.11` on the 8 line, and `symfony/process` `^8.1.10` on the 8 line. The 10–13 lines of
  `phpunit/php-code-coverage` and the 6.4 and 7 lines of the Symfony components keep their minimums. A project that
  locks an older version on a raised line runs `composer update` for that package before it installs 0.2.3.

## [0.2.2] - 2026-11-07

### Fixed

- A dataset key that is an enum case value or a class constant of a class declared in another file of the project,
  such as `IntegrationType::Upgates->value => [...]`, is resolved and the row gets a computed `differsBy` (#187).
- A Pest row that holds an enum case of a class declared in another file of the project is named the way Pest prints
  it, such as `(App\Enums\Level Enum (High, 2))` or `(App\Enums\Mode Enum (Strict))`, and gets a computed `differsBy`
  (#181). A row that holds a class constant is named by its value. A row that holds an object of a class other than
  `stdClass` stays unresolved: Pest names it by the properties the class declares.
- Both read the declaration through the project's own `psr-4` maps only, inside the project root and outside
  `vendor/`, with the PHP parser, one level deep; README *What the analysis reads* lists every rule.
  `ContractFingerprints::analyse()`, `PestFingerprints::analyse()` and `PestRowName::of()` take an optional
  `?ClassDeclarations` parameter; a caller that passes nothing gets the same result as before.
- The text report prints for a `merge-into-dataset` candidate the covering row values that the JSON field
  `coveringDiffersBy` lists, such as `covering differs by: value:2` (#190). Before, the line came from the tokens that
  make a candidate `review`, so it was missing for every merge candidate. Every other action prints the same line as
  before.
- The text report prints `unknown (a dataset row could not be resolved by static analysis)` for a candidate whose
  dataset row the analysis cannot resolve, and `unknown (the test could not be parsed)` for a test it cannot parse
  (#188). Before, both printed `unknown (the test or a dataset row could not be parsed)`, while the first step already
  named the real reason since #172. The README names both reasons for a `null` `differsBy`.
- A Pest row without a key whose name repeats in its dataset is named the way Pest numbers it, such as `('a') #1`,
  `('a') #2` and `('a') #3` for `->with(['a', 'a', 'b', 'a'])`, and gets a computed `differsBy` (#180). Before, every
  such row got the name without the number, the rows overwrote each other, and none matched a test of the coverage run.
  A repeated name of a row with a key, and a repeated name in a dataset combined with another one, stay unresolved.
- A PHPUnit test class in a project that runs Pest is analysed (#182). Pest writes the JUnit entry of such a class
  with a display name instead of the file and the method, such as `file="Probe (Tests\Unit\Probe)"` and
  `name="Normalizes with data set #0"` for `Tests\Unit\ProbeTest::testNormalizes`, so its tests were keyed by that
  display name, matched no test file and were never analysed. Such an entry now takes the file and the method of the
  class it names: the analysis looks for the class among the test files of the run whose file name is the short class
  name, and reads it with the PHP parser only.
- A row of a PHPUnit data provider without a string key is named by the counter PHPUnit uses (`with data set #0`,
  `#1`, …) and gets a computed `differsBy` (#182). PHPUnit 10.5 and 13.4 both count every row without a string key from
  0, whatever integer key the row has. This holds for a provider that returns an array and for a generator of top-level
  `yield` statements. A key the analysis cannot read stops the counter; the rows after it stay unresolved.
- An item of a list under an array key now carries the call path of the array, followed by the key and a `list`
  segment, such as `in:expect:function:build/call:toBe#0/value:'items'/list/value:'x'` for
  `expect(build())->toBe(['items' => ['x']])` (#191). Before, such an item had only the key path,
  `in:value:'items'/value:'x'`, so the same item in an argument and in an expected value had the same token. A test
  that stores `['items' => ['x']]` and expects `['items' => ['y']]` then had an empty `differsBy` against a test with
  the two values swapped, and the analysis proposed a false `delete`. Now the candidate is `merge-into-dataset` or
  `review`, and `differsBy` and `coveringDiffersBy` name the item with the assertion or the call it belongs to. The
  `list` segment keeps `store(['tags' => ['a']])` apart from `store(['tags' => 'a'])`. An item of a list under a key of
  an array no call receives gets the segment too: `in:value:'tags'/list/value:'a'`.
- An order token of a list or a map under a key of a call, such as
  `in:function:transfer#0/value:'k'/keys:value:'from'>value:'to'`, no longer counts as data. Before, a test that
  differed from its covering test only in that order was `merge-into-dataset`, although no row value expresses an order;
  it is `review` now.
- A candidate with an empty `differsBy` whose covering test passes an array key the candidate lacks to the same assertion
  call is `review`, not `delete`. The covering test then expects a larger value from the same call, so the candidate is
  another case, not a weaker copy. A method of the code under test whose name starts with `assert`, such as
  `$validator->assertSameAudience($lists, $stored)`, is read as an assertion, so before this change a dataset row
  that stored `['id' => 'seg']` was a `delete` candidate against a row that stored
  `['id' => 'seg', 'query' => 'entire_list', 'type' => 'rfm']`. The steps name the keys with the
  `MISSING_EXPECTATION_STEP`. A candidate that lacks the whole assertion of the covering test stays `delete`.
- Effect on existing output: the tokens of such list items and orders change in `differsBy`, `coveringDiffersBy` and
  `coveringOnly`, so the action of a candidate can change between 0.2.1 and this version. The coverage map and the
  baseline store source lines only, so they stay valid.
- `analyse --format=json` and `verify` print the JSON verbatim (#198). Before, the console formatter parsed the JSON as
  styled text: a backslash before `<` lost one backslash, so `json_decode()` failed on the invalid escape `\<`, and a
  formatter tag such as `<info>…</info>` inside a value was removed. A test named
  `it normalizes App\Models\<x> <info>y</info>` produced such output.
- A Pest test that combines several datasets, through several arguments of one `->with()` call or through chained
  `->with()` calls, gets a computed `differsBy` (#183). The analysis read only one dataset, so the combined row names
  Pest reports, such as `plain" / dataset "slash`, never matched, and every candidate of such a test had
  `differsBy: null` and the step that the dataset row could not be resolved. Each combination now has the values of its
  rows in the order of the datasets and the row name Pest reports. A combination with a row the analysis cannot name
  stays unresolved, as before.

## [0.2.1] - 2026-11-07

### Added

- Every candidate has `seconds`, its time in the coverage run, and every file and the summary have `candidateSeconds`,
  the sum over their candidates. The JSON and the text report order the files by `candidateSeconds` and the candidates
  of a file by `seconds`, so the review starts where removing a redundant test saves the most time. `seconds` is `null`
  for a test the run did not measure, such as a test `--across` took from the coverage map; such a candidate comes last.
- A new action `keep` marks a candidate that asserts a rejection — an error status, a validation error or an exception —
  when no covering test asserts any rejection. Its only step says to keep the test, because it covers the error path.
  A candidate that differs only in data from one test of the same file stays `merge-into-dataset`. `summary.byAction`
  counts `keep`, and the text report lists such candidates under `Tests to keep`.
- Every candidate has `coveringOnly`. For a candidate with an empty `differsBy` it lists every token the covering tests
  have and the candidate lacks, assertions included, so the report shows what the covering test asserts beyond the
  candidate. It is empty for every other candidate.
- `analyse` runs the files of failed test cases once more. A test case that passes in this retry is analysed and listed
  in `passedOnRetry` of its file; `summary.passedOnRetry` counts them. A test case that fails again stays in
  `failedTests`. When the retry run itself aborts, the result of the first run stays.

### Changed

- `RedundancyAnalyzer::analyze()` takes an optional `?CoverageResult $run` as its third parameter instead of
  `array $failedTests`. A caller that passed failed tests passes `new CoverageResult($linesByTest, $failedTests, [], [])`.
- `CoverageResult` takes two more required parameters, `array $seconds` and `array $passedOnRetry`;
  `CoverageResult::empty()` returns a result without tests.

## [0.2.0] - 2026-11-04

### Changed

- `ContractFingerprints::declaresNoTestCase()` takes a second, optional parameter `?Closure $extendsNoTestCase` (#168).
  A PHP caller that passes only the file gets the same result as before and needs no change. A caller that wants a
  file of classes with a parent class left out of the run passes a closure that receives the file path and returns
  `true` when no class in the file is a test case.
- `DatasetRows::fingerprints()` takes a fifth, optional parameter `?callable $nameByValue` (#171). It names a row
  without a key from its value; a caller that passes nothing gets the same result as before.
- `DatasetRows::fingerprints()` returns the fingerprint of the whole test, without a row name, when the test has rows
  but none of them can be named (#172). It returned an empty array before. A test whose rows could not be read at all
  already got that fingerprint.
- `Candidate` takes an eleventh, optional parameter `bool $hasUnresolvedDatasetRow` (#172). A caller that passes
  nothing gets the same steps as before.
- `coveringDiffersBy` of a `merge-into-dataset` candidate now lists the tokens of the covering test in the places where
  `differsBy` lists the tokens of the candidate, such as `in:function:store#1/value:2` against
  `in:function:store#1/value:1` (#174). It was empty before, so the values of the covering row had to be read from the
  covering test. `Candidate::coveringTokensForReview()`, the text report and the `coveringDiffersBy` of every other
  action do not change.

### Fixed

- The arguments of a call of a callable that another call returns, such as `$this->app->make(Action::class)($account)`,
  `app(Action::class)($account)` or `$factory()($account)`, now have their own tokens (#170). Before, such a call
  carried no argument tokens, so a test that called the callable without an argument and a test that passed one had
  the same fingerprint, and the analysis proposed a false `delete` that lost the test with the argument. The candidate
  is now `review`, and `coveringDiffersBy` names the argument that only the covering test passes.
- The text report escapes formatter tags, such as `<info>` or `</>`, in test names, `differsBy` values, failure
  messages and tests without source lines (#178). Before, a value read from the test source that held such a tag
  changed the styling of the report or dropped part of the value from the output.
- Each literal or constant inside the body of a closure or an arrow function passed to a call now has its own
  `differsBy` entry with a path into the closure, such as
  `in:call:withArgs#0/closure/expr/operator:booleanand#0/operator:identical#1/value:true` and
  `in:call:withArgs#0/closure/expr/operator:booleanand#1/operator:identical#1/value:true` for
  `$mock->withArgs(fn ($a, $b) => $a === true && $b === true)` (#175). Before, both places were one entry without a
  location, `value:true`, so a reader who turned only one of them into a dataset parameter built a merged test that
  checked a mix of both expectations. This holds for a literal under an array key or a cast inside the closure too.
  A literal that the closure returns, and a literal in an argument of a call inside the closure, keep the path they
  had.
- A candidate whose test or covering test takes its rows from a dataset that is not an inline array now gets a
  computed `differsBy` when the analysis can read the rows from the test file (#172). This holds for a function without
  arguments whose body is one `return` of an array, a closure or a function whose body only yields rows, and a named
  dataset keyed by a backed enum `->value` or a class constant with a string value that the same file declares. The
  analysis reads no other file, loads no class, runs no code of the test, and follows no call inside such a body.
  The same holds for a named dataset whose value is a closure, an arrow function or a call of a function without
  arguments, such as `dataset('numbers', fn () => [...])` (#172).
- A candidate whose dataset row the analysis cannot resolve now gets the step `A dataset row of this test or of a
  covering test could not be resolved by static analysis`, which names the reason, instead of `This test or its
  dataset row could not be parsed` (#172). This holds for a dataset built at runtime, such as a variable, a function
  with any other body, a loop, a condition or `yield from`, a dataset from another file, and a key the analysis cannot
  name, such as an enum declared in another file or a value with a control character.
- A candidate whose test or covering test is a row of a Pest dataset without a string key now gets a computed
  `differsBy` (#171). Pest names such a row from its values, such as `('customers')`, `(['vip', '12', '345.67'])` or
  `(stdClass)`, and the analysis read only rows with a string key, so the candidate got the step `This test or its
  dataset row could not be parsed` and `differsBy: null`. The same held for a plain test covered by such a row. The
  analysis now names such a row the way Pest does when every value is a literal: a string, a number, `true`, `false`,
  `null`, an array of such values, or `(object)` of a non-empty array. A row with any other value, a string with a
  control character, and a row whose name repeats in the dataset, which Pest numbers as `#1`, `#2`, still get that
  step.
- `map` and `analyse` no longer abort under PHPUnit when a `*Test.php` file holds a helper class whose parent class is
  not a test case, such as `final class RecordingListTest extends \ArrayObject` (#168). 0.1.10 kept every class with
  a parent class in the run, because the parent can be an abstract test case that supplies the test methods, and
  PHPUnit refused the file with `does not extend PHPUnit\Framework\TestCase`. Now a child process loads such a file
  through the runner's `vendor/autoload.php`, and the file is left out of the run when none of the classes it declares
  extends `PHPUnit\Framework\TestCase`. A class that inherits its test methods from an abstract test case stays in the
  run, and so does a file that cannot be loaded that way.

## [0.1.10] - 2026-11-02

### Changed

- The runner's own parallel mode (`pest --parallel`, or `paratest` next to `phpunit`) is removed (#164). Every run, one
  path or several, uses the tool's non-parallel groups, so `vendor/bin/paratest` is no longer needed next to `phpunit`.
  A PHP caller must update two signatures: `TestRunner::command()` no longer takes `$parallel` and `$processes`, so a
  positional call must drop its second and third argument, and `TestRedundancy::analyse()` takes only the test files,
  so a call that passes `requestedPaths:` must drop that argument.

### Fixed

- A run over a single folder or file no longer aborts when a test name is not valid UTF-8, such as a dataset row with a
  raw `"\xA0"` byte, and `map` over such a folder no longer stops with `String could not be parsed as XML` (#164). A
  single path ran the runner in its own parallel mode (`pest --parallel`, or `paratest` next to `phpunit`), and
  ParaTest merged the JUnit logs of its workers with `SimpleXMLElement`, which rejects the byte. Now a folder is
  expanded to its test files, and every run, one path or several, splits the files into the same non-parallel groups,
  each with its own `TEST_TOKEN` and `LARAVEL_PARALLEL_TESTING=1`, so a Laravel project keeps one test database per
  group, as it did in the runner's parallel mode; `env` in `test-redundancy.json` can still override it. A folder
  without test files runs no test and gives an empty map. Two further failures hid behind the first one. `JunitIndex`
  dropped every test case of a JUnit log with an invalid byte without a message, so a test file with such a test showed
  0 test cases. `map` stopped with `Malformed UTF-8 characters, possibly incorrectly encoded` when it saved the key of
  such a test. The log is now read with each invalid byte replaced by PHP's substitute character
  (`mbstring.substitute_character`, `?` by default), and `TestKey::make()` replaces it the same way, so the key of such
  a test has that character where the byte was. The same holds when the byte is in the description of a test, not in a
  dataset row: `JunitIndex` looks the test up by its method name with the byte replaced the same way, so such a test
  keeps one key and one test case instead of two keys and a phantom `__pest_evaluable_` candidate.
- `map` and `analyse` no longer abort when a `*Test.php` file declares no test case, such as an enum named
  `PureEnumTest` in a support folder (#163). With PHPUnit as the runner, the file stopped the run with an error that
  the class does not extend `PHPUnit\Framework\TestCase`, and `map` stopped on the first failed run, so no map was
  written. A file that only declares an enum, an interface, a trait, a function or a class that has no test method, and
  runs no other statement, is now left out of the coverage run and contributes no lines.
  `ContractFingerprints::declaresNoTestCase()` decides it, with the same parser as the test case count. A file that may
  declare a test case still runs: a Pest `it()`, `test()` or `arch()`, any call or `require`, a class that extends
  another class or uses a trait, and a file that does not parse.

## [0.1.9] - 2026-11-01

### Changed

- Each argument of a Pest test-level modifier other than `->throws()` now carries the token
  `call:<method>#<position>/` before its value, and a named argument carries its name instead of its position, in the
  same way as an argument of `->throws()` (#145). The modifiers are `->assignee()`, `->covers()`, `->coversClass()`,
  `->coversFunction()`, `->coversTrait()`, `->depends()`, `->done()`, `->fails()`, `->flaky()`, `->group()`,
  `->issue()`, `->note()`, `->pr()`, `->references()`, `->repeat()`, `->see()`, `->skip()`, `->skipOnPhp()`,
  `->ticket()`, `->todo()` and `->wip()`. For example, `->group('slow')` has the token `call:group#0/value:'slow'` in
  `PestFingerprints::of()`, `PestFingerprints::analyse()`, `differsBy` and `coveringDiffersBy`, not `value:'slow'`. A
  PHP caller or a script that looks for the plain `value:` or `const:` token of such an argument must look for the
  prefixed token, or use the new `PestFingerprints::isTestModifierToken()`. An argument that is not a literal or a
  constant also carries the token `call:<method>#<position>/source:<source code>`. Such an argument is no longer row
  data: a candidate whose modifier argument differs from the covering test, such as `->group('a')` against
  `->group('b')`, is `review`, not `merge-into-dataset` (#149). A dataset cannot vary a modifier that is chained on the
  whole test, so a merged test kept one value for every row and the modifier of the candidate was lost. A modifier
  without an argument, such as `->only()`, carries only its call, which is never data.
- A `review` candidate whose `differsBy` holds an argument of a Pest test-level modifier, such as `->group('a')`
  against `->group('b')`, now gets a dedicated step that names the modifier, such as `group()`, instead of only the
  generic `review` steps. The new `PestFingerprints::testModifierCalls()` returns the modifier calls, such as `group()`, from a list
  of tokens (#155).
- The closure of a Pest `->after()` now carries the token `call:after#<position>/` before each of its tokens, and a
  `read:` token keeps its prefix in front, such as `read:call:after#0/call:Mailer::sent`. For example,
  `->after(fn () => cleanup('mail'))` has the token `call:after#0/in:function:cleanup#0/value:'mail'` in
  `PestFingerprints::of()`, `PestFingerprints::analyse()`, `differsBy` and `coveringDiffersBy`, not
  `in:function:cleanup#0/value:'mail'`. A PHP caller or a script that looks for the plain token of a call inside the
  closure must look for the prefixed token, or use `PestFingerprints::isTestModifierToken()`. That method returns false
  for a `read:` token, so strip the leading `read:` prefix first, for example with `TokenCollector::withoutRead()`. The
  closure carries no `source:` token, because its tokens already describe it. A literal that differs inside the closure
  is no longer row data: the candidate is `review`, not `merge-into-dataset` (#156). An `expect()` or an `assert*()` call inside the
  closure counts as an assertion of the test, because Pest runs the closure after the test; the new
  `PestFingerprints::isAssertionInAfterClosure()` tells such a token.

### Fixed

- A Pest test whose only expectation is a test-level `->throws()`, `->throwsIf()` or `->throwsUnless()` with an
  argument no longer counts as a test that asserts nothing (`Candidate::$assertsNothing` is `false`). Before, the
  no-assertion step told the reader that the test "asserts only that the code under test throws no exception for its
  input", which is the opposite of what the test checks (#148).
- The omitted-argument step no longer names the arguments of a test-level call as arguments that the covering test
  omits. A method named `throws()` that the candidate calls in its body, such as `$stub->throws(E::class)`, and the
  `->throws(E::class)` that the covering test chains on the whole test share the token `call:throws`. The step read
  the test-level call of the covering test as a body call and said that the covering test omits the arguments
  `in:call:throws#0/const:E::class`, although the covering test never calls `$stub->throws()`. Now a call with an argument
  that is chained on the whole test, `->throws()`, `->throwsIf()`, `->throwsUnless()` or one of the modifiers above, is
  not counted as a call that the covering test makes in its body (#150).

## [0.1.8] - 2026-10-26

### Changed

- Each argument of a Pest `->throws()`, `->throwsIf()` or `->throwsUnless()` now carries the token
  `call:<method>#<position>/` before its value, and a named argument carries its name instead of its position. For
  example, `->throws(EmailNotFound::class, 'Empty.')` has the tokens `call:throws#0/const:EmailNotFound::class` and
  `call:throws#1/value:'Empty.'` in `PestFingerprints::of()`, `PestFingerprints::analyse()`, `differsBy` and
  `coveringDiffersBy`, not `const:EmailNotFound::class` and `value:'Empty.'`. A PHP caller or a script that looks for
  the plain `const:` or `value:` token of such an argument must look for the prefixed token, or use
  `PestFingerprints::isExpectedExceptionToken()`. An argument that is not a literal or a constant also carries the
  token `call:<method>#<position>/source:<source code>`, such as `call:throwsIf#0/source:$onLinux` for
  `->throwsIf($onLinux, …)`. The new `PestFingerprints::expectedExceptionTokens()` keeps the tokens of such calls and
  their arguments from a list of tokens (#145).

### Fixed

- A candidate is no longer `merge-into-dataset` when an argument of a Pest `->throws()`, `->throwsIf()` or
  `->throwsUnless()` in the candidate differs from the covering test. The argument can be the class, the message, the
  code or the condition, and it can be a variable, a property, a closure, an operator or an interpolated string, such
  as `->throwsIf($onLinux, …)` against `->throwsIf($onMac, …)`. A difference only in whitespace or comments is not a
  difference. Such a call is chained on the whole test, so a dataset cannot vary it per row, and the merge step kept
  one exception for every row: the expected exception of the candidate was lost. The class appeared in `differsBy` as
  the plain data token `const:EmailNotFound::class`, and the class of the covering test was listed nowhere. Now the
  arguments of such a call are not data and the candidate is `review`. When one test covers the candidate and
  `unionOnlyLines` is empty, `coveringDiffersBy` lists the arguments and the calls of this kind that only the covering
  test has. The steps then name them and say to move the expectation into the body as `expect(fn () => …)->toThrow()`,
  with the class and the message as row values (#145). An exception that a test expects in its body, through Pest's
  `toThrow()` or PHPUnit's `expectException()` and `expectExceptionMessage()`, stays data, because a row can pass the
  class or the message to it. The analysis compares the source code of an argument, never its value at run time: two
  tests whose arguments have the same source code, such as `->throws($exception)` in both tests, are not told apart.

## [0.1.7] - 2026-10-26

### Changed

- The public PHP property `Candidate::$coveringDiffersBy` and the constructor parameter of the same name are now
  `coveringDifference`. A PHP caller that reads `$candidate->coveringDiffersBy` or passes `coveringDiffersBy:` as a
  named argument must use `coveringDifference`, or `Candidate::coveringTokensForReview()` for the list that the
  report field `coveringDiffersBy` shows. The JSON report and the text report do not change (#136).

### Fixed

- The PHP property `Candidate::$coveringDiffersBy` no longer carries the name of the report field `coveringDiffersBy`
  while it holds another list. The property held the tokens of the covering test that the candidate lacks, so a
  candidate from `RedundancyAnalyzer::analyze()` could read a non-empty `coveringDiffersBy` while its action was not
  `review`: a `delete` candidate, e.g. `expect(render())->toBe($x)` covered by `expect(render())->toBe((string) $x)` or
  `foo(f())` covered by `foo(f() . 'a')`, a `merge-into-dataset` candidate, or a `review-dataset-row` candidate (#136).
  The property is now `Candidate::$coveringDifference`. The report field `coveringDiffersBy` in the JSON report, and
  `covering differs by` in the text report, do not change: they list only the tokens of the covering test that made the
  action `review`, as the README states, and they are empty for every other candidate.
  `Candidate::coveringTokensForReview()` returns the same list in PHP.
- The first step of a `merge-into-dataset` candidate whose covering test is a row of a named Pest dataset
  (`dataset('name', …)`) that other tests of the same file also use with `->with('name')` no longer tells the reader to
  add a row to the dataset of the covering test, as if only that test used it. A row added to the dataset is added to
  every test that uses it. Now the step names the dataset and the other tests and asks to add the row only when each of
  them stays correct with it, otherwise to give the covering test its own dataset (#135). The action is still
  `merge-into-dataset`, as for a row of a dataset that no other test uses. A test is a user of the dataset when it
  holds `->with('name')` at any position of its chain or as any argument of a `->with()`, so
  `->with('sizes')->with('name')` and `->with('sizes', 'name')` count too; before, only the first argument of the first
  `->with()` was read. The same detection now names those tests in the step of a row of a named dataset that
  `delete` would remove (#87), which is `review`. Only a string literal argument is read as a dataset name, so a test
  that passes the name through a variable, a constant or a spread argument, such as `->with($name)`,
  `->with(Names::SHAPES)` or `->with(...$names)`, is not detected as a user. A test the analysis does not parse, for
  example one whose inline dataset has rows without a string key, and a test inside a `describe()` block that is bound
  to the dataset with `describe(…)->with('name')`, are not detected as users, so the step then stays the plain add-row
  step. A named dataset defined in another file is not parsed, so a candidate covered by one of its rows is `review`, as
  before.
- A test that passes a literal where its covering test passes a closure that returns another value is no longer
  `merge-into-dataset`. Before, a closure argument carried only the `non-literal` token of its position and the value
  it returns, so `foo('a')` against `foo(fn () => 1)`, `foo(['k' => 'a'])` against `foo(['k' => fn () => 1])` and
  `foo(['a'])` against `foo([fn () => 1])` had a `differsBy` with a literal only and nothing in `coveringDiffersBy`. A
  row built from `differsBy` would pass the literal to a slot that receives a closure in the covering test (#134). Now
  a closure or an arrow function that is an argument of a call, a `new` expression or an assertion carries the call and
  the position followed by `closure`, e.g. `in:function:foo#0/closure`, and a closure inside an array carries its place
  and the prefix `element:`, e.g. `in:function:foo#0/value:'k'/element:closure`, as a variable does (#116). The same
  holds for a closure that is an operand of an operator. Such a token is not data, so the candidate is `review` and
  `coveringDiffersBy` lists it. This holds for `function () { return 1; }`, `static fn () => 1`, a named argument, a
  method call, a `new` expression, a nested key, a list item and an argument of an assertion. Two tests that pass a
  closure at the same place carry the same token, so `foo(fn () => 'a')` against `foo(fn () => 1)` stays
  `merge-into-dataset`. A closure that a dataset row passes to a parameter of the test is no closure argument of the
  body, so the type of the parameter decides as before (#95). Three shapes keep their verdict. A literal that equals the
  value the closure returns, under an array key or in an assertion argument, such as `foo(['k' => 1])` against
  `foo(['k' => fn () => 1])` or `toBe(1)` against `toBe(fn () => 1)`, is still `delete`. A closure in a `match` arm
  carries no token, so a literal there, such as `foo(match ($x) { 1 => 'a' })` against
  `foo(match ($x) { 1 => fn () => 1 })`, is still `merge-into-dataset`. The same holds for a candidate whose `match` arm
  holds the closure (see the next entry).
- A candidate that passes a closure where its covering test passes a literal is no longer `delete` or
  `merge-into-dataset` under an array key or in an assertion argument, and no longer `merge-into-dataset` as an
  operand of an operator. Before, `foo(['k' => fn () => 1])` against `foo(['k' => 1])` and
  `expect(f())->toBe(fn () => 1)` against `expect(f())->toBe(1)` had the same tokens, and the candidate was `delete`.
  The candidate `foo(['k' => fn () => 2])` against `foo(['k' => 1])`, `expect(f())->toBe(fn () => 2)` against
  `expect(f())->toBe(1)` and `foo($a ?? fn () => 2)` against `foo($a ?? 1)` was `merge-into-dataset`. Now the closure
  carries its own token, e.g. `in:function:foo#0/value:'k'/element:closure`, and the candidate is `review`. A closure
  in a `match` arm carries no token, so such a candidate keeps its verdict:
  `expect(f())->toBe(match ($x) { 1 => fn () => 1 })` against `expect(f())->toBe(match ($x) { 1 => 1 })` is still
  `delete`, and with `fn () => 2` it is still `merge-into-dataset`.
- A test with an assertion argument that holds a closure inside an operand, such as `$c ?? fn () => foo()`, is no
  longer `delete` when two subjects swap such arguments. Before, an argument that held a name next to a closure was
  reduced to its names, so `expect(g($a))->toBe($c ?? fn () => foo()); expect(g($b))->toBe($c ?? fn () => bar());`
  and the same pair with `foo()` and `bar()` swapped had the same tokens. Now an argument that holds a closure and no
  literal keeps its source code in a `bound:` token, wherever the closure sits in it, and the candidate is `review`.
- A test that pairs the same subjects with swapped values, where a subject carries no token of its own, is no longer
  `delete`. Before, the pairing of a subject with its value was lost in these shapes, so
  `expect('5')->toBe(5); expect('6')->toBe(6);` and `expect('5')->toBe(6); expect('6')->toBe(5);` had the same tokens,
  and one of them was `delete`. The same held for variables as subjects (`expect($a)->toBe(1)`), calls on other
  variables as subjects (`expect(json_encode($a))->toBe('x')`), variables as array keys
  (`store([$a => 1, $b => 2])`) and closures that return literals (`store(fn () => 1, fn () => 2)`). Now:
  - A variable that the test does not assign once carries its name wherever a property does: as an assertion subject,
    e.g. `expect:variable:a/call:toBe` and `in:expect:variable:a/call:toBe#0/value:1`, and as an array key, e.g.
    `in:function:store#0/variable:a/value:1` and `in:function:store#0/keys:variable:a>variable:b`. These swapped pairs
    are `merge-into-dataset`, and variable keys that swap places are `review`.
  - When a test has two or more assertions with different subjects that carry no token, such as literals, constants,
    element reads, lists, maps or enum case reads such as `Status::A->value`, each argument of these assertions
    carries its subject in its path: a literal, a constant or an empty array by its token, any other expression by
    its source code, e.g. `in:expect:value:'5'/call:toBe#0/value:5`, `in:expect:$r['a']/call:toBe#0/value:1`,
    `in:expect:[1]/call:toBe#0/value:3` and `in:expect:Status::A->value/call:toBe#0/value:1`. The swapped pair is
    `merge-into-dataset`. A test with one such subject
    keeps `in:call:toBe#0/value:5`. A test with two or more such subjects is now `review`, not
    `merge-into-dataset`, against a covering test that asserts other such subjects. The last argument of a PHPUnit
    `assert*` call is the subject when every argument other than the failure message is a literal or a constant, so
    `$this->assertSame(5, '5')` has the subject `'5'`. A variable as the failure message is never the subject.
  - A `bound:` token (#96) keeps every argument of the subject and of the assertion, not only a literal. An argument
    that holds no literal carries the names it holds, or else its source code, e.g.
    `bound:expect:function:json_encode#0:variable:a/call:toBe#0:'x'` and
    `bound:expect:function:json_encode#0:bar($a)/call:toBe#0:'x'`. An argument that holds a literal carries its source
    code, e.g. `bound:expect:function:strlen#0:$r['a']/call:toBe#0:1` and
    `bound:expect:function:json_encode#0:[$a, 1]/call:toBe#0:'x'`. It also keeps a literal or a constant as the
    receiver of the subject, e.g. `bound:expect:const:Status::A/call:label/call:toBe#0:'a'`. The value that a cast
    subject casts is kept by its token, or by its source code when it carries no token of its own, e.g.
    `bound:expect:cast:int/$r['a']/call:toBe#0:1`, `bound:expect:cast:string/Status::A->value/call:toBe#0:'1'` and
    `bound:expect:cast:object/[1]/call:toEqual#0:1`. These swapped pairs are `review`.
  - A closure or an arrow function passed to a call passes on the value it returns at the place of its argument, e.g.
    `in:function:store#0/value:1` for `store(fn () => 1)`. A closure as the subject of an assertion stands for the
    value it returns, so `expect(fn () => import(1))->toThrow(A::class)` has the subject `function:import`. The value
    a closure returns is the expression of each of its own `return` statements.

  Some shapes stay `delete`, among them these. A closure that the test assigns to a variable and then passes on, such as
  `$f = fn () => 1; $g = fn () => 2; store($f, $g);` against the same test with the values swapped, carries no place.
  An operator that a closure returns carries no token, as #131 states, so `store(fn () => $x + 1, fn () => $x + 2)`
  against the closures swapped is `delete`. A call that is not an assertion and pairs any argument with a literal in its
  arguments, such as `store($a, 1); store($b, 2);`, `store('a', 1); store('b', 2);` or
  `store(foo($a), 1); store(foo($b), 2);` against the same calls with the literals swapped, has no pairing token (#133).
  This holds for a method call, a `new` expression and named arguments as well. This release does not change other
  shapes that stay `delete` against the same test with the values swapped either, among them these four. A property or
  a method call on an element read, and a property of a call, such as `$u[0]->name`, `$r['a']->get()` next to
  `$r['b']->get()` or `foo()->a` next to `bar()->a`, give both subjects the same token, e.g. `property:name`. Array keys
  other than a literal, a constant, a variable or a property, such as `store([$r['a'] => 1, $r['b'] => 2])` or
  `store([foo($a) => 1, foo($b) => 2])`, give the values under them no place of their own. The same call asserted
  twice, such as `expect($s->next())->toBe(1); expect($s->next())->toBe(2);` or `$a = foo(); $b = foo();
  expect($a)->toBe(1); expect($b)->toBe(2);`, gives both subjects the same token. The closures of a Pest `sequence()`,
  such as `expect([1, 2])->sequence(fn ($e) => $e->toBe(1), fn ($e) => $e->toBe(2))`, carry no place.
- A test that spreads an argument of a call that is not an assertion where its covering test passes it plain, or the
  other way round, is no longer `delete`. Before, a spread argument carried the same tokens as the plain argument, so
  `foo(...$x)` and `foo($x)` had the same tokens, and one of them was `delete`. Now the spread of an argument of a call
  or an assertion is the operator `spread` with the spread value as operand 0, e.g. `in:function:foo#0/operator:spread`
  and `in:function:foo#0/operator:spread#0/operand:variable:x` for `foo(...$x)`. This holds for a variable or a
  property, and for an argument that carries no name, such as `foo(f())` and `foo(...f())`, `foo([1, 2])` and
  `foo(...[1, 2])`, or `foo(Foo::ITEMS)` and `foo(...Foo::ITEMS)`. When only the covering test spreads such an argument,
  the candidate is `review` and its `coveringDiffersBy` names the spread. Three shapes stay `delete`. A spread inside a
  list, such as `foo([...$x, ...$y])` against `foo([...$y, ...$x])`, carries no token. A spread that only the covering
  test has, around an argument of an assertion that carries no name, such as `expect(f())->toBe(1)` covered by
  `expect(...f())->toBe(1)`, gives the code under test the same input. An operator other than a spread that only the
  covering test has, around an argument that carries no name, such as `foo(f())` covered by `foo(f() . 'a')`, stays
  `delete` as in #131 (#132).
- A test whose argument holds another operator, the same names at other places, or fewer operands than its covering
  test is no longer `delete`. Before, an operator carried no token and a name inside it carried no place. So
  `foo($x + 1)` and `foo($x - 1)`, `foo(!$x)` and `foo(-$x)`, `foo(1 + 2)` and `foo(1 - 2)`, `foo($x . $y)` and
  `foo($y . $x)`, and `toBe($c ? $x : $y)` and `toBe($c ? $y : $x)` had the same tokens, and one of each pair was
  `delete`. `foo($x . $y)` covered by `foo($x . $y . $z)` was `delete` too. Now an operator in an argument of a call
  or an assertion carries `operator:<kind>` at its place, e.g. `in:function:foo#0/operator:plus`. A name inside it
  carries the place of its operand before the prefix `operand:`, e.g.
  `in:function:foo#0/operator:concat#1/operand:variable:y` for `$y` in `foo($x . $y)`. A literal or a constant operand
  carries its place before its own token, e.g. `in:function:foo#0/operator:minus#0/value:1` for `1` in `foo(1 - 2)`. A
  ternary numbers its condition 0, the value if true 1 and the value if false 2, and an operator inside an operator
  adds its own place, outermost first. These candidates are `review`. So are `foo(1 + 2)` covered by
  `foo(1 + 2 + 3)`, `foo(f() . 'a')` covered by `foo(f() . 'a' . 'b')`, and properties that swap places inside an
  operator, such as `transfer($a->id . $b->id)` against `transfer($b->id . $a->id)`. Literal operands that swap
  places, such as `foo(1 - 2)` against `foo(2 - 1)`, are `merge-into-dataset`. An operator in a list now takes part in
  the order of the list by its source code, e.g. `in:function:fullName#0/items:$first . $last>variable:title`, so
  `fullName([$first . $last, $title])` against `fullName([$title, $first . $last])` is `review` too. Three shapes stay
  `delete`. An operator in no argument of a call or an assertion, such as one that a closure returns or one assigned
  to a variable that the test passes on, carries no token. An operator that only the covering test has, around an argument that carries no name,
  such as `foo(f())` covered by `foo(f() . 'a')`, does not turn the candidate into `review`, like a name. An operator
  other than a binary operator, a ternary, an interpolated string or a unary `-`, `+`, `!` or `~`, such as
  `instanceof`, carries no token (#131).
- A test that passes or expects the same properties of other or swapped objects as its covering test is no longer
  `delete` when each property with a written-out name is a whole argument, a list element, an array key or value, an
  assertion subject or an expected value. Before, the name token of a property carried no token for its object. So `transfer([$a->id, $b->id])`
  and `transfer([$b->id, $a->id])` had the same tokens, and one of them was `delete`. The same held for
  `transfer($a->id)` against `transfer($b->id)` and for `expect($a->id)->toBe(1)` against `expect($b->id)->toBe(1)`. Now
  the name of a property also names its object when the object is a variable, a property or a class, e.g.
  `variable:a/property:id`, `variable:this/property:shop/property:url` and `property:self::enShop`. The order tokens of
  a list and of the keys of a map use this name, e.g.
  `in:function:transfer#0/items:variable:a/property:id>variable:b/property:id`, so these candidates are `review`. A
  property as an array key now also names the values under it with this name instead of `call:<name>`, e.g.
  `in:function:transfer#0/variable:a/property:id/value:1`. So `transfer([$a->id => 1, $b->id => 2])` against
  `transfer([$a->id => 2, $b->id => 1])` is `merge-into-dataset`, not `delete`. A nullsafe or a static property as the
  subject of an assertion is named the same way, so `$x = $a?->id; expect($x)->toBe(1)` against
  `$x = $b?->id; expect($x)->toBe(1)` is `review`. Two shapes stay `delete`. A property of an object that has no name,
  such as the result of a call in `$a->get()->id` or an element read in `$a['x']->id`, keeps `property:<name>` alone, so
  `transfer([$a->get()->id, $b->get()->id])` against `transfer([$b->get()->id, $a->get()->id])` is `delete`.
  A property whose name is not written out, such as `$a->$field` or `$a->{'id'}`, has no name token, so
  `transfer($a->$field)` against `transfer($b->$field)` is `delete` too (#130).

## [0.1.6] - 2026-10-26

### Fixed

- A test is no longer `delete` or `merge-into-dataset` when one of the two tests holds a variable or a property
  inside an operator, a ternary or an interpolated string and the other passes the name as the whole argument. Before, a
  name inside such an argument carried the same token as the name passed alone, e.g.
  `in:function:foo#0/variable:x` for both `foo($x . $y)` and `foo($x)`, so `foo($x)` was `delete` against
  `foo($x . $y)`, `expect(f())->toBe($x)` was `delete` against `expect(f())->toBe($c ? $x : 1)`, and
  `expect(f())->toBe($x . 'a')` was `merge-into-dataset` against `expect(f())->toBe($x)`. Now such a name has the
  prefix `operand:`, e.g. `in:function:foo#0/operand:variable:x`, also inside a unary operator such as `-$x` or `!$x`,
  and these candidates are `review`. The prefix combines with `element:` in the order the name is reached, so
  `foo([$x . $y])` has `in:function:foo#0/value:list-item/element:operand:variable:x` and is no longer `delete`
  against `foo([$x])`. This entry does not change a name inside a cast: it keeps its plain token, e.g.
  `in:function:foo#0/variable:x` for `foo((string) $x)` (#123).
- A test whose covering test holds a variable or a property at another place inside the same argument is no longer
  `merge-into-dataset` or `delete`. Before, a name inside an array carried only the place of the argument, so
  `toBe(['a' => $x, 'b' => 1])` and `toBe(['a' => 1, 'b' => $x])` had the same name token, the candidate was
  `merge-into-dataset`, and `transfer(['from' => $a, 'to' => $b])` against `transfer(['from' => $b, 'to' => $a])`
  was `delete`. Now the name also carries its place inside the argument: the key of each array it sits under, or
  `value:list-item` for an element of a list, e.g. `in:expect:function:f/call:toBe#0/value:'a'/element:variable:x`. A
  key that is a variable or a property names the value under it, e.g. `.../variable:k/element:variable:x` for
  `[$k => $x]`. These candidates are `review`. A name token or a `non-literal` token whose path crosses the key of an
  array, such as `in:function:foo#0/value:'k'/function:bar#0/variable:x` for `foo(['k' => bar($x)])`, is no longer
  read as data, so it is listed in `coveringDiffersBy` and the candidate against `foo(['k' => bar('a')])` is
  `review`, not `merge-into-dataset`. This also holds when the key contains `#` or a newline, such as
  `foo(['a#b' => $x])`. A variable or a property in a list now takes part in the order of the list elements by its
  name, e.g. `in:function:transfer#0/items:variable:a>variable:b`, so `transfer([$a, $b])` against
  `transfer([$b, $a])`, and `transfer([$a, 1])` against `transfer([1, $a])`, are `review`, not `delete` (#122).
- A test that calls the code under test once is no longer `delete` against a test that calls it twice through a
  callable held in a class constant. Before, a call such as `(self::HANDLER)('acme')` or
  `(Actions::ALL['cleanUp'])('acme')` carried no token, so two identical calls gave the same tokens as one call, and the
  test with one call was `delete`. Now such a call carries `function:` and the constant as written, with `:` escaped
  like the key of an array element: `function:self%3A%3AHANDLER` or `function:Actions%3A%3AALL['cleanUp']`. The
  fingerprint counts the call, so the candidate is `review`, and its arguments carry a position. Because `:` is
  escaped, a constant named like an assertion, such as `self::assertReady`, is not read as an assertion. A constant
  named only at run time, such as `($class::HANDLER)()`, still carries no token (#120).
- A `merge-into-dataset` candidate whose covering test is a row of a dataset test no longer asks to turn that test into
  a dataset test again. The first step is now `Add a row with the values in differsBy to the dataset of "<test>".`, with
  the name of the dataset test without the row. A covering test that is not a dataset row keeps the step `Turn "<test>"
  into one test with a dataset and add a row with the values in differsBy.`. A test whose values equal a row of the
  covering dataset is now `delete`, covered by that row, and the row is no longer a candidate covered by that test.
  Before, a row that runs fewer lines than such a test was `delete` covered by the test, and the test was
  `merge-into-dataset` into another row, so following both proposals deleted the row and added it back (#118).
- A test that has a cast its covering test lacks is no longer `delete` or `merge-into-dataset`. Before, a
  cast carried no token, so `store([(object) ['code' => null]])` and `store([['code' => null]])` had the same tokens,
  and a `merge-into-dataset` row built from `differsBy` dropped the cast and passed an array instead of a `stdClass`.
  Now a cast carries a token for its type at its place, e.g. `in:function:store#0/cast:object`, so a cast that moves to
  another argument, property or list item also differs. Each token inside the cast carries the cast in its path, and in
  an argument also the place of the argument, e.g. `in:function:store#0/cast:object/key:value:'code'` for
  `store((object) ['code' => null])`, so `store((int) '5', (int) '6')` and `store((int) '6', (int) '5')` are
  `merge-into-dataset`, never `delete`. An alias carries the token of its type, so `(integer)` carries `cast:int`, and
  `(double)` carries `cast:float` and is ordered as `(float)`. The token is listed in `differsBy`, and the candidate is
  `review`. A cast that only the covering test has in an argument of a call that is not an assertion, such as
  `store((string) $x)` against `store($x)`, is listed in `coveringDiffersBy`, and the candidate is `review`. The variable or property inside a cast keeps its name token, so
  `connect((int) $this->enShop)` still carries `in:function:connect#0/property:enShop`. A cast that an assertion
  receives as its subject, or that is an array key, carries the cast together with what it casts, e.g.
  `expect:cast:string/variable:response/call:body/call:toBe` for `expect((string) $response->body())->toBe('x')` and
  `in:function:store#0/cast:string/const:Foo::A/value:1` for `store([(string) Foo::A => 1])`, so two such tests with
  swapped values are `merge-into-dataset`, never `delete`. A cast in a list is ordered by its source, like an array or
  a call with arguments (#117).
- A test is no longer `merge-into-dataset` when the covering test fills the differing slot of an assertion with an array
  that holds a variable or a property. Before, the key `$subscriber->email` in `expect($response->updatedEmails())->toBe([$subscriber->email => ['field1' => 'value1']])`
  carried no token, so a candidate with `toBe([])` was `merge-into-dataset`, although a dataset row cannot hold the key.
  Now each variable or property that is a key or a value of an array that an assertion receives, at any depth, carries
  `element:variable:` or `element:property:` at the position of that argument, such as
  `in:expect:variable:response/call:updatedEmails/call:toBe#0/element:property:email`. The token is listed in
  `coveringDiffersBy`, and the candidate is `review`. The same holds for an array that a call other than an assertion
  receives, such as `store(['key' => $id])`, and for the variable or property that an array element read holds, such as
  `$row` in `toBe($row['email'])`. The `element:` prefix keeps such a name apart from the same name passed as the
  whole argument, so `toBe([$x])` and `toBe($x)` differ, and neither test is `delete` against the other. An enum case read, such as `Status::Active->value`, stays a value and carries no
  name, also inside an operator or a ternary, so a covering test with `connect(Status::Active->value . 'x')` is
  `merge-into-dataset` against `connect('a' . 'x')`, because a dataset row holds the enum value (#116).
- A test that calls the code under test once is no longer `delete` against a test that calls it twice through a
  callable held in an array element. Before, a call such as `($this->actions['cleanUp'])('acme')` carried no token, so
  two identical calls gave the same tokens as one call, and the test with one call was `delete`. Now such a call
  carries `function:` and the callable as written, e.g. `function:$this->actions['cleanUp']` or `function:$actions[0]`,
  like the call of a callable held in a property of #103. The fingerprint counts the call, so the candidate is
  `review`, and its arguments carry a position. The key is written like a `value:` or `const:` token without its
  prefix, so a literal integer, a literal string, a negative number and a constant key all carry a token, e.g.
  `function:$actions[-1]`. In the key, `%`, `/`, `#` and `:` are written as `%25`, `%2F`, `%23` and `%3A`, because
  `/`, `#` and `:` separate the parts of a token: `($this->commands['import:products'])('acme')` carries
  `function:$this->commands['import%3Aproducts']`, and a key such as `'x:assertTrue'` is not read as an assertion. A
  call through a key or a receiver named only at run time, such as `($this->actions[$name])()`, still carries no
  token (#114).
- A test whose interpolated string has another literal text than its covering test is no longer `delete`. Before,
  the literal parts of an interpolated string carried no token, so `toBe("Hello {$this->user->name}")` and
  `toBe("Hi {$this->user->name}")` had the same tokens, and the candidate was `delete` with an empty `differsBy`. Now
  each literal part carries a `value:` token, like a string joined with `.`: `"Hello {$this->user->name}"` has
  `value:'Hello '`. The two tests differ in `differsBy`, and the candidate is `review` (#110).
- A test that calls the code under test once is no longer `delete` or `merge-into-dataset` against a test that calls
  it twice through a callable held in a property. Before, a call such as `($this->cleanUp)($this->account)` or
  `(self::$resolve)('campaign_{name}', $campaign)` carried no token, so two identical calls gave the same tokens as
  one call. A test that runs the cleanup once and asserts the state was `delete`, covered by a test that runs it twice,
  and no test asserted the state after a single call. Now such a call carries `function:` and the callable as written,
  e.g. `function:$this->cleanUp`, `function:$this?->actions->cleanUp` or `function:self::$resolve`, like the call of a
  variable `function:$action` of #102. The fingerprint counts the call, so the covering test that makes it twice lists
  it in `coveringDiffersBy`, and the candidate is `review`. Its arguments carry a position too. A nullsafe method call
  such as `$this->action?->handle('acme')` carried no token either. It now carries `call:handle`, like the method call
  `$this->action->handle('acme')`, and an assertion on its result names the same receiver. A callable that the test
  names only at run time, such as `($this->{$name})()`, still carries no token (#103).
- A `merge-into-dataset` candidate is now `review` when it passes an optional argument that its covering test omits.
  Before, a candidate such as `new PredictedData(date: $date, newCustomersForecastCount: 24)` was merged into the
  covering test `new PredictedData(date: $date)`, which relies on the default `= null`. A dataset row passes every
  argument, so the case "the argument is omitted, the default applies" disappeared, and `coveringDiffersBy` did not
  name the omission. The same held for a positional argument, such as the third argument of
  `($action)('john@example.com', 20, $events)` against `($action)('john@example.com', 20)`. Now the action is
  `review`, and a new step lists the arguments of the candidate that the covering test omits and says to merge only when
  the row passes them as a spread array that is empty for the covering row. A call of a variable, such as
  `$action(...)` or `($action)(...)`, has the token `function:$action` now, so its arguments carry a position like the
  arguments of a named function (#102).
- The order of the calls that arrange a test is part of its fingerprint. Before, the tokens of a test did not depend on
  the order of its statements, so two tests that create the same records in another order, such as
  `JsonFloatScopeTest` with the matching row first and the row with `null` last, had the same tokens. One of them was
  `delete` with an empty `differsBy`, and the order the test protects was lost. Now a test body with two or more calls
  that carry literal input and are not assertions has one token for each pair of these calls, the earlier call first,
  like the list-order tokens of #98, e.g. `calls:store(1)>store(2)` for `store(1); store(2);`. A call is named by its
  normalized source code without the variable it is assigned to, so two tests that make the same calls in the same
  order under other variable names still match. Tests and dataset rows that make the same calls in another order differ
  in `differsBy`, and the candidate is `review`. `differsBy` lists an order token only when the covering test makes the
  same two calls in the other order, so a test that makes another or an extra call keeps its action. An order token is
  never read as an assertion (#101).
- A variable or a property that a test passes to a call or to an assertion now carries a token that names it. Before,
  an argument that was not a literal carried only the `non-literal` token of its position, and an argument of an
  assertion carried nothing, so two tests that pass different objects, such as `connect($this->enShop)` and
  `connect($this->mainShop)`, or expect different variables, such as `toContain($canvaUserId)` and
  `toContain($otherCanvaUserId)`, looked the same when their literals matched, and the candidate was `delete` or
  `merge-into-dataset`. Now the argument carries the call, the position and `variable:<name>` or `property:<name>`,
  such as `in:function:connect#0/property:enShop` and
  `in:expect:function:linksOf/call:toContain#0/variable:canvaUserId`, so such tests differ in `differsBy` and the
  candidate is `review`. A `merge-into-dataset` candidate is also `review` when its covering test passes a variable or
  a property where the candidate passes a literal, such as `dispatchBulkStep($account->name)` against
  `dispatchBulkStep('happypet')`. A static or a nullsafe property, such as `self::$enShop` or `$shop?->url`, is named
  as a property, and each variable or property inside an operator, a cast, a ternary or an interpolated string that is
  the argument is named at the position of that argument, such as
  `in:expect:function:resolveUtm/call:toBe#0/property:title` for `toBe('no_segment_tag_' . $campaign->title)` or
  `toBe((string) $campaign->title)`. A parameter of the test closure or test method, which a dataset row
  fills, carries no name (#100).
- A `delete` candidate no longer ignores an arrangement that only its covering test has outside the literal arguments
  of the code under test. Before, `coveringDiffersBy` listed only the array keys and the literal arguments, so a
  covering test that arranges a mock that throws (`->andThrow(new InvalidDomain())`), a wrapping call
  (`strtoupper($email)`), an extra arrangement call (`createVerifiedDomain()`, `ob_start()`), or an extra argument held in
  a variable (`$url = fake()->url()`, `$campaign->id`) left the candidate `delete` with an empty `differsBy` and an empty
  `coveringDiffersBy`, and the input class of the candidate was lost. Now `coveringDiffersBy` lists every call,
  function and `new` expression that the covering test makes and the candidate does not, or makes more times, and the
  candidate is `review`. An argument of a call that is not an assertion, whose value is not a literal, carries a new
  `non-literal` token with the call and the position, such as `in:function:logEvent#3/non-literal`, so an argument
  position that only the covering test fills is listed too. A call that the covering test only reads in an assertion
  it adds, such as `expect(activeState())` or `assertSame(5, $order->total())`, is not an arrangement, so a candidate
  with the same arrangement stays `delete`. A `merge-into-dataset` candidate keeps its action when the covering test
  takes the position as a parameter (#99).
- A failing test case no longer discards the coverage of the whole `analyse` run. Before, `CoverageRun` threw
  `ProcessFailedException` on the first worker group with a non-zero exit code, so the coverage of every other group
  was lost and the measured durations were not recorded. Now `analyse` leaves every failed or errored test case out of
  the analysis, so it is never a candidate and never a covering test, and it records the durations of every group that
  finished. The report lists the left-out test cases with the failure message in the new `failedTests` field of each
  file, counts them in `summary.failedTests`, and the text format prints a `Failed tests` list. `analyse` exits with `1`
  while a test case fails. A process that ends without a coverage file or a JUnit log still aborts the run, and `map`
  and `verify` still abort when a test case fails (#93).
- A test is no longer `merge-into-dataset` into a dataset row when a value in its `differsBy` cannot become row data.
  Before, the steps asked to add a row with the values in `differsBy` even when the covering closure hard-codes the
  value in its body, does not pass the argument at all, or declares a parameter type that does not take the value, such
  as `null` for `int $reminderCode`. Such a row lands in another parameter, is dropped, or throws a `TypeError`, so the
  case of the candidate was lost. Now each value in `differsBy` must sit at a position that a parameter of the covering
  closure or test method reaches, and the type of that parameter must take the value; otherwise the action is `review`.
  A slot the body hard-codes is never row data, also in a list that the body builds around a parameter, such as the `5`
  in `f([$n, 5])` (#95).
- An assertion keeps the literal arguments of its subject when the test asserts that subject with two or more
  different argument lists. Before, the subject kept the calls of its chain but not their arguments, so two tests that
  expect the same values for swapped arguments, such as `$mapping->get(1)` → `Column::VALUE` and `$mapping->get(2)` →
  `Column::MIN_SPEND` against the reverse, had the same assertion tokens. `differsBy` listed only the inputs, and a
  `merge-into-dataset` row built from it kept the expectations of the covering test, which contradict the candidate.
  Now each such assertion also has a `bound:` token with the literal arguments of the subject and of the assertion,
  e.g. `bound:expect:variable:mapping/call:get#0:1/call:toBe#0:Column::VALUE`, also for a named argument such as
  `pipelineId: 99`. The token leaves out the failure message of the assertion, so two tests that pair the same
  arguments with the same values under another message stay `merge-into-dataset`. `differsBy` names the assertion
  that differs, and the candidate is `review` (#96).
- A `merge-into-dataset` candidate whose expected value is smaller than the expected value of its covering test is
  `review`. Before, an expected list without an element, an expected array without a key, or an assertion without an
  argument that only the covering test passes produced no token: `differsBy` named only the inputs and the values both
  tests expect, and a row built from it kept the larger expectation of the covering test, so the point of the candidate
  was lost. Now `coveringDiffersBy` lists the longer expected list
  (`in:expect:function:resolve/call:toEqualCanonicalizing#0/value:list-item`), the expected key the candidate lacks
  (`in:expect:new:Context/call:toArray/call:toBe#0/key:value:'impersonator_email'`), and the assertion argument at a
  position where `differsBy` lists no value (`in:call:toThrow#1/value:'vocatives_cz.csv:2'`). A new step says to merge
  the candidate only into a row that takes its whole expected value as a value of its own. A key nested in an expected
  value that `differsBy` already lists, a list whose whole expected value `differsBy` already lists as empty (`value:[]`),
  the failure message of an assertion, and an expected value that a parameter of the covering dataset row reaches do not
  count. This replaces the behaviour of #79 for a `merge-into-dataset`
  candidate: a key that the covering test passes only to an assertion now makes it `review`. A `delete` candidate is
  unchanged, so a covering test that only asserts more about the same input still leaves it `delete` (#97).
- The order of the elements of a list literal is part of its fingerprint. Before, two dataset rows or tests that pass
  the same list in another order, such as `['email', 'a', 'b']` and `['a', 'b', 'email']`, or `[3, 5]` and `[5, 3]`,
  had the same tokens, so one of them was `delete` with an empty `differsBy`, and the boundary it protects, such as the
  first or the last index, was lost. Now a list with two or more elements has one token for each pair of its elements,
  the earlier element first, like the key-order tokens of #87, e.g. `in:function:store#0/items:value:3>value:5` for
  `store([3, 5])`. A non-empty array, and a call or a `new` expression with arguments, is named by its normalized
  source code, e.g. `items:new Money(1)>new Money(2)`, so a list of rows or of objects counts its order too, and the
  same data written with other quotes, another integer base, another constant case or a comment stays the same
  element. Rows and tests whose lists differ only in order differ in `differsBy`, and the candidate is `review`.
  `differsBy` lists an order token only when the covering test has the same two elements in the other order, so a
  test whose list has another or an extra element of any kind stays `merge-into-dataset`, and a test that swaps
  elements the covering test also has is `review`, also when another value differs (#98).

## [0.1.5] - 2026-10-24

### Fixed

- A test that passes exactly the values of a row of a dataset is `delete`, covered by that row, not `merge-into-dataset`
  against another row of the dataset. Before, the covering test was the first test that runs the same lines, so the row
  `December 25th` covered a test that passes the values of the row `June 15th`, and the steps asked to add a row that
  already exists. Now a single test that runs every line of the candidate and has an empty `differsBy` is preferred as
  `coveredBy`. It is a kept test, or a test that the analysis removes after the candidate, so the covering test is never
  a test that is removed before the candidate. The fixture reports `it adds one and two` and `testGreetsJane` as `delete`
  (#88).
- The order of the keys of an array literal is part of its fingerprint. An array with two or more keys has one token
  for each pair of its keys, the earlier key first, e.g. `in:function:store#0/keys:value:'a'>value:'b'` for
  `store(['a' => 1, 'b' => 2])`. Two dataset rows that pass the same array with the keys in another order differ in
  `differsBy`, so such a row is no longer reported with the action `delete`. The order tokens of the covering test are
  not listed in `coveringDiffersBy`, and an order token of a key that the covering test lacks is not listed in
  `differsBy`, because that key is listed already. Every array with two or more keys gets new tokens (#87).
- A row of a named dataset (`dataset('name', …)`) that another test of the same file also uses with `->with('name')` is
  `review`, not `delete`, because deleting the row removes it from every test that uses the dataset. The first step
  names the dataset and the other tests, and it is the first step of every other action of such a row too (#87).
- The subject of an assertion on a method call carries the receiver of that call. `expect($moment->format('Y-m-d'))`
  has the subject `variable:moment/call:format`, and `expect($interval->applyTo($moment)->format('Y-m-d'))` has
  `call:applyTo/call:format`, so a test that asserts its input is no longer `merge-into-dataset` into a test that
  asserts the result of a call on that input. Its `differsBy` lists the assertion on the other receiver, e.g.
  `expect:variable:moment/call:format/call:toBe`, and the candidate is `review`. Before, both subjects were
  `call:format`. Only the nearest receiver is kept, and a literal or a constant receiver adds nothing, e.g.
  `Status::Active->label()` keeps `call:label`. Every assertion on a method call gets new tokens:
  `expect(app(Templates::class)->create())` has `expect:function:app/call:create/…` instead of `expect:call:create/…`
  (#86).

## [0.1.4] - 2026-10-24

### Fixed

- An enum case read through `->value` or `->name` as an array key inside a call argument keeps the call path and the
  `key:` prefix, like a literal key. `store([CouponType::FIXED->value => true])` has the tokens
  `in:function:store#0/key:const:CouponType::FIXED->value` and
  `in:function:store#0/const:CouponType::FIXED->value/value:true`. Before, the key had neither the path nor the prefix,
  `const:CouponType::FIXED->value`, and the value under it carried the key as `call:value`, e.g.
  `in:function:store#0/call:value/value:true`. An enum key of an array no call receives also gets the `key:` prefix,
  `key:const:CouponType::FIXED->value`, and the value under it becomes `in:const:CouponType::FIXED->value/value:true`;
  before, they were `const:CouponType::FIXED->value` and `in:call:value/value:true` (#82).
- A key that the covering test passes only to an assertion, such as a key of the array `toEqual` expects, is not
  listed in `coveringDiffersBy` and no longer makes the candidate `review`. A top-level key and a nested key under an
  assertion are treated the same way: `in:expect:function:build/call:toEqual#0/key:value:'type'` and
  `in:expect:function:build/call:toEqual#0/value:'properties'/key:value:'senderMail'` both count as passed to the
  assertion. Before, every such key was listed for a test with an assertion and for a `merge-into-dataset` candidate,
  and a top-level key was listed for a test without an assertion. In the variants case of #71, `coveringDiffersBy`
  then named `in:expect:…/call:toEqual#0/value:'properties'/key:value:'variants'` next to the input key (#79).
- An enum case read through `->value` inside a call argument carries the path of the argument, like any other argument
  value, and its token names the property it reads:
  `$this->post('/import', ['default_type' => CouponType::FIXED->value])` has the token
  `in:call:post#1/value:'default_type'/const:CouponType::FIXED->value` instead of
  `in:value:'default_type'/const:CouponType::FIXED`, and `store(CouponType::FIXED->value)` and
  `store([CouponType::FIXED->value])` have `in:function:store#0/const:CouponType::FIXED->value`. A test that passes the
  enum value is then `merge-into-dataset` against a test that passes a literal, the enum case itself, or its `->name` to
  the same argument. Before, the token had no argument position, so the candidate was `review` against a literal, and
  `->value`, `->name` and the case itself had the same token, so a test that passes `->name` was `delete` against a test
  that passes `->value` (#76).
- A `merge-into-dataset` candidate whose covering test passes an argument at a position where `differsBy` lists no
  value, such as `store(1, 2)` against `store(3)`, is `review`. `coveringDiffersBy` lists the argument tokens, e.g.
  `in:function:store#1/value:2`, and the steps ask whether the code under test behaves differently without one of
  these values. Before, the extra argument could not be told apart from a differing value, so `coveringDiffersBy`
  stayed empty and the steps merged the candidate into a row that still passed the argument (#75).
- An array key carries the path of its array, the same path a literal in the array has, e.g.
  `in:function:store#0/value:'custom_fields'/key:value:'color'` instead of `key:value:'color'`. A key nested in a value
  that `differsBy` already lists then does not count as a key the candidate lacks, because a dataset row replaces the
  whole value: `store(['custom_fields' => []])` against `store(['custom_fields' => ['color' => 'red']])` is
  `merge-into-dataset`. Before, a `key:` token carried no path, so the key sent the candidate to `review`. The same key
  under another call or another argument is now a different token, and a key nested in a call argument is named only
  in the step about array keys (#74).
- A list carries its length: every element of a non-empty array literal without keys counts once in the token
  `value:list-item`, with the path of the list, e.g. `in:function:collect#0/value:list-item`. A test that passes the
  same item several times in one list, such as `collect([$click, $click, $click])`, is then `review` or
  `merge-into-dataset` against a test that passes it once. Before, `differsBy` was empty and the test was `delete`,
  because a variable read again in the same list adds no token. A list that unpacks an array with `...` carries no
  length. The token also appears in `coveringDiffersBy` when the covering test passes a longer list (#72).
- A `merge-into-dataset` candidate whose covering test sets an array key the candidate lacks, such as a key the covering
  dataset row sets through a parameter, is `review`. `coveringDiffersBy` lists the `key:` tokens, and the steps ask
  whether the code under test reads one of these keys. Before, `coveringDiffersBy` stayed empty and the steps merged the
  candidate into a row that still set the key, so the case without the key was lost (#71).
- A call, function call or `new` expression that a test assigns once to a local variable is counted where the test
  first passes the variable on as a call argument or an array value, so it has the same tokens as the same call passed
  inline. Before, `$email = sprintf('email@%s', $domain); notify($email);` listed the literal in `differsBy` against
  `notify(sprintf('email@%s', $domain))`. A first read that does not pass the variable on, or that is in a loop body,
  keeps the tokens without a path (#71).

## [0.1.3] - 2026-10-24

### Changed

- The concurrent groups of a coverage run are balanced by the time of each test file instead of round-robin. Every run
  stores the time of each test file from its JUnit log in `.test-redundancy/durations.json`. The next run puts the
  longest file first and every file into the group with the smallest total; a file without a stored time goes first,
  and without any stored time the files are split round-robin as before. For tests that share no state inside one
  process the report and the baseline stay the same (#54).
- `analyse` without `--across` does not run a test file that declares exactly one test case and no dataset, because
  such a file can never hold a candidate. A file with a dataset (`->with()`, `->repeat()`, `#[DataProvider]`,
  `#[TestWith]`, `@dataProvider`, `@testWith`), a named or shared dataset, or a test case the parser cannot resolve
  still runs. A skipped file counts in `summary.testFiles` and `summary.testCases`, `summary.skippedFiles` counts it,
  and it stays in the baseline without lines, so `verify` still runs it and lists a deleted skipped file in
  `missingTestFiles`. The candidates of every other file stay the same. `--across` and `map` run every file (#56).
- With `pcov`, the coverage run instruments only the `source` directories. `pcov.directory` is the one `source`
  directory, or the deepest directory that holds all of them, and `pcov.exclude` keeps out `vendor/` and what lies
  under that directory outside the `source`. Before, `pcov` instrumented every PHP file under the project root, such
  as the tests, `database/` and `config/`. A `source` directory that does not exist is skipped, and the project root
  stays the `pcov.directory` when none exists. The recorded lines of the `source` stay the same (#55).

### Fixed

- A candidate without an assertion is reported with the action `review` instead of `delete` when its covering test
  arranges more input, such as a call, function, `new` expression or value that the candidate lacks. The tokens are
  listed in `coveringDiffersBy`, and a step asks whether the empty or missing input is a case of its own. An assertion
  and a value passed only to an assertion do not count (#60).
- A dataset row whose value is a closure or an arrow function carries the token `value:closure:<hash>`, a hash of the
  closure source as `nikic/php-parser` prints it. Two rows whose closures have different bodies differ in `differsBy`,
  so such a row is no longer reported with the action `delete` against its sibling row. Two closures that differ only
  in formatting still have the same token (#57).
- A dataset row whose value is a map of literals, such as `['listId' => 1, 'store' => 'shop']`, now carries the
  position of the parameter it binds to and, through it, the argument position of the call it reaches, such as
  `in:function:changedKeys#1/value:'store'/value:'shop'`. The same holds for a map written inline in a call and for a
  map the test assigns once to a local variable and reads, so a local map and the same map inline still have the same
  tokens. A list or map nested in a row list or map binds too. Two rows that swap the same maps between two arguments
  differ in `differsBy`, so such a row is no longer reported with the action `delete` against its sibling row (#58).
- A value that an argument passes on through an array or a nested call now carries every enclosing call and array key
  in the contract fingerprint, such as `in:function:json_encode#0/function:json_encode#0/value:'test'/value:true` for
  `json_encode(json_encode(['test' => true]))`. A dataset row whose value its sibling row passes through one more call
  differs in `differsBy`, so such a row is no longer reported with the action `delete`. An assertion that receives the
  value through another call stays out of the path, so `expect(add(1, 2))` and `$sum = add(1, 2)` keep the same
  tokens. An operand of an operator, a cast or a closure body keeps no call path, so `foo('a' . $suffix)` does not get
  the token of `foo('a')`. A list item keeps the call path only as a direct item of an argument, so `foo([[1]])` does
  not get the token of `foo(1)`, and `foo(['a' => [1]])` (`in:value:'a'/value:1`) does not get the token of
  `foo(['a' => 1])` (#59).
- An assertion now carries its subject in the contract fingerprint: the value passed to `expect()` or `->and()`, or the
  last argument of a PHPUnit `assert*` call that is not a literal or a constant, such as
  `expect:call:create/call:toBeGreaterThan` and `in:expect:call:create/call:toBeGreaterThan#0/value:0`. Two tests that
  make the same assertion on different subjects differ in `differsBy`, so such a test is no longer reported with the
  action `delete`. A variable the test assigns once stands for its value, so `$sum = add(1, 2); expect($sum)` and
  `expect(add(1, 2))` keep the same tokens (#61).

## [0.1.2] - 2026-10-23

### Added

- `unionOnlyLines` in the JSON report and `union only lines` in the text report list the source lines of a candidate
  that the covering test with `differsBy: []` does not run, because only the union of the `coveredBy` tests reaches
  them (#45).

### Fixed

- A candidate is reported with the action `delete` only when one covering test matches its contract (`differsBy: []`)
  and runs every source line the candidate runs. When the matching test runs only some of the lines and a second
  covering test runs the rest, the action is now `review`, and `unionOnlyLines` names the lines the matching test
  misses. Before, such a candidate got `differsBy: []` and the action `delete`, and deleting it left the lines of the
  second test without an assertion (#45).
- A candidate whose covering test sets an array key the candidate does not set, or sets it more times, is reported
  with the action `review` instead of `delete`, and `coveringDiffersBy` names the key (`key:value:'variants'`). A
  missing array key is another input shape, not less of the same data. The steps ask whether the code under test
  reads the key, and say to keep the test when it does. Before, a dataset row without the key got `differsBy: []` and
  the action `delete`. A test such as `add(1, 2)` covered by the dataset row `[1, 2, 3]` is still reported with the
  action `delete`, because positional values carry no `key:` token (#46).
- A candidate whose covering test passes a value to a call that is not an assertion, such as an argument of the code
  under test, and the candidate does not pass it, or passes it fewer times, is reported with the action `review`
  instead of `delete`. `coveringDiffersBy` names the value (`in:call:getByListIdAndLastId#4/value:'email'`), and the
  steps ask whether the code under test behaves differently without it. An element of a list passed straight to a call
  now carries the call and the argument position in the contract fingerprint (`in:function:store#0/value:'a'`), so a
  list without an element is told apart from the full list. A value the covering test passes only to an assertion,
  such as `toBe`, `assert*` or `expect*`, keeps the action `delete`, so a test such as `add(1, 2)` covered by the
  dataset row `[1, 2, 3]` is still reported with the action `delete` (#47).
- A list of literals that reaches the code under test through a local variable the test assigns once, or through a
  dataset row, now carries the call path its elements carry when the list is written inline in the call, such as
  `in:call:getByListIdAndLastId#4/value:'email'`. A candidate whose list lacks an element the covering test passes in
  the same way is reported with the action `review`, and `coveringDiffersBy` names the element. Before, both forms got
  `differsBy: []` and the action `delete` (#51).

## [0.1.1] - 2026-10-23

### Added

- `coveringDiffersBy` in the JSON report and `covering differs by` in the text report list the calls, functions and
  `new` expressions of the covering test that made the action `review` although `differsBy` holds only data, for
  example `call:forget`. The `review` steps name them (#27).

### Fixed

- A literal, constant or empty array passed straight to a call or a `new` expression now carries the call and the
  argument position in the contract fingerprint (`in:function:store#0/value:true`), or the argument name for a named
  argument. A literal, constant or empty array of a dataset row is counted where the test reads the parameter at its
  position, and so is a literal that the test assigns once to a local variable. Two dataset rows, or two calls, with the
  same literals at swapped positions, such as `[false, true]` and `[true, false]`, are reported with a non-empty
  `differsBy` instead of `differsBy: []` and the action `delete`. A test such as `add(1, 2)` covered by the dataset row
  `[1, 2, 3]` of `add($first, $second)`, or a test that passes the literal through a local variable, is still reported
  with the action `delete`. A dataset row value such as `new Contact()` is counted once, however many times the test
  reads it (#37).
- A call, function call or `new` expression in the body of a `foreach`, `for`, `while` or `do` loop now carries a
  `loop:` prefix in the contract fingerprint (`loop:call:Batch::import`), because the fingerprint cannot count how many
  times the loop runs. A test that makes the call in a loop against one that makes it once is reported with the action
  `review` instead of `merge-into-dataset` (#33). A test that makes the call once, covered by a test that makes it in a
  loop, is reported with the action `review` instead of `delete`.
- `verify` no longer lists a line in `lostLines` and says to restore a test when no covering test file changed. `analyse`
  stores a hash of each analysed test file in the baseline. A lost line whose covering test files are all unchanged is
  reported in the new `unstableLines`, with an instruction not to restore a test, and `verify` exits with `0`. A baseline
  written by an earlier version reports every lost line as before.
- A call made through Pest's negation `->not` or `->not()` now carries a `not:` prefix in the contract fingerprint
  (`not:call:toBeEmpty`), so a test that asserts the opposite result is reported with a non-empty `differsBy`
  and the action `review` instead of `delete` (#10).
- `verify` reports a lost line in a source file that changed since `analyse` in `lostLines`, not in `unstableLines`.
  `analyse` stores a hash of each covered source file in the baseline. A baseline written before this change has no
  source hashes, so `verify` reports every lost line of it in `lostLines`.
- An array key now carries a `key:` prefix in the contract fingerprint (`key:value:'x'`),
  so a dataset row whose input equals only an array key of the covering row is reported with `differsBy: ["value:'x'"]`
  instead of `differsBy: []` and the action `delete` (#11).
- A candidate whose covering test makes a call, function call or `new` expression the candidate lacks is reported
  with the action `review` instead of `merge-into-dataset`. `merge-into-dataset` now requires that the two tests differ
  only in data in both directions, so a dataset can express them as rows of one test (#12).
- `verify` reports a lost line in `lostLines`, not in `unstableLines`, when a test support file changed since `analyse`:
  a Pest dataset, `tests/Pest.php`, a base test case, a trait or a fixture. `analyse` stores a digest of these files in
  the baseline. A baseline written before this change has no digest, so `verify` reports every lost line of it in
  `lostLines` (#20).
- `differsBy` is the smallest difference against one covering test, not against the union of all covering tests.
  A candidate whose values each appear in some covering test, but never together in one, is reported with the action
  `review` instead of `delete` (#15).
- An empty array literal `[]` now carries the token `value:[]` in the contract fingerprint, so a test or dataset row
  that differs from its covering test only by passing `[]` is reported with `differsBy: ["value:[]"]` instead of
  `differsBy: []` and the action `delete` (#16).
- The contract fingerprint counts each token instead of storing it once. A candidate whose covering test makes a call,
  function call or `new` expression more or fewer times than the candidate, for example creates two records where the
  candidate creates one, is reported with the action `review` instead of `merge-into-dataset`. A token the candidate
  uses more times than the covering test appears in `differsBy`, so a test that differs only by repeating a value is
  no longer reported as `delete`. The count is the number of places the token appears in the test source, so a call
  inside a loop body counts once (#17).
- A Pest assertion written as a property, without parentheses (`expect($x)->toBeEmpty`, `expect($x)->not->toBeEmpty`),
  now carries the same token as its call form (`call:toBeEmpty`, `not:call:toBeEmpty`) in the contract fingerprint.
  Only a property fetch on an `expect()` chain whose name is a method of Pest's `Expectation` is collected; a plain
  object property and a higher-order property such as `expect($user)->name` carry no token (#21).
- A boolean, string, number or constant used as the value of an array key now carries the path of its keys in the
  contract fingerprint (`in:value:'enabled'/value:false`). A dataset row that passes the same literal without that key,
  or under another key, is reported with a non-empty `differsBy` and the action `review-dataset-row` or `review`
  instead of `differsBy: []` and the action `delete` (#25).
- An empty array literal `[]` used as the value of an array key now carries the path of its keys in the contract
  fingerprint (`in:value:'tags'/value:[]`), like the other literals since #25. A dataset row whose empty array the
  covering row has only under an unrelated key is reported with a non-empty `differsBy` and the action
  `review-dataset-row` or `review` instead of `differsBy: []` and the action `delete` (#36).

## [0.1] - 2026-10-22

### Added

- `vendor/bin/test-redundancy [paths]` — finds PHPUnit and Pest test cases whose covered lines other test cases
  already cover, from one run with per-test coverage. A folder runs in parallel.
- A logo: one coverage circle with a check mark in a frame, also used in the social preview.
- JSON output for AI agents with an `action` per candidate (`delete`, `merge-into-dataset`, `review-dataset-row`,
  `review`), the smallest covering set, and what the candidate asserts beyond it. `--format=text` for people.
- `map` and `--across` — a per-test coverage map of the whole suite, to compare tests across files.
- `test-redundancy.json` for source paths, ignored sources, environment, processes, map path and runner.
- Support for PHP 8.4–8.5, Pest 3–5 and PHPUnit 10–13.
- `testsWithoutSourceLines` and `summary.staleMap` in the JSON report.
- `verify` — fails and lists every source line the last `analyse` covered that no test covers any more.
- `steps` per candidate and a `workflow` for AI agents; compact JSON by default, `--pretty` to indent it.
- `--processes` for `analyse` and `map`; several paths run as concurrent groups, each with its own `TEST_TOKEN`.
- Pest tests in a namespace, inside `describe()` blocks and with shared `dataset()` rows get a contract fingerprint.
- `pekral/ai-olympus` as a development dependency, with its Claude Code and Codex rules, skills and agents.

### Changed

- The Composer keywords name Pest, paratest, code and test coverage, duplicate tests and AI agents, so Packagist search
  finds the package.
- The package requires PHP 8.4 or newer; the quality checks run on PHP 8.4 and 8.5.
- The tests run only in parallel: `processes` must be at least 2, PHPUnit needs `paratest`, and the one `env` map
  replaces `env` and `parallelEnv`.

### Fixed

- Parallel workers get the coverage settings through `--passthru-php` and the project configuration through
  `--configuration`; before, a worker that guessed another `pcov.directory` recorded no coverage.

[Unreleased]: https://github.com/pekral/test-redundancy/compare/0.3.0...HEAD
[0.3.0]: https://github.com/pekral/test-redundancy/compare/0.2.6...0.3.0
[0.2.6]: https://github.com/pekral/test-redundancy/compare/0.2.5...0.2.6
[0.2.5]: https://github.com/pekral/test-redundancy/compare/0.2.4...0.2.5
[0.2.4]: https://github.com/pekral/test-redundancy/compare/0.2.3...0.2.4
[0.2.3]: https://github.com/pekral/test-redundancy/compare/0.2.2...0.2.3
[0.2.2]: https://github.com/pekral/test-redundancy/compare/0.2.1...0.2.2
[0.2.1]: https://github.com/pekral/test-redundancy/compare/0.2.0...0.2.1
[0.2.0]: https://github.com/pekral/test-redundancy/compare/0.1.10...0.2.0
[0.1.10]: https://github.com/pekral/test-redundancy/compare/0.1.9...0.1.10
[0.1.9]: https://github.com/pekral/test-redundancy/compare/0.1.8...0.1.9
[0.1.8]: https://github.com/pekral/test-redundancy/compare/0.1.7...0.1.8
[0.1.7]: https://github.com/pekral/test-redundancy/compare/0.1.6...0.1.7
[0.1.6]: https://github.com/pekral/test-redundancy/compare/0.1.5...0.1.6
[0.1.5]: https://github.com/pekral/test-redundancy/compare/0.1.4...0.1.5
[0.1.4]: https://github.com/pekral/test-redundancy/compare/0.1.3...0.1.4
[0.1.3]: https://github.com/pekral/test-redundancy/compare/0.1.2...0.1.3
[0.1.2]: https://github.com/pekral/test-redundancy/compare/0.1.1...0.1.2
[0.1.1]: https://github.com/pekral/test-redundancy/compare/0.1...0.1.1
[0.1]: https://github.com/pekral/test-redundancy/releases/tag/0.1
