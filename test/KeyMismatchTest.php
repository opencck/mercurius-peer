<?php

declare(strict_types=1);

namespace Mercurius\Peer\Test;

use Amp\Cancellation;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\A2aKeyMismatch;
use Mercurius\Peer\A2aSocket;
use Mercurius\Peer\AgentIdentity;
use Mercurius\Peer\PeerEndpoint;
use RuntimeException;

/** spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование */
final class KeyMismatchTest extends AsyncTestCase {
    private static function peer(string $key): PeerEndpoint {
        return new class ($key) implements PeerEndpoint {
            public function __construct(private readonly string $key) {}

            public function peerName(): string {
                return 'peer';
            }

            public function peerUrl(): string {
                return 'https://peer.example.com';
            }

            public function peerPublicKey(): string {
                return $this->key;
            }

            public function peerCard(): ?array {
                return null;
            }

            public function peerIdentity(): string {
                return '';
            }
        };
    }

    /** A client whose peer answers signed by $signer (null — not signed) with the status. */
    private static function client(?AgentIdentity $signer, int $status = 200): A2aClient {
        return new A2aClient(new HttpClient(new class ($signer, $status) implements DelegateHttpClient {
            public function __construct(private readonly ?AgentIdentity $signer, private readonly int $status) {}

            public function request(Request $request, Cancellation $cancellation): Response {
                $body = '{"result":{"ok":true}}';
                $headers = $this->signer === null ? [] : ['x-a2a-signature' => $this->signer->sign(AgentIdentity::responseData($request->getHeader('x-a2a-nonce') ?? '', $body))];
                return new Response('1.1', $this->status, null, $headers, $body, $request);
            }
        }, []), AgentIdentity::generate());
    }

    public function testAnAnswerOfAnotherKeyIsToldAndAnUnsignedOneIsNot(): void {
        $pinned = AgentIdentity::generate();
        $told = [];
        foreach ([[$pinned, 200], [null, 502], [AgentIdentity::generate(), 200]] as $i => [$signer, $status]) {
            $client = self::client($signer, $status);
            $client->onKeyMismatch(static function (PeerEndpoint $peer) use (&$told, $i): void {
                $told[] = [$i, $peer->peerName()];
            });
            try {
                $client->rpc(self::peer($pinned->publicKey), 'token', 'GetTask', []);
                self::assertSame(0, $i);
            } catch (RuntimeException $e) {
                self::assertSame($i === 2, $e instanceof A2aKeyMismatch);
            }
        }
        self::assertSame([[2, 'peer']], $told);
    }

    public function testAFileOfAnotherKeyIsToldToo(): void {
        $told = 0;
        $client = self::client(AgentIdentity::generate());
        $client->onKeyMismatch(static function () use (&$told): void {
            $told++;
        });
        try {
            $client->download(self::peer(AgentIdentity::generate()->publicKey), 'token', '1', 'a.txt');
            self::fail('a file of another key was taken');
        } catch (RuntimeException) {
        }
        self::assertSame(1, $told);
    }

    public function testAHandshakeTellsAnotherKeyFromARefusal(): void {
        $me = AgentIdentity::generate();
        $pinned = AgentIdentity::generate();
        foreach ([[['type' => 'denied', 'reason' => 'no'], false], [['type' => 'challenge', 'nonce' => 'n'], false], [['type' => 'challenge', 'nonce' => 'n', 'signature' => base64_encode('x')], true]] as [$answer, $mismatch]) {
            [$here, $there] = MemoryTransport::pair();
            $there->send(json_encode($answer, JSON_THROW_ON_ERROR));
            try {
                A2aSocket::open($here, $me, $pinned->publicKey, 1.0);
                self::fail('the handshake passed');
            } catch (RuntimeException $e) {
                self::assertSame($mismatch, $e instanceof A2aKeyMismatch, $e->getMessage());
            }
        }
    }
}
