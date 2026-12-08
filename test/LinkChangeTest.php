<?php

declare(strict_types=1);

namespace Mercurius\Peer\Test;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Peer\A2aLinks;
use Mercurius\Peer\A2aSocket;

use function Amp\delay;

/**
 * Who uses a neighbour over its connection hears when the neighbour became reachable and when it stopped being: a
 * second connection to the same key that closes does not make the neighbour unreachable.
 *
 * spec: brief/network.md#принимающая-сторона
 */
final class LinkChangeTest extends AsyncTestCase {
    private static function socket(): A2aSocket {
        [$ours] = MemoryTransport::pair();
        return A2aSocket::accepted($ours, static fn(array $request): array => []);
    }

    public function testUpThenDownWhenTheLastConnectionCloses(): void {
        $links = new A2aLinks();
        /** @var list<string> $heard */
        $heard = [];
        $links->onChange(static function (string $fingerprint, string $name, bool $up) use (&$heard): void {
            $heard[] = $fingerprint . ' ' . $name . ' ' . ($up ? 'up' : 'down');
        });
        $first = self::socket();
        $second = self::socket();
        $links->add(A2aLinks::IN, 'north', 'fp1', $first);
        $links->add(A2aLinks::OUT, 'north', 'fp1', $second);
        delay(0.01);
        self::assertSame(['fp1 north up', 'fp1 north up'], $heard);

        $first->close();
        delay(0.01);
        self::assertSame(['fp1 north up', 'fp1 north up'], $heard, 'another connection to the key is still open');

        $second->close();
        delay(0.01);
        self::assertSame(['fp1 north up', 'fp1 north up', 'fp1 north down'], self::heard($heard));
    }

    /**
     * @param list<string> $heard
     * @return list<string>
     */
    private static function heard(array $heard): array {
        return $heard;
    }

    public function testAListenerThatFailsDoesNotBreakTheLinks(): void {
        $links = new A2aLinks();
        $links->onChange(static function (): void {
            throw new \RuntimeException('listener failed');
        });
        $socket = self::socket();
        $links->add(A2aLinks::IN, 'north', 'fp1', $socket);
        delay(0.01);
        self::assertSame($socket, $links->to('fp1'));
        $socket->close();
        delay(0.01);
        self::assertNull($links->to('fp1'));
    }
}
