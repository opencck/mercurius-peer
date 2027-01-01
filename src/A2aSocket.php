<?php

declare(strict_types=1);

namespace Mercurius\Peer;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredFuture;
use Amp\NullCancellation;
use Amp\TimeoutCancellation;
use Mercurius\Peer\Models\ModelCallError;
use Mercurius\Peer\Models\ModelCallStream;
use RuntimeException;
use Throwable;

use function Amp\async;
use function Mercurius\Peer\t;

/**
 * The leader's end of a connection to a peer: the handshake (the leader's key and number, the peer's number
 * signed by the peer and checked against its pinned key, the peer's number signed by the leader), then
 * JSON-RPC requests matched by id. Frames are read all the time in a fiber of their own, so the peer never stalls
 * on a full connection; a closed connection fails what waits. The connection goes both ways: a frame with a method is a
 * request of the other side, answered by the given handler (the other side's tasks for this agent); none — refused.
 *
 * spec: brief/network.md#подключения-агентов
 *
 * spec: brief/network.md#вход-по-websocket-и-несколько-ключей
 */
final class A2aSocket {
    /**
     * The version of the handshake: 2 — both signatures name the address dialed. An agent of another version is
     * turned away with this said, not with a signature that does not match.
     *
     * spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование
     */
    public const VERSION = 2;

    private int $nextId = 1;
    /** @var array<int, DeferredFuture<array<array-key, mixed>>> */
    private array $pending = [];
    private bool $closed = false;
    /** @var \Amp\Future<void> the reading of frames: it ends when the connection closes */
    private readonly \Amp\Future $reading;
    public float $lastUsed;
    public int $requests = 0;
    /** @var (\Closure(string, array<array-key, mixed>): void)|null told of a notice of the other side: a method, no id */
    private ?\Closure $notice = null;
    /** @var array<string, ModelCallStream> running calls to the other side's models, by the key of a call */
    private array $streams = [];
    /** fires when the connection closes: a call the other side runs here stops with it */
    private readonly \Amp\DeferredCancellation $gone;

    /**
     * @param (\Closure(array<array-key, mixed>, self): array<string, mixed>)|null $serve answers a request of the other
     *        side; it gets this connection too, to send notices of a call and to stop it when the connection closes
     */
    private function __construct(private readonly A2aTransport $transport, private readonly ?\Closure $serve = null) {
        $this->gone = new \Amp\DeferredCancellation();
        $this->lastUsed = microtime(true);
        $this->reading = async($this->read(...));
        $this->reading->ignore();
    }

    /**
     * The follower's end once the leader proved its key: requests of the leader go to $serve.
     *
     * @param \Closure(array<array-key, mixed>, self): array<string, mixed> $serve
     */
    public static function accepted(A2aTransport $transport, \Closure $serve): self {
        return new self($transport, $serve);
    }

    /** Waits until the connection closes. */
    public function join(): void {
        $this->reading->await();
    }

