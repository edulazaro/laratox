<?php

namespace EduLazaro\Laratox\Testing;

use PHPUnit\Framework\Assert;
use ToxicFilter\Exception\ServerError;
use ToxicFilter\Transport;

/**
 * Answers from memory. Installed by `ToxicFilter::fake()` under the SDK's real client.
 *
 *   $fake = ToxicFilter::fake();                  // everything allowed
 *   $fake->shouldBlock('spam', 'Contains a link');
 *   $fake->shouldReview('toxicity', when: fn ($request) => ...);
 *   $fake->assertSentCount(1);
 *   $fake->withStatements();                      // blocks carry a statement of reasons
 *   $fake->shouldFail();                          // the API is down: a 503
 *
 * Every verdict it answers is filed, so `records()`, `record()`, `resolve()` and `feedback()`
 * work on them as they do on the API: a held comment can be listed, resolved and judged.
 */
class FakeToxicFilter implements Transport
{
    /** Endpoints that answer with a verdict. */
    private const VERDICTS = ['text', 'email', 'name', 'signup', 'image', 'prompt', 'url', 'conversation'];

    /** The most locales the API accepts on one call. */
    private const MAX_LOCALES = 10;

    /** What a person may do with a held verdict. */
    private const RESOLUTIONS = ['approved', 'rejected'];

    /** What a customer may say about a verdict. */
    private const JUDGEMENTS = ['correct', 'false_positive', 'false_negative'];

    /**
     * The verdicts answered so far, by id, oldest first, with what has been done about them.
     *
     * @var array<string, array{result: array<string, mixed>, kind: string, created_at: string, review: array<string, mixed>, feedback: array<string, mixed>|null}>
     */
    private array $records = [];

    /** @var list<array{decision: string, category: string, reason: string, score: float, when: callable|null}> */
    private array $answers = [];

    /** @var list<array{method: string, path: string, query: array<string, mixed>, body: array<string, mixed>|null, headers: array<string, string>}> */
    private array $sent = [];

    /** @var array<string, mixed>|null */
    private ?array $raw = null;

    private int $count = 0;

    /** @var list<array{status: int, when: callable|null}> */
    private array $failures = [];

    private bool $statements = false;

    /**
     * Blocks carry a statement of reasons, as on a project that writes them.
     *
     * @return static
     */
    public function withStatements(): static
    {
        $this->statements = true;

        return $this;
    }

    /**
     * Allow everything again.
     *
     * @return static
     */
    public function shouldAllow(): static
    {
        $this->answers = [];
        $this->failures = [];
        $this->raw = null;

        return $this;
    }

    /**
     * Answer `review`, for every request or only those `$when` accepts.
     *
     * @param string $category
     * @param string $reason
     * @param float $score
     * @param (callable(array<string, mixed>): bool)|null $when
     * @return static
     */
    public function shouldReview(string $category = 'toxicity', string $reason = 'Held for review by the fake.', float $score = 0.6, ?callable $when = null): static
    {
        return $this->answer('review', $category, $reason, $score, $when);
    }

    /**
     * Answer `block`, for every request or only those `$when` accepts.
     *
     * @param string $category
     * @param string $reason
     * @param float $score
     * @param (callable(array<string, mixed>): bool)|null $when
     * @return static
     */
    public function shouldBlock(string $category = 'toxicity', string $reason = 'Refused by the fake.', float $score = 0.95, ?callable $when = null): static
    {
        return $this->answer('block', $category, $reason, $score, $when);
    }

    /**
     * Fail as the API does when it cannot give a verdict, for every request or only those
     * `$when` accepts: 503 by default (down), 429 (rate limited), 402 (out of credits), 401
     * (wrong key), or 0 for a connection that never opened. The fake's client does not
     * retry, so the exception arrives at once.
     *
     * @param int $status
     * @param (callable(array<string, mixed>): bool)|null $when
     * @return static
     */
    public function shouldFail(int $status = 503, ?callable $when = null): static
    {
        $this->failures[] = compact('status', 'when');

        return $this;
    }

    /**
     * Merge these fields into every verdict.
     *
     * @param array<string, mixed> $verdict
     * @return static
     */
    public function respondWith(array $verdict): static
    {
        $this->raw = $verdict;

        return $this;
    }

    /**
     * Every request received, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    /**
     * @param (callable(array<string, mixed>): bool)|null $callback
     * @return void
     */
    public function assertSent(?callable $callback = null): void
    {
        Assert::assertNotSame([], $this->matching($callback), $callback ? 'No request to ToxicFilter matched.' : 'Nothing was sent to ToxicFilter.');
    }

