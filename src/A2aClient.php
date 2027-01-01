<?php

declare(strict_types=1);

namespace Mercurius\Peer;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\File\File;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\Http\Client\StreamedContent;
use Amp\NullCancellation;
use Mercurius\Peer\Models\ModelCallError;
use Mercurius\Peer\Models\ModelCallStream;
use Mercurius\Peer\Models\PeerModelList;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use function Amp\async;
use function Amp\File\deleteFile;
use function Amp\File\getSize;
use function Amp\File\openFile;
use function Mercurius\Peer\t;

/**
 * Talks to a peer over A2A v1.0: its card, a task, the state of a task. The transport is the one the
 * peer's card names: WebSocket (one connection, the keys proved once by the handshake) or HTTP (each request
 * signed). This agent presents to each peer the key chosen for it; an answer counts only when it comes from the
 * key pinned for the peer. Errors carry no token.
 *
 * spec: brief/network.md#вход-по-websocket-и-несколько-ключей
 *
 * spec: brief/network.md#протокол-a2a-v10
 * ref: references/hermes-agent/plugins/platforms/a2a/tools.py@e96221fa:L146-L254 — discover, call and check a remote
 *      agent; here without streaming: the leader polls GetTask
 */
final class A2aClient {
    /** @var array<string, A2aSocket> open connections by peer and key */
    private array $sockets = [];
    /** @var (\Closure(PeerEndpoint): void)|null */
    private ?\Closure $keyMismatch = null;

    /** @param (\Closure(string, string): A2aTransport)|null $connect opens a WebSocket by its url with the entrance token */
    public function __construct(
        private readonly HttpClient $http,
        private readonly AgentIdentity $identity,
        private readonly ?IdentityKeys $keys = null,
        private readonly ?\Closure $connect = null,
        /** live connections with other agents, in both directions */
        private readonly ?A2aLinks $links = null,
        /** @var (\Closure(string, string, string): ((\Closure(array<array-key, mixed>, A2aSocket): array<string, mixed>)|null))|null who answers the peer's requests: by its key, name and address */
        private readonly ?\Closure $serveFor = null,
        /** the public address of this agent: a peer that does not know it yet shows it and its name to its owner */
        private readonly string $self = '',
        /** http — files go ahead by POST /a2a/files; ws — as bytes in the message over a WebSocket */
        public readonly string $fileTransport = 'http',
        /** the name to introduce itself with, when it is not the first label of $self (a client of MCP has no address) */
        private readonly string $name = '',
    ) {}

    /**
     * Who hears that an answer at the address of a peer was signed with another key than the pinned one: whatever the call
     * was, and before its own error reaches the caller.
     *
     * spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование
     *
     * @param \Closure(PeerEndpoint): void $heard
     */
    public function onKeyMismatch(\Closure $heard): void {
        $this->keyMismatch = $heard;
    }

    /** Whether the peer signed it; a signature of another key is told, no signature is only a no. */
    private function signedBy(PeerEndpoint $peer, string $data, ?string $signature): bool {
        if ($signature === null || $signature === '') {
            return false;
        }
        if (AgentIdentity::verify($peer->peerPublicKey(), $data, $signature)) {
            return true;
        }
        if ($this->keyMismatch !== null) {
            ($this->keyMismatch)($peer);
        }
        return false;
    }

    /**
     * What this agent tells of itself on the way in: a name (the first label of its host) and its address.
     *
     * spec: brief/network.md#незнакомый-агент-стучится
     *
     * @return array{name?: string, url?: string}
     */
    public function about(): array {
        $about = $this->self === '' || !str_starts_with($this->self, 'http') ? [] : ['name' => self::nameOfUrl($this->self), 'url' => $this->self];
        return $this->name === '' ? $about : ['name' => $this->name] + $about;
    }

    /**
     * Any method of A2A at the peer, over its transport; a refusal is a RuntimeException with the reason.
     *
     * spec: brief/network.md#инструменты-mcp-сети — the tools of a client of MCP are methods of A2A
     *
     * @param array<string, mixed> $params
     * @return array<array-key, mixed>
     */
    public function rpc(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $method, array $params, ?Cancellation $cancellation = null): array {
        return $this->call($peer, $token, $method, $params, $cancellation);
    }

    /** The first label of the host of an address: what an instance calls itself to a peer. */
    public static function nameOfUrl(string $url): string {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? explode('.', $host)[0] : '';
    }

    /** ws — the peer's card names a WebSocket; http otherwise (peers added before the card said it). */
    public static function transport(PeerEndpoint $peer): string {
        $card = $peer->peerCard() ?? [];
        /** @var mixed $meta */
        $meta = $card['mercurius'] ?? null;
        return is_array($meta) && ($meta['transport'] ?? null) === 'ws' && is_string($meta['ws'] ?? null) ? 'ws' : 'http';
    }

    /** The WebSocket address the peer's card names; '' — none. */
    public static function socketUrl(PeerEndpoint $peer): string {
        $card = $peer->peerCard() ?? [];
        /** @var mixed $meta */
        $meta = $card['mercurius'] ?? null;
        /** @var mixed $url */
        $url = is_array($meta) ? ($meta['ws'] ?? null) : null;
        return is_string($url) ? $url : '';
    }

    /** Opens a connection to the peer now, or finds a live one. */
    public function connect(PeerEndpoint $peer, #[SensitiveParameter] string $token): A2aSocket {
        return $this->socket($peer, $token);
    }

