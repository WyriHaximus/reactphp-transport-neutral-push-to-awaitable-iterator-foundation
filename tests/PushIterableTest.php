<?php

declare(strict_types=1);

namespace WyriHaximus\React\TransportNeutralPushToAwaitableIteratorFoundation\Tests;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use React\EventLoop\Loop;
use RuntimeException;
use Throwable;
use WeakReference;
use WyriHaximus\AsyncTestUtilities\AsyncTestCase;
use WyriHaximus\React\TransportNeutralPushToAwaitableIteratorFoundation\PushIterable;

use function bin2hex;
use function gc_collect_cycles;
use function iterator_to_array;
use function random_bytes;
use function React\Async\async;
use function React\Async\await;

final class PushIterableTest extends AsyncTestCase
{
    #[Test]
    public function iterableCanOnlyBeConsumedOnce(): void
    {
        $items = PushIterable::withoutCleanup();
        $items->getIterator();

        self::expectException(LogicException::class);
        $items->getIterator();
    }

    #[Test]
    public function queuedValuesAreYieldedInFifoOrderWithSequentialKeys(): void
    {
        $items = PushIterable::withoutCleanup();
        $items->push('first');
        $items->push('second');
        $items->complete();

        $actual = [];
        foreach ($items as $key => $value) {
            $actual[$key] = $value;
        }

        self::assertSame([0 => 'first', 1 => 'second'], $actual);
    }

    #[Test]
    public function completionWithNoQueuedValuesEndsIteration(): void
    {
        $items = PushIterable::withoutCleanup();
        $items->complete();

        self::assertSame([], iterator_to_array($items, true));
    }

    #[Test]
    public function valuesPushedWhileWaitingWakeTheIteratorInOrder(): void
    {
        $items    = PushIterable::withoutCleanup();
        $consumer = async(static function () use ($items): array {
            $values = [];
            foreach ($items as $key => $value) {
                $values[$key] = $value;
            }

            return $values;
        })();

        Loop::futureTick(static function () use ($items): void {
            $items->push('first');
            $items->push('second');
            $items->complete();
        });

        self::assertSame([0 => 'first', 1 => 'second'], await($consumer));
    }

    #[Test]
    public function failureDrainsQueuedValuesBeforeThrowing(): void
    {
        $failure = new RuntimeException('source failed');
        $items   = PushIterable::withoutCleanup();
        $items->push('buffered');
        $items->fail($failure);

        $values = [];
        try {
            foreach ($items as $value) {
                $values[] = $value;
            }

            self::fail('Expected the source failure to be thrown.');
        } catch (RuntimeException $actual) {
            self::assertSame($failure, $actual);
        }

        self::assertSame(['buffered'], $values);
    }

    #[Test]
    public function failureWhileWaitingPropagatesToTheConsumer(): void
    {
        $failure  = new RuntimeException('source failed while waiting');
        $items    = PushIterable::withoutCleanup();
        $consumer = async(static function () use ($items): array {
            $values = [];
            foreach ($items as $value) {
                $values[] = $value;
            }

            return $values;
        })();

        Loop::futureTick(static function () use ($items, $failure): void {
            $items->fail($failure);
        });

        try {
            await($consumer);
            self::fail('Expected the source failure to be thrown.');
        } catch (RuntimeException $actual) {
            self::assertSame($failure, $actual);
        }
    }

    #[Test]
    public function earlyBreakAndReleaseOfFinalReferenceRunsCleanupOnce(): void
    {
        $cleanupCalls = 0;
        $items        = new PushIterable(static function () use (&$cleanupCalls): void {
            $cleanupCalls++;
        });

        /** @var WeakReference<PushIterable<int>> $weakItems */
        $weakItems = WeakReference::create($items);
        $callback  = static function (int $value) use ($weakItems): void {
            $items = $weakItems->get();
            if (! ($items instanceof PushIterable)) {
                return;
            }

            $items->push($value);
        };

        $items->push(1);
        foreach ($items as $value) {
            self::assertSame(1, $value);
            break;
        }

        unset($items);
        gc_collect_cycles();

        self::assertNull($weakItems->get());

        $callback(2);
        self::assertSame(1, $cleanupCalls);
    }

    #[Test]
    public function disposeWakesWaiterDiscardsValuesAndIgnoresLaterSignals(): void
    {
        $cleanupCalls = 0;
        $items        = new PushIterable(static function () use (&$cleanupCalls): void {
            $cleanupCalls++;
        });
        $consumer     = async(static function () use ($items): array {
            $values = [];
            foreach ($items as $value) {
                $values[] = $value;
            }

            return $values;
        })();

        Loop::futureTick(static function () use ($items): void {
            $items->dispose();
            $items->push('late');
            $items->complete();
            $items->fail(new RuntimeException('late failure'));
            $items->dispose();
        });

        self::assertSame([], await($consumer));
        self::assertSame(1, $cleanupCalls);
    }

