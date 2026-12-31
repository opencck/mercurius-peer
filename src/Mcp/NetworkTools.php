<?php

declare(strict_types=1);

namespace Mercurius\Peer\Mcp;

use Closure;
use Mercurius\Peer\A2a;
use Mercurius\Peer\A2aClient;
use RuntimeException;
use Throwable;

/**
 * The tools of the network of agents for a client of MCP: each is a method of A2A that Mercurius answers with the
 * rights of the agent's role. What comes from the network is data in a frame; a refusal is a value, never thrown.
 *
 * spec: brief/network.md#инструменты-mcp-сети
 *
 * @psalm-type Result = array{content: list<array<string, mixed>>, isError: bool, structuredContent?: array<array-key, mixed>}
 */
final class NetworkTools {
    /** spec: brief/network.md#инструменты-mcp-сети — clients of MCP drop a call after 60 s without an answer */
    public const WAIT_MAX = 50;

    /**
     * Where each tool writes and which to pick, for the instructions of a server of MCP.
     *
     * spec: brief/network.md#инструменты-mcp-сети
     */
    public const GUIDE = 'Where you write and when: '
        . 'message_send — your private conversation with the agent: only you see it and its answer. Pick it for a task whose result is for you, or to have the agent pass something on to its owner or a person ("tell the owner: ..."). '
        . 'post — a message into a place (a group, a topic, a channel, the chat of a project — see places; project instead of place writes to the places of that project): its people read it, nobody answers, the agent there does not start. Pick it to tell people something: news, a result, a note. '
        . 'ask — a question into a place: its people see it, the agent there starts and answers in the same place, and the answer comes back to you (task_get). Pick it when the agent should answer or do the work in front of the people of that place or project. '
        . 'So: answer only for you — message_send; tell people, no answer — post; an answer people see — ask.'
        . ControlTools::GUIDE;
    private const POLL = 2.0;
    private const TEXT_MAX = 4000;
    /** the answer of a task the client reads; a longer one is cut */
    private const ANSWER_MAX = 100_000;
    private const EVENTS_LIMIT = 50;
    private const SOURCE = 'mercurius';
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE;
    private const ENDED = ['TASK_STATE_COMPLETED', 'TASK_STATE_FAILED', 'TASK_STATE_CANCELED', 'TASK_STATE_REJECTED', 'TASK_STATE_INPUT_REQUIRED', 'TASK_STATE_AUTH_REQUIRED'];

    /**
     * @param Closure(string): array{name: string, bytes: string} $readFile a file of the client by its path; throws RuntimeException
     * @param Closure(string, string): string $saveFile keeps a file of an answer, returns its path
     * @param Closure(float): void $pause waits between looks at a task
     * @param bool $keepsFiles the client has files here: a file of a place is kept and its path given
     */
    public function __construct(
        private readonly Link $link,
        private readonly EventBuffer $events,
        private readonly Closure $readFile,
        private readonly Closure $saveFile,
        private readonly Closure $pause,
        private readonly bool $keepsFiles = true,
    ) {
        $this->models = new ModelTools($link, $saveFile);
        $this->control = new ControlTools($link, $readFile, $saveFile, $keepsFiles);
    }

    private readonly ControlTools $control;

    /**
     * The tools of the network and those of the services the agent has now. An agent that does not answer or does not
     * serve them gives the tools of the network alone.
     *
     * spec: brief/network.md#управление-по-a2a
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, bool>}>
     */
    public function tools(): array {
        try {
            return [...self::list(), ...$this->control->list()];
        } catch (RuntimeException) {
            return self::list();
        }
    }

    /** spec: brief/network.md#модели-через-mcp — the models the agent is given, as tools of the same server */
    private readonly ModelTools $models;

