<?php

declare(strict_types=1);

namespace Webconsulting\WebconJev\Tests\Unit\Service;

use JsonException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use Webconsulting\WebconJev\Client\Dto\Answer;
use Webconsulting\WebconJev\Client\Dto\DecisionResult;
use Webconsulting\WebconJev\Client\Dto\QuestionType;
use Webconsulting\WebconJev\Client\Dto\Usage;
use Webconsulting\WebconJev\Domain\Model\Decision;
use Webconsulting\WebconJev\Service\RunLogger;
use Webconsulting\WebconJev\Tests\Double\TestSettings;

final class RunLoggerTest extends TestCase
{
    #[Test]
    public function databaseInsertionFailureIsCaughtAndLoggedWithoutRawExceptionMessage(): void
    {
        $connection = self::createStub(Connection::class);
        $connection->method('insert')->willThrowException(
            new RuntimeException('SQLSTATE[22001]: rejected row containing PII alice@example.org', 22001),
        );

        $pool = self::createStub(ConnectionPool::class);
        $pool->method('getConnectionForTable')->willReturn($connection);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Could not record Jev run log entry.',
                self::callback(static function (array $context): bool {
                    $serialized = json_encode($context, JSON_THROW_ON_ERROR);

                    return $context === [
                        'decision' => 'routing',
                        'context' => RunLogger::CONTEXT_FINISHER,
                        'exception' => RuntimeException::class,
                        'code' => 22001,
                    ]
                        && !str_contains($serialized, 'alice@example.org')
                        && !str_contains($serialized, 'SQLSTATE');
                }),
            );

        $runLogger = new RunLogger($pool, TestSettings::with(['logRuns' => '1']), $logger);
        $runLogger->log(self::decision(), DecisionResult::fallback('busy'), RunLogger::CONTEXT_FINISHER);
    }

    #[Test]
    public function jsonSerializationFailureIsCaughtAndLoggedWithSafeMetadataOnly(): void
    {
        $pool = $this->createMock(ConnectionPool::class);
        $pool->expects($this->never())->method('getConnectionForTable');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Could not record Jev run log entry.',
                self::callback(static fn(array $context): bool => $context === [
                    'decision' => 'routing',
                    'context' => RunLogger::CONTEXT_FINISHER,
                    'exception' => JsonException::class,
                    'code' => JSON_ERROR_INF_OR_NAN,
                ]),
            );

        $badAnswer = Answer::fromResponse('score', QuestionType::Score, ['score' => INF, 'confidence' => 0.5]);
        $result = new DecisionResult(['score' => $badAnswer], 'jev-test', new Usage());

        $runLogger = new RunLogger($pool, TestSettings::with(['logRuns' => '1']), $logger);
        $runLogger->log(self::decision(), $result, RunLogger::CONTEXT_FINISHER);
    }

    private static function decision(): Decision
    {
        return new Decision(1, 'routing', 'Routing', '', '', '', 0.6, -1, 'office@example.com', []);
    }
}
