<?php

declare(strict_types=1);

namespace Webconsulting\WebconJev\Tests\Unit\Client;

use JsonException;
use Netresearch\NrVault\Service\VaultServiceInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\Stream;
use Webconsulting\WebconJev\Client\Dto\Question;
use Webconsulting\WebconJev\Client\Dto\QuestionType;
use Webconsulting\WebconJev\Client\HttpJevClient;
use Webconsulting\WebconJev\Exception\AuthenticationException;
use Webconsulting\WebconJev\Exception\InvalidResponseException;
use Webconsulting\WebconJev\Exception\JevException;
use Webconsulting\WebconJev\Exception\RateLimitException;
use Webconsulting\WebconJev\Exception\UnavailableException;
use Webconsulting\WebconJev\Service\TokenProvider;
use Webconsulting\WebconJev\Tests\Double\TestSettings;

final class HttpJevClientTest extends TestCase
{
    private const string SENSITIVE_ENDPOINT = 'https://user:super-secret-pass@api.example.test:8443/v1/systemone?api_key=query-secret#frag';
    private const string SAFE_ENDPOINT = 'https://api.example.test:8443/v1/systemone';

    #[Test]
    public function httpErrorsThrowBoundedPublicMessageAndLogOnlySafeMetadata(): void
    {
        $rawBody = json_encode([
            'error' => 'Echoed PII alice@example.org SSN 123-45-6789 Bearer sk-secret-token-123',
        ], JSON_THROW_ON_ERROR);
        $response = new Response(self::stream($rawBody), 502);

        $requestFactory = self::createStub(RequestFactory::class);
        $requestFactory->method('request')->willReturn($response);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Jev API returned an error response.',
                self::callback(static function (array $context): bool {
                    $serialized = json_encode($context, JSON_THROW_ON_ERROR);

                    return $context === [
                        'reason' => 'server_error',
                        'endpoint' => self::SAFE_ENDPOINT,
                        'status' => 502,
                    ]
                        && !str_contains($serialized, 'alice@example.org')
                        && !str_contains($serialized, 'sk-secret-token-123')
                        && !str_contains($serialized, 'super-secret-pass')
                        && !str_contains($serialized, 'query-secret');
                }),
            );

        $client = $this->createClient($requestFactory, $logger);

        try {
            $client->ask('hello', self::questions());
            self::fail('Expected UnavailableException to be thrown.');
        } catch (UnavailableException $exception) {
            self::assertSame('Jev returned HTTP 502.', $exception->getMessage());
            self::assertStringNotContainsString('alice@example.org', $exception->getMessage());
            self::assertStringNotContainsString('sk-secret-token-123', $exception->getMessage());
        }
    }

    #[Test]
    public function authAndRateLimitErrorsDoNotLeakUpstreamBodies(): void
    {
        $secretHtml = '<html><body>Internal gateway trace: secret-header-xyz</body></html>';

        foreach ([
            [401, AuthenticationException::class, 'Jev rejected the API token (HTTP 401).'],
            [429, RateLimitException::class, 'Jev is rate limiting or overloaded (HTTP 429).'],
        ] as [$status, $expectedClass, $expectedMessage]) {
            $requestFactory = self::createStub(RequestFactory::class);
            $requestFactory->method('request')->willReturn(new Response(self::stream($secretHtml), $status));

            $client = $this->createClient($requestFactory, new NullLogger());

            try {
                $client->ask('hello', self::questions());
                self::fail('Expected exception for status ' . $status);
            } catch (JevException $exception) {
                self::assertInstanceOf($expectedClass, $exception);
                self::assertSame($expectedMessage, $exception->getMessage());
                self::assertStringNotContainsString('secret-header-xyz', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function transportFailureLogsOnlySafeMetadataAndStrippedEndpoint(): void
    {
        $requestFactory = self::createStub(RequestFactory::class);
        $requestFactory->method('request')
            ->willThrowException(new RuntimeException('cURL error 28: Bearer top-secret-key for alice@example.org'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Jev request transport failed.',
                self::callback(static function (array $context): bool {
                    $serialized = json_encode($context, JSON_THROW_ON_ERROR);

                    return $context === [
                        'reason' => 'transport_error',
                        'endpoint' => self::SAFE_ENDPOINT,
                        'exception' => RuntimeException::class,
                    ]
                        && !str_contains($serialized, 'top-secret-key')
                        && !str_contains($serialized, 'alice@example.org')
                        && !str_contains($serialized, 'super-secret-pass')
                        && !str_contains($serialized, 'query-secret');
                }),
            );

        $client = $this->createClient($requestFactory, $logger);

        try {
            $client->ask('hello', self::questions());
            self::fail('Expected UnavailableException.');
        } catch (UnavailableException $exception) {
            self::assertSame('Could not reach Jev.', $exception->getMessage());
            self::assertStringNotContainsString('top-secret-key', $exception->getMessage());
        }
    }

    #[Test]
    public function nonJsonResponseLogsOnlySafeMetadataWithoutRawBody(): void
    {
        $requestFactory = self::createStub(RequestFactory::class);
        $requestFactory->method('request')
            ->willReturn(new Response(self::stream('<html>Bad Gateway: echo bob@example.org</html>'), 200));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Jev returned a non-JSON response.',
                self::callback(static fn(array $context): bool => $context === [
                    'reason' => 'invalid_json',
                    'endpoint' => self::SAFE_ENDPOINT,
                    'status' => 200,
                    'exception' => JsonException::class,
                ]),
            );

        $client = $this->createClient($requestFactory, $logger);

        $this->expectException(InvalidResponseException::class);
        $this->expectExceptionMessage('Jev did not answer with JSON.');

        $client->ask('hello', self::questions());
    }

    #[Test]
    public function missingAnswersResponseLogsOnlySafeMetadataWithoutRawResponseKeys(): void
    {
        $rawJson = json_encode(['secret_customer_key' => 'alice@example.org'], JSON_THROW_ON_ERROR);
        $requestFactory = self::createStub(RequestFactory::class);
        $requestFactory->method('request')->willReturn(new Response(self::stream($rawJson), 200));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                'Jev returned a response without an "answers" object.',
                self::callback(static function (array $context): bool {
                    $serialized = json_encode($context, JSON_THROW_ON_ERROR);

                    return $context === [
                        'reason' => 'missing_answers',
                        'endpoint' => self::SAFE_ENDPOINT,
                        'status' => 200,
                    ] && !str_contains($serialized, 'secret_customer_key');
                }),
            );

        $client = $this->createClient($requestFactory, $logger);

        $this->expectException(InvalidResponseException::class);
        $this->expectExceptionMessage('Jev answered without an "answers" object.');

        $client->ask('hello', self::questions());
    }

    private function createClient(RequestFactory $requestFactory, LoggerInterface $logger): HttpJevClient
    {
        $settings = TestSettings::with([
            'enabled' => '1',
            'model' => 'jev-test',
            'endpoint' => self::SENSITIVE_ENDPOINT,
        ]);
        $vault = self::createStub(VaultServiceInterface::class);
        $vault->method('retrieve')->willReturn('test-token');

        return new HttpJevClient(
            $requestFactory,
            new TokenProvider($vault, $settings, new NullLogger()),
            $settings,
            $logger,
        );
    }

    /**
     * @return array<string, Question>
     */
    private static function questions(): array
    {
        return ['urgent' => new Question('urgent', QuestionType::Noul, 'Is this urgent?')];
    }

    private static function stream(string $content): Stream
    {
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($content);
        $stream->rewind();

        return $stream;
    }
}
