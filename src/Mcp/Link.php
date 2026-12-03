<?php

declare(strict_types=1);

namespace Mercurius\Peer\Mcp;

use RuntimeException;

/**
 * What the tools of the network need from Mercurius: the bridge reaches it over A2A, the entrance /mcp of the core
 * hands the call to its own server of A2A. A refusal is a RuntimeException with its reason.
 *
 * spec: brief/network.md#два-входа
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
}
