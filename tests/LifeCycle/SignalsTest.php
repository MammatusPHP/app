<?php

declare(strict_types=1);

namespace Mammatus\Tests\LifeCycle;

use Fiber;
use Mammatus\LifeCycle\Signals;
use Mammatus\LifeCycleEvents\Initialize;
use Mammatus\LifeCycleEvents\Shutdown;
use Mockery;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Promise;
use RuntimeException;
use WyriHaximus\TestUtilities\TestCase;

use function getmypid;
use function posix_kill;
use function React\Async\await;

use const SIGTERM;

final class SignalsTest extends TestCase
{
    #[Test]
    public function runThrough(): void
    {
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->expects('log')->with('debug', '[signals] Caught {signal} signal', ['listener' => 'signals', 'signal' => 'SIGINT'])->atLeast()->once();
        $logger->expects('log')->with(self::isString(), self::isString(), self::isArray())->times(12);

        $loop = Mockery::mock(LoopInterface::class);
        /** @phpstan-ignore staticMethod.internal */
        Loop::set($loop);
        $loop->expects('addSignal')->withArgs(static function (int $signal, callable $listener): bool {
            $listener($signal);

            return true;
        })->atLeast()->once();
        $loop->expects('removeSignal')->with(self::isInt(), self::isCallable())->atLeast()->once();
        $loop->expects('futureTick')->withArgs(static function (callable $listener): bool {
            $listener();

            return true;
        })->atLeast()->once();

        $eventDispatcher = Mockery::mock(EventDispatcherInterface::class);
        $eventDispatcher->expects('dispatch')->with(self::isInstanceOf(Shutdown::class))->atLeast()->once();

        new Signals($logger, $eventDispatcher)->handle(new Initialize());
    }

    /** They need a fiber for that, and the strictest loop doesn't allow those in a signal handler */
    #[Test]
    #[RequiresFunction('pcntl_signal')]
    public function shutdownListenersCanWait(): void
    {
        $loop = new StreamSelectLoop();
        /** @phpstan-ignore staticMethod.internal */
        Loop::set($loop);
        $events          = [];
        $eventDispatcher = Mockery::mock(EventDispatcherInterface::class);
        $eventDispatcher->expects('dispatch')->once()->andReturnUsing(static function (Shutdown $shutdown) use (&$events): Shutdown {
            $events[] = Fiber::getCurrent() instanceof Fiber ? 'in a fiber' : 'not in a fiber';
            await(new Promise(static function (callable $resolve): void {
                Loop::addTimer(0.01, static fn () => $resolve(null));
            }));
            $events[] = 'waited';

            return $shutdown;
        });

        new Signals(new NullLogger(), $eventDispatcher)->handle(new Initialize());
        $loop->addTimer(0.01, static fn (): bool => posix_kill((int) getmypid(), SIGTERM));
        $loop->run();

        self::assertSame(['in a fiber', 'waited'], $events);
    }

    /** The listeners after it don't run, so whatever those had to stop would keep the process going */
    #[Test]
    #[RequiresFunction('pcntl_signal')]
    public function failingShutdownListenerEndsTheProcess(): void
    {
        $loop = new StreamSelectLoop();
        /** @phpstan-ignore staticMethod.internal */
        Loop::set($loop);
        $eventDispatcher = Mockery::mock(EventDispatcherInterface::class);
        $eventDispatcher->expects('dispatch')->once()->andThrow(new RuntimeException('Listener failed'));

        new Signals(new NullLogger(), $eventDispatcher)->handle(new Initialize());
        $loop->addTimer(0.01, static fn (): bool => posix_kill((int) getmypid(), SIGTERM));
        $loop->addTimer(1, static function (): void {
        });

        $this->expectExceptionObject(new RuntimeException('Listener failed'));

        $loop->run();
    }
}
