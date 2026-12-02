<?php

declare(strict_types=1);

namespace Mercurius\Peer\Models;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\NullCancellation;
use Amp\Pipeline\Queue;
use Closure;
use IteratorAggregate;
use Throwable;
use Traversable;

use function Amp\async;
use function Amp\delay;
use function Mercurius\Peer\t;

/**
 * One call to a neighbour's model: the pieces it sends (ModelDelta) in order, then its result. The deadline of the call
 * is silence, not length: every piece and every sign of life prolongs the wait; `silence` seconds without either — the
 * call is broken (`network`); `deadline` seconds in all — `timeout`. A cancellation tells the neighbour to stop.
 *
 * spec: brief/network.md#запрос-к-текстовой-модели
 *
 * @implements IteratorAggregate<int, array<array-key, mixed>>
 */
final class ModelCallStream implements IteratorAggregate {
    /** @var Queue<array<array-key, mixed>> */
    private readonly Queue $events;
    /** @var DeferredFuture<array<array-key, mixed>> */
    private readonly DeferredFuture $result;
    private float $last;
    private readonly float $started;
    private string $cancelId = '';

    /** @param (Closure(): void)|null $cancel tells the neighbour to stop the call */
    public function __construct(
        private readonly float $silence = 120.0,
        private readonly float $deadline = 900.0,
        ?Cancellation $cancellation = null,
        private readonly ?Closure $cancel = null,
    ) {
        $this->events = new Queue(4096);
        $this->result = new DeferredFuture();
        $this->result->getFuture()->ignore();
        $this->started = $this->last = microtime(true);
        $cancellation ??= new NullCancellation();
        $this->cancelId = $cancellation->subscribe(function (CancelledException $e): void {
            if ($this->cancel !== null && !$this->done()) {
                async($this->cancel)->ignore();
            }
            $this->fail($e);
        });
        $unsubscribe = $cancellation;
        $this->result->getFuture()->finally(fn() => $unsubscribe->unsubscribe($this->cancelId))->ignore();
        async($this->watch(...))->ignore();
    }

    /**
     * A stream that is already over: an answer that came whole.
     *
     * @param array<array-key, mixed> $result
     */
    public static function finished(array $result): self {
        $stream = new self();
        $stream->complete($result);
        return $stream;
    }

    /**
     * A piece of the call or a sign of life (`alive`): both prolong the wait, only a piece is an event.
     *
     * @param array<array-key, mixed> $event
     */
    public function event(array $event): void {
        if ($this->done()) {
            return;
        }
        $this->last = microtime(true);
        if (($event['alive'] ?? false) === true) {
            return;
        }
        $this->events->pushAsync($event)->ignore();
    }

    /** @param array<array-key, mixed> $result */
    public function complete(array $result): void {
        if ($this->done()) {
            return;
        }
        $this->result->complete($result);
        $this->events->complete();
    }

    public function fail(Throwable $error): void {
        if ($this->done()) {
            return;
        }
        $this->result->error($error);
        $this->events->complete();
    }

    /** @phpstan-impure */
    public function done(): bool {
        return $this->result->isComplete();
    }

    /** @return Traversable<int, array<array-key, mixed>> */
    public function getIterator(): Traversable {
        foreach ($this->events->iterate() as $event) {
            yield $event;
        }
    }

    /**
     * The result of the call.
     *
     * @return array<array-key, mixed>
     * @throws ModelCallError the neighbour refused or the call broke
     * @throws CancelledException the call was cancelled here
     */
    public function result(): array {
        return $this->result->getFuture()->await();
    }

    private function watch(): void {
        $step = max(0.005, min($this->silence / 5.0, 1.0));
        while (!$this->done()) {
            delay($step);
            $now = microtime(true);
            if ($this->done()) {
                return;
            }
            if ($now - $this->started >= $this->deadline) {
                $this->stop(new ModelCallError('timeout', null, null, null, t('peer.models.deadline')));
            } elseif ($now - $this->last >= $this->silence) {
                $this->stop(new ModelCallError('network', null, null, null, t('peer.models.silence')));
            }
        }
    }

    private function stop(ModelCallError $error): void {
        if ($this->cancel !== null) {
            async($this->cancel)->ignore();
        }
        $this->fail($error);
    }
}
