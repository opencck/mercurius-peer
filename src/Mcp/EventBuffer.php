<?php

declare(strict_types=1);

namespace Mercurius\Peer\Mcp;

/**
 * The events of projects, places and tasks wait here until the client of MCP reads them with a cursor: clients of
 * Claude do not show notifications of MCP to the model, so events are read, not pushed.
 *
 * spec: brief/network.md#инструменты-mcp-сети
 * ref: references/hermes-agent/gateway/platforms/webhook_mcp_events.py@e96221fa:L1-L124 — a cursor, a sign of a gap
 *      and a cap of the data of one event (32 000); here the events live in memory and are numbered by the buffer
 */
final class EventBuffer {
    public const CAPACITY = 500;
    public const DATA_MAX = 32_000;
    private const TEXT_KEEP = 2_000;

    /** @var list<array{id: int, kind: string, data: array<array-key, mixed>}> */
    private array $events = [];
    private int $last = 0;

    /** @param array<array-key, mixed> $data */
    public function push(string $kind, array $data): void {
        $this->events[] = ['id' => ++$this->last, 'kind' => $kind, 'data' => self::capped($data)];
        if (count($this->events) > self::CAPACITY) {
            array_shift($this->events);
        }
    }

    /**
     * The events after the cursor, at most $limit; gap — some events after the cursor are gone.
     *
     * @return array{events: list<array{id: int, kind: string, data: array<array-key, mixed>}>, cursor: int, gap: bool}
     */
    public function after(int $cursor, int $limit): array {
        $oldest = $this->events[0]['id'] ?? $this->last + 1;
        $found = [];
        foreach ($this->events as $event) {
            if ($event['id'] > $cursor && count($found) < max(1, $limit)) {
                $found[] = $event;
            }
        }
        $end = $found === [] ? max($cursor, $this->last) : $found[count($found) - 1]['id'];
        return ['events' => $found, 'cursor' => $end, 'gap' => $oldest > $cursor + 1 && $this->last > $cursor];
    }

    /**
     * Data of an event within DATA_MAX: long strings are cut to what fits, the keys stay.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function capped(array $data): array {
        if (self::size($data) <= self::DATA_MAX) {
            return $data;
        }
        $short = self::shortened($data);
        return self::size($short) <= self::DATA_MAX ? $short : ['cut' => true];
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function shortened(array $data): array {
        /** @var mixed $value */
        foreach ($data as $key => $value) {
            if (is_string($value) && mb_strlen($value) > self::TEXT_KEEP) {
                $data[$key] = mb_substr($value, 0, self::TEXT_KEEP) . '…';
            } elseif (is_array($value)) {
                $data[$key] = self::shortened($value);
            }
        }
        return $data;
    }

    /** @param array<array-key, mixed> $data */
    private static function size(array $data): int {
        return mb_strlen((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