    /**
     * A request over a live connection with an agent that is not a peer of this agent but connected here.
     *
     * @param array<string, mixed> $params
     * @return array<array-key, mixed>
     */
    public static function over(A2aSocket $socket, string $method, array $params, ?Cancellation $cancellation = null): array {
        return $socket->request($method, $params, $cancellation);
    }

    /** The key this agent presents to the peer. */
    public function identityFor(PeerEndpoint $peer): AgentIdentity {
        return $this->keys?->get($peer->peerIdentity()) ?? $this->identity;
    }

    /** @return array<array-key, mixed> */
    public function card(string $base, ?Cancellation $cancellation = null): array {
        return $this->request(new Request(rtrim($base, '/') . '/.well-known/agent-card.json'), $cancellation);
    }

    /**
     * The card of the agent at this address, with proof that it holds the key of the card: it signs a random number
     * of ours together with its address. A card copied from another agent, or fetched from it on our behalf, fails.
     *
     * spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование — a peer is added only when its card proves the key
     * @return array<array-key, mixed>
     * @throws RuntimeException the card does not prove its key
     */
    public function provenCard(string $base, ?Cancellation $cancellation = null): array {
        $nonce = bin2hex(random_bytes(16));
        $card = $this->request(new Request(rtrim($base, '/') . '/.well-known/agent-card.json?nonce=' . $nonce), $cancellation);
        $key = self::cardKey($card);
        $proof = isset($card['mercurius']) && is_array($card['mercurius']) && isset($card['mercurius']['proof']) && is_string($card['mercurius']['proof'])
            ? $card['mercurius']['proof']
            : '';
        if ($key === null || !AgentIdentity::verify($key, AgentIdentity::cardProofData($nonce, $base), $proof)) {
            throw new RuntimeException(t('peer.a2a_client.card_not_proven'));
        }
        return $card;
    }

    /**
     * @param list<string> $path
     * @param list<array{name: string, bytes: string}> $files
     * @param array{tokens?: int, leaderRun?: int, parentTask?: string} $lead
     * @return array<array-key, mixed> the task
     */
    public function send(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $messageId, string $text, int $depth, array $path, ?Cancellation $cancellation = null, array $files = [], ?string $contextId = null, array $lead = []): array {
        // spec: brief/internet.md#между-агентами — files go ahead by POST /a2a/files (form-data); bytes in the message only by
        // WebSocket when A2A_FILE_TRANSPORT=ws
        $refs = [];
        if ($files !== [] && !($this->fileTransport === 'ws' && self::transport($peer) === 'ws')) {
            $refs = $this->upload($peer, $token, $files, $cancellation);
            $files = [];
        }
        return self::taskOf($this->call($peer, $token, 'SendMessage', self::message($messageId, $text, $depth, $path, $files, $refs, $contextId, $lead), $cancellation));
    }

    /**
     * Asks the peer to stop a task it was given.
     *
     * @return array<array-key, mixed> the task
     */
    public function cancel(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $taskId, ?Cancellation $cancellation = null): array {
        return $this->call($peer, $token, 'CancelTask', ['id' => $taskId], $cancellation);
    }

    /** @param array<array-key, mixed> $task the context of a task at the peer; '' when it says none */
    public static function contextOf(array $task): string {
        $context = isset($task['contextId']) && is_string($task['contextId']) ? $task['contextId'] : null;
        return is_string($context) && preg_match('~^[\w.:-]{1,100}$~D', $context) === 1 ? $context : '';
    }

    /**
     * Sends files to the peer ahead of a message; returns references to them.
     *
     * @param list<array{name: string, bytes: string}> $files
     * @return list<array{id: string, filename: string, mediaType: string}>
     */
    public function upload(PeerEndpoint $peer, #[SensitiveParameter] string $token, array $files, ?Cancellation $cancellation = null): array {
        [$type, $body] = A2a::multipart($files);
        $url = rtrim($peer->peerUrl(), '/') . '/a2a/files';
        [$request, $nonce] = $this->signed($peer, $token, 'POST', $url, $body);
        $request->setHeader('content-type', $type);
        $request->setTransferTimeout(120);
        $data = $this->request($request, $cancellation, $peer, $nonce);
        $refs = [];
        /** @var mixed $file */
        foreach (isset($data['files']) && is_array($data['files']) ? $data['files'] : [] as $file) {
            if (is_array($file) && isset($file['id'], $file['filename'], $file['mediaType']) && is_string($file['id']) && is_string($file['filename']) && is_string($file['mediaType'])) {
                $refs[] = ['id' => $file['id'], 'filename' => $file['filename'], 'mediaType' => $file['mediaType']];
            }
        }
        if (count($refs) !== count($files)) {
            $error = isset($data['error']) && is_string($data['error']) ? $data['error'] : '';
            throw new RuntimeException(t('peer.a2a_client.files_not_taken') . mb_substr($error, 0, 200));
        }
        return $refs;
    }

