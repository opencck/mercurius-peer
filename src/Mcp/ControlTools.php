<?php

declare(strict_types=1);

namespace Mercurius\Peer\Mcp;

use Closure;
use Mercurius\Peer\A2a;
use RuntimeException;

/**
 * What a member sees and does in the client app, as tools: tabs of the browser, daemons, jobs, subagents, chats and
 * turns, files and git, skills, machines, confirmation cards. Each action is a method of `Control` and is answered with
 * the rights of this agent there. Tools of a group the agent does not have are not declared; reading and changing are
 * apart, so a client can let the first run by itself.
 *
 * spec: brief/network.md#управление-по-a2a
 * @psalm-type Result = array{content: list<array<string, mixed>>, isError: bool, structuredContent?: array<array-key, mixed>}
 */
final class ControlTools {
    /** what a client is told once: when to act itself and when to give the agent a task */
    public const GUIDE = ' You also see and do what a member of the client app does there, with the rights your role and projects give: tabs, daemons, jobs, subagents, runs, files, skills, machines, cards — reading, and the same name with _act — changing. '
        . 'Use them to look at a state or for a step you know exactly; when the work needs judgement or many steps, give it to the agent with message_send. context is project:<number> (projects), or mine — your own. '
        . 'Subscribe with cards_act (action subscribe) and read what changes with events. A card addressed to you is yours to decide; nobody else can answer it.';

    private const READ = 'read';
    private const WRITE = 'write';
    private const DESTRUCTIVE = 'destructive';
    private const SHOWN_MAX = 100_000;
    /** how many times more a tab without a picture yet is asked */
    private const LOOKS = 3;

