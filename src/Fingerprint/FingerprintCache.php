<?php

declare(strict_types = 1);

namespace Pekral\TestRedundancy\Fingerprint;

use Pekral\TestRedundancy\Support\TestKey;

final class FingerprintCache
{

    /** @var array<string, \Pekral\TestRedundancy\Fingerprint\FileFingerprints> */
    private array $byFile = [];

    private ?ClassDeclarations $declarations = null;

    public function __construct(private readonly string $projectRoot)
    {
    }

    /**
     * @param list<string> $coveringTestKeys
     * @return list<string>|null
     */
    public function difference(string $testKey, array $coveringTestKeys): ?array
    {
        $tokens = $this->tokens($testKey, $coveringTestKeys);

        if ($tokens === null) {
            return null;
        }

        $smallest = null;

        foreach ($tokens['covering'] as $covering) {
            $exceeding = OrderTokens::withoutImplied(
                $this->exceeding($tokens['own'], $covering),
                $covering,
                $this->exceeding($covering, $tokens['own']),
            );
            $difference = NonLiteralArguments::withoutImplied($exceeding, $exceeding);

            if ($smallest === null || count($difference) < count($smallest)) {
                $smallest = $difference;
            }
        }

        return $smallest ?? array_values(array_filter(
            array_keys($tokens['own']),
            static fn (string $token): bool => !TokenCollector::isReadToken($token),
        ));
    }

    /**
     * @param list<string> $coveringTestKeys
     * @return list<string>|null
     */
    public function coveringDifference(string $testKey, array $coveringTestKeys): ?array
    {
        $tokens = $this->tokens($testKey, $coveringTestKeys);

        if ($tokens === null) {
            return null;
        }

        $covering = TokenCollector::sum(...$tokens['covering']);
        $exceeding = array_values(array_filter(
            $this->exceeding($covering, $tokens['own']),
            static fn (string $token): bool => !OrderTokens::isToken($token),
        ));
        $onlyAssertionsRead = array_filter(
            $exceeding,
            fn (string $token): bool => $this->isOnlyRead($covering, $tokens['own'], $token),
        );

        $arranged = array_values(array_diff($exceeding, $onlyAssertionsRead));

        return array_map(
            static fn (string $token): string => in_array($token, $onlyAssertionsRead, strict: true)
                ? TokenCollector::readToken($token)
                : $token,
            NonLiteralArguments::withoutImplied($this->withoutReadPositions($exceeding, $onlyAssertionsRead), $arranged),
        );
    }

    /**
     * @param list<string> $coveringTestKeys
     * @return list<string>
     */
    public function omittedArguments(string $testKey, array $coveringTestKeys): array
    {
        $tokens = $this->tokens($testKey, $coveringTestKeys);
        $covering = array_keys(TokenCollector::sum(...array_map($this->withoutTestLevelCalls(...), $tokens['covering'] ?? [])));
        $isOmitted = static fn (?string $position): bool => $position !== null
            && NonLiteralArguments::isCallOfPositionMadeBy($position, $covering)
            && !NonLiteralArguments::isPositionFilledBy($position, $covering);

        return array_values(array_filter(
            array_keys($tokens['own'] ?? []),
            static fn (string $token): bool => $isOmitted(NonLiteralArguments::argumentPositionOf($token)),
        ));
    }

    /**
     * @param list<string> $coveringTestKeys
     */
    public function hasUnresolvedDatasetRow(string $testKey, array $coveringTestKeys): bool
    {
        $unparsed = array_filter([$testKey, ...$coveringTestKeys], fn (string $key): bool => $this->of($key) === null);

        return $unparsed !== [] && array_all($unparsed, $this->isUnresolvedDatasetRow(...));
    }

    public function sharedDataset(string $testKey): ?SharedDataset
    {
        return $this->fileOf($testKey)?->sharedDatasets[TestKey::withoutDatasetRow(TestKey::testCase($testKey))] ?? null;
    }

    /**
     * @param list<string> $coveringTestKeys
     */
    public function datasetParameters(string $testKey, array $coveringTestKeys): ?DatasetParameters
    {
        $parameters = count($coveringTestKeys) === 1
            ? $this->fileOf($coveringTestKeys[0])?->datasetParameters[TestKey::testCase($coveringTestKeys[0])] ?? null
            : null;

        return $parameters?->forCandidate(array_keys($this->of($testKey) ?? []));
    }