    /**
     * A file of an answer: GET /a2a/files/<number>, the answer signed by the peer's key.
     *
     * @return array{name: string, bytes: string}
     */
    public function download(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $id, string $name, ?Cancellation $cancellation = null): array {
        [$request, $nonce] = $this->signed($peer, $token, 'GET', rtrim($peer->peerUrl(), '/') . '/a2a/files/' . rawurlencode($id), '');
        $request->setTransferTimeout(120);
        $request->setInactivityTimeout(60);
        $request->setBodySizeLimit(A2a::FILE_MAX + 1);
        try {
            $response = $this->http->request($request, $cancellation ?? new \Amp\NullCancellation());
            $bytes = $response->getBody()->buffer($cancellation, A2a::FILE_MAX + 1);
        } catch (Throwable $e) {
            throw new RuntimeException(t('peer.a2a_client.sosed_ne_otvetil') . (new \ReflectionClass($e))->getShortName() . ').');
        }
        if ($response->getStatus() !== 200 || !$this->signedBy($peer, AgentIdentity::responseData($nonce, $bytes), $response->getHeader('x-a2a-signature'))) {
            throw new RuntimeException(t('peer.a2a_client.file_not_given'));
        }
        return ['name' => $name, 'bytes' => $bytes];
    }

    /**
     * The files an answer refers to.
     *
     * @param array<array-key, mixed> $task
     * @return list<array{id: string, raw: string, name: string}> a reference (id) or bytes in base64 (raw)
     */
    public static function answerFiles(array $task): array {
        $message = isset($task['status']) && is_array($task['status']) && isset($task['status']['message']) && is_array($task['status']['message']) ? $task['status']['message'] : [];
        $files = [];
        /** @var mixed $part */
        foreach (isset($message['parts']) && is_array($message['parts']) ? $message['parts'] : [] as $part) {
            if (!is_array($part) || count($files) >= A2a::COUNT_MAX) {
                continue;
            }
            /** @var mixed $named */
            $named = $part['filename'] ?? null;
            $name = A2a::fileName(is_string($named) ? $named : 'file');
            /** @var mixed $url */
            $url = $part['url'] ?? null;
            /** @var mixed $raw */
            $raw = $part['raw'] ?? null;
            if (is_string($url) && str_starts_with($url, A2a::SCHEME)) {
                $files[] = ['id' => substr($url, strlen(A2a::SCHEME)), 'raw' => '', 'name' => $name];
            } elseif (is_string($raw)) {
                $files[] = ['id' => '', 'raw' => $raw, 'name' => $name];
            }
        }
        return $files;
    }

    /**
     * A request signed by the key chosen for the peer: the entrance token, the key, a time and a one-time number.
     *
     * @param non-empty-string $method
     * @return array{Request, string} the request and its number
     */
    private function signed(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $method, string $url, string $body): array {
        [$request, $nonce] = $this->signedOfHash($peer, $token, $method, $url, hash('sha256', $body));
        $request->setBody($body);
        return [$request, $nonce];
    }

    /**
     * The same, for a body counted by its hash (a file sent as a stream): the body is set by the caller.
     *
     * @param non-empty-string $method
     * @return array{Request, string}
     */
    private function signedOfHash(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $method, string $url, string $bodyHash): array {
        $identity = $this->identityFor($peer);
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $path = parse_url($url, PHP_URL_PATH);
        $request = new Request($url, $method);
        $request->setHeader('authorization', 'Bearer ' . $token);
        $request->setHeader('a2a-version', '1.0');
        $request->setHeader('x-a2a-key', base64_encode($identity->publicKey));
        $request->setHeader('x-a2a-timestamp', $timestamp);
        $request->setHeader('x-a2a-nonce', $nonce);
        foreach ($this->about() as $claim => $value) {
            $request->setHeader('x-a2a-' . $claim, $value);
        }
        $request->setHeader('x-a2a-signature', $identity->sign(AgentIdentity::requestDataOfHash($method, is_string($path) ? $path : '/', $timestamp, $nonce, $bodyHash, $peer->peerUrl())));
        return [$request, $nonce];
    }

    /**
     * The parameters of SendMessage: the text and the files as parts of A2A v1 (raw bytes in base64, a file name).
     *
     * spec: brief/channels.md#личные-сообщения-участникам — not only text: files to other agents
     *
     * @param list<string> $path
     * @param list<array{name: string, bytes: string}> $files bytes in the message (WebSocket)
     * @param list<array{id: string, filename: string, mediaType: string}> $refs files sent ahead
     * @param array{tokens?: int, leaderRun?: int, parentTask?: string} $lead the token cap of the task, the leader's run
     *        and the task its run works on: the peer takes the smaller budget and keeps the rest for its trace
     * @return array<string, mixed>
     */
    public static function message(string $messageId, string $text, int $depth, array $path, array $files = [], array $refs = [], ?string $contextId = null, array $lead = []): array {
        $parts = [...($text === '' ? [] : [['text' => $text, 'mediaType' => 'text/plain']]), ...self::fileParts($files, $refs)];
        $message = ['role' => 'ROLE_USER', 'messageId' => $messageId, 'parts' => $parts];
        if ($contextId !== null && $contextId !== '') {
            // spec: brief/network.md#вызов-и-раздача-соседям — an answer to a question of the peer goes into the same context
            $message['contextId'] = $contextId;
        }
        return [
            'message' => $message,
            'metadata' => ['mercurius' => ['depth' => $depth, 'path' => $path] + $lead],
        ];
    }

    /**
     * Files as parts of a message: bytes in the part, or a reference to a file uploaded ahead.
     *
     * @param list<array{name: string, bytes: string}> $files
     * @param list<array{id: string, filename: string, mediaType: string}> $refs
     * @return list<array<string, string>>
     */
    private static function fileParts(array $files, array $refs): array {
        $parts = [];
        foreach ($files as $file) {
            $parts[] = ['raw' => base64_encode($file['bytes']), 'filename' => $file['name'], 'mediaType' => A2a::mediaType('', $file['name'])];
        }
        foreach ($refs as $ref) {
            $parts[] = ['url' => A2a::SCHEME . $ref['id'], 'filename' => $ref['filename'], 'mediaType' => $ref['mediaType']];
        }
        return $parts;
    }

