<?php

declare(strict_types=1);

namespace Mercurius\Peer\Test\Mcp;

use Mercurius\Peer\Mcp\EventBuffer;
use PHPUnit\Framework\TestCase;

/**
 * Events wait at the entrance until the client reads them: after a cursor, with a gap when some were lost.
 *
 * spec: brief/network.md#инструменты-mcp-сети
 */
final class EventBufferTest extends TestCase {
    public function testEventsAfterTheCursor(): void {
        $buffer = new EventBuffer();
        $buffer->push('ProjectEvent', ['text' => 'один']);
        $buffer->push('PlaceEvent', ['text' => 'два']);

        $first = $buffer->after(0, 10);
        self::assertSame([[1, 'ProjectEvent'], [2, 'PlaceEvent']], array_map(static fn(array $e): array => [$e['id'], $e['kind']], $first['events']));
        self::assertSame([2, false], [$first['cursor'], $first['gap']]);

        $buffer->push('TaskStatusUpdate', ['id' => 'task-1']);
        $next = $buffer->after($first['cursor'], 10);
        self::assertSame([3], array_column($next['events'], 'id'));
        self::assertSame([], $buffer->after($next['cursor'], 10)['events']);
    }

    public function testLimitKeepsTheRestForTheNextRead(): void {
        $buffer = new EventBuffer();
        for ($i = 1; $i <= 5; $i++) {
            $buffer->push('PlaceEvent', ['n' => $i]);
        }

        $page = $buffer->after(0, 2);

        self::assertSame([[1, 2], 2], [array_column($page['events'], 'id'), $page['cursor']]);
        self::assertSame([3, 4], array_column($buffer->after($page['cursor'], 2)['events'], 'id'));
    }

    public function testGapWhenOldEventsWereDropped(): void {
        $buffer = new EventBuffer();
        for ($i = 1; $i <= EventBuffer::CAPACITY + 1; $i++) {
            $buffer->push('PlaceEvent', ['n' => $i]);
        }

        $page = $buffer->after(0, 1);

        self::assertTrue($page['gap'], 'the first event is gone');
        self::assertSame([2], array_column($page['events'], 'id'));
        self::assertFalse($buffer->after(1, 1)['gap'], 'from the oldest kept one there is no gap');
    }

    public function testLongDataIsCut(): void {
        $buffer = new EventBuffer();
        $buffer->push('PlaceEvent', ['text' => str_repeat('я', 50_000), 'who' => 'agent']);

        $data = $buffer->after(0, 1)['events'][0]['data'];

        self::assertLessThanOrEqual(EventBuffer::DATA_MAX, mb_strlen((string) json_encode($data, JSON_UNESCAPED_UNICODE)));
        self::assertSame('agent', $data['who'] ?? null);
    }
}
