<?php

declare(strict_types=1);

namespace Mercurius\Peer\Test\Mcp;

use Mercurius\Peer\Mcp\EventBuffer;
use Mercurius\Peer\Mcp\Link;
use Mercurius\Peer\Mcp\ModelTools;
use Mercurius\Peer\Mcp\NetworkTools;
use Mercurius\Peer\Models\ModelCallError;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The models Mercurius gives a client of MCP, in the contract of providers from MCP: a catalog, a call by the arguments
 * of its kind, a long video started and read, a refusal with its kind.
 *
 * spec: brief/network.md#модели-через-mcp
 */
final class ModelToolsTest extends TestCase {
    private ModelLink $link;
    private NetworkTools $tools;
    /** @var array<string, string> */
    private array $saved = [];

    protected function setUp(): void {
        $this->link = new ModelLink();
        $this->link->results['ListModels'] = ['models' => [
            ['id' => 'gpt', 'kind' => 'chat', 'title' => 'GPT', 'input' => ['text', 'image'], 'context' => 200000, 'price' => ['mtok_in' => 1.25, 'mtok_out' => 10.0], 'paid' => 'key'],
            ['id' => 'see', 'kind' => 'vision', 'title' => 'See', 'input' => ['image']],
            ['id' => 'see', 'kind' => 'video', 'title' => 'See', 'input' => ['video']],
            ['id' => 'veo', 'kind' => 'film', 'title' => 'Veo', 'price' => ['second' => 0.4]],
            ['id' => 'draw', 'kind' => 'image', 'price' => ['call' => 0.04, 'mtok_in' => 1.0]],
        ]];
        $this->tools = new NetworkTools($this->link, new EventBuffer(), static fn(string $p): array => ['name' => $p, 'bytes' => ''], function (string $name, string $bytes): string {
            $this->saved[$name] = $bytes;
            return '/files/' . $name;
        }, static function (float $s): void {});
    }

    /**
     * @param array<string, mixed> $args
     * @return array{content: list<array<string, mixed>>, isError: bool, structuredContent?: array<array-key, mixed>}
     */
    private function call(string $name, array $args = []): array {
        /** @var array{content: list<array<string, mixed>>, isError: bool, structuredContent?: array<array-key, mixed>} */
        return $this->tools->call($name, $args);
    }

    /**
     * @param array{content: list<array<string, mixed>>, isError: bool, structuredContent?: array<array-key, mixed>} $result
     * @return array<array-key, mixed>
     */
    private static function data(array $result): array {
        return $result['structuredContent'] ?? [];
    }

    private static function dig(mixed $value, string|int ...$keys): mixed {
        foreach ($keys as $key) {
            /** @var mixed $value */
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }
        return $value;
    }

    public function testTheToolsAreListedWithTheNetwork(): void {
        $names = array_column(NetworkTools::list(), 'name');

        foreach (ModelTools::NAMES as $name) {
            self::assertContains($name, $names);
        }
        $tools = array_column(NetworkTools::list(), null, 'name');
        self::assertTrue($tools['models_list']['annotations']['readOnlyHint'] ?? false);
        self::assertFalse($tools['model_call']['annotations']['readOnlyHint'] ?? true);
    }

    public function testTheCatalogFollowsTheContract(): void {
        $models = self::data($this->call('models_list'))['models'] ?? null;

        self::assertIsArray($models);
        $byKind = [];
        foreach ($models as $model) {
            self::assertIsArray($model);
            $byKind[(string) json_encode(self::dig($model, 'kind'))] = $model;
        }
        self::assertSame(['id' => 'gpt', 'kind' => 'chat', 'tool' => 'model_call', 'title' => 'GPT', 'input' => ['text', 'image'], 'price' => ['unit' => 'mtok_in', 'usd' => 1.25], 'context' => 200000], $byKind['"chat"']);
        self::assertSame('model_call_get', $byKind['"film"']['result_tool'] ?? null, 'a video is started and read');
        self::assertSame(['unit' => 'second', 'usd' => 0.4], $byKind['"film"']['price'] ?? null);
        self::assertSame(['unit' => 'call', 'usd' => 0.04], $byKind['"image"']['price'] ?? null, 'a price per call comes first');
        self::assertArrayNotHasKey('result_tool', $byKind['"chat"']);
        self::assertCount(5, $models, 'one row per kind');
    }

