<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Correlation\Infrastructure;

use Erpify\Shared\Correlation\Infrastructure\ScopedCorrelationContext;
use Erpify\Shared\Http\Infrastructure\CorrelationIdListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(ScopedCorrelationContext::class)]
final class ScopedCorrelationContextTest extends TestCase
{
    private const string REQUEST_ID = '019877c2-1f3a-7b8c-8d2e-1a2b3c4d5e6f';

    private const string CARRIED_ID = '019877c2-2a4b-7c9d-9e3f-2b3c4d5e6f7a';

    #[Test]
    public function itAnswersTheIdOfTheMainRequest(): void
    {
        $context = new ScopedCorrelationContext(new RequestStack([$this->requestCarrying(self::REQUEST_ID)]));

        $this->assertSame(self::REQUEST_ID, $context->current());
    }

    #[Test]
    public function aSubRequestAnswersItsMainRequestsId(): void
    {
        $context = new ScopedCorrelationContext(
            new RequestStack([$this->requestCarrying(self::REQUEST_ID), new Request()]),
        );

        $this->assertSame(self::REQUEST_ID, $context->current());
    }

    #[Test]
    #[DataProvider('provideARequestAttributeThatIsNotCanonicalIsNotAdoptedCases')]
    public function aRequestAttributeThatIsNotCanonicalIsNotAdopted(mixed $attribute): void
    {
        $request = new Request();
        $request->attributes->set(CorrelationIdListener::ATTRIBUTE_KEY, $attribute);

        $current = (new ScopedCorrelationContext(new RequestStack([$request])))->current();

        $this->assertTrue(CorrelationIdListener::isCanonical($current));
        $this->assertNotSame($attribute, $current);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideARequestAttributeThatIsNotCanonicalIsNotAdoptedCases(): iterable
    {
        yield 'absent' => [null];
        yield 'not a string' => [42];
        yield 'not a uuid' => ['not-a-uuid'];
        yield 'upper case' => [\strtoupper(self::REQUEST_ID)];
        yield 'a uuid of another version' => ['019877c2-1f3a-4b8c-8d2e-1a2b3c4d5e6f'];
        yield 'a trailing newline' => [self::REQUEST_ID . "\n"];
        yield 'an embedded newline' => [\substr(self::REQUEST_ID, 0, 18) . "\n" . \substr(self::REQUEST_ID, 19)];
        yield 'too long' => [self::REQUEST_ID . '0'];
    }

    #[Test]
    public function withNothingInFlightItMintsOneIdAndKeepsAnsweringIt(): void
    {
        $context = new ScopedCorrelationContext(new RequestStack());

        $first = $context->current();

        $this->assertTrue(CorrelationIdListener::isCanonical($first));
        $this->assertSame($first, $context->current(), 'what one process writes must correlate among itself');
    }

    #[Test]
    public function aDeliveryAnswersTheIdItsMessageCarried(): void
    {
        $context = new ScopedCorrelationContext(new RequestStack());
        $ofProcess = $context->current();

        $context->enterDelivery(self::CARRIED_ID);

        $this->assertSame(self::CARRIED_ID, $context->current());
        $this->assertNotSame($ofProcess, $context->current());
    }

    #[Test]
    public function enteringADeliveryAnswersTheIdItRunsUnder(): void
    {
        $context = new ScopedCorrelationContext(new RequestStack());

        $this->assertSame(self::CARRIED_ID, $context->enterDelivery(self::CARRIED_ID));

        $minted = $context->enterDelivery(null);
        $this->assertSame($minted, $context->current());

        $replaced = $context->enterDelivery('not-a-canonical-id');
        $this->assertSame($replaced, $context->current());
        $this->assertTrue(CorrelationIdListener::isCanonical($replaced));
    }

    #[Test]
    public function aDeliveryIsAnsweredAheadOfARequestAndTheRequestOnceItIsLeft(): void
    {
        $context = new ScopedCorrelationContext(new RequestStack([$this->requestCarrying(self::REQUEST_ID)]));

        $context->enterDelivery(self::CARRIED_ID);
        $this->assertSame(self::CARRIED_ID, $context->current());

        $context->leaveDelivery();
        $this->assertSame(self::REQUEST_ID, $context->current());
    }

    #[Test]
    public function aRequestIsStillAnsweredAfterItLeftTheStackUntilItIsLeft(): void
    {
        $stack = new RequestStack();
        $context = new ScopedCorrelationContext($stack);
        $ofProcess = $context->current();

        $this->rememberARequestThatHasLeftTheStack($stack, $context);

        $this->assertSame(self::REQUEST_ID, $context->current(), 'the terminate phase runs with an empty stack');

        $context->leaveRequest();

        $this->assertSame($ofProcess, $context->current(), 'leaving a request answers the process again');
    }

    #[Test]
    public function enteringARequestThatCarriesNoCanonicalIdForgetsThePreviousOne(): void
    {
        $stack = new RequestStack([$this->requestCarrying(self::REQUEST_ID)]);
        $context = new ScopedCorrelationContext($stack);
        $context->enterRequest();
        $stack->pop();
        $stack->push(new Request());

        $context->enterRequest();
        $stack->pop();

        $this->assertNotSame(self::REQUEST_ID, $context->current());
    }

    #[Test]
    public function aDeliveryThatCarriedNoIdGetsAFreshOneOfItsOwn(): void
    {
        $context = new ScopedCorrelationContext(new RequestStack());
        $ofProcess = $context->current();

        $context->enterDelivery(null);
        $first = $context->current();

        $this->assertTrue(CorrelationIdListener::isCanonical($first));
        $this->assertNotSame($ofProcess, $first, 'a tick must not share the id of the worker that ran it');
        $this->assertSame($first, $context->current());

        $context->enterDelivery(null);

        $this->assertNotSame($first, $context->current(), 'two unstamped deliveries are two units of work');
    }

    #[Test]
    public function aCarriedIdThatIsNotCanonicalIsReplacedRatherThanAdopted(): void
    {
        $context = new ScopedCorrelationContext(new RequestStack());

        $context->enterDelivery('00000000-0000-4000-8000-000000000000');

        $this->assertTrue(CorrelationIdListener::isCanonical($context->current()));
    }

    #[Test]
    public function leavingADeliveryStopsAnsweringItsId(): void
    {
        $context = new ScopedCorrelationContext(new RequestStack());
        $ofProcess = $context->current();
        $context->enterDelivery(self::CARRIED_ID);

        $context->leaveDelivery();

        $this->assertSame($ofProcess, $context->current());
    }

    #[Test]
    public function aResetForgetsTheDeliveryTheRememberedRequestAndTheProcessId(): void
    {
        $stack = new RequestStack();
        $context = new ScopedCorrelationContext($stack);
        $ofProcess = $context->current();
        $this->rememberARequestThatHasLeftTheStack($stack, $context);
        $context->enterDelivery(self::CARRIED_ID);

        $this->resetAsTheKernelAndTheWorkerDo($context);

        $afterReset = $context->current();
        $this->assertNotSame(self::CARRIED_ID, $afterReset);
        $this->assertNotSame(self::REQUEST_ID, $afterReset);
        $this->assertNotSame($ofProcess, $afterReset);
    }

    /**
     * The state the terminate phase runs in: the request was on the stack when its scope opened, and is gone.
     */
    private function rememberARequestThatHasLeftTheStack(RequestStack $stack, ScopedCorrelationContext $context): void
    {
        $stack->push($this->requestCarrying(self::REQUEST_ID));
        $context->enterRequest();
        $stack->pop();
    }

    private function resetAsTheKernelAndTheWorkerDo(ResetInterface $service): void
    {
        $service->reset();
    }

    private function requestCarrying(string $correlationId): Request
    {
        $request = new Request();
        $request->attributes->set(CorrelationIdListener::ATTRIBUTE_KEY, $correlationId);

        return $request;
    }
}