    /**
     * @param list<string> $coveringTestKeys
     * @return list<string>
     */
    public function rejectionsTheCoveringTestsLack(string $testKey, array $coveringTestKeys): array
    {
        $tokens = $this->tokens($testKey, $coveringTestKeys);

        if ($tokens === null || array_any(
            $tokens['covering'],
            static fn (array $covering): bool => RejectionAssertion::tokensOf(array_keys($covering)) !== [],
        )
        ) {
            return [];
        }

        return RejectionAssertion::tokensOf(array_keys($tokens['own']));
    }

    public function assertsNothing(string $testKey): bool
    {
        $tokens = array_keys($this->of($testKey) ?? []);

        return PestFingerprints::expectedExceptionTokens($tokens) === []
            && array_filter($tokens, TokenCollector::isAssertionToken(...)) === [];
    }

    /**
     * @param list<string> $coveringTestKeys
     * @return array{own: array<string, int>, covering: list<array<string, int>>}|null
     */
    private function tokens(string $testKey, array $coveringTestKeys): ?array
    {
        $own = $this->of($testKey);

        if ($own === null) {
            return null;
        }

        $coveringTokens = [];

        foreach ($coveringTestKeys as $coveringTestKey) {
            $tokens = $this->of($coveringTestKey);

            if ($tokens === null) {
                return null;
            }

            $coveringTokens[] = $tokens;
        }

        return ['own' => $own, 'covering' => $coveringTokens];
    }

    /**
     * @param array<string, int> $tokens
     * @param array<string, int> $other
     * @return list<string>
     */
    private function exceeding(array $tokens, array $other): array
    {
        return array_keys(array_filter(
            $tokens,
            static fn (int $count, string $token): bool => !TokenCollector::isReadToken($token) && $count > ($other[$token] ?? 0),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * @param list<string> $exceeding
     * @param array<int, string> $onlyAssertionsRead
     * @return list<string>
     */
    private function withoutReadPositions(array $exceeding, array $onlyAssertionsRead): array
    {
        return array_values(array_filter(
            $exceeding,
            static fn (string $token): bool => !NonLiteralArguments::isToken($token)
                || !in_array($token, $onlyAssertionsRead, strict: true),
        ));
    }

    /**
     * @param array<string, int> $covering
     * @param array<string, int> $own
     */
    private function isOnlyRead(array $covering, array $own, string $token): bool
    {
        $call = NonLiteralArguments::callOf($token);

        return ($call === null || array_any(
            NonLiteralArguments::madeAs($call),
            static fn (string $made): bool => ($covering[$made] ?? 0) > ($own[$made] ?? 0),
        )) && $this->arranged($covering, $token) <= $this->arranged($own, $token);
    }

    /**
     * @param array<string, int> $counts
     */
    private function arranged(array $counts, string $token): int
    {
        return ($counts[$token] ?? 0) - ($counts[TokenCollector::readToken($token)] ?? 0);
    }

    private function isUnresolvedDatasetRow(string $testKey): bool
    {
        $test = TestKey::withoutDatasetRow(TestKey::testCase($testKey));

        return TestKey::isDatasetRow($testKey) && $this->of($testKey) === null && array_any(
            array_keys($this->fileOf($testKey)->fingerprints ?? []),
            static fn (string $testCase): bool => TestKey::withoutDatasetRow($testCase) === $test,
        );
    }

    /**
     * @return array<string, int>|null
     */
    private function of(string $testKey): ?array
    {
        return $this->fileOf($testKey)?->fingerprints[TestKey::testCase($testKey)] ?? null;
    }

    private function fileOf(string $testKey): ?FileFingerprints
    {
        $file = TestKey::file($testKey);
        $path = $this->projectRoot . DIRECTORY_SEPARATOR . $file;

        if (!is_file($path)) {
            return null;
        }

        $this->declarations ??= ClassDeclarations::forProject($this->projectRoot);

        return $this->byFile[$file] ??= ContractFingerprints::analyse($path, $this->declarations);
    }

    /**
     * @param array<string, int> $tokens
     * @return array<string, int>
     */
    private function withoutTestLevelCalls(array $tokens): array
    {
        $arguments = array_filter(
            array_keys($tokens),
            static fn (string $token): bool => str_contains($token, '#')
                && (PestFingerprints::isExpectedExceptionToken($token) || PestFingerprints::isTestModifierToken($token)),
        );

        foreach (array_unique(array_map(static fn (string $argument): string => explode('#', $argument, 2)[0], $arguments)) as $call) {
            $tokens[$call] = ($tokens[$call] ?? 0) - 1;
        }

        return array_filter(array_diff_key($tokens, array_flip($arguments)), static fn (int $count): bool => $count > 0);
    }

}
