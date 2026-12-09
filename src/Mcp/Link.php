<?php

declare(strict_types=1);

namespace Mercurius\Peer\Mcp;

use Mercurius\Peer\Models\ModelCallError;
use RuntimeException;

/**
 * What the tools of the network need from Mercurius: the bridge reaches it over A2A, the entrance /mcp of the core
 * hands the call to its own server of A2A. A refusal is a RuntimeException with its reason.
 *
 * spec: brief/network.md#две-точки-входа
 */
interface Link {
    /**
     * The card of the agent.
     *
     * @return array<array-key, mixed>
     * @throws RuntimeException
     */
    public function card(): array;

    /**
     * A method of A2A; its result.
     *
     * @param array<string, mixed> $params
     * @return array<array-key, mixed>
     * @throws RuntimeException
     */
    public function request(string $method, array $params): array;

    /**
     * A message to the agent (SendMessage) with files; the task it became.
     *
     * @param list<array{name: string, bytes: string}> $files
     * @return array<array-key, mixed>
     * @throws RuntimeException
     */
    public function send(string $text, array $files, ?string $contextId): array;

    /**
     * A file an answer refers to.
     *
     * @return array{name: string, bytes: string}
     * @throws RuntimeException
     */
    public function download(string $id, string $name): array;

    /**
     * Calls a model the agent gives (CallModel), without a stream: the result of the call, or for a long one
     * `{"state": "working"}`.
     *
     * spec: brief/network.md#модели-через-mcp
     * @param array<string, mixed> $request the request of the kind, files as references a2a-file:
     * @return array<array-key, mixed>
     * @throws ModelCallError the giving side refused, with its kind and reason
     * @throws RuntimeException
     */
    public function modelCall(string $call, string $model, string $kind, array $request): array;

    /**
     * The state of a call (GetModelCall): `{"state": "working"}` or its result.
     *
     * @return array<array-key, mixed>
     * @throws ModelCallError
     * @throws RuntimeException
     */
    public function modelState(string $call): array;

    /**
     * Gives a file of a call ahead of it; the number the agent gave it.
     *
     * @throws ModelCallError
     * @throws RuntimeException
     */
    public function putFile(string $name, string $mime, string $bytes): string;

    /**
     * A file of the result of a call by its number, no larger than $max bytes.
     *
     * @throws ModelCallError
     * @throws RuntimeException
     */
    public function getFile(string $id, int $max): string;
}
