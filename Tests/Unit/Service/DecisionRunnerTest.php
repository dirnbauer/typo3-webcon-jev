<?php

declare(strict_types=1);

namespace Webconsulting\WebconJev\Tests\Unit\Service;

use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use Webconsulting\WebconJev\Client\Dto\Answer;
use Webconsulting\WebconJev\Client\Dto\DecisionResult;
use Webconsulting\WebconJev\Client\Dto\QuestionType;
use Webconsulting\WebconJev\Client\Dto\Usage;
use Webconsulting\WebconJev\Client\JevClientInterface;
use Webconsulting\WebconJev\Domain\Model\Criterion;
use Webconsulting\WebconJev\Domain\Model\Decision;
use Webconsulting\WebconJev\Domain\Model\DecisionQuestion;
use Webconsulting\WebconJev\Exception\RateLimitException;
use Webconsulting\WebconJev\Service\DecisionRunner;
use Webconsulting\WebconJev\Service\RunLogger;
use Webconsulting\WebconJev\Service\StateBuilder;
use Webconsulting\WebconJev\Tests\Double\ArrayCache;
use Webconsulting\WebconJev\Tests\Double\FakeJevClient;
use Webconsulting\WebconJev\Tests\Double\TestSettings;

/**
 * Nothing here ever throws at a form. Every way a call can fail becomes a fallback carrying the
 * decision's default — and the cache and the budget guard both sit in front of the call.
 */
final class DecisionRunnerTest extends TestCase
{
    #[Test]
    public function aWorkingClientProducesAnOutcomeAndCachesIt(): void
    {
        $client = new FakeJevClient(self::answered('sales'));
        $cache = new ArrayCache();
        $runner = self::runner($client, $cache, cacheLifetime: 300);

        $first = $runner->run(self::decision(), ['field' => ['message' => 'Buy']]);
        $second = $runner->run(self::decision(), ['field' => ['message' => 'Buy']]);

        self::assertSame('sales', $first->answer('department')?->choice);
        self::assertFalse($first->result->fromCache);
        self::assertTrue($second->result->fromCache, 'the identical question reuses its answer');
        self::assertSame(1, $client->calls, 'the API was asked once');
    }

    #[Test]
    public function aDifferentStateIsADifferentQuestion(): void
    {
        $client = new FakeJevClient(self::answered('sales'));
        $runner = self::runner($client, new ArrayCache(), cacheLifetime: 300);

        $runner->run(self::decision(), ['field' => ['message' => 'Buy']]);
        $runner->run(self::decision(), ['field' => ['message' => 'Broken']]);

        self::assertSame(2, $client->calls);
    }

    #[Test]
    public function aCacheLifetimeOfZeroNeverReads(): void
    {
        $client = new FakeJevClient(self::answered('sales'));
        $runner = self::runner($client, new ArrayCache(), cacheLifetime: 0);

        $runner->run(self::decision(), ['field' => ['message' => 'Buy']]);
        $runner->run(self::decision(), ['field' => ['message' => 'Buy']]);

        self::assertSame(2, $client->calls);
    }

    #[Test]
    public function aClientFailureBecomesAFallbackNotAnException(): void
    {
        $client = new FakeJevClient(new RateLimitException('Jev is rate limiting'));
        $outcome = self::runner($client, new ArrayCache())->run(self::decision(), ['field' => ['message' => 'x']]);

        self::assertTrue($outcome->isFallback());
        self::assertSame('Jev is rate limiting', $outcome->result->fallbackReason);
        self::assertSame('office@example.com', $outcome->outcomeFor('department'));
    }

    #[Test]
    public function aFallbackIsNeverCached(): void
    {
        $client = new FakeJevClient(new RateLimitException('busy'));
        $cache = new ArrayCache();
        self::runner($client, $cache, cacheLifetime: 300)->run(self::decision(), ['field' => ['message' => 'x']]);

        self::assertSame([], array_filter(array_keys($cache->entries), static fn(string $k): bool => !str_starts_with($k, 'rate_')));
    }

    #[Test]
    public function anUnconfiguredClientFallsBackWithoutBeingAsked(): void
    {
        $client = new FakeJevClient(self::answered('sales'), configured: false);
        $outcome = self::runner($client, new ArrayCache())->run(self::decision(), ['field' => ['message' => 'x']]);

        self::assertTrue($outcome->isFallback());
        self::assertSame('no API token is configured', $outcome->result->fallbackReason);
        self::assertSame(0, $client->calls);
    }