    /**
     * @param callable(array<string, mixed>): bool $callback
     * @return void
     */
    public function assertNotSent(callable $callback): void
    {
        Assert::assertSame([], $this->matching($callback), 'A request to ToxicFilter matched and should not have.');
    }

    /**
     * @return void
     */
    public function assertNothingSent(): void
    {
        Assert::assertSame([], $this->sent, count($this->sent) . ' request(s) were sent to ToxicFilter.');
    }

    /**
     * @param int $count
     * @return void
     */
    public function assertSentCount(int $count): void
    {
        Assert::assertCount($count, $this->sent, 'ToxicFilter was called a different number of times.');
    }

    /**
     * Record the request and answer it.
     *
     * @param string $method
     * @param string $url
     * @param array<string, string> $headers
     * @param string|null $body
     * @return array{status: int, body: string}
     */
    public function send(string $method, string $url, array $headers, ?string $body): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $request = [
            'method' => $method,
            'path' => (string) parse_url($url, PHP_URL_PATH),
            'query' => $query,
            'body' => $body === null ? null : (array) json_decode($body, true),
            'headers' => $headers,
        ];

        $this->sent[] = $request;

        if (($failure = $this->failure($request)) !== null) {
            if ($failure === 0) {
                throw new ServerError('Could not reach ToxicFilter: the fake refused the connection.', 0);
            }

            return ['status' => $failure, 'body' => (string) json_encode($this->failing($failure))];
        }

        [$status, $answer] = $this->respond($request);

