<?php

declare(strict_types=1);

namespace Mercurius\Peer\Test\Mcp;

use Mercurius\Peer\Mcp\EventBuffer;
use Mercurius\Peer\Mcp\NetworkTools;
use PHPUnit\Framework\TestCase;

/** spec: brief/network.md#управление-по-a2a — tools by the groups the agent has, each action a method of Control */
final class ControlToolsTest extends TestCase {
    /** @var list<array{string, array<array-key, mixed>}> */
    private array $asked = [];
    /** @var array<string, array<array-key, mixed>> */
    private array $answers = [];
    /** @var (\Closure(): array<array-key, mixed>)|null the frames of a tab, one after another */
    private ?\Closure $frames = null;
    /** @var array<string, string> */
    private array $saved = [];

    /** @param list<string>|null $groups null — an agent without Control */
    private function tools(?array $groups = ['browser', 'jobs', 'files'], bool $keeps = true): NetworkTools {
        $link = new FakeLink();
        $link->answer = function (string $method, array $params) use ($groups): array {
            if ($groups === null) {
                throw new \RuntimeException('Method not found');
            }
            self::assertSame('Control', $method);
            $name = $params['method'] ?? null;
            self::assertIsString($name);
            if ($name === 'about') {
                return ['answer' => ['groups' => $groups, 'member' => 5, 'chat' => 'ws:p5']];
            }
            /** @var array<array-key, mixed> $given */
            $given = json_decode(json_encode($params['params'] ?? [], JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
            $this->asked[] = [$name, $given];
            return ['answer' => $name === 'browser.frame' && $this->frames !== null ? ($this->frames)() : $this->answers[$name] ?? ['ok' => true]];
        };
        return new NetworkTools($link, new EventBuffer(), static fn(string $p): array => ['name' => basename($p), 'bytes' => 'abc'], function (string $name, string $bytes): string {
            $this->saved[$name] = $bytes;
            return '/files/' . $name;
        }, static function (float $s): void {}, keepsFiles: $keeps);
    }

    public function testOnlyTheGroupsTheAgentHasAreDeclared(): void {
        $names = array_column($this->tools()->tools(), 'name');
        foreach (['message_send', 'tabs', 'tab_act', 'jobs', 'job_act', 'files', 'cards', 'cards_act'] as $name) {
            self::assertContains($name, $names);
        }
        self::assertNotContains('daemons', $names);
        self::assertNotContains('machine_act', $names);
        self::assertEquals(NetworkTools::list(), $this->tools(null)->tools(), 'an older agent');
        $hints = array_column($this->tools()->tools(), 'annotations', 'name');
        self::assertTrue($hints['tabs']['readOnlyHint'] ?? null);
        self::assertTrue($hints['tab_act']['destructiveHint'] ?? null);
    }

    public function testActionsBecomeMethods(): void {
        $tools = $this->tools();
        self::assertFalse($tools->call('jobs', ['action' => 'list'])['isError']);
        $tools->call('job_act', ['action' => 'run', 'id' => 7, 'evil' => 1]);
        $tools->call('tab_act', ['action' => 'click', 'context' => 'project:3', 'profile' => 'web', 'id' => 't1', 'x' => 10, 'y' => 20]);
        $tools->call('cards_act', ['action' => 'press', 'message' => 'm1', 'data' => 'ap:1:a', 'chat' => 'ws:p9']);

        self::assertSame(['jobs.list', ['context' => 'member:5']], $this->asked[0]);
        self::assertSame('job.act', $this->asked[1][0]);
        self::assertEqualsCanonicalizing(['action' => 'run_now', 'id' => 7], $this->asked[1][1]);
        $events = $this->asked[2][1]['events'] ?? null;
        self::assertIsArray($events);
        self::assertSame(['move', 'down', 'up'], array_column($events, 'kind'));
        self::assertSame('ws:p5', $this->asked[3][1]['chat'] ?? null, 'only its own cards');
        self::assertTrue($tools->call('job_act', ['action' => 'launch'])['isError']);
    }

    public function testWhatIsLeftOutHasASense(): void {
        $tools = $this->tools();
        $tools->call('cards_act', ['action' => 'subscribe', 'contexts' => ['mine', 'project:1']]);
        $tools->call('files', ['action' => 'list', 'source' => 's']);
        $tools->call('files', ['action' => 'list', 'source' => 's', 'path' => 'src']);
        $tools->call('file_act', ['action' => 'write', 'source' => 's', 'path' => 'a', 'text' => 'b']);
        $tools->call('file_act', ['action' => 'write', 'source' => 's', 'path' => 'a', 'text' => 'b', 'sha256' => 'c0']);

        self::assertSame(['member:5', 'project:1'], $this->asked[0][1]['contexts'] ?? null);
        self::assertSame([''], $this->asked[1][1]['paths'] ?? null, 'the top');
        self::assertSame(['src'], $this->asked[2][1]['paths'] ?? null);
        self::assertSame('', $this->asked[3][1]['sha256'] ?? null, 'a new file');
        self::assertSame('c0', $this->asked[4][1]['sha256'] ?? null);
        $tools->call('files', ['action' => 'diff', 'source' => 's', 'repo' => 'r', 'path' => 'a']);
        self::assertSame('head', $this->asked[5][1]['base'] ?? null, 'all that is not committed');
        $tools->call('job_act', ['action' => 'pause', 'id' => '7']);
        $tools->call('tab_act', ['action' => 'close', 'profile' => 'web', 'id' => '535123']);
        self::assertSame([7, '535123'], [$this->asked[6][1]['id'] ?? null, $this->asked[7][1]['id'] ?? null], 'a number in quotes; a tab has a name');
        $asked = $tools->call('file_act', ['action' => 'drop', 'source' => 's', 'path' => 'a']);
        self::assertTrue($asked['isError']);
        self::assertStringContainsString('agreed', json_encode($asked, JSON_THROW_ON_ERROR));
        self::assertCount(8, $this->asked, 'nothing is asked of the agent before the word of the user');
        $tools->call('runs', ['action' => 'step', 'run' => '19', 'step' => '3']);
        self::assertSame([19, 3], [$this->asked[8][1]['run'] ?? null, $this->asked[8][1]['step'] ?? null]);
    }

    public function testATabNobodyWatchedIsAskedAgainForItsFirstPicture(): void {
        $this->answers = ['browser.frame' => ['n' => 0, 'jpeg' => null, 'hash' => 'h1', 'state' => ['url' => 'https://example.com']]];
        $this->tools()->call('tabs', ['action' => 'look', 'profile' => 'web', 'id' => 't1']);
        self::assertCount(4, $this->asked, 'a few times, not for ever');
        self::assertSame(['h1', 3], [$this->asked[1][1]['hash'] ?? null, $this->asked[1][1]['wait'] ?? null]);
        $this->asked = [];
        $this->answers = ['browser.frame' => ['jpeg' => null, 'hash' => '', 'state' => null, 'text' => 'No tab']];
        $this->tools()->call('tabs', ['action' => 'look', 'profile' => 'web', 'id' => 't1']);
        self::assertCount(1, $this->asked, 'a tab that is gone');
        $this->asked = [];
        $this->answers = ['browser.frame' => ['jpeg' => null, 'hash' => 'h1', 'state' => ['ask' => ['id' => 'a1', 'kind' => 'dialog']]]];
        $this->tools()->call('tabs', ['action' => 'look', 'profile' => 'web', 'id' => 't1']);
        self::assertCount(1, $this->asked, 'a page that waits for an answer draws nothing');
        $asked = 0;
        $this->frames = static function () use (&$asked): array {
            return ++$asked < 3 ? ['jpeg' => null, 'hash' => 'h1', 'state' => $asked === 1 ? ['url' => 'https://example.com'] : null, 'text' => ''] : ['jpeg' => 'SlBH', 'hash' => 'h1', 'state' => null, 'text' => ''];
        };
        $look = $this->tools()->call('tabs', ['action' => 'look', 'profile' => 'web', 'id' => 't1']);
        self::assertSame(3, $asked);
        self::assertStringContainsString('example.com', json_encode($look, JSON_THROW_ON_ERROR), 'the state told once stays');
    }

    public function testAPictureIsABlockAndAFileIsReadInOneCall(): void {
        $this->answers = [
            'browser.frame' => ['jpeg' => 'SlBH', 'state' => ['url' => 'https://example.com']],
            'explorer.read' => ['path' => 'a.txt', 'url' => '/api/app/files/T1'],
            'file.take' => ['filename' => 'a.txt', 'mediaType' => 'text/plain', 'raw' => base64_encode('привет')],
        ];
        $look = $this->tools()->call('tabs', ['action' => 'look', 'profile' => 'web', 'id' => 't1']);
        self::assertSame(['type' => 'image', 'data' => 'SlBH', 'mimeType' => 'image/jpeg'], $look['content'][1] ?? null);
        self::assertStringNotContainsString('SlBH', json_encode(array_slice($look['content'], 0, 1), JSON_THROW_ON_ERROR));

        $read = json_encode($this->tools()->call('files', ['action' => 'read', 'source' => 's', 'path' => 'a.txt']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('привет', $read);
        self::assertStringNotContainsString('/api/app/files/', $read);

        $this->answers['file.take'] = ['filename' => 'a.zip', 'mediaType' => 'application/zip', 'raw' => base64_encode("PK\0\1")];
        $this->tools()->call('files', ['action' => 'read', 'source' => 's', 'path' => 'a.zip']);
        self::assertSame(['a.zip' => "PK\0\1"], $this->saved);
        self::assertStringContainsString('/api/app/files/T1', json_encode($this->tools(keeps: false)->call('files', ['action' => 'read', 'source' => 's', 'path' => 'a.zip']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function testAFileGoesToThePage(): void {
        $this->answers = ['browser.upload' => ['url' => '/api/app/files/T2']];
        $this->tools()->call('tab_act', ['action' => 'upload', 'profile' => 'web', 'id' => 't1', 'ask' => 'q1', 'file' => '/tmp/photo.png']);
        self::assertSame('photo.png', $this->asked[0][1]['name'] ?? null);
        self::assertSame(3, $this->asked[0][1]['size'] ?? null);
        self::assertSame(['file.give', ['url' => '/api/app/files/T2', 'raw' => 'YWJj']], $this->asked[1]);
    }
}
