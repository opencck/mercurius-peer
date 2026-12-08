<?php

declare(strict_types=1);

namespace Mercurius\Peer\Test;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Peer\A2a;
use Mercurius\Peer\A2aAlreadyLinked;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\A2aSocket;
use Mercurius\Peer\AgentIdentity;
use Mercurius\Peer\Models\ModelCallError;
use Mercurius\Peer\PeerEndpoint;

use function Amp\async;
use function Amp\delay;

final class ModelCallTest extends AsyncTestCase {
    /** @return array{A2aSocket, MemoryTransport} our end as a socket, the neighbour's end as a raw channel */
    private static function link(): array {
        [$ours, $theirs] = MemoryTransport::pair();
        return [A2aSocket::accepted($ours, static fn(array $request): array => A2a::error($request['id'] ?? null, A2a::ERR_UNAUTHORIZED, 'no')), $theirs];
    }

    /** @param array<array-key, mixed> $frame */
    private static function id(array $frame): mixed {
        return $frame['id'] ?? null;
    }

    /**
     * @param array<array-key, mixed>|null $frame
     * @return array<array-key, mixed>
     */
    private static function params(?array $frame): array {
        /** @var mixed $params */
        $params = $frame['params'] ?? null;
        return is_array($params) ? $params : [];
    }

    public function testDeltasArriveInOrderBeforeResult(): void {
        [$socket, $neighbour] = self::link();
        $stream = $socket->callStream(A2a::CALL_MODEL, ['call' => 'k1', 'model' => 'opus'], 'k1');
        $request = $neighbour->next();
        self::assertNotNull($request);
        self::assertSame(A2a::CALL_MODEL, $request['method'] ?? null);
        $neighbour->json(['jsonrpc' => '2.0', 'method' => A2a::MODEL_DELTA, 'params' => ['call' => 'k1', 'n' => 1, 'text' => 'a']]);
        $neighbour->json(['jsonrpc' => '2.0', 'method' => A2a::MODEL_DELTA, 'params' => ['call' => 'k1', 'n' => 2, 'text' => 'b']]);
        $neighbour->json(['jsonrpc' => '2.0', 'id' => self::id($request), 'result' => ['text' => 'ab']]);

        $texts = [];
        foreach ($stream as $event) {
            $texts[] = isset($event['text']) && is_string($event['text']) ? $event['text'] : null;
        }
        self::assertSame(['a', 'b'], $texts);
        self::assertSame(['text' => 'ab'], $stream->result());
    }

    public function testSilenceEndsTheCall(): void {
        [$socket, $neighbour] = self::link();
        $stream = $socket->callStream(A2a::CALL_MODEL, ['call' => 'k1'], 'k1', silence: 0.05);
        self::assertNotNull($neighbour->next());
        try {
            $stream->result();
            self::fail('a silent neighbour ends the call');
        } catch (ModelCallError $e) {
            self::assertSame('network', $e->kind);
        }
        self::assertTrue($socket->alive(), 'the connection stays');
    }

    public function testAliveProlongs(): void {
        [$socket, $neighbour] = self::link();
        $stream = $socket->callStream(A2a::CALL_MODEL, ['call' => 'k1'], 'k1', silence: 0.05);
        $request = $neighbour->next();
        self::assertNotNull($request);
        for ($i = 0; $i < 3; $i++) {
            delay(0.03);
            $neighbour->json(['jsonrpc' => '2.0', 'method' => A2a::MODEL_DELTA, 'params' => ['call' => 'k1', 'alive' => true]]);
        }
        $neighbour->json(['jsonrpc' => '2.0', 'id' => self::id($request), 'result' => ['text' => 'late']]);
        self::assertSame(['text' => 'late'], $stream->result());
        self::assertSame([], iterator_to_array($stream, false), 'signs of life are not events');
    }