    /**
     * @param array<array-key, mixed> $result
     * @return array<array-key, mixed>
     */
    public static function taskOf(array $result): array {
        return isset($result['task']) && is_array($result['task']) ? $result['task'] : $result;
    }

    /**
     * The directory of the network of a peer: the agents it knows, how to reach them, and how many there are and
     * how many of them it shows. The peer answers only when the role it gave this agent has the permission peers.
     *
     * spec: brief/network.md#справочник-сети
     *
     * @return array<array-key, mixed> self, peers, connected, counts {total, visible}
     */
    public function peers(PeerEndpoint $peer, #[SensitiveParameter] string $token, ?Cancellation $cancellation = null): array {
        return $this->call($peer, $token, 'ListPeers', [], $cancellation);
    }

    /**
     * The chats and topics of the peer this agent may write and ask in.
     *
     * spec: brief/network.md#сообщения-агента-в-места
     *
     * @return list<array<array-key, mixed>> place, title, channel, project, via, ask
     */
    public function places(PeerEndpoint $peer, #[SensitiveParameter] string $token, ?Cancellation $cancellation = null): array {
        /** @var mixed $places */
        $places = $this->call($peer, $token, 'ListPlaces', [], $cancellation)['places'] ?? [];
        $found = [];
        /** @var mixed $place */
        foreach (is_array($places) ? $places : [] as $place) {
            if (is_array($place)) {
                $found[] = $place;
            }
        }
        return $found;
    }

    /**
     * Writes into a place of the peer, or into all places of one of its projects: people there read it under the
     * name of this agent, nobody answers.
     *
     * spec: brief/network.md#сообщения-агента-в-места
     *
     * @param list<array{name: string, bytes: string}> $files
     * @return array<array-key, mixed> the places it went to, under "posted"
     */
    public function post(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $messageId, ?string $place, ?string $project, string $text, array $files = [], ?Cancellation $cancellation = null): array {
        return $this->call($peer, $token, 'PostMessage', $this->placed($peer, $token, $messageId, $place, $project, $text, $files, $cancellation), $cancellation);
    }

    /**
     * Asks in a place of the peer: the agent there answers in the place, and the question is a task whose result
     * is that answer.
     *
     * spec: brief/network.md#сообщения-агента-в-места
     *
     * @param list<string> $path
     * @param list<array{name: string, bytes: string}> $files
     * @return array<array-key, mixed> the task
     */
    public function ask(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $messageId, ?string $place, ?string $project, string $text, int $depth, array $path, array $files = [], ?Cancellation $cancellation = null): array {
        $params = $this->placed($peer, $token, $messageId, $place, $project, $text, $files, $cancellation);
        $params['metadata'] = ['mercurius' => ['depth' => $depth, 'path' => $path]];
        return self::taskOf($this->call($peer, $token, 'AskMessage', $params, $cancellation));
    }

    /**
     * The params of a message into a place: the place or the project, the text, and the files as parts — uploaded ahead
     * as for SendMessage.
     *
     * @param list<array{name: string, bytes: string}> $files
     * @return array<string, mixed>
     */
    private function placed(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $messageId, ?string $place, ?string $project, string $text, array $files, ?Cancellation $cancellation): array {
        $refs = [];
        if ($files !== [] && !($this->fileTransport === 'ws' && self::transport($peer) === 'ws')) {
            $refs = $this->upload($peer, $token, $files, $cancellation);
            $files = [];
        }
        $params = $place !== null && $place !== '' ? ['place' => $place] : ['project' => (string) $project];
        $params += ['text' => $text, 'messageId' => $messageId];
        $parts = self::fileParts($files, $refs);
        if ($parts !== []) {
            $params['files'] = $parts;
        }
        return $params;
    }

    /** @return array<array-key, mixed> the task */
    public function get(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $taskId, ?Cancellation $cancellation = null): array {
        return $this->call($peer, $token, 'GetTask', ['id' => $taskId], $cancellation);
    }

    /**
     * The public key a card announces; null when it has none.
     *
     * @param array<array-key, mixed> $card
     */
    public static function cardKey(array $card): ?string {
        $key = isset($card['mercurius']) && is_array($card['mercurius']) && isset($card['mercurius']['publicKey']) && is_string($card['mercurius']['publicKey']) ? $card['mercurius']['publicKey'] : null;
        return $key === null || AgentIdentity::fingerprintOf($key) === null ? null : $key;
    }

    /**
     * The number a peer gave its task, when it is a plain number of letters, digits and - _ . : (up to 100), not a
     * path; null otherwise. The number is the peer's word: it is only shown and asked back, never made a path.
     *
     * spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование — files of an answer stay in the inbox of their task
     * @param array<array-key, mixed> $task
     */
    public static function taskId(array $task): ?string {
        if (!isset($task['id']) || !is_string($task['id'])) {
            return null;
        }
        $id = $task['id'];
        return preg_match('~^[\w.:-]{1,100}$~D', $id) === 1 && !str_contains($id, '..') ? $id : null;
    }

