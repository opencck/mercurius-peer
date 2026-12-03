<?php

declare(strict_types=1);

namespace Mercurius\Peer\Test;

use Amp\Cancellation;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Mercurius\Peer\AgentIdentity;
use RuntimeException;

/** Answers a JSON-RPC request with a result signed by the neighbour's key, as a Mercurius does. */
final class RpcHttpFake implements DelegateHttpClient {
    /** @param \Closure(string, array<array-key, mixed>): array<string, mixed> $result gets the method and its params */
    public function __construct(private readonly AgentIdentity $key, private readonly \Closure $result) {}

    public function request(Request $request, Cancellation $cancellation): Response {
        $sent = json_decode($request->getBody()->getContent()->read() ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        self::assertArray($sent);
        /** @var mixed $method */
        $method = $sent['method'] ?? null;
        /** @var mixed $params */
        $params = $sent['params'] ?? [];
        $body = json_encode(['jsonrpc' => '2.0', 'id' => $sent['id'] ?? null, 'result' => ($this->result)(is_string($method) ? $method : '', is_array($params) ? $params : [])], JSON_THROW_ON_ERROR);
        $nonce = $request->getHeader('x-a2a-nonce') ?? '';
        return new Response('1.1', 200, null, ['content-type' => 'application/json', 'x-a2a-signature' => $this->key->sign(AgentIdentity::responseData($nonce, $body))], $body, $request);
    }

    /** @psalm-assert array<array-key, mixed> $value */
    private static function assertArray(mixed $value): void {
        if (!is_array($value)) {
            throw new RuntimeException('not a JSON object');
        }
    }
}