    #[Test]
    public function aDisabledExtensionFallsBackWithoutBeingAsked(): void
    {
        $client = new FakeJevClient(self::answered('sales'));
        $outcome = self::runner($client, new ArrayCache(), enabled: false)->run(self::decision(), ['field' => []]);

        self::assertTrue($outcome->isFallback());
        self::assertSame(0, $client->calls);
    }

    #[Test]
    public function aDecisionWithoutQuestionsFallsBackWithoutBeingAsked(): void
    {
        $client = new FakeJevClient(self::answered('sales'));
        $empty = new Decision(2, 'empty', 'Empty', '', '', '', 0.6, -1, 'office@example.com', []);
        $outcome = self::runner($client, new ArrayCache())->run($empty, ['field' => []]);

        self::assertTrue($outcome->isFallback());
        self::assertSame(0, $client->calls);
    }

    #[Test]
    public function aQuestionTheApiWouldRefuseFallsBackInsteadOfThrowing(): void
    {
        // A choice left with one option — possible after an edit in the record editor, which does
        // not know the API's rules. It used to throw straight through the powermail integrations.
        $client = new FakeJevClient(self::answered('sales'));
        $lonely = new Decision(3, 'lonely', 'Lonely', '', '', '', 0.6, -1, 'office@example.com', [
            new DecisionQuestion(1, 'department', QuestionType::Choice, 'Which?', [new Criterion(1, 'sales', 'Buying')]),
        ]);

        $outcome = self::runner($client, new ArrayCache())->run($lonely, ['field' => ['message' => 'x']]);

        self::assertTrue($outcome->isFallback());
        self::assertStringContainsString('at least two options', (string)$outcome->result->fallbackReason);
        self::assertSame('office@example.com', $outcome->outcomeFor('department'));
        self::assertSame(0, $client->calls);
    }

    #[Test]
    public function theBudgetGuardStopsCallsBeyondTheLimit(): void
    {
        $client = new FakeJevClient(self::answered('sales'));
        $runner = self::runner($client, new ArrayCache(), cacheLifetime: 0, maxCallsPerMinute: 2);

        $runner->run(self::decision(), ['field' => ['message' => 'a']]);
        $runner->run(self::decision(), ['field' => ['message' => 'b']]);
        $third = $runner->run(self::decision(), ['field' => ['message' => 'c']]);

        self::assertSame(2, $client->calls);
        self::assertTrue($third->isFallback());
        self::assertStringContainsString('budget guard', (string)$third->result->fallbackReason);
    }

    #[Test]
    public function aDecisionBuiltInCodeIsAnsweredCachedAndMappedLikeAStoredOne(): void
    {
        $client = new FakeJevClient(self::answered('sales'));
        $runner = self::runner($client, new ArrayCache(), cacheLifetime: 300);

        $first = $runner->run(self::builtInCode(), ['part' => 'We would like to buy'], 'my_extension_import');
        $second = $runner->run(self::builtInCode(), ['part' => 'We would like to buy'], 'my_extension_import');

        self::assertFalse($first->isFallback());
        self::assertSame(0, $first->decision->uid);
        self::assertSame('sales@example.com', $first->outcomeFor('department'), 'the option\'s outcome value');
        self::assertSame(['part' => 'We would like to buy'], $client->lastState);
        self::assertSame(['department'], array_keys($client->lastQuestions));
        self::assertTrue($second->result->fromCache, 'the identical question reuses its answer');
        self::assertSame(1, $client->calls);
    }

    #[Test]
    public function aDecisionBuiltInCodeFallsBackForEveryReasonAStoredOneDoes(): void
    {
        $context = ['part' => 'We would like to buy'];
        $outcomes = [
            'switched off' => self::runner(new FakeJevClient(self::answered('sales')), new ArrayCache(), enabled: false)
                ->run(self::builtInCode(), $context),
            'no token' => self::runner(new FakeJevClient(self::answered('sales'), configured: false), new ArrayCache())
                ->run(self::builtInCode(), $context),
            'client failure' => self::runner(new FakeJevClient(new RateLimitException('busy')), new ArrayCache())
                ->run(self::builtInCode(), $context),
        ];
        $budgeted = self::runner(new FakeJevClient(self::answered('sales')), new ArrayCache(), maxCallsPerMinute: 1);
        $budgeted->run(self::builtInCode(), ['part' => 'first']);
        $outcomes['budget spent'] = $budgeted->run(self::builtInCode(), ['part' => 'second']);

        foreach ($outcomes as $reason => $outcome) {
            self::assertTrue($outcome->isFallback(), $reason);
            self::assertSame('office@example.com', $outcome->outcomeFor('department'), $reason);
        }
    }