    #[Test]
    public function disposeDiscardsValuesAlreadyBuffered(): void
    {
        $items = PushIterable::withoutCleanup();
        $items->push('discarded');
        $items->dispose();

        self::assertSame([], iterator_to_array($items, true));
    }

    #[Test]
    public function cleanupExceptionDoesNotBreakTerminalStateOrRepeatCleanup(): void
    {
        $cleanupCalls = 0;
        $items        = new PushIterable(static function () use (&$cleanupCalls): never {
            $cleanupCalls++;

            throw new RuntimeException('cleanup failed');
        });

        $items->push('buffered');
        $items->complete();
        $items->complete();
        $items->fail(new RuntimeException('ignored failure'));

        self::assertSame(['buffered'], iterator_to_array($items, true));
        $items->dispose();
        self::assertSame(1, $cleanupCalls);
    }

    #[Test]
    public function sourceCallbackCannotRetainIterableAndLatePushAfterDisposeIsIgnored(): void
    {
        $cleanupCalls = 0;
        $items        = new PushIterable(static function () use (&$cleanupCalls): void {
            $cleanupCalls++;
        });

        /** @var WeakReference<PushIterable<int>> $weakItems */
        $weakItems = WeakReference::create($items);
        $callback  = static function (int $value) use ($weakItems): void {
            $items = $weakItems->get();
            if (! ($items instanceof PushIterable)) {
                return;
            }

            $items->push($value);
        };

        $items->dispose();
        $callback(1);

        self::assertSame([], iterator_to_array($items, true));

        unset($items);
        gc_collect_cycles();

        self::assertNull($weakItems->get());
        $callback(2);
        self::assertSame(1, $cleanupCalls);
    }

    #[Test]
    public function pullApiReturnsTrueWhileValuesAreBufferedAndTakeDequeuesInFifoOrder(): void
    {
        $items = PushIterable::withoutCleanup();
        $items->push('first');
        $items->push('second');

        self::assertTrue($items->waitForNext());
        self::assertTrue($items->waitForNext());
        self::assertSame('first', $items->take());
        self::assertSame('second', $items->take());
        self::assertFalse($items->isFinished());
    }

    #[Test]
    public function pullApiWaitBlocksUntilAValueIsPushed(): void
    {
        $items    = PushIterable::withoutCleanup();
        $consumer = async(static function () use ($items): array {
            $values = [];
            while ($items->waitForNext()) {
                $values[] = $items->take();
            }

            return $values;
        })();

        Loop::futureTick(static function () use ($items): void {
            $items->push('first');
            $items->push('second');
            $items->complete();
        });

        self::assertSame(['first', 'second'], await($consumer));
    }

    #[Test]
    public function everyPendingPullWaiterIsWokenByAPush(): void
    {
        $items  = PushIterable::withoutCleanup();
        $first  = async(static fn (): bool => $items->waitForNext())();
        $second = async(static fn (): bool => $items->waitForNext())();

        Loop::futureTick(static function () use ($items): void {
            $items->push('value');
        });

        self::assertTrue(await($first));
        self::assertTrue(await($second));
    }

    #[Test]
    public function pullApiThrowsPendingFailureOnceAfterDrainingBufferedValues(): void
    {
        $failure = new RuntimeException('source failed');
        $items   = PushIterable::withoutCleanup();
        $items->push('buffered');
        $items->fail($failure);

        self::assertTrue($items->waitForNext());
        self::assertSame('buffered', $items->take());

        try {
            $items->waitForNext();
            self::fail('Expected the source failure to be thrown.');
        } catch (RuntimeException $actual) {
            self::assertSame($failure, $actual);
        }

        self::assertFalse($items->waitForNext());
        self::assertTrue($items->isFinished());
    }

    #[Test]
    public function pullApiWaiterReceivesFailureRaisedWhileWaiting(): void
    {
        $failure  = new RuntimeException('source failed while waiting');
        $items    = PushIterable::withoutCleanup();
        $consumer = async(static fn (): bool => $items->waitForNext())();

        Loop::futureTick(static function () use ($items, $failure): void {
            $items->fail($failure);
        });

        try {
            await($consumer);
            self::fail('Expected the source failure to be thrown.');
        } catch (RuntimeException $actual) {
            self::assertSame($failure, $actual);
        }

        self::assertFalse($items->waitForNext());
    }