    /** @var array<string, array{group: string, hint: string, about: string, actions: array<string, array{0: string, 1?: array<string, mixed>}>, takes: list<string>}> */
    private const TOOLS = [
        'tabs' => ['group' => 'browser', 'hint' => self::READ,
            'about' => 'Tabs of the browser of the agent: list — the tabs of a context (id and profile name a tab); look — how the tab looks now, as a picture 1280×900, with its address, windows and what the page asks; saved — a file the tab downloaded, by its guid.',
            'actions' => ['list' => ['browser.tabs'], 'look' => ['browser.frame', ['panel' => 'mcp', 'control' => true, 'after' => 0, 'hash' => '', 'wait' => 0]], 'saved' => ['browser.saved']],
            'takes' => ['context', 'profile', 'id', 'guid']],
        'tab_act' => ['group' => 'browser', 'hint' => self::DESTRUCTIVE,
            'about' => 'Acts in a tab, beside the agent: click (x, y of the picture), type (text), press (key, like Enter), scroll (x, y, dy), open (url), back, forward, reload, copy — the selected text, answer — to a dialog, sign-in or list of the page (ask, ok, text/user/password/value), upload — a file the page asked for (ask, file), window — op switch or close with n, close — the tab, release — the tab from its holder. Look at the tab (tabs, look) first and after.',
            'actions' => ['click' => ['browser.input'], 'type' => ['browser.input'], 'press' => ['browser.input'], 'scroll' => ['browser.input'],
                'open' => ['browser.go', ['op' => 'open']], 'back' => ['browser.go', ['op' => 'back']], 'forward' => ['browser.go', ['op' => 'forward']], 'reload' => ['browser.go', ['op' => 'reload']],
                'copy' => ['browser.copy'], 'answer' => ['browser.answer'], 'upload' => ['browser.upload'], 'window' => ['browser.window'], 'close' => ['browser.tab', ['action' => 'close']], 'release' => ['browser.tab', ['action' => 'release']]],
            'takes' => ['context', 'profile', 'id', 'x', 'y', 'dy', 'text', 'key', 'url', 'ask', 'ok', 'user', 'password', 'value', 'file', 'raw', 'name', 'op', 'n']],
        'daemons' => ['group' => 'daemons', 'hint' => self::READ, 'about' => 'Daemons (long processes in the sandbox): list — of a context; log — the end of the log of one by its number.',
            'actions' => ['list' => ['daemons.list'], 'log' => ['daemon.log']], 'takes' => ['context', 'id']],
        'daemon_act' => ['group' => 'daemons', 'hint' => self::DESTRUCTIVE, 'about' => 'Starts, stops, restarts or deletes a daemon by its number.',
            'actions' => ['start' => ['daemon.act', ['action' => 'start']], 'stop' => ['daemon.act', ['action' => 'stop']], 'restart' => ['daemon.act', ['action' => 'restart']], 'delete' => ['daemon.act', ['action' => 'delete']]], 'takes' => ['id']],
        'jobs' => ['group' => 'jobs', 'hint' => self::READ, 'about' => 'Jobs on a schedule: contexts — where there are jobs; list — of a context, with the result of the last run; runs — the past runs of a job by its number.',
            'actions' => ['contexts' => ['jobs.contexts'], 'list' => ['jobs.list'], 'runs' => ['jobs.runs']], 'takes' => ['context', 'id']],
        'job_act' => ['group' => 'jobs', 'hint' => self::DESTRUCTIVE, 'about' => 'run — runs a job now, pause, resume, cancel — ends it for good.',
            'actions' => ['run' => ['job.act', ['action' => 'run_now']], 'pause' => ['job.act', ['action' => 'pause']], 'resume' => ['job.act', ['action' => 'resume']], 'cancel' => ['job.act', ['action' => 'cancel']]], 'takes' => ['id']],
        'subagents' => ['group' => 'subagents', 'hint' => self::READ, 'about' => 'Subagents at work in a context, in the turn and in the background; the turn of one is read with runs (steps).',
            'actions' => ['list' => ['subagents.list']], 'takes' => ['context']],
        'subagent_act' => ['group' => 'subagents', 'hint' => self::DESTRUCTIVE, 'about' => 'stop — ends a group of subagents by its number, stop_part — one of them (position), steer — tells one of them something (position, text).',
            'actions' => ['stop' => ['subagent.act', ['action' => 'stop']], 'stop_part' => ['subagent.act', ['action' => 'stop_part']], 'steer' => ['subagent.act', ['action' => 'steer']]], 'takes' => ['id', 'position', 'text']],
        'runs' => ['group' => 'chats', 'hint' => self::READ, 'about' => 'Chats and turns: chats — the list; history — messages of a chat (before — the cursor of the answer to page back); steps — the steps of a run; step — one step in full; info — where a chat works and its models.',
            'actions' => ['chats' => ['chats.list'], 'history' => ['chat.history'], 'steps' => ['run.steps'], 'step' => ['run.step', ['full' => true]], 'info' => ['chat.info']], 'takes' => ['chat', 'before', 'limit', 'run', 'step']],
        'run_act' => ['group' => 'chats', 'hint' => self::DESTRUCTIVE, 'about' => 'stop — stops the running turn of a chat; rename (title), archive (on); model (model, category) and effort (effort) of a chat.',
            'actions' => ['stop' => ['chat.stop'], 'rename' => ['chats.rename'], 'archive' => ['chats.archive'], 'model' => ['chat.model'], 'effort' => ['chat.effort']], 'takes' => ['chat', 'title', 'archived', 'model', 'category', 'effort']],
        'files' => ['group' => 'files', 'hint' => self::READ, 'about' => 'Files and git of a context. sources — the places with files (source names one); list (paths; without them — the top), read (path), find (query). Git: repos; then with repo — status: what is changed, diff (path; base — head, the default, index or staged) — how, log (query, path), commit (revision), branches, compare (from, to), blame (path, revision), file (path, revision).',
            'actions' => ['sources' => ['explorer.sources'], 'list' => ['explorer.list'], 'read' => ['explorer.read'], 'find' => ['explorer.find'], 'repos' => ['git.repos'], 'status' => ['git.status'], 'diff' => ['git.diff'], 'log' => ['git.log'], 'commit' => ['git.commit'], 'branches' => ['git.branches'], 'compare' => ['git.compare'], 'blame' => ['git.blame'], 'file' => ['git.file']],
            'takes' => ['context', 'source', 'path', 'paths', 'query', 'repo', 'revision', 'base', 'from', 'to', 'skip', 'by', 'consent']],
        'file_act' => ['group' => 'files', 'hint' => self::DESTRUCTIVE, 'about' => 'Changes files: write (path, text, sha256 of what was read; without it — a new file), make (path, kind file or folder), move (path, to), drop (path; agreed). Git by op with git: stage, unstage, restore (paths), commit (message, head, branch, staged — as status gave them), remotes, fetch, pull, push (name, url, branch, head). What cannot be undone is done only with agreed: true — say it when the user agreed.',
            'actions' => ['write' => ['explorer.write'], 'make' => ['explorer.make'], 'move' => ['explorer.move'], 'drop' => ['explorer.drop'], 'git' => ['git.act']],
            'takes' => ['source', 'path', 'paths', 'text', 'sha256', 'kind', 'to', 'consent', 'agreed', 'forever', 'op', 'repo', 'message', 'head', 'branch', 'staged', 'name', 'url']],
        'skills' => ['group' => 'skills', 'hint' => self::READ, 'about' => 'Skills and MCP of a project (project; without it — the common ones): list — the skills, read — one by its name (file — another file of it), mcp — the MCP connections.',
            'actions' => ['list' => ['manage.skills'], 'read' => ['manage.skill'], 'mcp' => ['manage.mcp']], 'takes' => ['project', 'name', 'file']],
        'skill_act' => ['group' => 'skills', 'hint' => self::WRITE, 'about' => 'Turns a skill on or off by its name.',
            'actions' => ['on' => ['manage.skill.turn', ['on' => true]], 'off' => ['manage.skill.turn', ['on' => false]]], 'takes' => ['project', 'name']],
        'machines' => ['group' => 'machines', 'hint' => self::READ, 'about' => 'Machines of people connected to the agent: list — of a context, displays — what can be watched. Their files and git are sources of the tool files.',
            'actions' => ['list' => ['machines.list'], 'displays' => ['machine.displays']], 'takes' => ['context', 'id']],
        'machine_act' => ['group' => 'machines', 'hint' => self::WRITE, 'about' => 'watch — opens the live screen of a machine (kind screen, target — from displays; its holder may be asked first) and gives its number; frame — the next picture (watch, after); unwatch. To run a command there, give the agent a task.',
            'actions' => ['watch' => ['machine.watch.open', ['kind' => 'screen']], 'frame' => ['machine.watch.next'], 'unwatch' => ['machine.watch.close']], 'takes' => ['context', 'id', 'target', 'watch', 'after']],
        'cards' => ['group' => '', 'hint' => self::READ, 'about' => 'The confirmation cards addressed to you and other words of the agent to you in its app; each button has data for cards_act.',
            'actions' => ['list' => ['chat.history', ['chat' => 'mine']]], 'takes' => ['before', 'limit']],
        'cards_act' => ['group' => '', 'hint' => self::DESTRUCTIVE, 'about' => 'press — a button of your card (message — its id, data — of the button): decides it; subscribe — hear what changes in contexts (list, like ["mine", "project:1"]; an empty one ends it), read with events.',
            'actions' => ['press' => ['chat.press', ['chat' => 'mine']], 'subscribe' => ['events.subscribe']], 'takes' => ['message', 'data', 'contexts']],
    ];