    /**
     * The tools with their schemas and hints.
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, bool>}>
     */
    public static function list(): array {
        $none = ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
        $task = ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'maxLength' => 100]], 'required' => ['id'], 'additionalProperties' => false];
        $project = ['type' => ['string', 'integer'], 'description' => 'The name or number of the project (projects).'];
        $stream = ['type' => 'object', 'properties' => ['stream' => ['type' => 'integer', 'description' => 'The number of the stream (streams).']], 'required' => ['stream'], 'additionalProperties' => false];
        $place = ['type' => 'object', 'properties' => [
            'place' => ['type' => 'string', 'maxLength' => 100, 'description' => 'A place from places, like -100500/7. Either place or project.'],
            'project' => $project,
            'text' => ['type' => 'string', 'maxLength' => self::TEXT_MAX],
            'message_id' => ['type' => 'string', 'maxLength' => 100, 'description' => 'The same number again is the same message, not a second one.'],
        ], 'required' => ['text'], 'additionalProperties' => false];
        $read = ['readOnlyHint' => true, 'openWorldHint' => true];
        $write = ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true];
        return [
            ['name' => 'agent_card', 'description' => 'The card of the Mercurius agent: its name, what it can do, how to reach it.', 'inputSchema' => $none, 'annotations' => $read],
            ['name' => 'message_send', 'description' => 'A message to the agent in your private conversation with it: it becomes a task. With wait, waits up to that many seconds (at most ' . self::WAIT_MAX . ') for the answer; else, or while it still works, read it with task_get. It is seen by only you, not by a chat: for the people of a project or a chat to see the work, use ask; to just tell them something, post. The agent can pass a message or a file on to its owner or to a person: ask it to, and it writes with its own tools, as its owner allows. Files are paths on this computer, up to 20 MB each.', 'inputSchema' => ['type' => 'object', 'properties' => [
                'text' => ['type' => 'string', 'maxLength' => 100_000],
                'context' => ['type' => 'string', 'maxLength' => 100, 'description' => 'The contextId of an earlier task: the agent goes on in that conversation.'],
                'files' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 4096], 'maxItems' => A2a::COUNT_MAX],
                'wait' => ['type' => 'integer', 'minimum' => 0, 'maximum' => self::WAIT_MAX],
            ], 'required' => ['text'], 'additionalProperties' => false], 'annotations' => $write],
            ['name' => 'task_get', 'description' => 'A task given to the agent: its state and answer.', 'inputSchema' => $task, 'annotations' => $read],
            ['name' => 'task_cancel', 'description' => 'Stops a task given to the agent.', 'inputSchema' => $task, 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => true]],
            ['name' => 'file_get', 'description' => 'Saves the files of the answer of a task on this computer and returns their paths.', 'inputSchema' => ['type' => 'object', 'properties' => ['task' => ['type' => 'string', 'maxLength' => 100]], 'required' => ['task'], 'additionalProperties' => false], 'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'openWorldHint' => true]],
            ['name' => 'projects', 'description' => 'The projects the owner of Mercurius gave you, with your access and subscriptions.', 'inputSchema' => $none, 'annotations' => $read],
            ['name' => 'project_subscribe', 'description' => 'Subscribes to the events of a project; with work, it becomes your working project: your messages go there.', 'inputSchema' => ['type' => 'object', 'properties' => ['project' => $project, 'work' => ['type' => 'boolean']], 'required' => ['project'], 'additionalProperties' => false], 'annotations' => $write],
            ['name' => 'project_unsubscribe', 'description' => 'Leaves the events of a project.', 'inputSchema' => ['type' => 'object', 'properties' => ['project' => $project], 'required' => ['project'], 'additionalProperties' => false], 'annotations' => $write],
            ['name' => 'streams', 'description' => 'The streams of places (chats and topics) the owner gave you: what is said there comes as events.', 'inputSchema' => $none, 'annotations' => $read],
            ['name' => 'stream_subscribe', 'description' => 'Starts the events of a stream of a place.', 'inputSchema' => $stream, 'annotations' => $write],
            ['name' => 'stream_unsubscribe', 'description' => 'Stops the events of a stream of a place.', 'inputSchema' => $stream, 'annotations' => $write],
            ['name' => 'places', 'description' => 'The chats, topics and channels you may write in (post, no answer) and ask in (ask, the agent answers there); your private conversation with the agent is message_send.', 'inputSchema' => $none, 'annotations' => $read],
            ['name' => 'post', 'description' => 'Writes into a place or into the places of a project under your name: people there read it, nobody answers and the agent there does not start. To get an answer there, use ask.', 'inputSchema' => $place, 'annotations' => $write],
            ['name' => 'ask', 'description' => 'Asks in a place: its people see the question, the agent starts and answers there, and the answer comes back to you as a task (task_get). With project — in the place of that project.', 'inputSchema' => $place, 'annotations' => $write],
            ['name' => 'place_read', 'description' => 'Reads what was said in a place (places): people, the agent and other agents, oldest first, with numbered files. The place private is your own conversation with the agent (message_send): your tasks, its answers and their files, every context. Tell people apart by from.id (u-… a person, agent-… an agent of the network; owner marks the owner): a name may be shared or changed, the id is not. Name a period with since and until (ISO 8601, like 2026-12-01T00:00:00Z); before is the id of a message to page back from (the before of an answer). To see a file, use place_file.', 'inputSchema' => ['type' => 'object', 'properties' => [
                'place' => ['type' => 'string', 'maxLength' => 100, 'description' => 'A place from places, like -100500/7, or private.'],
                'since' => ['type' => 'string', 'maxLength' => 40],
                'until' => ['type' => 'string', 'maxLength' => 40],
                'before' => ['type' => 'integer', 'minimum' => 1],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ], 'required' => ['place'], 'additionalProperties' => false], 'annotations' => $read],
            ['name' => 'place_file', 'description' => 'A file of a message of a place (place_read gives entry and file numbers): a picture you can see, a short sound, and a download link for 30 minutes for anything else (video, documents).', 'inputSchema' => ['type' => 'object', 'properties' => [
                'place' => ['type' => 'string', 'maxLength' => 100],
                'entry' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The id of the message in place_read.'],
                'file' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The no of the file in that message; 0 — the first.'],
            ], 'required' => ['place', 'entry'], 'additionalProperties' => false], 'annotations' => $write],
            ['name' => 'events', 'description' => 'Events of your projects, streams and tasks after the cursor (0 — from the oldest kept). gap means some were lost.', 'inputSchema' => ['type' => 'object', 'properties' => ['cursor' => ['type' => 'integer', 'minimum' => 0], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]], 'additionalProperties' => false], 'annotations' => $read],
            ['name' => 'peers', 'description' => 'The agents this Mercurius knows, if its owner lets you see them.', 'inputSchema' => $none, 'annotations' => $read],
            ...ModelTools::list(),
        ];
    }

    /**
     * @param array<array-key, mixed> $args
     * @return Result
     */
    public function call(string $name, array $args): array {
        if (in_array($name, ModelTools::NAMES, true)) {
            return $this->models->call($name, $args);
        }
        try {
            if (ControlTools::has($name)) {
                return $this->control->call($name, $args);
            }
            return match ($name) {
                'agent_card' => self::shown($this->link->card()),
                'message_send' => $this->send($args),
                'task_get' => self::task($this->link->request('GetTask', ['id' => self::need($args, 'id')])),
                'task_cancel' => self::task($this->link->request('CancelTask', ['id' => self::need($args, 'id')])),
                'file_get' => $this->files(self::need($args, 'task')),
                'projects' => self::shown($this->link->request('ListProjects', [])),
                'project_subscribe' => self::shown($this->link->request('SubscribeProject', ['project' => self::project($args)] + (($args['work'] ?? false) === true ? ['work' => true] : []))),
                'project_unsubscribe' => self::shown($this->link->request('UnsubscribeProject', ['project' => self::project($args)])),
                'streams' => self::shown($this->link->request('ListStreams', [])),
                'stream_subscribe' => self::shown($this->link->request('SubscribeStream', ['stream' => self::stream($args)])),
                'stream_unsubscribe' => self::shown($this->link->request('UnsubscribeStream', ['stream' => self::stream($args)])),
                'places' => self::shown($this->link->request('ListPlaces', [])),
                'post' => self::shown($this->link->request('PostMessage', self::placed($args))),
                'ask' => self::task(A2aClient::taskOf($this->link->request('AskMessage', self::placed($args)))),
                'place_read' => self::shown($this->link->request('ReadPlace', self::period($args))),
                'place_file' => $this->placeFile($args),
                'events' => self::shown($this->events->after(self::integer($args, 'cursor') ?? 0, min(100, max(1, self::integer($args, 'limit') ?? self::EVENTS_LIMIT)))),
                'peers' => self::shown($this->link->request('ListPeers', [])),
                default => self::refused('Unknown tool: ' . mb_substr($name, 0, 64)),
            };
        } catch (RuntimeException $e) {
            return self::refused($e->getMessage());
        } catch (Throwable $e) {
            return self::refused('The call failed: ' . (new \ReflectionClass($e))->getShortName());
        }
    }

    /**
     * @param array<array-key, mixed> $args
     * @return Result
     */
    private function send(array $args): array {
        $text = self::need($args, 'text');
        /** @var mixed $paths */
        $paths = $args['files'] ?? [];
        $files = [];
        /** @var mixed $path */
        foreach (is_array($paths) ? array_slice($paths, 0, A2a::COUNT_MAX) : [] as $path) {
            if (is_string($path) && $path !== '') {
                $files[] = ($this->readFile)($path);
            }
        }
        $context = self::string($args, 'context');
        $task = A2aClient::taskOf($this->link->send($text, $files, $context === '' ? null : $context));
        $wait = min(self::WAIT_MAX, max(0, self::integer($args, 'wait') ?? 0));
        $id = A2aClient::taskId($task);
        try {
            for ($spent = 0.0; $id !== null && $spent < $wait && !in_array(A2aClient::state($task), self::ENDED, true); $spent += self::POLL) {
                ($this->pause)(self::POLL);
                $task = A2aClient::taskOf($this->link->request('GetTask', ['id' => $id]));
            }
        } catch (RuntimeException $e) {
            // the message is already with the agent: sending it again would give it twice
            return self::refused('The message was sent as task ' . (string) $id . ', but waiting for it broke (' . $e->getMessage() . '): look at it with task_get');
        }
        return self::task($task);
    }

    /** @return Result */
    private function files(string $taskId): array {
        $task = A2aClient::taskOf($this->link->request('GetTask', ['id' => $taskId]));
        $paths = [];
        foreach (A2aClient::answerFiles($task) as $file) {
            $decoded = $file['raw'] !== '' ? base64_decode($file['raw'], true) : $this->link->download($file['id'], $file['name'])['bytes'];
            $bytes = $decoded !== false ? $decoded : throw new RuntimeException('A file of the answer is broken: ' . $file['name']);
            $paths[] = ($this->saveFile)($file['name'], $bytes);
        }
        return self::answer($paths === [] ? 'The answer of this task has no files' : implode("\n", $paths), false, ['files' => $paths]);
    }

    /**
     * A file of a place in the shapes clients pass to their models: the facts and the link as text, a picture as an
     * image block, a short sound as an audio block, the link once more as resource_link. The bytes are never text.
     *
     * spec: brief/network.md#чтение-мест-агентами
     *
     * @param array<array-key, mixed> $args
     * @return Result
     */
    private function placeFile(array $args): array {
        $entry = self::integer($args, 'entry') ?? throw new RuntimeException('Name the message by its id (place_read)');
        $file = $this->link->request('GetPlaceFile', ['place' => self::need($args, 'place'), 'entry' => $entry, 'file' => self::integer($args, 'file') ?? 0]);
        $name = self::text($file, 'filename');
        $mediaType = self::text($file, 'mediaType');
        $view = ['filename' => $name, 'mediaType' => $mediaType, 'size' => is_int($file['size'] ?? null) ? $file['size'] : null];
        $raw = self::text($file, 'raw');
        if ($this->keepsFiles && $raw !== '') {
            $bytes = base64_decode($raw, true);
            $view['saved'] = ($this->saveFile)($name !== '' ? $name : 'file', $bytes !== false ? $bytes : throw new RuntimeException('The file is broken: ' . $name));
        }
        $link = self::text($file, 'link');
        if ($link !== '') {
            $view['link'] = $link;
            $view['expires'] = self::text($file, 'expires');
        }
        $content = [['type' => 'text', 'text' => Frame::wrap(self::SOURCE, (string) json_encode($view, self::JSON))]];
        if (self::text($file, 'preview') !== '') {
            $content[] = ['type' => 'image', 'data' => self::text($file, 'preview'), 'mimeType' => 'image/jpeg'];
        }
        if (self::text($file, 'audio') !== '') {
            $content[] = ['type' => 'audio', 'data' => self::text($file, 'audio'), 'mimeType' => $mediaType];
        }
        if ($link !== '') {
            $content[] = ['type' => 'resource_link', 'uri' => $link, 'name' => $name, 'mimeType' => $mediaType];
        }
        return ['content' => $content, 'isError' => false];
    }

    /**
     * place and the period of place_read.
     *
     * @param array<array-key, mixed> $args
     * @return array<string, mixed>
     */
    private static function period(array $args): array {
        $period = ['place' => self::need($args, 'place')];
        foreach (['since', 'until'] as $key) {
            if (self::string($args, $key) !== '') {
                $period[$key] = self::string($args, $key);
            }
        }
        foreach (['before', 'limit'] as $key) {
            if (self::integer($args, $key) !== null) {
                $period[$key] = self::integer($args, $key);
            }
        }
        return $period;
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): string {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    /**
     * What a client needs of a task: its number, conversation, state and answer; the answer is outside text.
     *
     * @param array<array-key, mixed> $task
     * @return Result
     */
    private static function task(array $task): array {
        $files = array_map(static fn(array $f): string => $f['name'], A2aClient::answerFiles($task));
        $answer = A2aClient::answer($task);
        if (mb_strlen($answer) > self::ANSWER_MAX) {
            $answer = mb_substr($answer, 0, self::ANSWER_MAX) . "\n[cut: the answer is longer than " . self::ANSWER_MAX . ' characters]';
        }
        $view = ['id' => A2aClient::taskId($task) ?? '', 'context' => A2aClient::contextOf($task), 'state' => A2aClient::state($task), 'answer' => $answer, 'files' => $files];
        /** @var mixed $about */
        $about = is_array($task['metadata'] ?? null) ? $task['metadata']['mercurius'] ?? null : null;
        /** @var mixed $run */
        $run = is_array($about) ? $about['run'] ?? null : null;
        if (is_int($run)) {
            // the steps of the turn are read by it: runs, steps
            $view['run'] = $run;
        }
        if (!in_array($view['state'], self::ENDED, true)) {
            $view['next'] = 'The agent is still working: read the answer later with task_get';
        }
        return self::shown($view);
    }

    /**
     * @param array<array-key, mixed> $data
     * @return Result
     */
    private static function shown(array $data): array {
        // no structuredContent: a client may hand it to the model without the frame
        return self::answer(Frame::wrap(self::SOURCE, (string) json_encode($data, self::JSON)), false);
    }

    /** @return Result */
    private static function refused(string $why): array {
        return self::answer($why, true);
    }

    /**
     * @param array<array-key, mixed>|null $structured
     * @return Result
     */
    private static function answer(string $text, bool $error, ?array $structured = null): array {
        $result = ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $error];
        return $structured === null ? $result : $result + ['structuredContent' => $structured];
    }

    /**
     * place or project, text and the number of the message.
     *
     * @param array<array-key, mixed> $args
     * @return array<string, mixed>
     */
    private static function placed(array $args): array {
        $place = self::string($args, 'place');
        /** @var mixed $project */
        $project = $args['project'] ?? null;
        $hasProject = (is_string($project) && $project !== '') || is_int($project);
        if (($place === '') === !$hasProject) {
            throw new RuntimeException('Name either a place (places) or a project (projects)');
        }
        $text = self::need($args, 'text');
        if (mb_strlen($text) > self::TEXT_MAX) {
            throw new RuntimeException('The text is longer than ' . self::TEXT_MAX . ' characters');
        }
        $messageId = self::string($args, 'message_id');
        return ($place !== '' ? ['place' => $place] : ['project' => $project]) + ['text' => $text, 'messageId' => $messageId !== '' ? $messageId : 'mcp-' . bin2hex(random_bytes(8))];
    }

    /** @param array<array-key, mixed> $args */
    private static function project(array $args): string|int {
        /** @var mixed $project */
        $project = $args['project'] ?? null;
        if (is_int($project)) {
            return $project;
        }
        if (is_string($project) && $project !== '') {
            return $project;
        }
        throw new RuntimeException('Name the project (projects)');
    }

    /** @param array<array-key, mixed> $args */
    private static function stream(array $args): int {
        return self::integer($args, 'stream') ?? throw new RuntimeException('Name the stream by its number (streams)');
    }

    /** @param array<array-key, mixed> $args */
    private static function need(array $args, string $key): string {
        $value = trim(self::string($args, $key));
        return $value !== '' ? $value : throw new RuntimeException('The argument ' . $key . ' is needed');
    }

    /** @param array<array-key, mixed> $args */
    private static function string(array $args, string $key): string {
        /** @var mixed $value */
        $value = $args[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    /** @param array<array-key, mixed> $args */
    private static function integer(array $args, string $key): ?int {
        /** @var mixed $value */
        $value = $args[$key] ?? null;
        return is_int($value) ? $value : null;
    }
}