        return ['status' => $status, 'body' => (string) json_encode($answer)];
    }

    /**
     * @param string $decision
     * @param string $category
     * @param string $reason
     * @param float $score
     * @param callable|null $when
     * @return static
     */
    private function answer(string $decision, string $category, string $reason, float $score, ?callable $when): static
    {
        $this->answers[] = compact('decision', 'category', 'reason', 'score', 'when');

        return $this;
    }

    /**
     * What the API would answer. Unknown endpoints get a 404.
     *
     * @param array<string, mixed> $request
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function respond(array $request): array
    {
        $endpoint = substr($request['path'], strlen('/api/v1/'));

        if ($invalid = $this->invalid($request)) {
            return [422, $invalid];
        }

        return match (true) {
            in_array($endpoint, self::VERDICTS, true) => [200, $this->verdict($request) + ['credits' => $this->credits()]],
            $endpoint === 'batch' => [200, $this->batch($request)],
            $endpoint === 'batches' => [200, ['batches' => []]],
            $endpoint === 'ping' => [200, ['ok' => true, 'version' => 'v1', 'mode' => 'test', 'time' => date(DATE_ATOM)]],
            $endpoint === 'usage' => [200, ['credits' => $this->credits() + ['allowance' => 2000]]],
            $endpoint === 'statements/transparency' => [200, ['statements' => [], 'next' => null]],
            $endpoint === 'records' => [200, $this->records((array) $request['query'])],
            (bool) preg_match('#^records/([^/]+)$#', $endpoint, $m) => $this->filed($m[1], fn () => [200, $this->review($m[1])]),
            (bool) preg_match('#^records/([^/]+)/resolve$#', $endpoint, $m) => $this->filed($m[1], fn () => $this->resolve($m[1], (array) $request['body'])),
            (bool) preg_match('#^records/([^/]+)/feedback$#', $endpoint, $m) => $this->filed($m[1], fn () => $this->judge($m[1], (array) $request['body'])),
            (bool) preg_match('#^records/([^/]+)/statement$#', $endpoint, $m) => $this->statements
                ? [200, ['id' => $m[1], 'statement' => $this->statement($m[1])]]
                : [409, ['error' => ['code' => 'no_restriction', 'message' => 'This verdict restricts nothing, so it has no statement of reasons.']]],
            (bool) preg_match('#^records/([^/]+)/appeal$#', $endpoint, $m) => [201, $this->record($m[1], ['state' => 'open', 'reason' => $request['body']['reason'] ?? null])],
            (bool) preg_match('#^records/([^/]+)/appeal/resolve$#', $endpoint, $m) => [200, $this->record($m[1], [
                'state' => $request['body']['outcome'] ?? 'upheld',
                'resolved_by' => $request['body']['moderator'] ?? null,
                'explanation' => $request['body']['explanation'] ?? null,
            ]) + ['appeal_decision' => 'We have reviewed your appeal. ' . ($request['body']['explanation'] ?? '')]],
            default => [404, ['error' => ['code' => 'not_found', 'message' => "The fake does not answer {$request['path']}."]]],
        };
    }

    /**
     * The API's limits that a test can trip over, answered with its 422.
     *
     * Only what an integration gets wrong without noticing: a fake that accepts what the API
     * refuses lets a test pass while every real call fails.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    private function invalid(array $request): ?array
    {
        // A call, or a batch envelope. The API refuses a bad ITEM inside its answer, not
        // with a 422 for the whole batch, and the fake does not model that.
        if (count((array) ($request['body']['locales'] ?? [])) <= self::MAX_LOCALES) {
            return null;
        }

        $message = 'The locales field must not have more than ' . self::MAX_LOCALES . ' items.';

        return ['message' => $message, 'errors' => ['locales' => [$message]]];
    }

    /**
     * One verdict, in the API's shape.
     *
     * @param array<string, mixed> $request
     * @param array<string, mixed>|null $item A batch item, when answering one.
     * @return array<string, mixed>
     */
    private function verdict(array $request, ?array $item = null): array
    {
        $fields = $item ?? (array) ($request['body'] ?? []);
        $answer = $this->pick(['body' => $fields] + $request);

        $effort = is_string($fields['effort'] ?? null) ? $fields['effort'] : 'low';

        $verdict = [
            'id' => 'mod_fake' . str_pad((string) ++$this->count, 6, '0', STR_PAD_LEFT),
            'reference' => $fields['reference'] ?? null,
            'decision' => $answer['decision'] ?? 'allow',
            'flagged' => $answer ? [$answer['category']] : [],
            'scores' => $answer ? [$answer['category'] => $answer['score']] : [],
            'signals' => $answer ? [[
                'category' => $answer['category'],
                'score' => $answer['score'],
                'detector' => 'fake',
                'reason' => $answer['reason'],
                'evidence' => [],
            ]] : [],
            'effort' => $effort,
            'model' => $effort === 'low' ? ['read' => false] : ['read' => false, 'why' => 'settled'],
            'took_ms' => 0,
            'cached' => false,
            'charged' => 0,
            'policy' => ['slug' => 'default', 'version' => 0],
        ];

        if ($this->statements && $verdict['decision'] === 'block') {
            $verdict['statement'] = $this->statement($verdict['id']);
        }

        $verdict = $this->raw === null ? $verdict : array_replace($verdict, $this->raw);

        $this->records[(string) $verdict['id']] = [
            'result' => $verdict,
            'kind' => is_string($fields['kind'] ?? null) ? $fields['kind'] : substr($request['path'], strlen('/api/v1/')),
            'created_at' => date(DATE_ATOM),
            'review' => ['state' => $verdict['decision'] === 'review' ? 'open' : null, 'resolved_at' => null, 'resolved_by' => null, 'note' => null],
            'feedback' => null,
        ];

        return $verdict;
    }

    /**
     * The filed verdicts, newest first, filtered like the API: by default only the open ones.
     *
     * @param array<string, mixed> $query
     * @return array{records: list<array<string, mixed>>, next_before: null}
     */
    private function records(array $query): array
    {
        $state = (string) ($query['state'] ?? 'open');

        $rows = array_filter(array_reverse($this->records), function (array $row) use ($state, $query): bool {
            $review = $row['review']['state'];

            return match ($state) {
                'any' => true,
                'resolved' => in_array($review, self::RESOLUTIONS, true),
                default => $review === $state,
            }
                && (! isset($query['decision']) || $row['result']['decision'] === $query['decision'])
                && (! isset($query['reference']) || $row['result']['reference'] === $query['reference'])
                && (! isset($query['kind']) || $row['kind'] === $query['kind']);
        });

        $limit = max(1, min(200, (int) ($query['limit'] ?? 50)));

        return [
            'records' => array_values(array_map(fn (array $row) => $row['result'], array_slice($rows, 0, $limit))),
            'next_before' => null,
        ];
    }

    /**
     * Answer about a filed verdict, or the API's 404 when there is none with that id.
     *
     * @param string $id
     * @param callable(): array{0: int, 1: array<string, mixed>} $answer
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function filed(string $id, callable $answer): array
    {
        if (! isset($this->records[$id])) {
            return [404, ['error' => ['code' => 'record_not_found', 'message' => 'No verdict with that id on this account.']]];
        }

        return $answer();
    }

    /**
     * A filed verdict as the review endpoints return it.
     *
     * @param string $id
     * @return array<string, mixed>
     */
    private function review(string $id): array
    {
        $row = $this->records[$id];

        return $row['result'] + [
            'kind' => $row['kind'],
            'created_at' => $row['created_at'],
            'review' => $row['review'],
            'feedback' => $row['feedback'],
        ];
    }

    /**
     * A person approves or rejects a verdict.
     *
     * @param string $id
     * @param array<string, mixed> $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function resolve(string $id, array $body): array
    {
        if (! in_array($body['action'] ?? null, self::RESOLUTIONS, true)) {
            return [422, $this->refused('action', 'The selected action is invalid.')];
        }

        $this->records[$id]['review'] = [
            'state' => $body['action'],
            'resolved_at' => date(DATE_ATOM),
            'resolved_by' => $body['moderator'] ?? null,
            'note' => $body['note'] ?? null,
        ];

        return [200, $this->review($id)];
    }

    /**
     * The customer says whether a verdict was right. A second answer replaces the first.
     *
     * @param string $id
     * @param array<string, mixed> $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function judge(string $id, array $body): array
    {
        if (! in_array($body['verdict'] ?? null, self::JUDGEMENTS, true)) {
            return [422, $this->refused('verdict', 'The selected verdict is invalid.')];
        }

        $this->records[$id]['feedback'] = ['verdict' => $body['verdict'], 'note' => $body['note'] ?? null, 'at' => date(DATE_ATOM)];

        return [200, $this->review($id)];
    }

    /**
     * A 422 in the API's shape.
     *
     * @param string $field
     * @param string $message
     * @return array<string, mixed>
     */
    private function refused(string $field, string $message): array
    {
        return ['message' => $message, 'errors' => [$field => [$message]]];
    }

    /**
     * A statement of reasons in the API's shape.
     *
     * @param string $id
     * @return array<string, mixed>
     */
    private function statement(string $id): array
    {
        return [
            'restrictions' => ['removal'],
            'territories' => [],
            'duration' => null,
            'facts' => ['flagged' => [], 'reasons' => ['Refused by the fake.'], 'source' => 'own_initiative'],
            'automated' => ['detection' => true, 'decision' => true],
            'ground' => ['type' => 'terms', 'policy' => null, 'clauses' => [], 'terms_url' => null],
            'redress' => ['internal' => null, 'out_of_court' => true, 'judicial' => true],
            'locale' => 'en',
            'text' => "We have removed your content.\nReference: {$id}",
        ];
    }

    /**
     * A filed verdict with an appeal on it.
     *
     * @param string $id
     * @param array<string, mixed> $appeal
     * @return array<string, mixed>
     */
    private function record(string $id, array $appeal): array
    {
        return [
            'id' => $id,
            'decision' => 'block',
            'flagged' => [],
            'scores' => [],
            'signals' => [],
            'appeal' => $appeal + ['filed_at' => date(DATE_ATOM)],
        ];
    }

    /**
     * A sync batch: one verdict per item, with its index.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function batch(array $request): array
    {
        $items = array_values((array) ($request['body']['items'] ?? []));
        $results = [];

        foreach ($items as $index => $item) {
            $results[] = ['index' => $index] + $this->verdict($request, (array) $item);
        }

        return [
            'batch_id' => 'bat_fake',
            'status' => 'completed',
            'count' => count($items),
            'processed' => count($items),
            'failed' => 0,
            'credits_charged' => 0,
            'results' => $results,
            'credits' => $this->credits(),
        ];
    }

    /**
     * The status of the latest failure that applies to this request, or null to answer it.
     *
     * @param array<string, mixed> $request
     * @return int|null
     */
    private function failure(array $request): ?int
    {
        foreach (array_reverse($this->failures) as $failure) {
            if ($failure['when'] === null || ($failure['when'])($request)) {
                return $failure['status'];
            }
        }

        return null;
    }

    /**
     * The body the API sends with each failure, so the SDK builds the same exception.
     *
     * @param int $status
     * @return array<string, mixed>
     */
    private function failing(int $status): array
    {
        return match ($status) {
            401 => ['error' => ['code' => 'invalid_api_key', 'message' => 'The API key is not valid.']],
            402 => [
                'error' => ['code' => 'quota_exhausted', 'message' => 'Not enough credits for this call.'],
                'credits' => ['remaining' => 0, 'required' => 1, 'renews_at' => null],
            ],
            429 => [
                'error' => ['code' => 'rate_limited', 'message' => 'Too many requests. This is a rate limit, not a quota: retry in 1 seconds.'],
                'retry_after' => 1,
            ],
            default => ['message' => 'Service Unavailable'],
        };
    }

    /**
     * The latest answer that applies to this request, or null to allow it.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>|null
     */
    private function pick(array $request): ?array
    {
        foreach (array_reverse($this->answers) as $answer) {
            if ($answer['when'] === null || ($answer['when'])($request)) {
                return $answer;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function credits(): array
    {
        return ['remaining' => 2000, 'charged' => 0, 'renews_at' => null];
    }

    /**
     * @param (callable(array<string, mixed>): bool)|null $callback
     * @return list<array<string, mixed>>
     */
    private function matching(?callable $callback): array
    {
        return array_values(array_filter($this->sent, fn (array $request) => $callback === null || $callback($request)));
    }
}