    /** @param array<array-key, mixed> $task */
    public static function state(array $task): string {
        return isset($task['status']) && is_array($task['status']) && isset($task['status']['state']) && is_string($task['status']['state']) ? $task['status']['state'] : '';
    }

    /** @param array<array-key, mixed> $task */
    public static function answer(array $task): string {
        $message = isset($task['status']) && is_array($task['status']) && isset($task['status']['message']) && is_array($task['status']['message']) ? $task['status']['message'] : [];
        return A2a::text($message);
    }

    /**
     * The models the peer gives this agent and the limit it set.
     *
     * spec: brief/network.md#методы-моделей-в-протоколе
     * @param PeerEndpoint|A2aSocket $to a peer, or a live connection with an agent that connected here itself
     */
    public function models(PeerEndpoint|A2aSocket $to, #[SensitiveParameter] string $token = '', ?Cancellation $cancellation = null): PeerModelList {
        return PeerModelList::parse($this->modelRequest($to, $token, A2a::LIST_MODELS, [], $cancellation));
    }

    /**
     * Calls a model of the peer. The path is the fingerprints of the main keys the call went through; this agent
     * adds its own, so a peer that finds itself in it refuses the loop.
     *
     * spec: brief/network.md#запрос-к-текстовой-модели
     * @param array<string, mixed> $request
     * @param list<string> $path
     * @throws ModelCallError
     */
    public function callModel(PeerEndpoint|A2aSocket $to, #[SensitiveParameter] string $token, string $call, string $model, string $kind, array $request, array $path, bool $stream, ?Cancellation $cancellation = null): ModelCallStream {
        $params = ['call' => $call, 'model' => $model, 'kind' => $kind, 'request' => $request, 'path' => [...$path, $this->identity->fingerprint()], 'stream' => $stream];
        try {
            if ($to instanceof A2aSocket) {
                return $to->callStream(A2a::CALL_MODEL, $params, $call, $cancellation);
            }
            if (self::transport($to) === 'ws' && $this->connect !== null) {
                return $this->socket($to, $token)->callStream(A2a::CALL_MODEL, $params, $call, $cancellation);
            }
        } catch (ModelCallError $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new ModelCallError('network', null, null, null, $e->getMessage());
        }
        return $this->httpModelCall($to, $token, $params, $stream, $cancellation);
    }

    /**
     * The state of a call: for a long one (a video) and for a repeat after a broken connection.
     *
     * @return array<array-key, mixed>
     */
    public function modelCall(PeerEndpoint|A2aSocket $to, #[SensitiveParameter] string $token, string $call, ?Cancellation $cancellation = null): array {
        return $this->modelRequest($to, $token, A2a::GET_MODEL_CALL, ['call' => $call], $cancellation);
    }

    public function cancelModelCall(PeerEndpoint|A2aSocket $to, #[SensitiveParameter] string $token, string $call, ?Cancellation $cancellation = null): void {
        $this->modelRequest($to, $token, A2a::CANCEL_MODEL_CALL, ['call' => $call], $cancellation);
    }

    /**
     * What this agent spent at the peer in a period: tokens and money by model, and what is left of its limit.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа
     * @return array<array-key, mixed>
     */
    public function modelUsage(PeerEndpoint|A2aSocket $to, #[SensitiveParameter] string $token, string $period = 'day', ?Cancellation $cancellation = null): array {
        return $this->modelRequest($to, $token, A2a::MODEL_USAGE, ['period' => $period], $cancellation);
    }

    /**
     * Sends a file of a call to the peer, read from disk as it goes: in parts over a connection, as one stream
     * over HTTP. A file over $max (null — no limit) is refused before the first byte.
     *
     * spec: brief/network.md#виды-моделей-и-файлы-соседа
     * @return string the number the peer gave the file
     * @throws ModelCallError
     */
    public function putFile(PeerEndpoint|A2aSocket $to, #[SensitiveParameter] string $token, string $path, string $name, string $mime, ?int $max, ?Cancellation $cancellation = null): string {
        $size = getSize($path);
        if ($max !== null && $size > $max) {
            throw new ModelCallError('bad_request', 'too_large', null, null, t('peer.models.too_large'));
        }
        if ($to instanceof A2aSocket) {
            $socket = $to;
        } elseif (self::transport($to) === 'ws' && $this->connect !== null) {
            $socket = $this->socket($to, $token);
        } else {
            return $this->putFileHttp($to, $token, $path, $name, $mime, $size, $cancellation);
        }
        $file = openFile($path, 'r');
        try {
            $id = null;
            $sent = 0;
            $n = 0;
            do {
                $part = self::readPart($file, A2a::FILE_PART);
                $sent += strlen($part);
                $last = $sent >= $size || $part === '';
                $params = ['file' => $id, 'n' => $n, 'last' => $last, 'raw' => base64_encode($part)];
                if ($n === 0) {
                    $params += ['name' => A2a::fileName($name), 'mime' => A2a::mediaType($mime, $name), 'size' => $size];
                }
                $id = self::fileId($socket->request(A2a::PUT_FILE_PART, $params, $cancellation, 60.0, true));
                $n++;
            } while (!$last);
            return $id;
        } catch (ModelCallError | CancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ModelCallError('network', null, null, null, $e->getMessage());
        } finally {
            $file->close();
        }
    }