    #[Test]
    public function failureAfterCompletionIsIgnoredByThePullApi(): void
    {
        $items = PushIterable::withoutCleanup();
        $items->complete();
        $items->fail(new RuntimeException('ignored failure'));

        self::assertFalse($items->waitForNext());
    }

    #[Test]
    public function disposeDuringPendingWaitEndsTheWaitWithoutAValue(): void
    {
        $items    = PushIterable::withoutCleanup();
        $consumer = async(static fn (): bool => $items->waitForNext())();

        Loop::futureTick(static function () use ($items): void {
            $items->dispose();
        });

        self::assertFalse(await($consumer));
    }

    #[Test]
    #[DataProvider('nothingBufferedProvider')]
    public function takeThrowsWhenNothingIsBuffered(Closure $prepare): void
    {
        $items = PushIterable::withoutCleanup();
        $prepare($items);

        self::expectException(LogicException::class);
        $items->take();
    }

    #[Test]
    #[DataProvider('endingSignalProvider')]
    public function pullApiIgnoresPushesAfterATerminalSignal(Closure $terminate): void
    {
        $items = PushIterable::withoutCleanup();
        $terminate($items);
        $items->push('late');

        self::assertFalse($items->waitForNext());
        self::assertTrue($items->isFinished());
    }

    #[Test]
    #[DataProvider('randomValueCountProvider')]
    public function pullApiDrainsRandomValuesInOrder(int $count): void
    {
        $expected = [];
        $items    = PushIterable::withoutCleanup();
        for ($i = 0; $i < $count; $i++) {
            $value      = bin2hex(random_bytes(4));
            $expected[] = $value;
            $items->push($value);
        }

        $items->complete();

        $actual = [];
        while ($items->waitForNext()) {
            $actual[] = $items->take();
        }

        self::assertSame($expected, $actual);
        self::assertTrue($items->isFinished());
    }

    #[Test]
    #[DataProvider('terminalSignalProvider')]
    public function cleanupRunsSynchronouslyBeforeTheSignalReturns(Closure $terminate): void
    {
        $cleanupCalls = 0;
        $items        = new PushIterable(static function () use (&$cleanupCalls): void {
            $cleanupCalls++;
        });

        $terminate($items);

        self::assertSame(1, $cleanupCalls);
    }

    #[Test]
    #[DataProvider('terminalSignalProvider')]
    public function cleanupExceptionIsReportedToTheErrorHandlerForEveryTerminalSignal(Closure $terminate): void
    {
        $cleanupFailure = new RuntimeException('cleanup failed');
        $reported       = [];
        $items          = PushIterable::withCleanupErrorHandler(
            static function () use ($cleanupFailure): never {
                throw $cleanupFailure;
            },
            static function (Throwable $failure) use (&$reported): void {
                $reported[] = $failure;
            },
        );

        $terminate($items);

        self::assertSame([$cleanupFailure], $reported);
    }

    #[Test]
    public function cleanupExceptionIsSwallowedWithoutAnErrorHandler(): void
    {
        $items = new PushIterable(static function (): never {
            throw new RuntimeException('cleanup failed');
        });

        $items->dispose();
        $items->dispose();

        self::assertFalse($items->waitForNext());
    }

    /** @return iterable<string, array{Closure(PushIterable<mixed>): void}> */
    public static function nothingBufferedProvider(): iterable
    {
        yield 'completed' => [
            static function (PushIterable $items): void {
                $items->complete();
            },
        ];

        yield 'drained' => [
            static function (PushIterable $items): void {
                $items->push('value');
                $items->take();
            },
        ];

        yield 'disposed' => [
            static function (PushIterable $items): void {
                $items->push('value');
                $items->dispose();
            },
        ];
    }

    /** @return iterable<string, array{Closure(PushIterable<mixed>): void}> */
    public static function terminalSignalProvider(): iterable
    {
        yield 'complete' => [
            static function (PushIterable $items): void {
                $items->complete();
            },
        ];

        yield 'fail' => [
            static function (PushIterable $items): void {
                $items->fail(new RuntimeException('source failed'));
            },
        ];

        yield 'dispose' => [
            static function (PushIterable $items): void {
                $items->dispose();
            },
        ];
    }

    /** @return iterable<string, array{Closure(PushIterable<mixed>): void}> */
    public static function endingSignalProvider(): iterable
    {
        yield 'complete' => [
            static function (PushIterable $items): void {
                $items->complete();
            },
        ];

        yield 'dispose' => [
            static function (PushIterable $items): void {
                $items->dispose();
            },
        ];
    }

    /** @return iterable<string, array{int}> */
    public static function randomValueCountProvider(): iterable
    {
        yield 'none' => [0];
        yield 'one' => [1];
        yield 'few' => [2];
        yield 'many' => [64];
    }
}
