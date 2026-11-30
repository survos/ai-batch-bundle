<?php

declare(strict_types=1);

namespace Tacman\AiBatch\Service;

use Survos\Lecto\Batcher;
use Survos\Lecto\Exception\ApiException;
use Survos\Lecto\Exception\LectoException;
use Survos\Lecto\Exception\RateLimitException;
use Survos\Lecto\LectoClient;
use Survos\Lecto\Model\Dictionary;
use Survos\Lecto\Model\Formality;
use Survos\Lecto\Model\TranslateRequest;
use Survos\Lecto\Plan;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tacman\AiBatch\Contract\BatchCapablePlatformInterface;
use Tacman\AiBatch\Model\BatchJob;
use Tacman\AiBatch\Model\BatchRequest;
use Tacman\AiBatch\Model\BatchResult;

/**
 * Lecto translation (v2, LLM) as a batch provider. Lecto has no batch API, so the job is kept here and run
 * by the poll: submitBatch() stores the request lines and returns at once, like OpenAI or Mistral; each
 * checkBatch() -- the Scheduler's PollBatchesMessage, every two minutes -- translates the next slice of lines
 * through the synchronous v2 endpoint (packed to the plan's limits by survos/lecto-php's Batcher) and reports
 * progress; fetchResults() yields one BatchResult per custom_id once the job is complete.
 *
 * Request lines: BatchRequest::raw($customId, LectoBatchClient::ENDPOINT, $body) or self::request(), where
 * $body is the v2 request ({texts, to, from?, context?, notes?, formality?, dictionaries?}). Result body is
 * {from, translated_characters, requests, translations: [{to, translated: []}]} -- what a synchronous call
 * returns, so the same code can apply a sync or a batch answer.
 *
 * State lives in "<storageDir>/<job id>/": requests.jsonl, results.jsonl, state.json. A slice is locked, so
 * overlapping polls never translate a line twice; a 429 ends the slice and the next poll resumes.
 */
final class LectoBatchClient implements BatchCapablePlatformInterface
{
    public const string PROVIDER = 'lecto';
    public const string ENDPOINT = '/v2/translate/text';

