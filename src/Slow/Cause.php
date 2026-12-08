<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Slow;

enum Cause: string
{

    case StorageReset = 'storage-reset';
    case Network = 'network';
    case RealWait = 'real-wait';
    case HeavySetup = 'heavy-setup';
    case SingleRecordWrites = 'single-record-writes';
    case ExternalResource = 'external-resource';
    case RedundantTest = 'redundant-test';
    case Unclassified = 'unclassified';

    public function fix(): string
    {
        return match ($this) {
            self::StorageReset => 'Keep the isolation and make the reset cheaper: migrate once per run and wrap each test in a '
                . 'transaction (RefreshDatabase), or truncate only the tables the test writes (DatabaseTruncation). '
                . 'Do not change an assertion.',
            self::Network => 'Replace the real call with a fake at the boundary, such as Http::fake(), an injected client, '
                . 'or an injected resolver or socket double, so the test asserts the same result without the round trip. '
                . 'Do not change an assertion.',
            self::RealWait => 'Replace the wait with a controlled clock: freeze or advance the time with the test clock '
                . '(Carbon::setTestNow(), travel(), Sleep::fake() or an injected clock) and let the polled condition succeed at once. '
                . 'Do not change an assertion.',
            self::HeavySetup => 'Build the shared object graph once, in setUpBeforeClass() or beforeAll(), '
                . 'and give each test only the part it changes. Do not share state that a test mutates. Do not change an assertion.',
            self::SingleRecordWrites => 'Write the records in one batch: one multi-row insert() or upsert() instead of one write '
                . 'for each pass of the loop, with the same stored data. Do not change an assertion.',
            self::ExternalResource => 'Create the resource once per run, in setUpBeforeClass(), beforeAll() or the test bootstrap, '
                . 'and reset only its content between tests. Do not change an assertion.',
            self::RedundantTest => 'Follow the steps of the redundancy analysis in "redundancy". '
                . 'Delete the test only when its action is "delete".',
            self::Unclassified => 'No fix is proposed: the tool cannot prove the cause. Settle it with the step in "confirmWith".',
        };
    }

    public function confirmWith(): string
    {
        return match ($this) {
            self::StorageReset => 'Run the test alone under a profiler (Xdebug profiler or SPX). '
                . 'The migration or reset call must hold most of the time.',
            self::Network => 'Run the test alone with the network cut, such as a sandbox without network. '
                . 'The test must fail at once or run fast when the call is the cost.',
            self::RealWait => 'Run the test alone and compare its time with the waits named in the evidence. '
                . 'The waits must add up to most of the time.',
            self::HeavySetup => 'Time the hook alone, with a timer around it or a profiler on one test of the file. '
                . 'The hook must hold the time that every test of the file shares.',
            self::SingleRecordWrites => 'Count the queries of the test with the query log and time the loop. '
                . 'The writes must hold most of the time.',
            self::ExternalResource => 'Time the creation of the resource in the hook alone. '
                . 'It must hold the time that every test of the file shares.',
            self::RedundantTest => 'Run vendor/bin/test-redundancy verify after the change. Every covered line must stay covered.',
            self::Unclassified => 'Run the test alone under a profiler (Xdebug profiler or SPX), '
                . 'time the hook apart from the body, and read the slowest call.',
        };
    }

    public function needsSharedCost(): bool
    {
        return $this === self::HeavySetup || $this === self::ExternalResource;
    }

}
