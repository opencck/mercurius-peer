<?php

declare(strict_types=1);

namespace Mercurius\Peer\Test;

use Amp\Http\Client\HttpClient;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Peer\A2a;
use Mercurius\Peer\A2aAlreadyLinked;
use Mercurius\Peer\A2aTransport;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\A2aLinks;
use Mercurius\Peer\A2aSocket;
use Mercurius\Peer\AgentIdentity;

use function Amp\async;
use function Amp\delay;

/**
 * One connection per pair of agents: a refusal with its code, the probe of an old connection, and two handshakes at
 * once that leave the connection of the smaller key.
 *
 * spec: brief/network.md#одно-соединение-и-агент-без-адреса
 */
final class SingleLinkTest extends AsyncTestCase {
    private static function socket(): A2aSocket {
        [$ours] = MemoryTransport::pair();
        return A2aSocket::accepted($ours, static fn(array $request): array => ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => []]);
    }

    public function testRefusalAfterTheProofIsAlreadyLinked(): void {
        [$ours, $theirs] = MemoryTransport::pair();
        $server = async(static function () use ($theirs): void {
            $theirs->next();
            $theirs->json(['type' => 'challenge', 'nonce' => 'x']);
        });
        try {
            A2aSocket::open($ours, AgentIdentity::generate(), AgentIdentity::generate()->publicKey);
            self::fail('a challenge not signed is refused');
        } catch (\RuntimeException $e) {
            self::assertNotInstanceOf(A2aAlreadyLinked::class, $e);
        }
        $server->await();

        // the neighbour proves who it is, checks ours, then says a connection exists
        $me = AgentIdentity::generate();
        $neighbour = AgentIdentity::generate();
        [$ours, $theirs] = MemoryTransport::pair();
        $server = async(static function () use ($theirs, $me, $neighbour): void {
            $hello = $theirs->next() ?? [];
            $nonce = isset($hello['nonce']) && is_string($hello['nonce']) ? $hello['nonce'] : '';
            $theirs->json(['type' => 'challenge', 'nonce' => 'server-nonce-0123456789', 'key' => $neighbour->publicKey,
                'signature' => $neighbour->sign(AgentIdentity::wsServerData($nonce, 'server-nonce-0123456789', $me->fingerprint(), ''))]);
            $theirs->next();
            $theirs->json(['type' => 'denied', 'code' => A2a::ERR_ALREADY_LINKED, 'reason' => 'a connection exists']);
        });
        $this->expectException(A2aAlreadyLinked::class);
        try {
            A2aSocket::open($ours, $me, $neighbour->publicKey);
        } finally {
            $server->await();
        }
    }

    public function testProbeTellsALiveConnectionFromADeadOne(): void {
        [$ours, $theirs] = MemoryTransport::pair();
        $live = A2aSocket::accepted($ours, static fn(array $r): array => []);
        $answering = A2aSocket::accepted($theirs, static fn(array $r): array => ['jsonrpc' => '2.0', 'id' => $r['id'] ?? null, 'error' => ['code' => -32601, 'message' => 'no']]);
        self::assertTrue($live->probe(1.0), 'any answer, an error too, says the other side is there');
        $answering->close();

        [$silent] = MemoryTransport::pair();
        // the timer of a timeout does not hold the loop; in an agent other work does, here this one
        $busy = \Revolt\EventLoop::delay(1.0, static fn() => null);
        self::assertFalse(A2aSocket::accepted($silent, static fn(array $r): array => [])->probe(0.1));
        \Revolt\EventLoop::cancel($busy);
    }

    public function testTwoConnectionsAtOnceLeaveTheOneOfTheSmallerKey(): void {
        $small = 'SHA256:aaaa';
        $large = 'SHA256:bbbb';

        // here the smaller key is mine: the connection I opened stays
        $links = new A2aLinks();
        $out = self::socket();
        $in = self::socket();
        $links->add(A2aLinks::OUT, 'north', $large, $out, $small);
        $links->add(A2aLinks::IN, 'north', $large, $in, $small);
        self::assertTrue($out->alive());
        self::assertFalse($in->alive());

        // there the smaller key is the neighbour's: the connection it opened stays, on both sides alike
        $links = new A2aLinks();
        $out = self::socket();
        $in = self::socket();
        $links->add(A2aLinks::IN, 'east', $small, $in, $large);
        $links->add(A2aLinks::OUT, 'east', $small, $out, $large);
        self::assertTrue($in->alive());
        self::assertFalse($out->alive());
    }

    public function testTheClientUsesTheConnectionThatWon(): void {
        $me = AgentIdentity::generate();
        $neighbour = AgentIdentity::generate();
        $links = new A2aLinks();
        $winner = self::socket();
        $connect = static function (string $url, string $token) use ($links, $winner, $me, $neighbour): A2aTransport {
            [$ours, $theirs] = MemoryTransport::pair();
            async(static function () use ($theirs, $links, $winner, $me, $neighbour): void {
                $hello = $theirs->next() ?? [];
                $nonce = isset($hello['nonce']) && is_string($hello['nonce']) ? $hello['nonce'] : '';
                $theirs->json(['type' => 'challenge', 'nonce' => 'server-nonce-0123456789', 'key' => $neighbour->publicKey,
                    'signature' => $neighbour->sign(AgentIdentity::wsServerData($nonce, 'server-nonce-0123456789', $me->fingerprint(), 'https://north.example'))]);
                $theirs->next();
                // the neighbour's own connection to us came up a moment earlier
                $links->add(A2aLinks::IN, 'north', $neighbour->fingerprint(), $winner, $me->fingerprint());
                $theirs->json(['type' => 'denied', 'code' => A2a::ERR_ALREADY_LINKED, 'reason' => 'a connection exists']);
            })->ignore();
            return $ours;
        };
        $noHttp = new class implements \Amp\Http\Client\DelegateHttpClient {
            public function request(\Amp\Http\Client\Request $request, \Amp\Cancellation $cancellation): \Amp\Http\Client\Response {
                throw new \RuntimeException('no http here');
            }
        };
        $client = new A2aClient(new HttpClient($noHttp, []), $me, null, $connect, $links);
        $peer = new class ($neighbour->publicKey) implements \Mercurius\Peer\PeerEndpoint {
            public function __construct(private readonly string $key) {}

            public function peerName(): string {
                return 'north';
            }

            public function peerUrl(): string {
                return 'https://north.example';
            }

            public function peerPublicKey(): string {
                return $this->key;
            }

            /** @return array<string, mixed> */
            public function peerCard(): array {
                return ['mercurius' => ['transport' => 'ws', 'ws' => 'wss://north.example/a2a/ws']];
            }

            public function peerIdentity(): string {
                return '';
            }
        };

        self::assertSame($winner, $client->connect($peer, 'token'));
        delay(0.01);
    }
}
