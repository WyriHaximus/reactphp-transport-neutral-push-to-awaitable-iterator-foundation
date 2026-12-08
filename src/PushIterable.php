<?php

declare(strict_types=1);

namespace WyriHaximus\React\TransportNeutralPushToAwaitableIteratorFoundation;

use Closure;
use Generator;
use IteratorAggregate;
use LogicException;
use React\Promise\Deferred;
use SplQueue;
use Throwable;
use Traversable;

use function React\Async\await;

/**
 * @template TValue
 * @implements IteratorAggregate<int, TValue>
 * @api
 */
final class PushIterable implements IteratorAggregate
{
    /** @var SplQueue<TValue> */
    private readonly SplQueue $queue;

    /** @var Closure(): void|null */
    private Closure|null $onDispose;

    /** @var Closure(Throwable): void|null */
    private Closure|null $onDisposeError = null;

    /** @var Deferred<null>|null */
    private Deferred|null $waiter = null;

    private bool $iteratorCreated = false;
    private bool $terminal        = false;
    private bool $disposed        = false;
    private bool $cleanupInvoked  = false;

    private Throwable|null $failure = null;

    /** @param callable(): void $onDispose Runs synchronously once, when the iterable ends or is disposed. Exceptions it throws are swallowed. */
    public function __construct(callable $onDispose)
    {
        $this->queue     = new SplQueue();
        $this->onDispose = Closure::fromCallable($onDispose);
    }

    /** @return self<mixed> */
    public static function withoutCleanup(): self
    {
        return new self(static function (): void {
        });
    }

    /**
     * Like the constructor, but exceptions thrown by `$onDispose` are passed to `$onDisposeError` instead of being
     * swallowed. Exceptions thrown by `$onDisposeError` propagate to the caller of the terminating method.
     *
     * @param callable(): void          $onDispose
     * @param callable(Throwable): void $onDisposeError
     *
     * @return self<mixed>
     */
    public static function withCleanupErrorHandler(callable $onDispose, callable $onDisposeError): self
    {
        $items                 = new self($onDispose);
        $items->onDisposeError = Closure::fromCallable($onDisposeError);

        return $items;
    }

    public function __destruct()
    {
        $this->dispose();
    }

    /**
     * Queue a value for the consumer. Values pushed after a terminal signal are ignored.
     *
     * @param TValue $value
     */
    public function push(mixed $value): void
    {
        if ($this->terminal) {
            return;
        }

        $this->queue->enqueue($value);
        $this->wakeWaiter();
    }

    /** Mark normal completion. Buffered values are yielded before iteration ends. */
    public function complete(): void
    {
        $this->terminate();
    }

    /**
     * Fail the source. Buffered values are yielded before the failure is thrown to the consumer.
     */
    public function fail(Throwable $failure): void
    {
        if ($this->terminal) {
            return;
        }

        $this->failure = $failure;
        $this->terminate();
    }

    /**
     * End iteration, discard buffered values, and release the source.
     *
     * This is idempotent. Cleanup runs synchronously before this method returns. Adapters that need deferred
     * cleanup should schedule it themselves inside the `$onDispose` callback.
     */
    public function dispose(): void
    {
        if ($this->disposed) {
            return;
        }

        $this->disposed = true;
        $this->terminal = true;
        $this->failure  = null;

        while (! $this->queue->isEmpty()) {
            $this->queue->dequeue();
        }

        $this->invokeCleanup();
        $this->wakeWaiter();
    }

    /** @return Traversable<int, TValue> */
    public function getIterator(): Traversable
    {
        if ($this->iteratorCreated) {
            throw new LogicException('A PushIterable can only be iterated once.');
        }

        $this->iteratorCreated = true;

        return $this->iterate();
    }

    /**
     * Block until a value is buffered or the iterable has ended.
     *
     * Returns `true` when a value is buffered and `false` once finished. When the buffer is empty and a failure is
     * pending, that failure is thrown once; afterwards the iterable reports finished.
     */
    public function waitForNext(): bool
    {
        while (true) {
            if (! $this->queue->isEmpty()) {
                return true;
            }

            if ($this->terminal) {
                if ($this->failure instanceof Throwable) {
                    $failure       = $this->failure;
                    $this->failure = null;

                    throw $failure;
                }

                return false;
            }

            $this->waiter ??= new Deferred();
            await($this->waiter->promise());
        }
    }

    /**
     * Dequeue the next buffered value. Call `waitForNext()` first.
     *
     * @return TValue
     *
     * @throws LogicException When no value is buffered.
     */
    public function take(): mixed
    {
        if ($this->queue->isEmpty()) {
            throw new LogicException('No value is buffered, call waitForNext() first.');
        }

        return $this->queue->dequeue();
    }

    /**
     * True once the iterable has terminated and no values are buffered. A pending failure is still thrown by
     * `waitForNext()`.
     */
    public function isFinished(): bool
    {
        return $this->terminal && $this->queue->isEmpty();
    }

    /** @return Generator<int, TValue, mixed, void> */
    private function iterate(): Generator
    {
        $key = 0;

        while ($this->waitForNext()) {
            yield $key++ => $this->take();
        }
    }

    private function terminate(): void
    {
        if ($this->terminal) {
            return;
        }

        $this->terminal = true;

        $this->invokeCleanup();
        $this->wakeWaiter();
    }

    private function invokeCleanup(): void
    {
        if ($this->cleanupInvoked) {
            return;
        }

        $this->cleanupInvoked = true;
        $onDispose            = $this->onDispose;
        $this->onDispose      = null;

        try {
            $onDispose?->__invoke();
        } catch (Throwable $cleanupFailure) {
            $this->onDisposeError?->__invoke($cleanupFailure);
        }
    }

    private function wakeWaiter(): void
    {
        $waiter       = $this->waiter;
        $this->waiter = null;
        $waiter?->resolve(null);
    }
}
