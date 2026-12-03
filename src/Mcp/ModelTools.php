<?php

declare(strict_types=1);

namespace Mercurius\Peer\Mcp;

use Closure;
use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;
use Mercurius\Peer\Models\PeerModel;
use Mercurius\Peer\Models\PeerModelList;
use RuntimeException;

/**
 * The models Mercurius gives the agent of a client of MCP, in the contract of providers of models from MCP: a catalog
 * (`models_list`), a call by the arguments of its kind (`model_call`), a long video started and read
 * (`model_call_get`). A Mercurius that connects this server gets a provider of these models without code of its own;
 * any other client calls them as tools. Each call is a method of models of A2A.
 *
 * The answers of the model tools carry structured content: the provider of the core reads its fields (the text and
 * calls of a chat, the id of a video, the kind of a refusal). Their text, like any data of the network, is in a frame.
 *
 * spec: brief/network.md#модели-через-mcp
 * spec: brief/skills-mcp.md#провайдеры-моделей-от-mcp — the contract of the catalog and the arguments of the kinds
 *
 * @psalm-type Result = array{content: list<array<string, mixed>>, isError: bool, structuredContent?: array<array-key, mixed>}
 */
final class ModelTools {
    public const NAMES = ['models_list', 'model_call', 'model_call_get', 'model_call_cancel', 'models_usage'];
    /** files of an answer go to the client inline up to this much together; past it — only their paths */
    public const INLINE_MAX = 20 * 1024 * 1024;
    /** a file of a request or of a result is held in memory whole */
    private const FILE_MAX = 100_000_000;
    /** the price of a row of the catalog: one unit, the one a call is charged by first */
    private const PRICE_ORDER = ['call', 'second', 'mtok_in', 'mtok_out'];
    private const PERIODS = ['day', 'week', 'month'];
    /** the arguments of the kinds of media that go to the model as they are */
    private const MEDIA_ARGS = ['prompt', 'aspect_ratio', 'text', 'voice', 'instructions', 'duration', 'resolution', 'question'];
    /**
     * The id of a row the core keeps: a name, then one optional part after a slash that may hold colons.
     * ref: packages/mcp-client/src/Models/ModelsContract.php (ID) — the same form; a name of Mercurius outside it
     * (`claude:claude-opus-5`, several slashes, `@`) is put into it, and a call takes either.
     */
    private const CONTRACT_ID = '~^[A-Za-z0-9][A-Za-z0-9._-]{0,63}(?:/[A-Za-z0-9._:-]{1,63})?\z~';
    private const SOURCE = 'mercurius';
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE;

    private ?PeerModelList $catalog = null;

    /** @param Closure(string, string): string $saveFile keeps a file of an answer, returns its path */
    public function __construct(private readonly Link $link, private readonly Closure $saveFile) {}

