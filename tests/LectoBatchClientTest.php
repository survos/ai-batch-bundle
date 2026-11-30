<?php

declare(strict_types=1);

namespace Tacman\AiBatch\Tests;

use PHPUnit\Framework\TestCase;
use Survos\Lecto\Model\Dictionary;
use Survos\Lecto\Model\TranslateRequest;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tacman\AiBatch\Model\BatchRequest;
use Tacman\AiBatch\Model\BatchResult;
use Tacman\AiBatch\Service\LectoBatchClient;

final class LectoBatchClientTest extends TestCase
{
    private string $dir;
    /** @var list<array<string, mixed>> request bodies Lecto received */
    private array $sent = [];
    /** Answer with 429 for these call numbers (1-based). @var list<int> */
    private array $rateLimited = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/lecto-batch-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /** A Lecto stand-in: upper-cases each text per target; refuses texts containing "BAD" with Lecto's 400. */
    private function client(float $sliceSeconds = 60.0): LectoBatchClient
    {
        $calls = 0;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
            ++$calls;
            if (in_array($calls, $this->rateLimited, true)) {
                return new MockResponse('{"status":429}', ['http_code' => 429, 'response_headers' => ['retry-after' => '30']]);
            }
            $body = json_decode((string) $options['body'], true, flags: JSON_THROW_ON_ERROR);
            $this->sent[] = $body;
            foreach ($body['texts'] as $t) {
                if (str_contains($t, 'BAD')) {
                    return new MockResponse('{"status":400,"details":{"text":"invalid source text","message":"invalid input in request"}}', ['http_code' => 400]);
                }
            }

            return new MockResponse(json_encode([
                'from' => $body['from'] ?? 'auto',
                'translated_characters' => array_sum(array_map('mb_strlen', $body['texts'])) * count($body['to']),
                'translations' => array_map(static fn (string $to): array => ['to' => $to, 'translated' => array_map(static fn (string $t): string => strtoupper($t).'@'.$to, $body['texts'])], $body['to']),
            ], JSON_THROW_ON_ERROR));
        }, 'https://api.lecto.ai');

        return new LectoBatchClient($http, 'k3y', $this->dir, 'payg', $sliceSeconds);
    }

    /** @return list<BatchRequest> */
    private function requests(): array
    {
        return [
            LectoBatchClient::request('obj-1', new TranslateRequest(['Ceramic bowl', 'Gold mask'], ['es', 'de'], 'en', 'Museum catalogue titles')),
            LectoBatchClient::request('obj-2', new TranslateRequest(['Bill Clinton visits'], ['es'], 'en', dictionaries: [Dictionary::keep('en', 'es', ['Bill Clinton'])])),
            LectoBatchClient::request('obj-3', new TranslateRequest(['Woven textile'], ['fr'], 'en', notes: ['Object title'])),
        ];
    }

    public function testSubmitReturnsAtOnceAndPollsRunTheJob(): void
    {
        $client = $this->client();
        $job = $client->submitBatch($this->requests(), ['metadata' => ['dataset' => 'mus/test']]);

        self::assertSame('validating', $job->status);
        self::assertSame('lecto', $job->provider);
        self::assertSame(3, $job->totalCount);
        self::assertSame([], $this->sent, 'submitting does not translate');

        $job = $client->checkBatch($job->id);
        self::assertTrue($job->isComplete());
        self::assertSame(3, $job->completedCount);
        self::assertSame(0, $job->failedCount);

        $results = iterator_to_array((static fn () => yield from $client->fetchResults($job))(), false);
        self::assertSame(['obj-1', 'obj-2', 'obj-3'], array_map(static fn (BatchResult $r): string => $r->customId, $results));
        self::assertTrue($results[0]->success);
        self::assertSame(['es' => ['CERAMIC BOWL@es', 'GOLD MASK@es'], 'de' => ['CERAMIC BOWL@de', 'GOLD MASK@de']], $results[0]->content);
        self::assertSame('Museum catalogue titles', $this->sent[0]['context']);
        self::assertSame("Bill Clinton\tBill Clinton", $this->sent[1]['dictionaries'][0]['entries'], 'glossaries survive the round trip through the job file');
        self::assertSame(['Object title'], $this->sent[2]['notes']);

        self::assertTrue($client->checkBatch($job->id)->isComplete(), 'polling a finished job is harmless');
        self::assertCount(3, $this->sent, 'and translates nothing again');
    }

    public function testARateLimitPausesTheJobUntilTheNextPoll(): void
    {
        $client = $this->client();
        $this->rateLimited = [2];
        $job = $client->submitBatch($this->requests());

        $job = $client->checkBatch($job->id);
        self::assertSame('in_progress', $job->status);
        self::assertSame(1, $job->completedCount, 'the line before the 429 is kept');

        $job = $client->checkBatch($job->id);
        self::assertTrue($job->isComplete());
        self::assertSame(3, $job->completedCount);
        self::assertSame(0, $job->failedCount, 'a rate limit is a pause, not a failure');
    }

    public function testATimeBudgetSpreadsTheJobOverPolls(): void
    {
        $client = $this->client(sliceSeconds: 0.0);
        $job = $client->submitBatch($this->requests());

        self::assertSame(0, $client->checkBatch($job->id)->completedCount, 'no budget, no work');
        self::assertSame('in_progress', $client->checkBatch($job->id)->status);
    }

    public function testARefusedLineIsAFailedResultNotACrash(): void
    {
        $client = $this->client();
        $job = $client->submitBatch([
            LectoBatchClient::request('ok', new TranslateRequest(['Fine'], ['es'], 'en')),
            LectoBatchClient::request('bad', new TranslateRequest(['BAD text'], ['es'], 'en')),
        ]);
        $job = $client->checkBatch($job->id);

        self::assertTrue($job->isComplete());
        self::assertSame(1, $job->failedCount);
        $results = iterator_to_array((static fn () => yield from $client->fetchResults($job))(), false);
        self::assertFalse($results[1]->success);
        self::assertSame('400', $results[1]->errorCode);
        self::assertStringContainsString('invalid input in request', (string) $results[1]->error);
    }

    public function testCancelStopsTheJobAndKeepsWhatWasDone(): void
    {
        $client = $this->client(sliceSeconds: 0.0);
        $job = $client->submitBatch($this->requests());
        $job = $client->cancelBatch($job->id);

        self::assertSame('cancelled', $job->status);
        self::assertSame('cancelled', $client->checkBatch($job->id)->status, 'a cancelled job is not resumed');
        self::assertSame([], iterator_to_array((static fn () => yield from $client->fetchResults($job))(), false));
    }

    public function testOnlyRawV2LinesAreAccepted(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->client()->submitBatch([new BatchRequest('x', 'system', 'user', 'gpt-4o-mini')]);
    }

    public function testResultsBeforeCompletionAreRefused(): void
    {
        $client = $this->client(sliceSeconds: 0.0);
        $job = $client->submitBatch($this->requests());

        $this->expectException(\LogicException::class);
        iterator_to_array((static fn () => yield from $client->fetchResults($job))());
    }

    public function testArchivedLinesReplayByProviderName(): void
    {
        $line = ['custom_id' => 'obj-9', 'response' => ['status_code' => 200, 'body' => ['from' => 'en', 'translated_characters' => 4, 'requests' => 1, 'translations' => [['to' => 'es', 'translated' => ['Hola']]]]]];

        $result = BatchResult::fromProviderLine('lecto', $line);
        self::assertTrue($result->success);
        self::assertSame(['es' => ['Hola']], $result->content);
    }
}
