<?php

declare(strict_types=1);

namespace Mercurius\Peer;

/**
 * The live connections between this agent and others: outgoing (this agent connected) and incoming (another agent
 * connected here). A connection goes both ways, so to write to an agent any live connection with it serves, whichever
 * side opened it; a new one is opened only when there is none. The owner sees the list, the agent opens and closes
 * its own connections.
 *
 * spec: brief/network.md#подключения-агентов
 */
final class A2aLinks {
    public const OUT = 'out';
    public const IN = 'in';

    private int $next = 1;
    /** @var array<int, array{direction: string, name: string, fingerprint: string, socket: A2aSocket, opened: float, mine: string}> */
    private array $links = [];
    /** @var (\Closure(string, string, array<array-key, mixed>): void)|null notices of the other sides: name, method, params */
    private ?\Closure $notice = null;

    /** @var (\Closure(string, string, bool): void)|null who hears that an agent became reachable or stopped being */
    private ?\Closure $change = null;

    /** @param \Closure(string, string, array<array-key, mixed>): void $notice */
    public function onNotice(\Closure $notice): void {
        $this->notice = $notice;
    }

    /**
     * Who hears of an agent reachable over a connection: its fingerprint, its name and whether it is reachable now. Up
     * is told for every connection added; down — when the last connection with the key closed.
     *
     * spec: brief/network.md#принимающая-сторона
     * @param \Closure(string, string, bool): void $change
     */
    public function onChange(\Closure $change): void {
        $this->change = $change;
    }

    private function tell(string $fingerprint, string $name, bool $up): void {
        $change = $this->change;
        if ($change === null) {
            return;
        }
        \Revolt\EventLoop::queue(static function () use ($change, $fingerprint, $name, $up): void {
            try {
                $change($fingerprint, $name, $up);
            } catch (\Throwable) {
                // a listener that failed does not break the connections
            }
        });
    }

    /**
     * @param self::OUT|self::IN $direction
     * @param string $mine the fingerprint of this agent's key on this connection; '' — two connections with the agent
     *        are not resolved
     */
    public function add(string $direction, string $name, string $fingerprint, A2aSocket $socket, string $mine = ''): int {
        $this->prune();
        $id = $this->next++;
        $socket->onNotice(function (string $method, array $params) use ($name): void {
            if ($this->notice !== null) {
                ($this->notice)($name, $method, $params);
            }
        });
        $this->links[$id] = ['direction' => $direction, 'name' => $name, 'fingerprint' => $fingerprint, 'socket' => $socket, 'opened' => microtime(true), 'mine' => $mine];
        $this->settle($id);
        if (isset($this->links[$id])) {
            $this->tell($fingerprint, $name, true);
            $socket->gone()->subscribe(function () use ($id, $fingerprint, $name): void {
                unset($this->links[$id]);
                if ($this->to($fingerprint) === null) {
                    $this->tell($fingerprint, $name, false);
                }
            });
        }
        return $id;
    }

    /**
     * Two handshakes with the same agent passed at once, each way: the connection opened by the side with the smaller
     * key stays. Both sides count the same, so both keep the same connection.
     *
     * spec: brief/network.md#одно-соединение-и-агент-без-адреса
     */
    private function settle(int $id): void {
        $new = $this->links[$id];
        if ($new['mine'] === '') {
            return;
        }
        foreach ($this->links as $other => $link) {
            if ($other === $id || $link['fingerprint'] !== $new['fingerprint'] || $link['direction'] === $new['direction'] || $link['mine'] !== $new['mine']) {
                continue;
            }
            $out = $new['direction'] === self::OUT ? $id : $other;
            $in = $out === $id ? $other : $id;
            // the outgoing one was opened by me, the incoming one by the other side
            $this->close(strcmp($new['mine'], $new['fingerprint']) < 0 ? $in : $out);
            return;
        }
    }

    /** A live connection with the agent of this key, an outgoing one first; null — none. */
    public function to(string $fingerprint): ?A2aSocket {
        $this->prune();
        $found = null;
        foreach ($this->links as $link) {
            if ($link['fingerprint'] === $fingerprint) {
                if ($link['direction'] === self::OUT) {
                    return $link['socket'];
                }
                $found ??= $link['socket'];
            }
        }
        return $found;
    }

    /** A live connection with the agent known here by this name (an incoming one is named as its owner let it in). */
    public function named(string $name): ?A2aSocket {
        $this->prune();
        foreach ($this->links as $link) {
            if ($link['name'] === $name) {
                return $link['socket'];
            }
        }
        return null;
    }

    /** Closes every connection with the agent of this key; how many were closed. */
    public function closeKey(string $fingerprint): int {
        $closed = 0;
        foreach ($this->links as $id => $link) {
            if ($link['fingerprint'] === $fingerprint && $this->close($id)) {
                ++$closed;
            }
        }
        return $closed;
    }

    public function close(int $id): bool {
        $link = $this->links[$id] ?? null;
        if ($link === null) {
            return false;
        }
        unset($this->links[$id]);
        $link['socket']->close();
        return true;
    }

    /** @return list<array{id: int, direction: string, name: string, fingerprint: string, opened: float, lastUsed: float, requests: int}> */
    public function all(): array {
        $this->prune();
        $list = [];
        foreach ($this->links as $id => $link) {
            $list[] = ['id' => $id, 'direction' => $link['direction'], 'name' => $link['name'], 'fingerprint' => $link['fingerprint'], 'opened' => $link['opened'], 'lastUsed' => $link['socket']->lastUsed, 'requests' => $link['socket']->requests];
        }
        return $list;
    }

    private function prune(): void {
        foreach ($this->links as $id => $link) {
            if (!$link['socket']->alive()) {
                unset($this->links[$id]);
            }
        }
    }
}