    public function testDeadline(): void {
        [$socket, $neighbour] = self::link();
        $stream = $socket->callStream(A2a::CALL_MODEL, ['call' => 'k1'], 'k1', silence: 0.05, deadline: 0.1);
        self::assertNotNull($neighbour->next());
        $alive = async(static function () use ($neighbour): void {
            for ($i = 0; $i < 10; $i++) {
                delay(0.02);
                $neighbour->json(['jsonrpc' => '2.0', 'method' => A2a::MODEL_DELTA, 'params' => ['call' => 'k1', 'alive' => true]]);
            }
        });
        try {
            $stream->result();
            self::fail('the whole call has a deadline');
        } catch (ModelCallError $e) {
            self::assertSame('timeout', $e->kind);
        }
        $alive->await();
    }

    public function testCancellationSendsCancel(): void {
        [$socket, $neighbour] = self::link();
        $cancel = new DeferredCancellation();
        $stream = $socket->callStream(A2a::CALL_MODEL, ['call' => 'k1'], 'k1', $cancel->getCancellation());
        self::assertNotNull($neighbour->next());
        $cancel->cancel();
        $frame = $neighbour->next();
        self::assertSame(A2a::CANCEL_MODEL_CALL, $frame['method'] ?? null);
        self::assertSame(['call' => 'k1'], self::params($frame));
        $this->expectException(CancelledException::class);
        $stream->result();
    }

    public function testErrorKeepsItsKind(): void {
        [$socket, $neighbour] = self::link();
        $stream = $socket->callStream(A2a::CALL_MODEL, ['call' => 'k1'], 'k1');
        $request = $neighbour->next();
        self::assertNotNull($request);
        $neighbour->json(A2a::error(self::id($request), A2a::ERR_LIMIT, 'x', ['kind' => 'rate_limited', 'reason' => 'limit', 'resetsAt' => 1_800_000_000]));
        try {
            $stream->result();
            self::fail('the error comes back');
        } catch (ModelCallError $e) {
            self::assertSame('limit', $e->reason);
            self::assertSame(1_800_000_000, $e->resetsAt);
            self::assertSame(A2a::ERR_LIMIT, $e->rpcCode);
        }
    }

    public function testTooLargeIsRefusedLocally(): void {
        [$socket, $neighbour] = self::link();
        try {
            $socket->callStream(A2a::CALL_MODEL, ['call' => 'k1', 'request' => str_repeat('a', A2a::MODEL_BODY_MAX)], 'k1');
            self::fail('too large');
        } catch (ModelCallError $e) {
            self::assertSame('too_large', $e->reason);
        }
        self::assertNull($neighbour->next(0.05), 'nothing went to the neighbour');
        self::assertTrue($socket->alive());
    }

    public function testDeltaOfOtherCallIsNotMixed(): void {
        [$socket, $neighbour] = self::link();
        $one = $socket->callStream(A2a::CALL_MODEL, ['call' => 'one'], 'one');
        $two = $socket->callStream(A2a::CALL_MODEL, ['call' => 'two'], 'two');
        $first = $neighbour->next();
        $second = $neighbour->next();
        self::assertNotNull($first);
        self::assertNotNull($second);
        $neighbour->json(['jsonrpc' => '2.0', 'method' => A2a::MODEL_DELTA, 'params' => ['call' => 'two', 'text' => '2']]);
        $neighbour->json(['jsonrpc' => '2.0', 'method' => A2a::MODEL_DELTA, 'params' => ['call' => 'one', 'text' => '1']]);
        $neighbour->json(['jsonrpc' => '2.0', 'id' => self::id($first), 'result' => []]);
        $neighbour->json(['jsonrpc' => '2.0', 'id' => self::id($second), 'result' => []]);
        self::assertSame(['1'], array_map(static fn(array $e): mixed => $e['text'] ?? null, iterator_to_array($one, false)));
        self::assertSame(['2'], array_map(static fn(array $e): mixed => $e['text'] ?? null, iterator_to_array($two, false)));
    }

