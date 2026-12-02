<?php

declare(strict_types=1);

namespace Mercurius\Peer\Models;

use Mercurius\Peer\A2a;
use RuntimeException;

/**
 * A call to a neighbour's model failed. The kind is one of the error kinds of a model provider (the values of
 * Mercurius\Llm\ErrorKind, repeated here: this package does not depend on the llm one); the reason says why the giving
 * side refused (`lost` — the result of a repeated call is gone); retryAfter and resetsAt say when to come back.
 * The message is for people; a machine reads only data().
 *
 * spec: brief/network.md#методы-моделей-в-протоколе
 */
final class ModelCallError extends RuntimeException {
    public const KINDS = ['auth', 'rate_limited', 'bad_request', 'context_length', 'content_filter', 'server', 'timeout',
        'network', 'insufficient_credits', 'unknown'];
    public const REASONS = ['no_grant', 'gone', 'limit', 'paused', 'busy', 'loop', 'too_large', 'revoked', 'plan', 'lost'];
    /** a pause longer than a day is not a pause a neighbour may ask for */
    private const RETRY_MAX = 86_400.0;

    public readonly string $kind;
    public readonly ?string $reason;
    public readonly ?float $retryAfter;
    public readonly ?int $resetsAt;

    public function __construct(
        string $kind,
        ?string $reason,
        ?float $retryAfter,
        ?int $resetsAt,
        string $message = '',
        public readonly int $rpcCode = A2a::ERR_MODEL,
    ) {
        parent::__construct($message === '' ? $kind : $message);
        $this->kind = in_array($kind, self::KINDS, true) ? $kind : 'unknown';
        $this->reason = $reason !== null && in_array($reason, self::REASONS, true) ? $reason : null;
        $this->retryAfter = $retryAfter !== null && $retryAfter >= 0 && $retryAfter <= self::RETRY_MAX ? $retryAfter : null;
        $this->resetsAt = $resetsAt !== null && $resetsAt > 0 ? $resetsAt : null;
    }

    /** @return array{kind: string, reason: ?string, retryAfter: ?float, resetsAt: ?int} */
    public function data(): array {
        return ['kind' => $this->kind, 'reason' => $this->reason, 'retryAfter' => $this->retryAfter, 'resetsAt' => $this->resetsAt];
    }

    /** @param array<array-key, mixed> $error the error object of a JSON-RPC answer — untrusted */
    public static function fromRpc(array $error): self {
        /** @var mixed $data */
        $data = $error['data'] ?? null;
        $data = is_array($data) ? $data : [];
        /** @var mixed $retry */
        $retry = $data['retryAfter'] ?? null;
        /** @var mixed $resets */
        $resets = $data['resetsAt'] ?? null;
        /** @var mixed $code */
        $code = $error['code'] ?? null;
        $reason = isset($data['reason']) && is_string($data['reason']) ? $data['reason'] : null;
        return new self(
            isset($data['kind']) && is_string($data['kind']) ? $data['kind'] : 'unknown',
            $reason,
            is_int($retry) || is_float($retry) ? (float) $retry : null,
            is_int($resets) ? $resets : null,
            isset($error['message']) && is_string($error['message']) ? ModelId::clean($error['message'], 500) : '',
            is_int($code) ? $code : A2a::ERR_MODEL,
        );
    }
}
