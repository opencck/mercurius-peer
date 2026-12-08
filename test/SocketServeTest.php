<?php

declare(strict_types=1);

namespace Mercurius\Peer\Test;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Peer\A2a;
use Mercurius\Peer\A2aSocket;

use function Amp\delay;

final class SocketServeTest extends AsyncTestCase {
    public function testServeGetsTheConnectionAndItsEnd(): void {
        [$ours, $theirs] = MemoryTransport::pair();
        $seen = null;
        $socket = A2aSocket::accepted($ours, static function (array $request, A2aSocket $socket) use (&$seen): array {
            $seen = $socket;
            return ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => ['ok' => true]];
        });
        $theirs->json(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'Ping', 'params' => []]);
        $answer = $theirs->next();
        self::assertSame(['ok' => true], $answer['result'] ?? null);
        self::assertSame($socket, $seen);

        $gone = $socket->gone();
        self::assertFalse($gone->isRequested());
        $theirs->close();
        delay(0.05);
        self::assertTrue($gone->isRequested());
    }

    public function testClosingOurEndStopsWhatTheOtherSideAsked(): void {
        [$ours] = MemoryTransport::pair();
        $socket = A2aSocket::accepted($ours, static fn(array $request): array => ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => []]);
        $socket->close();
        self::assertTrue($socket->gone()->isRequested());
    }
}