    #[Test]
    public function anotherModelIsAnotherQuestion(): void
    {
        $client = new FakeJevClient(self::answered('sales'));
        $runner = self::runner($client, new ArrayCache(), cacheLifetime: 300);
        $decision = self::decision();

        $runner->run($decision, ['field' => ['message' => 'Buy']]);
        $runner->run(new Decision(1, 'routing', 'Routing', '', '', 'jev-large', 0.6, Decision::CACHE_LIFETIME_INHERIT, 'office@example.com', $decision->questions), ['field' => ['message' => 'Buy']]);

        self::assertSame(2, $client->calls, 'an answer one model gave is not reused for another');
    }

    #[Test]
    public function changingConfiguredDefaultModelDoesNotReuseStaleCache(): void
    {
        $cache = new ArrayCache();
        $firstClient = new FakeJevClient(self::answered('sales'));
        $secondClient = new FakeJevClient(self::answered('support'));
        $decision = self::decision();

        $firstRunner = self::runner($firstClient, $cache, cacheLifetime: 300, model: 'jev-alpha');
        $secondRunner = self::runner($secondClient, $cache, cacheLifetime: 300, model: 'jev-beta');

        $first = $firstRunner->run($decision, ['field' => ['message' => 'Buy']]);
        $second = $secondRunner->run($decision, ['field' => ['message' => 'Buy']]);

        self::assertSame(1, $firstClient->calls);
        self::assertSame('jev-alpha', $firstClient->lastModel);
        self::assertSame(1, $secondClient->calls);
        self::assertSame('jev-beta', $secondClient->lastModel);
        self::assertFalse($second->result->fromCache);
        self::assertSame('sales', $first->answer('department')?->choice);
        self::assertSame('support', $second->answer('department')?->choice);
    }

    #[Test]
    public function malformedUtf8InputFallsBackInsteadOfCrashing(): void
    {
        $client = new FakeJevClient(self::answered('sales'));
        $runner = self::runner($client, new ArrayCache(), cacheLifetime: 300);

        $outcome = $runner->run(self::decision(), ['field' => ['message' => "\xB1\x31"]]);

        self::assertTrue($outcome->isFallback());
        self::assertSame('office@example.com', $outcome->outcomeFor('department'));
        self::assertSame(0, $client->calls);
    }

    private static function runner(
        JevClientInterface $client,
        FrontendInterface $cache,
        int $cacheLifetime = 0,
        int $maxCallsPerMinute = 0,
        bool $enabled = true,
        string $model = 'jev-latest',
    ): DecisionRunner {
        $settings = TestSettings::with([
            'cacheLifetime' => (string)$cacheLifetime,
            'maxCallsPerMinute' => (string)$maxCallsPerMinute,
            'enabled' => $enabled ? '1' : '0',
            'logRuns' => '0',
            'model' => $model,
        ]);

        // With logRuns off the logger never touches the pool, so a mock that must not be called
        // is the honest dependency.
        $pool = self::createMockPool();

        return new DecisionRunner(
            $client,
            new StateBuilder(),
            new RunLogger($pool, $settings, new NullLogger()),
            $settings,
            $cache,
            new NullLogger(),
        );
    }

    private static function createMockPool(): ConnectionPool
    {
        return new class extends ConnectionPool {
            public function getConnectionForTable(string $tableName): never
            {
                throw new LogicException('The run log must not be written when logRuns is off.');
            }
        };
    }

    private static function decision(): Decision
    {
        $question = new DecisionQuestion(1, 'department', QuestionType::Choice, 'Which?', [
            new Criterion(1, 'sales', 'Buying', 'sales@example.com'),
            new Criterion(2, 'support', 'Broken', 'support@example.com'),
        ]);

        return new Decision(1, 'routing', 'Routing', '', '', '', 0.6, Decision::CACHE_LIFETIME_INHERIT, 'office@example.com', [$question]);
    }

    /**
     * A decision an integration builds for the occasion: nothing stored, so every uid is 0.
     */
    private static function builtInCode(): Decision
    {
        $question = new DecisionQuestion(0, 'department', QuestionType::Choice, 'Which department should answer this part?', [
            new Criterion(0, 'sales', 'Buying', 'sales@example.com'),
            new Criterion(0, 'support', 'Broken', 'support@example.com'),
        ]);

        return new Decision(0, 'my_extension.department', 'Department', '', '', '', 0.6, Decision::CACHE_LIFETIME_INHERIT, 'office@example.com', [$question]);
    }

    private static function answered(string $choice): DecisionResult
    {
        return new DecisionResult(
            ['department' => Answer::fromResponse('department', QuestionType::Choice, ['choice' => $choice, 'confidence' => 0.9])],
            'jev-test',
            new Usage(100),
            durationMs: 12.0,
        );
    }
}
