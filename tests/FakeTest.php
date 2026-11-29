<?php

namespace EduLazaro\Laratox\Tests;

use EduLazaro\Laratox\Facades\ToxicFilter;
use Illuminate\Support\Facades\Http;
use ToxicFilter\Client;
use ToxicFilter\Exception\ApiError;
use ToxicFilter\Exception\AuthenticationError;
use ToxicFilter\Exception\InvalidRequest;
use ToxicFilter\Exception\NotFound;
use ToxicFilter\Exception\ServerError;

class FakeTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    /**
     * @return void
     */
    public function test_everything_is_allowed_by_default(): void
    {
        $fake = ToxicFilter::fake();

        $verdict = ToxicFilter::text('hello there')->reference('comment_1')->check();

        $this->assertTrue($verdict->allowed());
        $this->assertSame('comment_1', $verdict->reference());
        $fake->assertSent(fn (array $request) => $request['path'] === '/api/v1/text' && $request['body']['content'] === 'hello there');
        $fake->assertSentCount(1);
    }

    /**
     * @return void
     */
    public function test_it_blocks_and_holds_when_told(): void
    {
        $fake = ToxicFilter::fake()->shouldBlock('spam', 'Contains a referral link');

        $blocked = ToxicFilter::text('join via my link')->check();

        $this->assertTrue($blocked->blocked());
        $this->assertSame(['spam'], $blocked->flagged());
        $this->assertSame(0.95, $blocked->score('spam'));
        $this->assertSame(['Contains a referral link'], $blocked->reasons());

        $fake->shouldReview('toxicity');
        $this->assertTrue(ToxicFilter::text('meh')->check()->needsReview());

        $fake->shouldAllow();
        $this->assertTrue(ToxicFilter::text('meh')->check()->allowed());
    }

    /**
     * @return void
     */
    public function test_an_answer_can_apply_to_some_requests_only(): void
    {
        ToxicFilter::fake()->shouldBlock('spam', when: fn (array $request) => str_contains($request['body']['content'] ?? '', 'casino'));

        $this->assertTrue(ToxicFilter::text('best casino bonus')->check()->blocked());
        $this->assertTrue(ToxicFilter::text('good morning')->check()->allowed());
    }

    /**
     * @return void
     */
    public function test_an_injected_client_is_the_fake_too(): void
    {
        $fake = ToxicFilter::fake()->shouldBlock();

        $this->assertTrue(app(Client::class)->name('admin_official')->blocked());
        $fake->assertSent(fn (array $request) => $request['path'] === '/api/v1/name');
    }

    /**
     * @return void
     */
    public function test_a_batch_answers_every_item(): void
    {
        ToxicFilter::fake()->shouldBlock('spam', when: fn (array $request) => ($request['body']['content'] ?? '') === 'spam');

        $verdicts = ToxicFilter::batch([
            ['kind' => 'text', 'content' => 'hello'],
            ['kind' => 'text', 'content' => 'spam'],
        ])->verdicts();

        $this->assertTrue($verdicts[0]->allowed());
        $this->assertTrue($verdicts[1]->blocked());
    }

    /**
     * @return void
     */
    public function test_recent_batches_answer_an_empty_list(): void
    {
        ToxicFilter::fake();

        $this->assertSame([], ToxicFilter::batches());
    }

    /**
     * @return void
     */
    public function test_an_endpoint_it_does_not_model_is_a_404(): void
    {
        ToxicFilter::fake();

        $this->expectException(NotFound::class);

        ToxicFilter::keys();
    }

    /**
     * @return void
     */
    public function test_it_fails_like_the_api_when_it_cannot_answer(): void
    {
        $failures = [
            503 => fn (ApiError $e) => $this->assertInstanceOf(ServerError::class, $e),
            429 => fn (ApiError $e) => $this->assertSame(1, $e->retryAfter()),
            402 => fn (ApiError $e) => $this->assertSame([0, 1], [$e->remaining(), $e->required()]),
            401 => fn (ApiError $e) => $this->assertInstanceOf(AuthenticationError::class, $e),
            0 => fn (ApiError $e) => $this->assertSame([ServerError::class, 0], [$e::class, $e->status]),
        ];

        foreach ($failures as $status => $check) {
            $fake = ToxicFilter::fake()->shouldFail($status);

            try {
                ToxicFilter::text('hola')->check();
                $this->fail("A {$status} was answered with a verdict.");
            } catch (ApiError $e) {
                $this->assertSame($status, $e->status);
                $check($e);
            }

            $fake->assertSentCount(1);
        }
    }

    /**
     * @return void
     */
    public function test_a_failure_can_apply_to_some_requests_only_and_be_cleared(): void
    {
        $fake = ToxicFilter::fake()->shouldFail(503, fn (array $request) => $request['path'] === '/api/v1/url');

        $this->assertTrue(ToxicFilter::text('hola')->check()->allowed());

        try {
            ToxicFilter::url('https://example.com')->check();
            $this->fail('The url check was answered.');
        } catch (ServerError) {
        }

        $fake->shouldAllow();
        $this->assertTrue(ToxicFilter::url('https://example.com')->check()->allowed());
    }

    /**
     * @return void
     */
    public function test_a_held_verdict_can_be_listed_resolved_and_judged(): void
    {
        $fake = ToxicFilter::fake()->shouldReview('harassment', 'Aimed at the author.', 0.84);

        $held = ToxicFilter::text('You clearly never cooked this.')->reference('comment_7')->check();
        $fake->shouldAllow();
        ToxicFilter::text('Lovely recipe.')->check();

        $queue = ToxicFilter::records();
        $this->assertCount(1, $queue['records']);
        $this->assertSame($held->id(), $queue['records'][0]->id());
        $this->assertSame('comment_7', $queue['records'][0]->reference());

        $resolved = ToxicFilter::resolve($held->id(), 'approved', 'Lucía', 'Harsh, but about the recipe.');
        $this->assertSame('approved', $resolved->reviewState());
        $this->assertSame('Lucía', $resolved->resolvedBy());

        $this->assertSame([], ToxicFilter::records()['records']);
        $this->assertCount(2, ToxicFilter::records(['state' => 'any'])['records']);
        $this->assertCount(1, ToxicFilter::records(['state' => 'resolved'])['records']);

        $judged = ToxicFilter::feedback($held->id(), 'false_positive', 'Rude to the dish, not to anyone.');
        $this->assertSame('false_positive', $judged->feedback()['verdict']);
        $this->assertSame('approved', ToxicFilter::record($held->id())->reviewState());
        $fake->assertSent(fn (array $request) => $request['path'] === '/api/v1/records/' . $held->id() . '/resolve' && $request['body']['moderator'] === 'Lucía');
    }

    /**
     * @return void
     */
    public function test_a_verdict_it_never_gave_is_a_404_like_on_the_api(): void
    {
        ToxicFilter::fake();

        $this->expectException(NotFound::class);

        ToxicFilter::resolve('mod_never_given', 'approved');
    }

    /**
     * @return void
     */
    public function test_an_unknown_action_or_judgement_is_refused_like_the_api_does(): void
    {
        ToxicFilter::fake()->shouldReview();
        $verdict = ToxicFilter::text('Held.')->check();

        try {
            ToxicFilter::resolve($verdict->id(), 'published');
            $this->fail('An unknown action was accepted.');
        } catch (InvalidRequest) {
        }

        $this->expectException(InvalidRequest::class);

        ToxicFilter::feedback($verdict->id(), 'wrong');
    }

    /**
     * @return void
     */
    public function test_nothing_sent_can_be_asserted(): void
    {
        ToxicFilter::fake()->assertNothingSent();
    }

    /**
     * The global alias and the SDK's `ToxicFilter\` namespace do not collide.
     *
     * @return void
     */
    public function test_the_alias_and_the_sdk_namespace_do_not_collide(): void
    {
        \ToxicFilter::fake()->shouldBlock();

        $this->assertTrue(\ToxicFilter::text('x')->check()->blocked());
        $this->assertTrue(app(\ToxicFilter\Client::class)->text('x')->blocked());
    }

    /**
     * More locales than the API accepts is refused, like the API does.
     *
     * @return void
     */
    public function test_too_many_locales_is_refused_like_the_api_does(): void
    {
        ToxicFilter::fake();

        ToxicFilter::text('hola')->locale('es', 'en', 'pt', 'fr', 'it', 'de', 'nl', 'ca', 'pl', 'ru')->check();

        $this->expectException(\ToxicFilter\Exception\InvalidRequest::class);

        ToxicFilter::text('hola')->locale('es', 'en', 'pt', 'fr', 'it', 'de', 'nl', 'ca', 'pl', 'ru', 'tr')->check();
    }

    /**
     * @return void
     */
    public function test_blocks_carry_a_statement_and_appeals_are_answered(): void
    {
        $fake = ToxicFilter::fake()->withStatements()->shouldBlock('spam', 'Contains a link');

        $verdict = ToxicFilter::text('buy now')->check();

        $this->assertSame('removal', $verdict->statement()['restrictions'][0]);
        $this->assertStringContainsString('We have removed your content.', $verdict->statementText());
        $this->assertSame('removal', ToxicFilter::statement($verdict->id())['restrictions'][0]);

        $this->assertSame('open', ToxicFilter::appeal($verdict->id(), 'Not spam.')->appeal()['state']);

        $decided = ToxicFilter::resolveAppeal($verdict->id(), 'reversed', 'ana', 'A recipe.');
        $this->assertSame('reversed', $decided->appeal()['state']);
        $this->assertStringContainsString('A recipe.', $decided->appealDecision());

        $this->assertSame([], ToxicFilter::transparency('2026-10-01')['statements']);
        $fake->assertSent(fn ($request) => $request['path'] === '/api/v1/records/' . $verdict->id() . '/appeal/resolve');
    }

    /**
     * @return void
     */
    public function test_without_statements_there_is_none(): void
    {
        ToxicFilter::fake()->shouldBlock();

        $verdict = ToxicFilter::text('buy now')->check();

        $this->assertNull($verdict->statement());
    }
}
