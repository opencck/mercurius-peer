# mercurius-peer

**English** | [Русский](README.ru.md) | [中文](README.cn.md)

The agent-to-agent side of an AMPHP agent, A2A v1.0: an agent is known by its ECDSA P-256 key, not by a shared
token. The client fetches a neighbour's card and checks that the card proves its key, sends a task and asks for its
state or cancels it — over one WebSocket whose handshake proves both keys, or by HTTP with every request signed — and
sends files ahead of a message.

Part of [Mercurius](https://github.com/opencck/mercurius) — an autonomous personal agent. The package does not depend on the Mercurius application and can be used on its own.

**Status:** used by Mercurius between its instances. The server side (who may come in, the runs that answer a
neighbour, the store of files) lives in the application: it depends on its participants, policies and agent loop.

**Stack:** PHP 8.2+, AMPHP v3, `amphp/http-client` v5, OpenSSL.

## Parts

| Class | What it does |
|-------|--------------|
| `AgentIdentity` | A P-256 key: make, read from PEM, sign, verify, fingerprint; the exact data each signature covers |
| `A2aClient` | Card (with proof of its key), `SendMessage`, `GetTask`, `CancelTask`, files ahead of a message; WebSocket or signed HTTP, by the card |
| `A2aSocket`, `A2aTransport` | One JSON-RPC connection over any transport after a handshake of both keys; requests both ways and notices |
| `A2aLinks` | The live connections with other agents, in both directions |
| `A2a` | Error codes, file limits and scheme, the text of a message, a multipart upload |
| `Models\ModelCallStream`, `Models\ModelCallError`, `Models\PeerModelList` | Models of a neighbour: the list, a call as a stream of pieces, an error with its kind |
| `PeerEndpoint`, `IdentityKeys` | What an application gives: its record of a neighbour; the keys it presents to chosen neighbours |

## Use

```php
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\AgentIdentity;

$me = AgentIdentity::fromPem($pemKeptByYou);
$client = new A2aClient($httpClient, $me);
$card = $client->provenCard('https://neighbour.example.com');   // throws when the card does not prove its key
$task = $client->send($neighbour, $token, bin2hex(random_bytes(8)), 'Summarise the report', 0, []);
$directory = $client->peers($neighbour, $token);   // the agents it knows: addresses, WebSocket, keys; counts {total, visible}
```

`$neighbour` is your `PeerEndpoint`: its name, address, the public key from the proven card, the card itself. When the
card names the WebSocket transport, the client opens one connection with the key handshake and keeps it; otherwise each
request is a signed HTTP call. `peers()` is answered by a Mercurius only when the role it gave your key has the
permission `peers`.

Texts of errors are English; give your own once: `Mercurius\Peer\Texts::translateWith(fn(string $key): string => ...)`.

## Models of a neighbour

A Mercurius can give the models of its providers to another agent. The client lists them and calls them:

```php
$list = $client->models($neighbour, $token);            // PeerModelList: models (name, kind, window, price, paid) and your limit
$call = $client->callModel($neighbour, $token, bin2hex(random_bytes(16)), 'opus', 'chat', $request, [], stream: true);
foreach ($call as $piece) { /* ModelDelta: text, reasoning, tool calls */ }
$result = $call->result();                              // text, tool calls, usage, usd; throws ModelCallError
$usage = $client->modelUsage($neighbour, $token, 'day'); // what you spent there and what is left of your limit
```

- An error is a value: `ModelCallError` carries the kind of a provider error (`rate_limited`, `server`, ...), the
  reason the giver refused (`no_grant`, `limit`, `busy`, `loop`, `too_large`, ...), `retryAfter` and `resetsAt`.
- The deadline of a call is silence: each piece and sign of life prolongs the wait, 120 s without one break the call,
  15 minutes end it. A request over 28 MB is refused before it is sent.
- Over a WebSocket the pieces come as `ModelDelta` notices with the key of the call; over HTTP as `text/event-stream`,
  the last event signed by the neighbour's key.
- Files of a call go apart: `putFile()` and `getFile()` read and write the disk as they go, in parts of 180 000 bytes
  over a connection, as one stream over HTTP; the limit is yours (`null` — none).
- The path of a call is the fingerprints it went through; the client adds yours, a neighbour that finds itself in it
  refuses the loop. A second connection between the same two agents gets `A2aAlreadyLinked`.

## Checks

`composer check` — PHPUnit, PHPStan (level max) and Psalm (level 1). Mercurius checks client and server together.

## License

[MIT](LICENSE)