    /** @return list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, bool>}> */
    public static function list(): array {
        $file = ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'mime_type' => ['type' => 'string'], 'content_base64' => ['type' => 'string']], 'required' => ['content_base64']];
        $id = ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'maxLength' => 100]], 'required' => ['id'], 'additionalProperties' => false];
        $paid = ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true];
        return [
            ['name' => 'models_list', 'description' => 'The models the owner of Mercurius gives you: id, kind, the tool that calls it, price, window; and your limit.', 'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false], 'annotations' => ['readOnlyHint' => true, 'openWorldHint' => true]],
            ['name' => 'model_call', 'description' => 'Calls a model from models_list. chat: messages, tools, effort, max_tokens. image: prompt, aspect_ratio. voice: text, voice, instructions. film (a video): prompt, aspect_ratio, duration, resolution — answers an id for model_call_get. speech: files. vision and video: question, files. A model of several kinds takes kind.', 'inputSchema' => ['type' => 'object', 'properties' => [
                'model' => ['type' => 'string', 'maxLength' => 200],
                'kind' => ['type' => 'string', 'enum' => PeerModel::KINDS],
                'messages' => ['type' => 'array', 'items' => ['type' => 'object']],
                'tools' => ['type' => 'array', 'items' => ['type' => 'object']],
                'effort' => ['type' => 'string'],
                'max_tokens' => ['type' => 'integer', 'minimum' => 1],
                'prompt' => ['type' => 'string'],
                'aspect_ratio' => ['type' => 'string'],
                'text' => ['type' => 'string'],
                'voice' => ['type' => 'string'],
                'instructions' => ['type' => 'string'],
                'duration' => ['type' => 'integer', 'minimum' => 1],
                'resolution' => ['type' => 'string'],
                'question' => ['type' => 'string'],
                'files' => ['type' => 'array', 'items' => $file, 'maxItems' => A2a::COUNT_MAX],
            ], 'required' => ['model'], 'additionalProperties' => false], 'annotations' => $paid],
            ['name' => 'model_call_get', 'description' => 'The result of a long call (a video) by its id: {"done": false} until it is ready, then its files.', 'inputSchema' => $id, 'annotations' => ['readOnlyHint' => true, 'openWorldHint' => true]],
            ['name' => 'model_call_cancel', 'description' => 'Stops a call of a model by its id.', 'inputSchema' => $id, 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true]],
            ['name' => 'models_usage', 'description' => 'What you spent on the models of Mercurius in a period (day, week, month), by model, and what is left of your limit.', 'inputSchema' => ['type' => 'object', 'properties' => ['period' => ['type' => 'string', 'enum' => self::PERIODS]], 'additionalProperties' => false], 'annotations' => ['readOnlyHint' => true, 'openWorldHint' => true]],
        ];
    }

    /**
     * @param array<array-key, mixed> $args
     * @return Result
     */
    public function call(string $name, array $args): array {
        try {
            return match ($name) {
                'models_list' => $this->models(),
                'model_call' => $this->modelCall($args),
                'model_call_get' => $this->state(self::need($args, 'id')),
                'model_call_cancel' => $this->cancel(self::need($args, 'id')),
                'models_usage' => $this->usage($args),
                default => self::refused('Unknown tool: ' . mb_substr($name, 0, 64)),
            };
        } catch (ModelCallError $e) {
            // spec: brief/skills-mcp.md#провайдеры-моделей-от-mcp — a spent limit is a quota: the model rests an hour
            $kind = in_array($e->reason, ['limit', 'paused'], true) ? 'quota' : $e->kind;
            $error = ['kind' => $kind, 'reason' => $e->reason, 'retryAfter' => $e->retryAfter, 'resetsAt' => $e->resetsAt];
            return self::answer([self::text(($kind === 'quota' ? 'quota: ' : '') . $e->getMessage())], true, ['error' => $error]);
        } catch (\Throwable $e) {
            // a failure of this computer (a full disk, a temporary directory it cannot write) is an answer, not the end of the server
            return self::refused($e->getMessage());
        }
    }

    /** @return Result */
    private function models(): array {
        $list = $this->catalog(true);
        $ids = self::contractIds($list);
        $rows = array_map(static fn(PeerModel $m): array => self::row($m, $ids[$m->id] ?? $m->id), $list->models);
        $data = ['models' => $rows] + ($list->limit === null ? [] : ['limit' => $list->limit]);
        return self::answer([self::text(Frame::wrap(self::SOURCE, (string) json_encode($data, self::JSON)))], false, $data);
    }

    /** @return array<string, mixed> a row of the catalog of the contract */
    private static function row(PeerModel $model, string $id): array {
        $row = ['id' => $id, 'kind' => $model->kind, 'tool' => 'model_call'];
        if ($model->kind === 'film') {
            $row['result_tool'] = 'model_call_get';
        }
        $row += ['title' => $model->title, 'input' => $model->input];
        foreach (self::PRICE_ORDER as $unit) {
            if (isset($model->price[$unit])) {
                $row['price'] = ['unit' => $unit, 'usd' => $model->price[$unit]];
                break;
            }
        }
        return $model->context === null ? $row : $row + ['context' => $model->context];
    }

    /**
     * The id of each model in the form of the contract: as it is when it fits; otherwise the colons of the name become
     * dots, the slashes after the first — colons, other signs — dashes; what still does not fit, or would be taken twice,
     * is `m-` and a hash of the name.
     *
     * @return array<string, string> the name of Mercurius → the id of the row
     */
    private static function contractIds(PeerModelList $list): array {
        $ids = [];
        $taken = [];
        foreach ($list->models as $model) {
            if (isset($ids[$model->id])) {
                continue;
            }
            $id = self::contractId($model->id);
            if (isset($taken[$id])) {
                $id = 'm-' . substr(hash('sha256', $model->id), 0, 16);
            }
            $ids[$model->id] = $id;
            $taken[$id] = true;
        }
        return $ids;
    }

    private static function contractId(string $name): string {
        if (preg_match(self::CONTRACT_ID, $name) === 1) {
            return $name;
        }
        $head = $name;
        $tail = null;
        $slash = strpos($name, '/');
        if ($slash !== false) {
            $head = substr($name, 0, $slash);
            $tail = substr($name, $slash + 1);
        }
        $id = (string) preg_replace('~[^A-Za-z0-9._-]~', '.', $head);
        if ($tail !== null) {
            $id .= '/' . (string) preg_replace('~[^A-Za-z0-9._:-]~', '-', str_replace('/', ':', $tail));
        }
        return preg_match(self::CONTRACT_ID, $id) === 1 ? $id : 'm-' . substr(hash('sha256', $name), 0, 16);
    }

    private function catalog(bool $fresh): PeerModelList {
        if ($fresh || $this->catalog === null) {
            $this->catalog = PeerModelList::parse($this->link->request('ListModels', []));
        }
        return $this->catalog;
    }

    /**
     * @param array<array-key, mixed> $args
     * @return Result
     */
    private function modelCall(array $args): array {
        [$id, $kind] = $this->kindOf(self::need($args, 'model'), $args);
        $request = $kind === 'chat' ? self::chat($args) : $this->media($args);
        $call = 'mcp-' . bin2hex(random_bytes(8));
        $result = $this->link->modelCall($call, $id, $kind, $request);
        if (($result['state'] ?? null) === 'working') {
            return self::answer([self::text('id: ' . $call . "\nThe model is making it: read the result with model_call_get.")], false, ['id' => $call, 'state' => 'working']);
        }
        return $kind === 'chat' ? self::chatAnswer($result) : $this->made($result, false);
    }

    /**
     * The name of the model in Mercurius and the kind of the call: the only kind of the model, the one asked for, or
     * the one its arguments point to.
     *
     * @param array<array-key, mixed> $args
     * @return array{string, string}
     */
    private function kindOf(string $id, array $args): array {
        [$name, $kinds] = $this->kinds($id, false);
        if ($kinds === []) {
            [$name, $kinds] = $this->kinds($id, true);
        }
        if ($kinds === []) {
            throw new RuntimeException('No model ' . mb_substr($id, 0, 200) . ' among the models given to you: see models_list');
        }
        $asked = self::string($args, 'kind');
        if ($asked !== '') {
            return in_array($asked, $kinds, true) ? [$name, $asked] : throw new RuntimeException('The model ' . $id . ' does not do ' . $asked . ': it does ' . implode(', ', $kinds));
        }
        if (count($kinds) === 1) {
            return [$name, $kinds[0]];
        }
        $guess = match (true) {
            isset($args['messages']) => 'chat',
            isset($args['question']) => self::hasVideo($args) ? 'video' : 'vision',
            isset($args['prompt']) => isset($args['duration']) || isset($args['resolution']) ? 'film' : 'image',
            isset($args['text']) => 'voice',
            default => 'speech',
        };
        return in_array($guess, $kinds, true) ? [$name, $guess] : throw new RuntimeException('The model ' . $id . ' does ' . implode(', ', $kinds) . ': say which with kind');
    }

    /**
     * The kinds of a model named by its name in Mercurius or by its id of the catalog.
     *
     * @return array{string, list<string>}
     */
    private function kinds(string $id, bool $fresh): array {
        $list = $this->catalog($fresh);
        $name = $id;
        foreach (self::contractIds($list) as $own => $contract) {
            if ($own === $id || $contract === $id) {
                $name = $own;
                break;
            }
        }
        $kinds = [];
        foreach ($list->models as $model) {
            if ($model->id === $name) {
                $kinds[] = $model->kind;
            }
        }
        return [$name, $kinds];
    }

    /** @param array<array-key, mixed> $args */
    private static function hasVideo(array $args): bool {
        foreach (self::rows($args['files'] ?? null) as $file) {
            if (str_starts_with(self::string($file, 'mime_type'), 'video/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * The request of a chat in the words of the protocol: tool_calls → toolCalls with their arguments as a string,
     * tool_call_id → toolCallId, max_tokens → maxTokens.
     *
     * @param array<array-key, mixed> $args
     * @return array<string, mixed>
     */
    private static function chat(array $args): array {
        $messages = [];
        foreach (self::rows($args['messages'] ?? null) as $message) {
            /** @var mixed $content */
            $content = $message['content'] ?? '';
            $wire = ['role' => self::string($message, 'role'), 'content' => is_string($content) ? $content : (string) json_encode($content, self::JSON)];
            $calls = [];
            foreach (self::rows($message['tool_calls'] ?? null) as $call) {
                /** @var mixed $arguments */
                $arguments = $call['arguments'] ?? '{}';
                $calls[] = ['id' => self::string($call, 'id'), 'name' => self::string($call, 'name'), 'arguments' => is_string($arguments) ? $arguments : (string) json_encode($arguments === [] ? new \stdClass() : $arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)] + self::signature($call);
            }
            if ($calls !== []) {
                $wire['toolCalls'] = $calls;
            }
            if (self::string($message, 'tool_call_id') !== '') {
                $wire['toolCallId'] = self::string($message, 'tool_call_id');
            }
            // spec: brief/network.md#запрос-к-текстовой-модели — the reasoning and the signatures of calls go back to the model
            if (self::string($message, 'reasoning') !== '') {
                $wire['reasoning'] = self::string($message, 'reasoning');
            }
            $messages[] = $wire;
        }
        if ($messages === []) {
            throw new RuntimeException('A chat needs messages');
        }
        $tools = [];
        foreach (self::rows($args['tools'] ?? null) as $tool) {
            /** @var mixed $parameters */
            $parameters = $tool['parameters'] ?? [];
            $tools[] = ['name' => self::string($tool, 'name'), 'description' => self::string($tool, 'description'), 'parameters' => (object) (is_array($parameters) ? $parameters : [])];
        }
        /** @var mixed $max */
        $max = $args['max_tokens'] ?? null;
        return array_filter([
            'messages' => $messages,
            'tools' => $tools,
            'effort' => self::string($args, 'effort'),
            'maxTokens' => is_int($max) && $max > 0 ? $max : null,
            'session' => 'mcp',
        ], static fn(mixed $v): bool => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * The request of a kind of media: its arguments as they are, its files given ahead and named by references.
     *
     * @param array<array-key, mixed> $args
     * @return array<string, mixed>
     */
    private function media(array $args): array {
        $request = [];
        foreach (self::MEDIA_ARGS as $key) {
            /** @var mixed $value */
            $value = $args[$key] ?? null;
            if (is_string($value) || is_int($value)) {
                $request[$key] = $value;
            }
        }
        $files = [];
        $total = 0;
        foreach (array_slice(self::rows($args['files'] ?? null), 0, A2a::COUNT_MAX) as $file) {
            $bytes = base64_decode(self::string($file, 'content_base64'), true);
            if ($bytes === false || $bytes === '') {
                throw new RuntimeException('A file is not base64: ' . mb_substr(self::string($file, 'name'), 0, 100));
            }
            $total += strlen($bytes);
            if ($total > self::FILE_MAX) {
                throw new RuntimeException('The files are larger than ' . intdiv(self::FILE_MAX, 1_000_000) . ' MB together');
            }
            $name = A2a::fileName(self::string($file, 'name') === '' ? 'file' : self::string($file, 'name'));
            $mime = A2a::mediaType(self::string($file, 'mime_type'), $name);
            $files[] = ['file' => A2a::SCHEME . $this->link->putFile($name, $mime, $bytes), 'name' => $name, 'mime' => $mime];
        }
        return $files === [] ? $request : $request + ['files' => $files];
    }

    /**
     * @param array<array-key, mixed> $result
     * @return Result
     */
    private static function chatAnswer(array $result): array {
        $calls = [];
        foreach (self::rows($result['toolCalls'] ?? null) as $call) {
            $calls[] = ['id' => self::string($call, 'id'), 'name' => self::string($call, 'name'), 'arguments' => self::string($call, 'arguments')] + self::signature($call);
        }
        $usage = isset($result['usage']) && is_array($result['usage']) ? $result['usage'] : [];
        /** @var mixed $usd */
        $usd = $result['usd'] ?? null;
        $data = [
            'text' => self::string($result, 'text'),
            'tool_calls' => $calls,
            'finish' => self::string($result, 'finish'),
            'usage' => ['input' => self::count($usage['input'] ?? null), 'output' => self::count($usage['output'] ?? null)],
        ] + ((is_int($usd) || is_float($usd)) && $usd >= 0 ? ['usd' => $usd] : [])
            + (self::string($result, 'reasoning') === '' ? [] : ['reasoning' => self::string($result, 'reasoning')]);
        return self::answer([self::text(Frame::wrap(self::SOURCE, $data['text']))], false, $data);
    }

    /**
     * What a model of media made: its text, its files kept on this computer and, while they are small, given inline.
     *
     * @param array<array-key, mixed> $result
     * @return Result
     */
    private function made(array $result, bool $done): array {
        $text = self::string($result, 'text');
        $files = [];
        $inline = [];
        $total = 0;
        foreach (array_slice(self::rows($result['files'] ?? null), 0, A2a::COUNT_MAX) as $file) {
            $ref = self::string($file, 'file');
            if (!str_starts_with($ref, A2a::SCHEME)) {
                continue;
            }
            $name = A2a::fileName(self::string($file, 'name') === '' ? 'file' : self::string($file, 'name'));
            $mime = A2a::mediaType(self::string($file, 'mime'), $name);
            $bytes = $this->link->getFile(substr($ref, strlen(A2a::SCHEME)), self::FILE_MAX);
            $files[] = ['name' => $name, 'mime' => $mime, 'path' => ($this->saveFile)($name, $bytes)];
            $total += strlen($bytes);
            if ($total <= self::INLINE_MAX) {
                $inline[] = ['type' => 'resource', 'resource' => ['uri' => 'file:///' . rawurlencode($name), 'mimeType' => $mime, 'blob' => base64_encode($bytes)]];
            }
        }
        /** @var mixed $usd */
        $usd = $result['usd'] ?? null;
        $data = ($done ? ['done' => true] : []) + ['text' => $text, 'files' => $files] + ((is_int($usd) || is_float($usd)) && $usd >= 0 ? ['usd' => $usd] : []);
        $said = $text !== '' ? Frame::wrap(self::SOURCE, $text) : ($files === [] ? 'The model made nothing' : implode("\n", array_column($files, 'path')));
        return self::answer([self::text($said), ...$inline], false, $data);
    }

    /** @return Result */
    private function state(string $call): array {
        try {
            $state = $this->link->modelState($call);
        } catch (ModelCallError $e) {
            if ($e->kind !== 'network') {
                throw $e;
            }
            // the connection broke while the video is made: the call lives on, the provider of the core asks again
            return self::answer([self::text('Not ready yet: the connection broke, ask again later')], false, ['done' => false]);
        }
        if (($state['state'] ?? null) === 'working') {
            return self::answer([self::text('Not ready yet: ask again later')], false, ['done' => false]);
        }
        return $this->made($state, true);
    }

    /** @return Result */
    private function cancel(string $call): array {
        $this->link->request('CancelModelCall', ['call' => $call]);
        return self::answer([self::text('The call ' . $call . ' is stopped')], false);
    }

    /**
     * @param array<array-key, mixed> $args
     * @return Result
     */
    private function usage(array $args): array {
        $period = self::string($args, 'period');
        if ($period !== '' && !in_array($period, self::PERIODS, true)) {
            throw new RuntimeException('A period is day, week or month');
        }
        $data = $this->link->request('ModelUsage', ['period' => $period === '' ? 'day' : $period]);
        return self::answer([self::text(Frame::wrap(self::SOURCE, (string) json_encode($data, self::JSON)))], false, $data);
    }

    /** @return array{type: string, text: string} */
    private static function text(string $text): array {
        return ['type' => 'text', 'text' => $text];
    }

    /** @return Result */
    private static function refused(string $why): array {
        return self::answer([self::text($why)], true);
    }

    /**
     * @param list<array<string, mixed>> $content
     * @param array<array-key, mixed>|null $structured
     * @return Result
     */
    private static function answer(array $content, bool $error, ?array $structured = null): array {
        $result = ['content' => $content, 'isError' => $error];
        return $structured === null ? $result : $result + ['structuredContent' => $structured];
    }

    /** @param array<array-key, mixed> $args */
    private static function need(array $args, string $key): string {
        $value = self::string($args, $key);
        return $value !== '' ? $value : throw new RuntimeException('Missing ' . $key);
    }

    /** @param array<array-key, mixed> $from */
    private static function string(array $from, string $key): string {
        /** @var mixed $value */
        $value = $from[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    /**
     * @param array<array-key, mixed> $call
     * @return array{signature?: string}
     */
    private static function signature(array $call): array {
        return self::string($call, 'signature') === '' ? [] : ['signature' => self::string($call, 'signature')];
    }

    private static function count(mixed $value): int {
        return is_int($value) && $value > 0 ? $value : 0;
    }

    /**
     * The objects of a list; anything else in it is skipped.
     *
     * @return list<array<array-key, mixed>>
     */
    private static function rows(mixed $value): array {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