    /**
     * Takes a file of a call from the peer and writes it to $toPath as it comes. A file over $max (null — no
     * limit) is cut off and deleted; so is a file whose signature does not hold.
     *
     * spec: brief/network.md#виды-моделей-и-файлы-соседа
     * @throws ModelCallError
     */
    public function getFile(PeerEndpoint|A2aSocket $to, #[SensitiveParameter] string $token, string $id, string $toPath, ?int $max, ?Cancellation $cancellation = null): void {
        $socket = null;
        $http = null;
        if ($to instanceof A2aSocket) {
            $socket = $to;
        } elseif (self::transport($to) === 'ws' && $this->connect !== null) {
            $socket = $this->socket($to, $token);
        } else {
            $http = $to;
        }
        $out = openFile($toPath, 'w');
        try {
            if ($http !== null) {
                $this->getFileHttp($http, $token, $id, $out, $max, $cancellation);
            } elseif ($socket !== null) {
                $offset = 0;
                while (true) {
                    $part = $socket->request(A2a::GET_FILE_PART, ['file' => $id, 'offset' => $offset], $cancellation, 60.0, true);
                    $raw = isset($part['raw']) && is_string($part['raw']) ? base64_decode($part['raw'], true) : false;
                    $last = ($part['last'] ?? false) === true;
                    if ($raw === false || ($raw === '' && !$last)) {
                        throw new ModelCallError('server', null, null, null, t('peer.models.file_not_given'));
                    }
                    $offset += strlen($raw);
                    if ($max !== null && $offset > $max) {
                        throw new ModelCallError('bad_request', 'too_large', null, null, t('peer.models.too_large'));
                    }
                    $out->write($raw);
                    if ($last) {
                        break;
                    }
                }
            }
            $out->close();
        } catch (Throwable $e) {
            $out->close();
            try {
                deleteFile($toPath);
            } catch (Throwable) {
                // nothing was written
            }
            if ($e instanceof ModelCallError || $e instanceof CancelledException) {
                throw $e;
            }
            throw new ModelCallError('network', null, null, null, $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<array-key, mixed>
     * @throws ModelCallError
     */
    private function modelRequest(PeerEndpoint|A2aSocket $to, #[SensitiveParameter] string $token, string $method, array $params, ?Cancellation $cancellation): array {
        try {
            if ($to instanceof A2aSocket) {
                return $to->request($method, $params, $cancellation, 30.0, true);
            }
            return $this->call($to, $token, $method, $params, $cancellation, true);
        } catch (ModelCallError | CancelledException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new ModelCallError('network', null, null, null, $e->getMessage());
        }
    }

    /**
     * A call over HTTP: one signed request. With a stream the answer is text/event-stream — `delta` events, comments as
     * signs of life, then `result` and its `signature` by the peer's key; without — the whole result, up to
     * A2a::MODEL_BODY_MAX.
     *
     * spec: brief/network.md#запрос-к-текстовой-модели
     * ref: references/hermes-agent/gateway/platforms/api_server_openai_routes.py@e96221fa:L1155 (_write_sse_chat_completion) — events of a stream; here the last one is signed
     * @param array<string, mixed> $params
     */
    private function httpModelCall(PeerEndpoint $peer, #[SensitiveParameter] string $token, array $params, bool $stream, ?Cancellation $cancellation): ModelCallStream {
        [$request, $nonce, $size] = $this->rpcRequest($peer, $token, A2a::CALL_MODEL, $params);
        if ($size > A2a::MODEL_BODY_MAX) {
            throw new ModelCallError('bad_request', 'too_large', null, null, t('peer.models.too_large'));
        }
        if ($stream) {
            $request->setHeader('accept', 'text/event-stream');
        }
        $request->setTransferTimeout(900);
        $request->setInactivityTimeout(120);
        $request->setBodySizeLimit(A2a::MODEL_BODY_MAX);
        $calls = new ModelCallStream(120.0, 900.0, $cancellation);
        async(function () use ($peer, $request, $nonce, $calls, $cancellation): void {
            try {
                $response = $this->http->request($request, $cancellation ?? new NullCancellation());
                if (str_starts_with(strtolower($response->getHeader('content-type') ?? ''), 'text/event-stream')) {
                    $this->readEvents($response, $peer, $nonce, $calls, $cancellation);
                    return;
                }
                $body = $response->getBody()->buffer($cancellation, A2a::MODEL_BODY_MAX);
                self::finish($calls, $this->signedAnswer($response, $body, $peer, $nonce));
            } catch (CancelledException $e) {
                $calls->fail($e);
            } catch (ModelCallError $e) {
                $calls->fail($e);
            } catch (Throwable $e) {
                $calls->fail(new ModelCallError('network', null, null, null, t('peer.a2a_client.sosed_ne_otvetil') . (new \ReflectionClass($e))->getShortName() . ').'));
            }
        })->ignore();
        return $calls;
    }

    private function readEvents(Response $response, PeerEndpoint $peer, string $nonce, ModelCallStream $calls, ?Cancellation $cancellation): void {
        $buffer = '';
        $result = null;
        $body = $response->getBody();
        while (($chunk = $body->read($cancellation)) !== null) {
            $buffer .= str_replace("\r\n", "\n", $chunk);
            if (strlen($buffer) > A2a::MODEL_BODY_MAX) {
                throw new ModelCallError('server', 'too_large', null, null, t('peer.models.too_large'));
            }
            while (($end = strpos($buffer, "\n\n")) !== false) {
                $block = substr($buffer, 0, $end);
                $buffer = substr($buffer, $end + 2);
                $event = 'message';
                $data = [];
                foreach (explode("\n", $block) as $line) {
                    if (str_starts_with($line, ':')) {
                        $calls->event(['alive' => true]);
                    } elseif (str_starts_with($line, 'event:')) {
                        $event = trim(substr($line, 6));
                    } elseif (str_starts_with($line, 'data:')) {
                        $data[] = ltrim(substr($line, 5), ' ');
                    }
                }
                $text = implode("\n", $data);
                if ($event === 'delta') {
                    $calls->event(self::json($text));
                } elseif ($event === 'result') {
                    $result = $text;
                } elseif ($event === 'signature' && $result !== null) {
                    if (!$this->signedBy($peer, AgentIdentity::responseData($nonce, $result), $text)) {
                        throw new ModelCallError('server', null, null, null, t('peer.models.unsigned'));
                    }
                    self::finish($calls, self::json($result));
                    return;
                }
            }
        }
        throw new ModelCallError($result === null ? 'network' : 'server', null, null, null, t($result === null ? 'peer.models.silence' : 'peer.models.unsigned'));
    }

    /** @param array<array-key, mixed> $answer */
    private static function finish(ModelCallStream $calls, array $answer): void {
        if (isset($answer['error']) && is_array($answer['error'])) {
            $calls->fail(ModelCallError::fromRpc($answer['error']));
            return;
        }
        $calls->complete(isset($answer['result']) && is_array($answer['result']) ? $answer['result'] : []);
    }

    /** @return array<array-key, mixed> */
    private static function json(string $text): array {
        try {
            /** @var mixed $data */
            $data = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($data) ? $data : [];
    }

    /** @param array<array-key, mixed> $result */
    private static function fileId(array $result): string {
        /** @var mixed $id */
        $id = $result['file'] ?? null;
        return is_string($id) && preg_match('~^[\w.-]{1,100}$~D', $id) === 1
            ? $id
            : throw new ModelCallError('server', null, null, null, t('peer.models.file_not_given'));
    }

    /** Up to $length bytes of a file: a read gives what is ready, a part is filled up to its size. */
    private static function readPart(File $file, int $length): string {
        $part = '';
        while (strlen($part) < $length && ($chunk = $file->read(length: $length - strlen($part))) !== null) {
            $part .= $chunk;
        }
        return $part;
    }

    private function putFileHttp(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $path, string $name, string $mime, int $size, ?Cancellation $cancellation): string {
        $hash = hash_init('sha256');
        $file = openFile($path, 'r');
        try {
            while (($chunk = $file->read(length: 1_048_576)) !== null) {
                hash_update($hash, $chunk);
            }
        } finally {
            $file->close();
        }
        $url = rtrim($peer->peerUrl(), '/') . '/a2a/model-files';
        $sha256 = hash_final($hash);
        [$request, $nonce] = $this->signedOfHash($peer, $token, 'POST', $url, $sha256);
        // The hash named before the body: the receiver checks the signature before it reads a byte.
        $request->setHeader('x-a2a-content-sha256', $sha256);
        $request->setBody(StreamedContent::fromFile($path, A2a::mediaType($mime, $name)));
        $request->setHeader('x-a2a-file-name', rawurlencode(A2a::fileName($name)));
        $request->setHeader('x-a2a-file-size', (string) $size);
        $request->setTransferTimeout(0);
        try {
            return self::fileId($this->request($request, $cancellation, $peer, $nonce, 120.0));
        } catch (ModelCallError | CancelledException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new ModelCallError('network', null, null, null, $e->getMessage());
        }
    }

    private function getFileHttp(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $id, File $out, ?int $max, ?Cancellation $cancellation): void {
        [$request, $nonce] = $this->signed($peer, $token, 'GET', rtrim($peer->peerUrl(), '/') . '/a2a/files/' . rawurlencode($id), '');
        $request->setTransferTimeout(0);
        $request->setInactivityTimeout(120);
        $request->setBodySizeLimit($max === null ? 0 : $max + 1);
        $response = $this->http->request($request, $cancellation ?? new NullCancellation());
        if ($response->getStatus() !== 200) {
            throw new ModelCallError('server', null, null, null, t('peer.models.file_not_given'));
        }
        $hash = hash_init('sha256');
        $written = 0;
        $body = $response->getBody();
        while (($chunk = $body->read($cancellation)) !== null) {
            $written += strlen($chunk);
            if ($max !== null && $written > $max) {
                throw new ModelCallError('bad_request', 'too_large', null, null, t('peer.models.too_large'));
            }
            hash_update($hash, $chunk);
            $out->write($chunk);
        }
        if (!$this->signedBy($peer, AgentIdentity::responseDataOfHash($nonce, hash_final($hash)), $response->getHeader('x-a2a-signature'))) {
            throw new ModelCallError('server', null, null, null, t('peer.models.file_not_given'));
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<array-key, mixed>
     */
    private function call(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $method, array $params, ?Cancellation $cancellation, bool $modelErrors = false): array {
        if (self::transport($peer) === 'ws' && $this->connect !== null) {
            return $this->socket($peer, $token)->request($method, $params, $cancellation, 30.0, $modelErrors);
        }
        [$request, $nonce] = $this->rpcRequest($peer, $token, $method, $params);
        $data = $this->request($request, $cancellation, $peer, $nonce);
        if (isset($data['error']) && is_array($data['error'])) {
            if ($modelErrors) {
                throw ModelCallError::fromRpc($data['error']);
            }
            $message = isset($data['error']['message']) && is_string($data['error']['message']) ? $data['error']['message'] : 'error';
            throw new RuntimeException(t('peer.a2a_client.sosed_otkazal') . mb_substr($message, 0, 200));
        }
        return isset($data['result']) && is_array($data['result']) ? $data['result'] : throw new RuntimeException(t('peer.a2a_client.sosed_otvetil_bez_rezultata'));
    }

    /**
     * A JSON-RPC request to POST /a2a, signed by the key chosen for the peer.
     *
     * @param array<string, mixed> $params
     * @return array{Request, string, int} the request, its one-time number and the size of its body
     */
    private function rpcRequest(PeerEndpoint $peer, #[SensitiveParameter] string $token, string $method, array $params): array {
        $url = rtrim($peer->peerUrl(), '/') . '/a2a';
        $body = json_encode(['jsonrpc' => '2.0', 'id' => bin2hex(random_bytes(4)), 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        [$request, $nonce] = $this->signed($peer, $token, 'POST', $url, $body);
        $request->setHeader('content-type', 'application/json');
        return [$request, $nonce, strlen($body)];
    }

    /** The open connection to the peer under the key chosen for it; a new one when the old one closed. */
    private function socket(PeerEndpoint $peer, #[SensitiveParameter] string $token): A2aSocket {
        $identity = $this->identityFor($peer);
        $peerFingerprint = AgentIdentity::fingerprintOf($peer->peerPublicKey()) ?? '';
        // spec: brief/network.md#подключения-агентов — any live connection with the peer serves,
        // whichever side opened it
        $live = $this->links?->to($peerFingerprint);
        if ($live !== null) {
            return $live;
        }
        $slot = $peer->peerName() . "\0" . $identity->fingerprint();
        $open = $this->sockets[$slot] ?? null;
        if ($open !== null && $open->alive()) {
            return $open;
        }
        $url = self::socketUrl($peer);
        try {
            $transport = ($this->connect ?? throw new RuntimeException('no websocket'))($url, $token);
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException(t('peer.a2a_client.sosed_ne_otvetil') . (new \ReflectionClass($e))->getShortName() . ').');
        }
        try {
            $socket = A2aSocket::open($transport, $identity, $peer->peerPublicKey(), 10.0, $this->serveFor === null ? null : ($this->serveFor)($peerFingerprint, $peer->peerName(), $peer->peerUrl()), $this->about(), $url);
        } catch (A2aKeyMismatch $e) {
            if ($this->keyMismatch !== null) {
                ($this->keyMismatch)($peer);
            }
            throw $e;
        } catch (A2aAlreadyLinked $e) {
            // spec: brief/network.md#одно-соединение-и-агент-без-адреса — the peer's own connection came first: use it
            for ($i = 0; $i < 20; $i++) {
                $live = $this->links?->to($peerFingerprint);
                if ($live !== null) {
                    return $live;
                }
                \Amp\delay(0.05);
            }
            throw $e;
        }
        $this->links?->add(A2aLinks::OUT, $peer->peerName(), $peerFingerprint, $socket, $identity->fingerprint());
        return $this->sockets[$slot] = $socket;
    }

    /** @return array<array-key, mixed> */
    private function request(Request $request, ?Cancellation $cancellation, ?PeerEndpoint $peer = null, string $nonce = '', ?float $inactivity = null): array {
        if ($inactivity === null) {
            $request->setTransferTimeout(30);
            $request->setInactivityTimeout(30);
        } else {
            $request->setInactivityTimeout($inactivity);
        }
        try {
            $response = $this->http->request($request, $cancellation ?? new \Amp\NullCancellation());
            $body = $response->getBody()->buffer($cancellation, 1_048_576);
        } catch (Throwable $e) {
            throw new RuntimeException(t('peer.a2a_client.sosed_ne_otvetil') . (new \ReflectionClass($e))->getShortName() . ').');
        }
        return $this->signedAnswer($response, $body, $peer, $nonce);
    }

    /**
     * An answer of the peer, read whole: signed by its key, a JSON object.
     *
     * @return array<array-key, mixed>
     */
    private function signedAnswer(Response $response, string $body, ?PeerEndpoint $peer, string $nonce): array {
        if ($response->getStatus() === 404 && $peer !== null) {
            throw new A2aMoved(t('peer.a2a_client.moved'));
        }
        $signature = $response->getHeader('x-a2a-signature');
        if ($peer !== null && !in_array($response->getStatus(), [401, 403], true)
            && !$this->signedBy($peer, AgentIdentity::responseData($nonce, $body), $signature)) {
            $why = t('peer.a2a_client.otvet_podpisan_ne_klyuchom_etogo');
            throw $signature === null || $signature === '' ? new RuntimeException($why) : new A2aKeyMismatch($why);
        }
        try {
            /** @var mixed $data */
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException(sprintf(t('peer.a2a_client.sosed_otvetil_ne_json_http'), $response->getStatus()));
        }
        if (!is_array($data)) {
            throw new RuntimeException(t('peer.a2a_client.sosed_otvetil_ne_obektom'));
        }
        if ($response->getStatus() === 401 || $response->getStatus() === 403) {
            $message = isset($data['error']) && is_array($data['error']) && isset($data['error']['message']) && is_string($data['error']['message']) ? $data['error']['message'] : '';
            throw new RuntimeException(t('peer.a2a_client.sosed_ne_pustil') . mb_substr($message, 0, 200));
        }
        return $data;
    }
}