    public function testChatGoesOutAndComesBackInTheContract(): void {
        $this->link->answer = ['text' => 'Ищу', 'toolCalls' => [['id' => 'c2', 'name' => 'search', 'arguments' => '{"q":"y"}']], 'finish' => 'tool_calls', 'usage' => ['input' => 5, 'output' => 3], 'usd' => 0.01, 'paid' => 'key'];

        $result = $this->call('model_call', ['model' => 'gpt', 'messages' => [
            ['role' => 'user', 'content' => 'Найди'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'c1', 'name' => 'search', 'arguments' => ['q' => 'x']]]],
            ['role' => 'tool', 'content' => 'нашлось', 'tool_call_id' => 'c1'],
        ], 'tools' => [['name' => 'search', 'description' => 'Search', 'parameters' => ['type' => 'object']]], 'effort' => 'low', 'max_tokens' => 100]);

        self::assertFalse($result['isError'], (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        [$call, $model, $kind, $request] = $this->link->calls[0] ?? ['', '', '', []];
        self::assertMatchesRegularExpression('~^mcp-[0-9a-f]{16}$~', $call);
        self::assertSame(['gpt', 'chat'], [$model, $kind]);
        self::assertSame([
            ['role' => 'user', 'content' => 'Найди'],
            ['role' => 'assistant', 'content' => '', 'toolCalls' => [['id' => 'c1', 'name' => 'search', 'arguments' => '{"q":"x"}']]],
            ['role' => 'tool', 'content' => 'нашлось', 'toolCallId' => 'c1'],
        ], $request['messages'] ?? null);
        self::assertEquals([['name' => 'search', 'description' => 'Search', 'parameters' => (object) ['type' => 'object']]], $request['tools'] ?? null);
        self::assertSame(['low', 100], [$request['effort'] ?? null, $request['maxTokens'] ?? null]);
        self::assertSame(['text' => 'Ищу', 'tool_calls' => [['id' => 'c2', 'name' => 'search', 'arguments' => '{"q":"y"}']], 'finish' => 'tool_calls', 'usage' => ['input' => 5, 'output' => 3], 'usd' => 0.01], self::data($result));
    }

    public function testFilesGoAheadAndTheKindFollowsThem(): void {
        $this->link->answer = ['text' => 'Кот', 'files' => [['file' => 'a2a-file:r1', 'name' => 'frame.png', 'mime' => 'image/png']]];

        $result = $this->call('model_call', ['model' => 'see', 'question' => 'Кто там?', 'files' => [['name' => 'clip.mp4', 'mime_type' => 'video/mp4', 'content_base64' => base64_encode('video bytes')]]]);

        self::assertFalse($result['isError'], (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        self::assertSame([['clip.mp4', 'video/mp4', 'video bytes']], $this->link->put);
        [, , $kind, $request] = $this->link->calls[0] ?? ['', '', '', []];
        self::assertSame('video', $kind, 'a video file asks the video kind of a model that has both');
        self::assertSame(['question' => 'Кто там?', 'files' => [['file' => 'a2a-file:f1', 'name' => 'clip.mp4', 'mime' => 'video/mp4']]], $request);
        self::assertSame(['frame.png' => 'bytes of r1'], $this->saved);
        $resources = array_values(array_filter($result['content'], static fn(array $part): bool => ($part['type'] ?? null) === 'resource'));
        self::assertSame(base64_encode('bytes of r1'), self::dig($resources, 0, 'resource', 'blob'));
        self::assertSame('image/png', self::dig($resources, 0, 'resource', 'mimeType'));
        self::assertSame([['name' => 'frame.png', 'mime' => 'image/png', 'path' => '/files/frame.png']], self::data($result)['files'] ?? null);
    }

    public function testALargeFileIsAPathOnly(): void {
        $this->link->fileBytes = str_repeat('x', 21 * 1024 * 1024);
        $this->link->answer = ['files' => [['file' => 'a2a-file:r2', 'name' => 'big.png', 'mime' => 'image/png']]];

        $result = $this->call('model_call', ['model' => 'draw', 'prompt' => 'Кот']);

        self::assertFalse($result['isError']);
        self::assertSame([], array_filter($result['content'], static fn(array $part): bool => ($part['type'] ?? null) === 'resource'));
        self::assertSame('/files/big.png', self::dig(self::data($result), 'files', 0, 'path'));
    }

    public function testAVideoIsStartedAndRead(): void {
        $this->link->answer = ['state' => 'working'];

        $started = $this->call('model_call', ['model' => 'veo', 'prompt' => 'Кот бежит', 'duration' => 5]);
        $id = self::data($started)['id'] ?? null;
        self::assertIsString($id);
        self::assertSame($this->link->calls[0][0] ?? null, $id, 'the id is the key of the call');

        $this->link->states = [['state' => 'working'], ['state' => 'done', 'files' => [['file' => 'a2a-file:v1', 'name' => 'cat.mp4', 'mime' => 'video/mp4']]]];
        self::assertSame(['done' => false], self::data($this->call('model_call_get', ['id' => $id])));
        $done = $this->call('model_call_get', ['id' => $id]);

        self::assertSame(true, self::data($done)['done'] ?? null);
        self::assertSame('/files/cat.mp4', self::dig(self::data($done), 'files', 0, 'path'));
        self::assertSame([$id, $id], $this->link->stated);
    }

    public function testAnExhaustedLimitIsAQuota(): void {
        $this->link->refuse = new ModelCallError('rate_limited', 'limit', null, 1_800_000_000, 'The limit of this agent is over');

        $result = $this->call('model_call', ['model' => 'gpt', 'messages' => [['role' => 'user', 'content' => 'Привет']]]);

        self::assertTrue($result['isError']);
        self::assertSame(['kind' => 'quota', 'reason' => 'limit', 'retryAfter' => null, 'resetsAt' => 1_800_000_000], self::data($result)['error'] ?? null);
        self::assertStringContainsString('quota', (string) json_encode(self::dig($result, 'content', 0, 'text')));
    }

    public function testOtherRefusalsKeepTheirKind(): void {
        $this->link->refuse = new ModelCallError('context_length', null, null, null, 'Too long');

        /** @var mixed $error */
        $error = self::data($this->call('model_call', ['model' => 'gpt', 'messages' => [['role' => 'user', 'content' => 'x']]]))['error'] ?? null;

        self::assertSame('context_length', is_array($error) ? ($error['kind'] ?? null) : null);
    }

    public function testAnUnknownModelOrKindIsRefused(): void {
        self::assertTrue($this->call('model_call', ['model' => 'nope', 'prompt' => 'x'])['isError']);
        self::assertTrue($this->call('model_call', ['model' => 'gpt', 'kind' => 'image', 'prompt' => 'x'])['isError']);
        self::assertSame([], $this->link->calls);
    }

    public function testUsageAndCancel(): void {
        $this->link->results['ModelUsage'] = ['models' => [], 'limit' => null];

        self::assertFalse($this->call('models_usage', ['period' => 'week'])['isError']);
        self::assertFalse($this->call('model_call_cancel', ['id' => 'mcp-1'])['isError']);
        self::assertTrue($this->call('models_usage', ['period' => 'year'])['isError']);
        self::assertSame([['ModelUsage', ['period' => 'week']], ['CancelModelCall', ['call' => 'mcp-1']]], self::withoutCatalog($this->link->requests));
    }

    /**
     * @param list<array{string, array<array-key, mixed>}> $requests
     * @return list<array{string, array<array-key, mixed>}>
     */
    private static function withoutCatalog(array $requests): array {
        return array_values(array_filter($requests, static fn(array $r): bool => $r[0] !== 'ListModels'));
    }
}

/** A Mercurius that gives models: the test sets the answers. */
final class ModelLink implements Link {
    /** @var list<array{string, array<array-key, mixed>}> */
    public array $requests = [];
    /** @var array<string, array<array-key, mixed>> */
    public array $results = [];
    /** @var list<array{string, string, string, array<string, mixed>}> */
    public array $calls = [];
    /** @var array<array-key, mixed> */
    public array $answer = [];
    public ?ModelCallError $refuse = null;
    /** @var list<array<array-key, mixed>> */
    public array $states = [];
    /** @var list<string> */
    public array $stated = [];
    /** @var list<array{string, string, string}> */
    public array $put = [];
    public string $fileBytes = '';

    public function card(): array {
        return ['name' => 'Mercurius'];
    }

    public function request(string $method, array $params): array {
        $this->requests[] = [$method, $params];
        return $this->results[$method] ?? [];
    }

    public function send(string $text, array $files, ?string $contextId): array {
        throw new RuntimeException('not here');
    }

    public function download(string $id, string $name): array {
        throw new RuntimeException('not here');
    }

    public function modelCall(string $call, string $model, string $kind, array $request): array {
        if ($this->refuse !== null) {
            throw $this->refuse;
        }
        $this->calls[] = [$call, $model, $kind, $request];
        return $this->answer;
    }

    public function modelState(string $call): array {
        $this->stated[] = $call;
        return array_shift($this->states) ?? [];
    }

    public function putFile(string $name, string $mime, string $bytes): string {
        $this->put[] = [$name, $mime, $bytes];
        return 'f' . count($this->put);
    }

    public function getFile(string $id, int $max): string {
        return $this->fileBytes !== '' ? $this->fileBytes : 'bytes of ' . $id;
    }
}