    public function testOtherNoticesStillReachTheCommonReceiver(): void {
        [$socket, $neighbour] = self::link();
        $heard = [];
        $socket->onNotice(static function (string $method) use (&$heard): void {
            $heard[] = $method;
        });
        $neighbour->json(['jsonrpc' => '2.0', 'method' => A2a::MODELS_CHANGED, 'params' => []]);
        $neighbour->json(['jsonrpc' => '2.0', 'method' => A2a::MODEL_DELTA, 'params' => ['call' => 'unknown']]);
        delay(0.02);
        self::assertSame([A2a::MODELS_CHANGED, A2a::MODEL_DELTA], $heard);
    }

    public function testFileGoesInPartsAndBack(): void {
        [$socket, $neighbour] = self::link();
        $dir = sys_get_temp_dir() . '/peer-files-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $source = $dir . '/in.bin';
        $bytes = random_bytes(500_000);
        file_put_contents($source, $bytes);
        $stored = '';
        $server = async(static function () use ($neighbour, &$stored): void {
            while (($frame = $neighbour->next()) !== null) {
                $params = self::params($frame);
                if (($frame['method'] ?? null) === A2a::PUT_FILE_PART) {
                    $raw = isset($params['raw']) && is_string($params['raw']) ? base64_decode($params['raw'], true) : false;
                    $stored .= $raw === false ? '' : $raw;
                    $neighbour->json(['jsonrpc' => '2.0', 'id' => self::id($frame), 'result' => ['file' => 'f1']]);
                } elseif (($frame['method'] ?? null) === A2a::GET_FILE_PART) {
                    $offset = isset($params['offset']) && is_int($params['offset']) ? $params['offset'] : 0;
                    $raw = substr($stored, $offset, A2a::FILE_PART);
                    $neighbour->json(['jsonrpc' => '2.0', 'id' => self::id($frame), 'result' => ['raw' => base64_encode($raw), 'last' => $offset + strlen($raw) >= strlen($stored)]]);
                }
            }
        });
        $client = new A2aClient(new HttpClient(new NoHttp(), []), AgentIdentity::generate());

        self::assertSame('f1', $client->putFile($socket, '', $source, 'in.bin', 'application/octet-stream', null));
        self::assertSame(3, self::parts($neighbour), '500 000 bytes in parts of 180 000');
        self::assertSame($bytes, $stored);
        $client->getFile($socket, '', 'f1', $dir . '/out.bin', null);
        self::assertSame($bytes, file_get_contents($dir . '/out.bin'));

        $before = self::parts($neighbour);
        try {
            $client->putFile($socket, '', $source, 'in.bin', 'application/octet-stream', 100_000);
            self::fail('over the limit');
        } catch (ModelCallError $e) {
            self::assertSame('too_large', $e->reason);
        }
        self::assertSame($before, self::parts($neighbour), 'refused before the first part');
        try {
            $client->getFile($socket, '', 'f1', $dir . '/small.bin', 100_000);
            self::fail('over the limit');
        } catch (ModelCallError $e) {
            self::assertSame('too_large', $e->reason);
        }
        self::assertFileDoesNotExist($dir . '/small.bin', 'a cut file is not left');
        $neighbour->close();
        $server->await();
        $left = glob($dir . '/*');
        foreach ($left === false ? [] : $left as $file) {
            unlink($file);
        }
        rmdir($dir);
    }

    private static function parts(MemoryTransport $neighbour): int {
        return count(array_filter($neighbour->received, static fn(string $frame): bool => str_contains($frame, '"' . A2a::PUT_FILE_PART . '"')));
    }

    public function testSecondLinkIsRefused(): void {
        [$ours, $theirs] = MemoryTransport::pair();
        $server = async(static function () use ($theirs): void {
            $theirs->next();
            $theirs->json(['type' => 'denied', 'code' => A2a::ERR_ALREADY_LINKED, 'reason' => 'a connection exists']);
        });
        try {
            A2aSocket::open($ours, AgentIdentity::generate(), AgentIdentity::generate()->publicKey);
            self::fail('a second connection is refused');
        } catch (A2aAlreadyLinked $e) {
            self::assertStringContainsString('a connection exists', $e->getMessage());
        }
        $server->await();
    }