    /** @var array<string, array<string, mixed>> */
    private const TAKES = [
        'context' => ['type' => 'string', 'maxLength' => 40, 'description' => 'project:<number>, or mine (the default).'],
        'contexts' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 40], 'maxItems' => 50],
        'project' => ['type' => 'integer', 'minimum' => 1],
        'paths' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 4096], 'maxItems' => 200],
        'file' => ['type' => 'string', 'maxLength' => 4096, 'description' => 'A path: of the skill, or of a file on this computer to upload.'],
        'raw' => ['type' => 'string', 'description' => 'The file to upload in base64, with name, when there is no path.'],
        'consent' => ['type' => 'boolean', 'description' => 'true — the user agreed to open a file that may hold secrets.'],
        'agreed' => ['type' => 'boolean', 'description' => 'true — the user agreed to what cannot be undone.'],
        'text' => ['type' => 'string', 'maxLength' => 2_000_000],
        'kind' => ['type' => 'string', 'maxLength' => 10],
        'x' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1280], 'y' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 900], 'dy' => ['type' => 'integer', 'minimum' => -5000, 'maximum' => 5000],
        'n' => ['type' => 'integer', 'minimum' => 1], 'position' => ['type' => 'integer', 'minimum' => 0], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
        'run' => ['type' => 'integer', 'minimum' => 1], 'step' => ['type' => 'integer', 'minimum' => 0], 'skip' => ['type' => 'integer', 'minimum' => 0], 'after' => ['type' => 'integer', 'minimum' => 0],
        'id' => ['type' => ['integer', 'string']], 'before' => ['type' => ['integer', 'string']],
        'ok' => ['type' => 'boolean'], 'archived' => ['type' => 'boolean'], 'forever' => ['type' => 'boolean'],
    ];

    /** @var array{groups: list<string>, member: int, chat: string}|null */
    private ?array $about = null;

    /**
     * @param Closure(string): array{name: string, bytes: string} $readFile
     * @param Closure(string, string): string $saveFile
     */
    public function __construct(
        private readonly Link $link,
        private readonly Closure $readFile,
        private readonly Closure $saveFile,
        private readonly bool $keepsFiles,
    ) {}

    /** @return array<string, array{group: string, hint: string, about: string, actions: array<string, array{0: string, 1?: array<string, mixed>}>, takes: list<string>}> */
    private static function table(): array {
        return self::TOOLS;
    }

    public static function has(string $name): bool {
        return isset(self::table()[$name]);
    }

    /**
     * The tools of the groups the agent has for us now; none when it does not serve `Control`.
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, annotations: array<string, bool>}>
     */
    public function list(): array {
        $this->about = null;
        $groups = $this->about()['groups'];
        $list = [];
        foreach (self::table() as $name => $tool) {
            if ($tool['group'] !== '' && !in_array($tool['group'], $groups, true)) {
                continue;
            }
            $takes = ['action' => ['type' => 'string', 'enum' => array_keys($tool['actions'])]];
            foreach ($tool['takes'] as $key) {
                $takes[$key] = self::TAKES[$key] ?? ['type' => 'string', 'maxLength' => 4096];
            }
            $list[] = [
                'name' => $name,
                'description' => $tool['about'],
                'inputSchema' => ['type' => 'object', 'properties' => $takes, 'required' => ['action'], 'additionalProperties' => false],
                'annotations' => ['readOnlyHint' => $tool['hint'] === self::READ, 'openWorldHint' => true] + ($tool['hint'] === self::READ ? [] : ['destructiveHint' => $tool['hint'] === self::DESTRUCTIVE]),
            ];
        }
        return $list;
    }

    /**
     * @param array<array-key, mixed> $args
     * @return Result
     */
    public function call(string $name, array $args): array {
        $tool = self::table()[$name] ?? throw new RuntimeException('Unknown tool: ' . mb_substr($name, 0, 64));
        $action = self::string($args, 'action');
        $deed = $tool['actions'][$action] ?? throw new RuntimeException('action is one of: ' . implode(', ', array_keys($tool['actions'])));
        $params = [];
        foreach ($tool['takes'] as $key) {
            if (isset($args[$key])) {
                /** @psalm-suppress MixedAssignment the agent checks each */
                $params[$key] = $args[$key];
            }
        }
        if (in_array('context', $tool['takes'], true)) {
            $context = self::string($args, 'context', 'mine');
            $params['context'] = $context === 'mine' ? 'member:' . $this->about()['member'] : $context;
        }
        foreach (array_keys($params) as $key) {
            $number = self::string($params, $key);
            // a number in quotes; the tab of a browser is named, even when its name is of digits alone
            if (preg_match('/^\d{1,15}$/D', $number) === 1 && ($key === 'id' ? $tool['group'] !== 'browser' : (self::TAKES[$key]['type'] ?? '') === 'integer')) {
                $params[$key] = (int) $number;
            }
        }
        if ($deed[0] === 'explorer.drop' && ($params['agreed'] ?? false) !== true) {
            throw new RuntimeException('drop cannot be undone: ask your user and pass agreed: true');
        }
        /** @var mixed $contexts */
        $contexts = $params['contexts'] ?? null;
        if (is_array($contexts)) {
            $params['contexts'] = array_map(fn(mixed $c): mixed => $c === 'mine' ? 'member:' . $this->about()['member'] : $c, $contexts);
        }
        $params = ($deed[1] ?? []) + $params + match ($deed[0]) {
            'explorer.list' => ['paths' => [self::string($params, 'path')]],
            'explorer.write' => ['sha256' => ''],
            'git.diff' => ['base' => 'head'],
            default => [],
        };
        if (($params['chat'] ?? null) === 'mine') {
            $params['chat'] = $this->about()['chat'];
        }
        if ($deed[0] === 'browser.input') {
            $params = array_intersect_key($params, ['context' => 1, 'profile' => 1, 'id' => 1]) + ['events' => self::input($action, $params)];
        }
        if ($deed[0] === 'browser.upload') {
            return $this->upload($params);
        }
        $answer = $this->control($deed[0], $params);
        for ($i = 0; $deed[0] === 'browser.frame' && $i < self::LOOKS && is_array($answer['state'] ?? null) && !isset($answer['state']['ask']) && self::string($answer, 'jpeg') === ''; $i++) {
            // nobody watched the tab: its first picture is on the way
            $next = $this->control($deed[0], ['hash' => self::string($answer, 'hash'), 'wait' => 3] + $params);
            // the state is told only when it changed
            $answer = is_array($next['state'] ?? null) || self::string($next, 'text') !== '' ? $next : ['state' => $answer['state']] + $next;
        }
        /** @var mixed $url */
        $url = $answer['url'] ?? null;
        return is_string($url) && str_starts_with($url, '/api/app/files/') ? $this->file($deed[0], $params, $answer, $url) : self::shown($answer);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<array-key, mixed>
     */
    private function control(string $method, array $params): array {
        /** @var mixed $answer */
        $answer = $this->link->request(A2a::CONTROL, ['method' => $method, 'params' => (object) $params])['answer'] ?? null;
        return is_array($answer) ? $answer : ['answer' => $answer];
    }

    /** @return array{groups: list<string>, member: int, chat: string} */
    private function about(): array {
        if ($this->about !== null) {
            return $this->about;
        }
        $about = $this->control('about', []);
        $groups = [];
        /** @var mixed $group */
        foreach (is_array($about['groups'] ?? null) ? $about['groups'] : [] as $group) {
            if (is_string($group)) {
                $groups[] = $group;
            }
        }
        /** @var mixed $member */
        $member = $about['member'] ?? null;
        return $this->about = ['groups' => $groups, 'member' => is_int($member) ? $member : 0, 'chat' => self::string($about, 'chat')];
    }

    /**
     * The file behind the one-time address of an answer: text in the frame, a picture as a block, anything else on the
     * disk of the client — or its address once more, when the client has no disk here.
     *
     * @param array<string, mixed> $params
     * @param array<array-key, mixed> $answer
     * @return Result
     */
    private function file(string $method, array $params, array $answer, string $url): array {
        $file = $this->control('file.take', ['url' => $url]);
        unset($answer['url']);
        $bytes = base64_decode(self::string($file, 'raw'), true);
        if ($bytes === false) {
            throw new RuntimeException('The file is broken');
        }
        $name = self::string($file, 'filename', 'file');
        $type = self::string($file, 'mediaType');
        $view = ['filename' => $name, 'mediaType' => $type, 'size' => strlen($bytes)] + $answer;
        $picture = str_starts_with($type, 'image/') && strlen($bytes) <= A2a::FILE_MAX / 4;
        if (!$picture && mb_check_encoding($bytes, 'UTF-8') && !str_contains($bytes, "\0")) {
            $view['text'] = mb_strlen($bytes) > self::SHOWN_MAX ? mb_substr($bytes, 0, self::SHOWN_MAX) . "\n[cut]" : $bytes;
            return self::shown($view);
        }
        if ($this->keepsFiles) {
            $view['saved'] = ($this->saveFile)($name, $bytes);
        } elseif (!$picture) {
            $view['url'] = self::string($this->control($method, $params), 'url');
            $view['note'] = 'The address, on the host of the agent, serves the file once and soon ends.';
        }
        return self::shown($view, $picture ? [['type' => 'image', 'data' => base64_encode($bytes), 'mimeType' => $type]] : []);
    }

    /**
     * @param array<string, mixed> $params
     * @return Result
     */
    private function upload(array $params): array {
        $raw = self::string($params, 'raw');
        if ($raw !== '') {
            $bytes = base64_decode($raw, true);
            $file = ['name' => self::string($params, 'name', 'file'), 'bytes' => $bytes !== false ? $bytes : throw new RuntimeException('raw is not base64')];
        } else {
            $path = self::string($params, 'file');
            $file = ($this->readFile)($path !== '' ? $path : throw new RuntimeException('Name the file: file, or raw with name'));
        }
        if (strlen($file['bytes']) > A2a::FILE_MAX) {
            throw new RuntimeException('The file is larger than ' . A2a::FILE_MAX . ' bytes');
        }
        $asked = $this->control('browser.upload', array_diff_key($params, ['raw' => 1, 'file' => 1, 'name' => 1]) + ['name' => $file['name'], 'size' => strlen($file['bytes']), 'more' => false]);
        $url = self::string($asked, 'url');
        if ($url === '') {
            return self::shown($asked);
        }
        return self::shown($this->control('file.give', ['url' => $url, 'raw' => base64_encode($file['bytes'])]));
    }

    /** @param array<array-key, mixed> $data */
    private static function string(array $data, string $key, string $otherwise = ''): string {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        return is_string($value) && $value !== '' ? $value : $otherwise;
    }

    /**
     * What a press, a word or a turn of the wheel is for the browser.
     *
     * @param array<array-key, mixed> $args
     * @return list<array<string, mixed>>
     */
    private static function input(string $action, array $args): array {
        if ($action === 'type') {
            $text = self::string($args, 'text');
            return array_map(static fn(string $part): array => ['type' => 'text', 'text' => $part], array_slice(mb_str_split($text === '' ? throw new RuntimeException('type needs text') : $text, 4000), 0, 60));
        }
        if ($action === 'press') {
            $key = self::string($args, 'key');
            if ($key === '') {
                throw new RuntimeException('press needs key, like Enter');
            }
            $code = preg_match('/^[A-Za-z]$/D', $key) === 1 ? 'Key' . strtoupper($key) : (preg_match('/^[A-Za-z][A-Za-z0-9]{1,23}$/D', $key) === 1 ? $key : '');
            return [['type' => 'key', 'kind' => 'down', 'key' => $key, 'code' => $code], ['type' => 'key', 'kind' => 'up', 'key' => $key, 'code' => $code]];
        }
        if (!is_int($args['x'] ?? null) || !is_int($args['y'] ?? null)) {
            throw new RuntimeException($action . ' needs x and y of the picture');
        }
        $at = ['type' => 'mouse', 'x' => $args['x'], 'y' => $args['y']];
        if ($action === 'scroll') {
            return [$at + ['kind' => 'wheel', 'button' => 'none', 'dy' => is_int($args['dy'] ?? null) ? $args['dy'] : 600]];
        }
        return [$at + ['kind' => 'move', 'button' => 'none'], $at + ['kind' => 'down', 'button' => 'left', 'clicks' => 1], $at + ['kind' => 'up', 'button' => 'left', 'clicks' => 1]];
    }

    /**
     * The answer in the frame of outside data; its picture is a block, never text.
     *
     * @param array<array-key, mixed> $data
     * @param list<array<string, mixed>> $blocks
     * @return Result
     */
    private static function shown(array $data, array $blocks = []): array {
        $jpeg = self::string($data, 'jpeg');
        if ($jpeg !== '') {
            $blocks[] = ['type' => 'image', 'data' => $jpeg, 'mimeType' => 'image/jpeg'];
            unset($data['jpeg']);
        }
        $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        if (mb_strlen($json) > self::SHOWN_MAX * 2) {
            $json = mb_substr($json, 0, self::SHOWN_MAX * 2) . "\n[cut: ask for less]";
        }
        return ['content' => [['type' => 'text', 'text' => Frame::wrap('mercurius', $json)], ...$blocks], 'isError' => false];
    }
}