    /**
     * @param (\Closure(array<array-key, mixed>, self): array<string, mixed>)|null $serve answers requests of the peer
     * @param array{name?: string, url?: string} $about what this agent tells of itself: a peer that does not know
     *        it yet shows this to its owner
     * @param string $audience the address this agent dialed: both signatures of the handshake name it, so a handshake
     *        relayed by another instance does not hold at either end
     * @throws RuntimeException the peer refused, or it is not who its pinned key says
     */
    public static function open(A2aTransport $transport, AgentIdentity $me, string $peerKey, float $timeout = 10.0, ?\Closure $serve = null, array $about = [], string $audience = ''): self {
        $deadline = new TimeoutCancellation($timeout);
        $nonce = bin2hex(random_bytes(16));
        try {
            $transport->send(json_encode(['type' => 'hello', 'version' => self::VERSION, 'key' => $me->publicKey, 'nonce' => $nonce] + $about, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $challenge = self::frame($transport->receive($deadline));
            if (($challenge['type'] ?? null) === 'denied') {
                throw self::refusal($challenge);
            }
            $serverNonce = isset($challenge['nonce']) && is_string($challenge['nonce']) ? $challenge['nonce'] : '';
            $signature = isset($challenge['signature']) && is_string($challenge['signature']) ? $challenge['signature'] : '';
            $peerFingerprint = AgentIdentity::fingerprintOf($peerKey) ?? '';
            if (($challenge['type'] ?? null) !== 'challenge' || $serverNonce === ''
                || !AgentIdentity::verify($peerKey, AgentIdentity::wsServerData($nonce, $serverNonce, $me->fingerprint(), $audience), $signature)) {
                $why = t('peer.a2a_client.otvet_podpisan_ne_klyuchom_etogo');
                throw ($challenge['type'] ?? null) === 'challenge' && $serverNonce !== '' && $signature !== '' ? new A2aKeyMismatch($why) : new RuntimeException($why);
            }
            $transport->send(json_encode(['type' => 'auth', 'signature' => $me->sign(AgentIdentity::wsClientData($serverNonce, $nonce, $peerFingerprint, $audience))], JSON_THROW_ON_ERROR));
            $ready = self::frame($transport->receive($deadline));
            if (($ready['type'] ?? null) !== 'ready') {
                // spec: brief/network.md#одно-соединение-и-агент-без-адреса — the peer says a connection exists
                //       only after both keys are proven
                throw self::refusal($ready);
            }
        } catch (CancelledException) {
            $transport->close();
            throw new RuntimeException(t('peer.a2a_client.sosed_ne_otvetil') . 'handshake).');
        } catch (RuntimeException $e) {
            $transport->close();
            throw $e;
        }
        return new self($transport, $serve);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<array-key, mixed> the result
     * @throws RuntimeException
     */
    public function request(string $method, array $params, ?Cancellation $cancellation = null, float $timeout = 30.0, bool $modelErrors = false): array {
        if ($this->closed) {
            throw new RuntimeException(t('peer.a2a_client.sosed_ne_otvetil') . 'closed).');
        }
        $id = $this->nextId++;
        $this->lastUsed = microtime(true);
        $this->requests++;
        /** @var DeferredFuture<array<array-key, mixed>> $deferred */
        $deferred = new DeferredFuture();
        $this->pending[$id] = $deferred;
        try {
            $this->transport->send(json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $answer = $deferred->getFuture()->await(new CompositeCancellation($cancellation ?? new NullCancellation(), new TimeoutCancellation($timeout)));
        } catch (CancelledException) {
            throw new RuntimeException(t('peer.a2a_client.sosed_ne_otvetil') . 'timeout).');
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException(t('peer.a2a_client.sosed_ne_otvetil') . (new \ReflectionClass($e))->getShortName() . ').');
        } finally {
            unset($this->pending[$id]);
        }
        if (isset($answer['error']) && is_array($answer['error'])) {
            if ($modelErrors) {
                throw ModelCallError::fromRpc($answer['error']);
            }
            $message = isset($answer['error']['message']) && is_string($answer['error']['message']) ? $answer['error']['message'] : 'error';
            throw new RuntimeException(t('peer.a2a_client.sosed_otkazal') . mb_substr($message, 0, 200));
        }
        return isset($answer['result']) && is_array($answer['result']) ? $answer['result'] : throw new RuntimeException(t('peer.a2a_client.sosed_otvetil_bez_rezultata'));
    }

    /**
     * A call to a model of the other side. Its deadline is silence: each ModelDelta with this key — a piece or a sign of
     * life — prolongs the wait, `silence` seconds without one break the call, `deadline` seconds end it. A request over
     * A2a::MODEL_BODY_MAX is refused here: a frame that big would close the connection for everyone on it.
     *
     * spec: brief/network.md#запрос-к-текстовой-модели
     * @param array<string, mixed> $params
     * @throws ModelCallError the request is too large or the connection is gone
     */
    public function callStream(string $method, array $params, string $callKey, ?Cancellation $cancellation = null, float $silence = 120.0, float $deadline = 900.0): ModelCallStream {
        $id = $this->nextId++;
        $frame = json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($frame) > A2a::MODEL_BODY_MAX) {
            throw new ModelCallError('bad_request', 'too_large', null, null, t('peer.models.too_large'));
        }
        if ($this->closed) {
            throw new ModelCallError('network', null, null, null, t('peer.a2a_client.sosed_ne_otvetil') . 'closed).');
        }
        $this->lastUsed = microtime(true);
        $this->requests++;
        $stream = new ModelCallStream($silence, $deadline, $cancellation, function () use ($callKey): void {
            try {
                $this->request(A2a::CANCEL_MODEL_CALL, ['call' => $callKey], null, 10.0);
            } catch (Throwable) {
                // the peer stops the call itself when the connection is gone
            }
        });
        /** @var DeferredFuture<array<array-key, mixed>> $deferred */
        $deferred = new DeferredFuture();
        $this->pending[$id] = $deferred;
        $this->streams[$callKey] = $stream;
        async(static function () use ($deferred, $stream): void {
            try {
                $answer = $deferred->getFuture()->await();
            } catch (Throwable) {
                $stream->fail(new ModelCallError('network', null, null, null, t('peer.a2a_client.sosed_ne_otvetil') . 'closed).'));
                return;
            }
            if (isset($answer['error']) && is_array($answer['error'])) {
                $stream->fail(ModelCallError::fromRpc($answer['error']));
            } else {
                $stream->complete(isset($answer['result']) && is_array($answer['result']) ? $answer['result'] : []);
            }
        })->ignore();
        async(function () use ($stream, $id, $callKey): void {
            try {
                $stream->result();
            } catch (Throwable) {
                // told to the caller
            }
            unset($this->pending[$id]);
            if (($this->streams[$callKey] ?? null) === $stream) {
                unset($this->streams[$callKey]);
            }
        })->ignore();
        try {
            $this->transport->send($frame);
        } catch (Throwable) {
            $stream->fail(new ModelCallError('network', null, null, null, t('peer.a2a_client.sosed_ne_otvetil') . 'closed).'));
        }
        return $stream;
    }

    /**
     * A notice to the other side: a JSON-RPC notification, no answer. Lost when the connection is gone — the other side
     * still polls.
     *
     * spec: brief/network.md#вход-по-websocket-и-несколько-ключей — the end of a task is pushed over a live connection
     * @param array<string, mixed> $params
     */
    public function notify(string $method, array $params): void {
        if ($this->closed) {
            return;
        }
        try {
            $this->transport->send(json_encode(['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        } catch (Throwable) {
            // the connection is gone
        }
    }

    /** @param \Closure(string, array<array-key, mixed>): void $notice */
    public function onNotice(\Closure $notice): void {
        $this->notice = $notice;
    }

    public function alive(): bool {
        return !$this->closed && !$this->transport->isClosed();
    }

    /**
     * Whether the other side still answers: any answer to a request, an error too, within $timeout seconds.
     *
     * spec: brief/network.md#одно-соединение-и-агент-без-адреса — the side that refused a second connection checks
     *       the old one
     */
    public function probe(float $timeout = 5.0): bool {
        if (!$this->alive()) {
            return false;
        }
        $id = $this->nextId++;
        /** @var DeferredFuture<array<array-key, mixed>> $deferred */
        $deferred = new DeferredFuture();
        $this->pending[$id] = $deferred;
        try {
            $this->transport->send(json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'Ping', 'params' => new \stdClass()], JSON_THROW_ON_ERROR));
            $deferred->getFuture()->await(new TimeoutCancellation($timeout));
            return true;
        } catch (Throwable) {
            return false;
        } finally {
            unset($this->pending[$id]);
        }
    }

    /**
     * Fires when the connection closes: what the other side asked for here stops with it.
     *
     * spec: brief/network.md#отдающая-сторона — a closed connection stops the call at the provider
     */
    public function gone(): \Amp\Cancellation {
        return $this->gone->getCancellation();
    }

    public function close(): void {
        $this->transport->close();
        $this->fail();
    }

    private function read(): void {
        try {
            while (($frame = $this->transport->receive()) !== null) {
                $message = self::frame($frame);
                if (isset($message['method']) && !array_key_exists('id', $message)) {
                    // a notice of the other side: nothing is answered
                    $method = is_string($message['method']) ? $message['method'] : '';
                    $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : [];
                    $call = isset($params['call']) && is_string($params['call']) ? $params['call'] : '';
                    $stream = ($method === A2a::MODEL_DELTA || $method === A2a::MODEL_CALL_UPDATE) ? ($this->streams[$call] ?? null) : null;
                    if ($stream !== null) {
                        // a piece of a running call goes to its own receiver, in the order it came
                        $stream->event($params);
                        continue;
                    }
                    $notice = $this->notice;
                    if ($notice !== null && $method !== '') {
                        async(static fn() => $notice($method, $params))->ignore();
                    }
                    continue;
                }
                if (isset($message['method'])) {
                    // a request of the other side: answered in its own fiber, reading goes on
                    $this->lastUsed = microtime(true);
                    async(fn() => $this->answer($message))->ignore();
                    continue;
                }
                /** @var mixed $id */
                $id = $message['id'] ?? null;
                if (!is_int($id)) {
                    continue;
                }
                $waiting = $this->pending[$id] ?? null;
                if ($waiting !== null) {
                    unset($this->pending[$id]);
                    $waiting->complete($message);
                }
            }
        } catch (Throwable) {
            // the connection broke: what waits fails below
        }
        $this->fail();
    }

    /** @param array<array-key, mixed> $request */
    private function answer(array $request): void {
        /** @var mixed $id */
        $id = $request['id'] ?? null;
        $answer = $this->serve === null
            ? A2a::error($id, A2a::ERR_UNAUTHORIZED, 'this agent takes no requests on this connection')
            : ($this->serve)($request, $this);
        try {
            $this->transport->send(json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (Throwable) {
            // the connection is gone
        }
    }

    private function fail(): void {
        $this->closed = true;
        if (!$this->gone->isCancelled()) {
            $this->gone->cancel();
        }
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $deferred) {
            $deferred->error(new RuntimeException(t('peer.a2a_client.sosed_ne_otvetil') . 'closed).'));
        }
        $streams = $this->streams;
        $this->streams = [];
        foreach ($streams as $stream) {
            $stream->fail(new ModelCallError('network', null, null, null, t('peer.a2a_client.sosed_ne_otvetil') . 'closed).'));
        }
    }

    /** @param array<array-key, mixed> $frame a denial of the peer */
    private static function refusal(array $frame): RuntimeException {
        return ($frame['code'] ?? null) === A2a::ERR_ALREADY_LINKED
            ? new A2aAlreadyLinked(t('peer.models.already_linked') . self::reason($frame))
            : new RuntimeException(t('peer.a2a_client.sosed_ne_pustil') . self::reason($frame));
    }

    /** @param array<array-key, mixed> $frame */
    private static function reason(array $frame): string {
        return isset($frame['reason']) && is_string($frame['reason']) ? mb_substr($frame['reason'], 0, 300) : '';
    }

    /** @return array<array-key, mixed> */
    private static function frame(?string $text): array {
        try {
            /** @var mixed $data */
            $data = $text === null ? null : json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($data) ? $data : [];
    }
}
