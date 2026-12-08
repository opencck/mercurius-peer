# mercurius-peer

[English](README.md) | [Русский](README.ru.md) | **中文**

> 本文由模型翻译，尚未经人工审校；如有出入，以英文版为准。

AMPHP 智能体的智能体间通信部分，A2A v1.0：智能体由其 ECDSA P-256 密钥标识，而非共享令牌。客户端获取邻居的卡片并检查该卡片能证明其密钥，发送任务并查询其状态或取消——通过一条握手时验证双方密钥的 WebSocket，或通过每个请求都签名的 HTTP——并在消息之前发送文件。

属于 [Mercurius](https://github.com/opencck/mercurius)——一个自主的个人智能体。该软件包不依赖 Mercurius 应用，可以单独使用。

**状态：** 已被 Mercurius 在其各实例之间使用。服务端部分（谁可以进入、应答邻居的运行、文件存储）位于应用中：它依赖应用的参与者、策略和智能体循环。

**技术栈：** PHP 8.2+、AMPHP v3、`amphp/http-client` v5、OpenSSL。

## 组成部分

| 类 | 作用 |
|----|------|
| `AgentIdentity` | P-256 密钥：生成、从 PEM 读取、签名、验证、指纹；每个签名所覆盖的确切数据 |
| `A2aClient` | 卡片（附其密钥证明）、`SendMessage`、`GetTask`、`CancelTask`、消息之前的文件；按卡片选择 WebSocket 或签名 HTTP |
| `A2aSocket`、`A2aTransport` | 双方密钥握手之后，在任意传输上的一条 JSON-RPC 连接；双向的请求和通知 |
| `A2aLinks` | 与其他智能体之间的在线连接，双向均包含 |
| `A2a` | 错误码、文件限制和方案、消息文本、multipart 上传 |
| `Models\ModelCallStream`、`Models\ModelCallError`、`Models\PeerModelList` | 邻居的模型：列表、以片段流形式进行的调用、带种类的错误 |
| `PeerEndpoint`、`IdentityKeys` | 应用需提供的内容：它对邻居的记录；它向选定邻居出示的密钥 |

## 使用

```php
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\AgentIdentity;

$me = AgentIdentity::fromPem($pemKeptByYou);
$client = new A2aClient($httpClient, $me);
$card = $client->provenCard('https://neighbour.example.com');   // throws when the card does not prove its key
$task = $client->send($neighbour, $token, bin2hex(random_bytes(8)), 'Summarise the report', 0, []);
$directory = $client->peers($neighbour, $token);   // 它知道的智能体：地址、WebSocket、密钥；counts {total, visible}
```

`$neighbour` 是你的 `PeerEndpoint`：名称、地址、来自已验证名片的公钥以及名片本身。若名片指明 WebSocket 传输，客户端会
打开一个带密钥握手的连接并保持它；否则每个请求都是一次签名的 HTTP 调用。只有当 Mercurius 给你的密钥分配的角色拥有
`peers` 权限时，它才会响应 `peers()`。

错误文本为英文；可一次性提供你自己的：`Mercurius\Peer\Texts::translateWith(fn(string $key): string => ...)`。

## 邻居的模型

Mercurius 可以把自己提供方的模型交给另一个智能体使用。客户端负责列出并调用它们：

```php
$list = $client->models($neighbour, $token);            // PeerModelList：模型（名称、种类、窗口、价格、paid）以及你的限额
$call = $client->callModel($neighbour, $token, bin2hex(random_bytes(16)), 'opus', 'chat', $request, [], stream: true);
foreach ($call as $piece) { /* ModelDelta：文本、推理、工具调用 */ }
$result = $call->result();                              // 文本、工具调用、usage、usd；失败时抛出 ModelCallError
$usage = $client->modelUsage($neighbour, $token, 'day'); // 你在对方那里花了多少，限额还剩多少
```

- 错误是一个值：`ModelCallError` 带有提供方错误的种类（`rate_limited`、`server` 等）、给出方拒绝的原因（`no_grant`、
  `limit`、`busy`、`loop`、`too_large` 等）、`retryAfter` 和 `resetsAt`。
- 调用的期限按静默计算：每个片段和存活信号都会延长等待，120 秒没有任何信号即中断，总时长上限 15 分钟。超过 28 MB
  的请求在发送前就被拒绝。
- 通过 WebSocket，片段以带调用键的 `ModelDelta` 通知到达；通过 HTTP，则为 `text/event-stream`，最后一个事件由邻居的
  密钥签名。
- 调用的文件单独传输：`putFile()` 和 `getFile()` 边读边写磁盘——经连接时按 180 000 字节分块，经 HTTP 时为一个流；
  限额由你决定（`null` 表示不限）。
- 调用路径是它经过的指纹列表；客户端会追加你的指纹，发现自己已在路径中的邻居会拒绝这个环。同一对智能体之间的第二个
  连接会得到 `A2aAlreadyLinked`。

## 检查

`composer check` —— PHPUnit、PHPStan（level max）和 Psalm（level 1）。Mercurius 会将客户端和服务端一起检查。

## 许可证

[MIT](LICENSE)