    private ?LectoClient $lecto = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $storageDir,
        /** Plan whose per-request limits each line is packed to: payg, flexible, sandbox, growth, business. */
        private readonly string $plan = 'payg',
        /** Seconds of translation per checkBatch(); the rest waits for the next poll. */
        private readonly float $sliceSeconds = 60.0,
        ?LectoClient $lecto = null,
    ) {
        $this->lecto = $lecto;
    }

    /** A batch line for one v2 translation request (several texts, several targets). */
    public static function request(string $customId, TranslateRequest $request): BatchRequest
    {
        return BatchRequest::raw($customId, self::ENDPOINT, $request->toArray(), 'lecto-v2');
    }

    public function supportsBatch(): bool
    {
        return '' !== $this->apiKey;
    }

    /**
     * @param BatchRequest[]       $requests v2 translation lines (see self::request())
     * @param array<string, mixed> $options  metadata (array), stored with the job
     */
    public function submitBatch(array $requests, array $options = []): BatchJob
    {
        if ([] === $requests) {
            throw new \InvalidArgumentException('A Lecto batch needs at least one request.');
        }
        $seen = [];
        $lines = '';
        foreach ($requests as $r) {
            if (self::ENDPOINT !== ($r->endpoint ?? self::ENDPOINT) || null === $r->body) {
                throw new \InvalidArgumentException(sprintf('Lecto batch lines are raw %s requests (LectoBatchClient::request()); got %s.', self::ENDPOINT, $r->endpoint ?? 'a chat prompt'));
            }
            if (isset($seen[$r->customId])) {
                throw new \InvalidArgumentException(sprintf('custom_id "%s" appears twice.', $r->customId));
            }
            $seen[$r->customId] = true;
            self::translateRequest($r->body); // validate now, not two polls later
            $lines .= json_encode(['custom_id' => $r->customId, 'body' => $r->body], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        }

        $id = 'lecto_'.bin2hex(random_bytes(8));
        $dir = $this->dir($id);
        if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create '.$dir);
        }
        file_put_contents($dir.'/requests.jsonl', $lines);
        touch($dir.'/results.jsonl');
        $state = [
            'id' => $id, 'status' => 'validating', 'total' => count($requests), 'cursor' => 0,
            'completed' => 0, 'failed' => 0, 'characters' => 0, 'created_at' => time(), 'completed_at' => null,
            'plan' => $this->plan, 'metadata' => $options['metadata'] ?? null,
        ];
        $this->saveState($id, $state);

        return self::job($state);
    }

    /** Runs the next slice of the job, then reports where it stands. */
    public function checkBatch(string $batchId): BatchJob
    {
        return $this->locked($batchId, function (array $state) use ($batchId): array {
            if (in_array($state['status'], ['completed', 'failed', 'cancelled', 'expired'], true)) {
                return $state;
            }
            $state['status'] = 'in_progress';
            $lines = file($this->dir($batchId).'/requests.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $results = fopen($this->dir($batchId).'/results.jsonl', 'a') ?: throw new \RuntimeException('Cannot write results for '.$batchId);
            $batcher = new Batcher($this->lecto(), Plan::tryFrom($state['plan']) ?? Plan::PayAsYouGo);
            $deadline = microtime(true) + $this->sliceSeconds;
            try {
                while ($state['cursor'] < count($lines) && microtime(true) < $deadline) {
                    $line = json_decode($lines[$state['cursor']], true, flags: JSON_THROW_ON_ERROR);
                    try {
                        $response = $batcher->translate(self::translateRequest($line['body']));
                        $out = ['custom_id' => $line['custom_id'], 'response' => ['status_code' => 200, 'body' => [
                            'from' => $response->from,
                            'translated_characters' => $response->translatedCharacters,
                            'requests' => $response->requests,
                            'translations' => array_map(static fn ($t): array => ['to' => $t->to, 'translated' => $t->translated], $response->translations),
                        ]]];
                        ++$state['completed'];
                        $state['characters'] += $response->translatedCharacters;
                    } catch (RateLimitException) {
                        break; // the plan's limit: leave the line for the next poll
                    } catch (ApiException $e) {
                        $out = ['custom_id' => $line['custom_id'], 'response' => ['status_code' => $e->statusCode, 'body' => ['details' => $e->details]], 'error' => ['message' => $e->getMessage(), 'code' => (string) $e->statusCode]];
                        ++$state['failed'];
                    } catch (LectoException $e) {
                        $out = ['custom_id' => $line['custom_id'], 'response' => null, 'error' => ['message' => $e->getMessage(), 'code' => 'invalid']];
                        ++$state['failed'];
                    }
                    fwrite($results, json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
                    fflush($results);
                    ++$state['cursor'];
                    $this->saveState($batchId, $state); // one line at a time: a crash never repeats a paid line
                }
            } finally {
                fclose($results);
            }
            if ($state['cursor'] >= count($lines)) {
                $state['status'] = 'completed';
                $state['completed_at'] = time();
            }

            return $state;
        });
    }

    /** @return iterable<BatchResult> */
    public function fetchResults(BatchJob $job): iterable
    {
        if (!$job->isTerminal()) {
            throw new \LogicException("Lecto batch {$job->id} is still {$job->status}");
        }
        $file = $this->dir($job->id).'/results.jsonl';
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            yield BatchResult::fromLectoLine(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
        }
    }

    /** Stops the job; lines already translated stay in its results. */
    public function cancelBatch(string $batchId): BatchJob
    {
        return $this->locked($batchId, static function (array $state): array {
            if (!in_array($state['status'], ['completed', 'failed', 'expired'], true)) {
                $state['status'] = 'cancelled';
                $state['completed_at'] = time();
            }

            return $state;
        });
    }

    /** @param array<string, mixed> $body a v2 request body */
    private static function translateRequest(array $body): TranslateRequest
    {
        $dictionaries = [];
        foreach ((array) ($body['dictionaries'] ?? []) as $d) {
            $entries = [];
            foreach (preg_split('/\R/', (string) ($d['entries'] ?? '')) ?: [] as $row) {
                if ('' !== trim($row)) {
                    [$source, $target] = array_pad(explode('csv' === ($d['entries_format'] ?? 'tsv') ? ',' : "\t", $row, 2), 2, '');
                    $entries[$source] = $target;
                }
            }
            $dictionaries[] = new Dictionary((string) $d['source_lang'], (string) $d['target_lang'], $entries);
        }

        return new TranslateRequest(
            texts: array_values(array_map('strval', (array) ($body['texts'] ?? []))),
            to: array_values(array_map('strval', (array) ($body['to'] ?? []))),
            from: isset($body['from']) ? (string) $body['from'] : null,
            context: isset($body['context']) ? (string) $body['context'] : null,
            notes: isset($body['notes']) ? array_values(array_map('strval', (array) $body['notes'])) : null,
            formality: isset($body['formality']) ? Formality::from((string) $body['formality']) : null,
            dictionaries: $dictionaries,
        );
    }

    /** @param array<string, mixed> $state */
    private static function job(array $state): BatchJob
    {
        return new BatchJob(
            id: $state['id'],
            status: $state['status'],
            provider: self::PROVIDER,
            totalCount: (int) $state['total'],
            completedCount: (int) $state['completed'],
            failedCount: (int) $state['failed'],
            createdAt: $state['created_at'],
            completedAt: $state['completed_at'],
            raw: $state,
        );
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $change */
    private function locked(string $batchId, callable $change): BatchJob
    {
        if (1 !== preg_match('/^lecto_[0-9a-f]{16}$/D', $batchId) || !is_file($this->dir($batchId).'/state.json')) {
            throw new \InvalidArgumentException(sprintf('No Lecto batch "%s".', $batchId));
        }
        $lock = fopen($this->dir($batchId).'/.lock', 'c') ?: throw new \RuntimeException('Cannot lock '.$batchId);
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return self::job($this->loadState($batchId)); // another poll is translating this job
            }
            $state = $change($this->loadState($batchId));
            $this->saveState($batchId, $state);

            return self::job($state);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function lecto(): LectoClient
    {
        return $this->lecto ??= new LectoClient(new Psr18Client($this->http), $this->apiKey);
    }

    private function dir(string $id): string
    {
        return rtrim($this->storageDir, '/').'/'.$id;
    }

    /** @return array<string, mixed> */
    private function loadState(string $id): array
    {
        return json_decode((string) file_get_contents($this->dir($id).'/state.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $state */
    private function saveState(string $id, array $state): void
    {
        $file = $this->dir($id).'/state.json';
        file_put_contents($file.'.tmp', json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        rename($file.'.tmp', $file);
    }
}