    public function testThePathEndsWithOurKey(): void {
        [$socket, $neighbour] = self::link();
        $me = AgentIdentity::generate();
        $client = new A2aClient(new HttpClient(new NoHttp(), []), $me);
        $stream = $client->callModel($socket, '', 'k1', 'opus', 'chat', ['messages' => []], ['SHA256:aa'], true);
        $request = $neighbour->next();
        $params = self::params($request);
        self::assertSame(['SHA256:aa', $me->fingerprint()], $params['path'] ?? null);
        self::assertSame(['call' => 'k1', 'model' => 'opus', 'kind' => 'chat'], array_intersect_key($params, ['call' => 1, 'model' => 1, 'kind' => 1]));
        $neighbour->json(['jsonrpc' => '2.0', 'id' => self::id($request ?? []), 'result' => ['text' => 'ok']]);
        self::assertSame(['text' => 'ok'], $stream->result());
    }

    public function testHttpStreamChecksTheSignatureOfTheResult(): void {
        $neighbour = AgentIdentity::generate();
        $peer = new HttpPeer($neighbour->publicKey);
        $client = new A2aClient(new HttpClient(new SseHttpFake($neighbour, true), []), AgentIdentity::generate());
        $stream = $client->callModel($peer, 'entrance', 'k1', 'opus', 'chat', [], [], true);
        self::assertSame(['a', 'b'], array_map(static fn(array $e): mixed => $e['text'] ?? null, iterator_to_array($stream, false)));
        self::assertSame(['text' => 'ab'], $stream->result());

        $forged = (new A2aClient(new HttpClient(new SseHttpFake($neighbour, false), []), AgentIdentity::generate()))
            ->callModel($peer, 'entrance', 'k1', 'opus', 'chat', [], [], true);
        $this->expectException(ModelCallError::class);
        $forged->result();
    }

    public function testHttpModelsAreParsed(): void {
        $neighbour = AgentIdentity::generate();
        $http = new RpcHttpFake($neighbour, static fn(string $method): array => $method === A2a::LIST_MODELS
            ? ['models' => [['id' => 'opus', 'kind' => 'chat'], ['id' => 'a b', 'kind' => 'chat']]]
            : []);
        $list = (new A2aClient(new HttpClient($http, []), AgentIdentity::generate()))->models(new HttpPeer($neighbour->publicKey), 'entrance');
        self::assertSame(['opus'], array_map(static fn($m): string => $m->id, $list->models));
    }
}

final class HttpPeer implements PeerEndpoint {
    public function __construct(private readonly string $key) {}

    public function peerName(): string {
        return 'north';
    }

    public function peerUrl(): string {
        return 'https://north.example.com';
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
}

final class NoHttp implements DelegateHttpClient {
    public function request(Request $request, Cancellation $cancellation): Response {
        throw new \RuntimeException('no HTTP in this test');
    }
}

/** Answers CallModel with a stream of events; the last event signed by the neighbour's key or by another key. */
final class SseHttpFake implements DelegateHttpClient {
    public function __construct(private readonly AgentIdentity $key, private readonly bool $honest) {}

    public function request(Request $request, Cancellation $cancellation): Response {
        $nonce = $request->getHeader('x-a2a-nonce') ?? '';
        $result = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['text' => 'ab']], JSON_THROW_ON_ERROR);
        $signer = $this->honest ? $this->key : AgentIdentity::generate();
        $body = "event: delta\ndata: {\"call\":\"k1\",\"text\":\"a\"}\n\n"
            . ": alive\n\n"
            . "event: delta\ndata: {\"call\":\"k1\",\"text\":\"b\"}\n\n"
            . "event: result\ndata: " . $result . "\n\n"
            . "event: signature\ndata: " . $signer->sign(AgentIdentity::responseData($nonce, $result)) . "\n\n";
        return new Response('1.1', 200, null, ['content-type' => 'text/event-stream'], $body, $request);
    }
}
