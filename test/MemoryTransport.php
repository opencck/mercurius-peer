<?php

declare(strict_types=1);

namespace Mercurius\Peer\Test;

use Amp\Cancellation;
use Amp\Pipeline\ConcurrentIterator;
use Amp\Pipeline\Queue;
use Mercurius\Peer\A2aTransport;

/** One end of a connection in memory: what one end sends, the other receives, in order. */
final class MemoryTransport implements A2aTransport {
    /** @var Queue<string> */
    private Queue $inbox;
    /** @var ConcurrentIterator<string> */
    private ConcurrentIterator $frames;
    private ?self $other = null;
    private bool $closed = false;
    /** @var list<string> every frame this end sent */
    public array $sent = [];
    /** @var list<string> every frame this end received */
    public array $received = [];

    private function __construct() {
        $this->inbox = new Queue(1000);
        $this->frames = $this->inbox->iterate();
    }

    /** @return array{self, self} two ends of one connection */
    public static function pair(): array {
        $one = new self();
        $two = new self();
        $one->other = $two;
        $two->other = $one;
        return [$one, $two];
    }

    public function send(string $text): void {
        if ($this->closed || $this->other === null || $this->other->closed) {
            throw new \RuntimeException('closed');
        }
        $this->sent[] = $text;
        $this->other->inbox->pushAsync($text)->ignore();
    }

    public function receive(?Cancellation $cancellation = null): ?string {
        if ($this->closed) {
            return null;
        }
        try {
            if (!$this->frames->continue($cancellation)) {
                return null;
            }
            $frame = $this->frames->getValue();
            $this->received[] = $frame;
            return $frame;
        } catch (\Amp\Pipeline\DisposedException) {
            return null;
        }
    }

    /**
     * The next frame as JSON; null — none came in time.
     *
     * @return array<array-key, mixed>|null
     */
    public function next(float $timeout = 1.0): ?array {
        try {
            $text = $this->receive(new \Amp\TimeoutCancellation($timeout));
        } catch (\Amp\CancelledException) {
            return null;
        }
        /** @var mixed $data */
        $data = $text === null ? null : json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $message */
    public function json(array $message): void {
        $this->send(json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function close(): void {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if (!$this->inbox->isComplete()) {
            $this->inbox->complete();
        }
        $other = $this->other;
        if ($other !== null && !$other->closed) {
            $other->closed = true;
            if (!$other->inbox->isComplete()) {
                $other->inbox->complete();
            }
        }
    }

    public function isClosed(): bool {
        return $this->closed;
    }
}
