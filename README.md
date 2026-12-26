# Sync Invoker

把会阻塞的 PHP 方法交给独立进程执行，让 Swoole 的业务进程在等待结果时还能处理其他请求。每个同步 worker 同一时间只执行一个任务，每个 worker 独立监听一个 Unix Socket。全部繁忙时，调用方在自己的协程中等待空闲 worker。

假设一个同步 SDK 需要 1 秒才能返回。把这段代码封装在 `Driver` 的 `slow()` 方法里，HTTP 请求的协程就能用一行代码调用它。

```php
$reply = $invoker->invoke(2.0)->slow();
```

当前协程会等待结果，其他协程可以继续运行。`2.0` 表示调用方愿意等 **2 秒**，排队时间也算在内。

**请在 Swoole 协程里调用业务方法。** 挂载成功后，可以在协程外用 `invoke()` 创建客户端，也可以提前调用 `limitWorkerLife()`。实际调用 `slow()` 等业务方法时，如果当前没有协程，客户端会在预约 worker 之前抛出 `LogicException`，不会投递任务。下方示例通过 `enable_coroutine` 开启 HTTP 请求协程。

[快速开始](#快速开始) · [读取结果](#读取结果) · [调用流程](#调用流程) · [超时与强杀](#超时与强杀) · [编写 Driver](#编写-driver) · [配置参考](#配置参考) · [常见问题](#常见问题)

## 快速开始

### 1. 安装

需要 PHP CLI（`>=8.2, <9.0`）、Swoole 扩展（`>=6.2.0`）、Composer，以及支持 Unix Socket 和进程信号的操作系统。先确认命令行使用的 PHP 已加载 Swoole。

```bash
php -v
php --ri swoole
```

在自己的 PHP 项目中，进入项目根目录，用 Composer 安装 Sync Invoker。

```bash
composer require easyswoole/sync-invoker
```

Composer 会自动安装 `easyswoole/process ^1.0.3` 和 `easyswoole/spl ^2.0`。在本仓库的源码目录里，直接运行 `composer install` 即可。

> **`limitWorkerLife()` 仅在 `2.2.5` 之后的版本中提供。**可用 `composer show easyswoole/sync-invoker` 查看项目中安装的版本。

**从旧版升级。** 请确认业务方法都在协程里调用。客户端现在先预约空闲 worker，再向它投递任务。无需配置 `asyncAccept` 或 `maxConcurrency`，如在自己的配置文件中声明过这两项，可以移除。用 `setWorkerNum()` 调整并行执行的任务数。**升级时请完整重启服务。** 预约 ID 只在请求头中传递，旧版和新版进程不能混用。`Command` 已移除 `getReservationId()` 和 `setReservationId()`。如果 Driver 需要跟踪业务请求，请自行传入业务 ID。

**共用同一 `tempDir` 的多个 Invoker 同时运行时，必须使用不同的 `serverName`。** 升级前请检查各实例的配置，尤其是都使用默认名称 `EasySwoole` 的项目。

业务代码通过 `$invoker->invoke()` 获取客户端。客户端直接使用挂载时创建的 `WorkerRegistry` 预约 worker。单独启动的进程仅凭 Socket 路径无法预约 worker。

### 2. 创建服务

在项目根目录新建 `server.php`，与 `vendor/` 目录同级。示例把同一个慢方法放在两个路由下，方便对比默认超时和超时强杀的区别。

```php
<?php

use EasySwoole\SyncInvoker\Client\ResponseStatus;
use EasySwoole\SyncInvoker\Config;
use EasySwoole\SyncInvoker\Driver\AbstractDriver;
use EasySwoole\SyncInvoker\SyncInvoker;
use Swoole\Http\Request;
use Swoole\Http\Response as HttpResponse;
use Swoole\Http\Server;

require __DIR__ . '/vendor/autoload.php';

// 同步 worker 执行这里的业务方法。
final class DemoDriver extends AbstractDriver
{
    public function plus(int $a, int $b): void
    {
        $this->response($a + $b);
    }

    public function slow(): void
    {
        sleep(1); // 模拟一次耗时 1 秒的同步 SDK 调用
        $this->response('done');
    }
}

$config = new Config();
$config->setServerName('Demo');
$config->setWorkerNum(1);
$config->setDriver(new DemoDriver());

$server = new Server('127.0.0.1', 9501);
$server->set(['worker_num' => 1, 'enable_coroutine' => true]);

$invoker = new SyncInvoker($config);
$invoker->attachServer($server); // 在 start() 前挂载一次

// HTTP 业务进程在请求协程里发起调用。
$server->on('request', static function (Request $request, HttpResponse $http) use ($invoker): void {
    $reply = match ($request->server['request_uri']) {
        '/slow'  => $invoker->invoke(0.2)->slow(),
        '/limit' => $invoker->invoke(0.2)->limitWorkerLife()->slow(),
        default => $invoker->invoke()->plus(20, 22),
    };

    $http->status(match ($reply->status) {
        ResponseStatus::Ok => 200,
        ResponseStatus::Timeout => 504,
        ResponseStatus::TransportError => 502,
    });
    $http->header('Content-Type', 'application/json');
    $http->end(json_encode($reply, JSON_THROW_ON_ERROR) . "\n");
});

$server->start();
```

`$server` 的 `worker_num` 控制处理 HTTP 请求的业务进程数，`$config->setWorkerNum()` 控制执行 Driver 方法的同步进程数。两者可以独立设置。

### 3. 启动并验证

在第一个终端启动服务，保持它运行。按 `Ctrl+C` 可以停止服务。

```bash
php server.php
```

在第二个终端访问首页。`plus(20, 22)` 在同步 worker 中执行，HTTP 请求拿到结果 `42`。

```bash
curl -sS http://127.0.0.1:9501/
```

```json
{"status":"ok","result":42,"msg":""}
```

再请求 `/slow`。业务方法要运行 1 秒，但调用方只等 0.2 秒，因此通常约 200ms 后就会收到以下响应。

```bash
curl -sS http://127.0.0.1:9501/slow
```

```json
{"status":"timeout","result":null,"msg":"Call deadline exceeded"}
```

**试试连续请求。** 等上一次请求的任务执行完（约 1 秒），再一起运行下面两行命令。第一行收到超时响应后，第二行马上请求首页并打印耗时。

```bash
curl -sS http://127.0.0.1:9501/slow
curl -sS -w '第二次请求耗时 %{time_total} 秒\n' http://127.0.0.1:9501/
```

第二次请求通常要等约 **0.8 秒**。唯一的同步 worker 仍在执行 `slow()`，等它完成后才轮到 `plus()`。把 `setWorkerNum(1)` 改为 `setWorkerNum(2)`，重启服务再试，空闲的第二个 worker 就可以接手加法任务。

最后，在 worker 空闲时请求 `/limit`，观察第一个终端的服务日志。

```bash
curl -sS http://127.0.0.1:9501/limit
```

客户端同样收到 `timeout`。这次负责监控超时的独立进程（Watchdog）会在扫描到超时任务时终止对应的同步 worker，日志中可能出现 `signal=9`。等 Swoole 拉起新进程，再访问首页仍会得到 `42`。详见[超时与强杀](#超时与强杀)。

## 读取结果

`$invoker->invoke()` 创建一个客户端。调用它的业务方法时才真正投递任务，并返回 [`Client\Response`](src/Client/Response.php)。示例中的 `$http` 是 Swoole 的 HTTP 响应，`$reply` 是 Sync Invoker 的调用结果。HTTP 状态码由示例自行映射。

先判断 `$reply->status`，再取 `$reply->result`。三个字段均为只读属性。

| `status` 枚举 | JSON 值 | 应该怎么处理 |
| --- | --- | --- |
| `ResponseStatus::Ok` | `ok` | 已收到业务结果。读取 `result`，合法值包括 `false` 和 `null`。 |
| `ResponseStatus::Timeout` | `timeout` | 调用预算已耗尽。检查排队或执行耗时，重试前先确认是否已产生业务副作用。 |
| `ResponseStatus::TransportError` | `transport_error` | 未能正常交换请求或响应。记录 `msg`，检查进程、Socket 和数据能否序列化。 |

`Ok` 时 `msg` 为空字符串，另外两种状态的 `result` 均为 `null`。`msg` 供排查问题使用，程序分支应比较 [ResponseStatus](src/Client/ResponseStatus.php) 枚举。

例如，Driver 调用 `$this->response(['found' => false])` 表示没有找到用户。只要结果正常送达，`status` 仍是 `Ok`，业务代码需要再判断 `$reply->result['found']`。

## 调用流程

`attachServer()` 通过每个 SyncInvoker 实例独立的 `ProcessRegistry` 把同步 worker 和 Watchdog 挂载到 Swoole Server。进程启动后会向这个注册表报告 PID 和心跳。

客户端通过 `WorkerRegistry` 预约同步 worker。每个 worker 有一条独立的 Socket 路径和一个 `WorkerSlot`，用共享原子变量保存 PID、预约状态和执行超时记录。worker 先执行 `onWorkerStart` 初始化业务资源。Unix Socket 监听成功后，Process 组件在第一次 `accept()` 之前调用 `onListenReady()`，此时 worker 才在 `WorkerSlot` 中登记 PID 并标记自己空闲。初始化期间或监听失败时，客户端无法预约该 worker。

客户端从随机位置开始查找空闲 worker。它使用原子比较并交换（CAS）把空闲状态改为带截止时间的预约 ID。即使多个客户端同时看到同一个空闲 worker，也只有一个能预约成功。

```mermaid
flowchart TD
    A["调用业务方法，计算总截止时间"] --> B{"还有时间吗？"}
    B -->|否| T["返回 Timeout"]
    B -->|是| C{"预约到空闲 worker？"}
    C -->|否| D["当前协程等待最多 50ms"]
    D --> B
    C -->|是| E["编码请求，连接该 worker 并发送任务"]
    E --> F{"请求头中的预约 ID 匹配且未过期？"}
    F -->|否| G["关闭连接，跳过任务"]
    F -->|是| H["标记忙碌，在投递截止前读完包体"]
    H --> Q{"解码后任务仍有效？"}
    Q -->|否| G
    Q -->|是| R["执行 Driver"]
    R --> I["尝试返回响应，关闭连接"]
    I --> J["恢复空闲或退出回收"]
```

以两个同步 worker 和三个请求为例。

1. A 和 B 分别占用一个 worker。A 需要 10 秒，B 需要 0.1 秒。此时 C 在调用方等待，还没有建立连接。
2. B 先完成。C 下次尝试时就有机会预约刚空闲的 worker，无需等待 A 完成。如果 C 等待期间已经超时，客户端直接返回 `Timeout`，没有任务发给 worker。
3. 预约失败后，客户端按剩余时间的一半等待，最短 1ms，最长 50ms。例如还剩 30ms 时，约 15ms 后就会再试。剩余不足 1ms 时不再等待，直接返回超时。多个等待者会重新竞争，**不保证先到先执行**。

**投递预算为 500ms**。从预约成功开始，请求编码、连接、发送和 worker 收包共用这份预算。如果本次调用更早到期，就用调用的截止时间。预约 ID 中的截止时间向上取整到毫秒，以免预约提前失效。客户端仍按原始的 `expireTime` 限制调用总耗时。收到完整的 12 字节请求头后，worker 先用预约 ID 原子确认接单，再读取包体。旧请求无法接管或释放新的预约。

接单后，worker 保持忙碌直到本次处理结束。包体没有按时收齐，worker 就关闭连接并释放自己。包体按时收齐后，反序列化和业务执行使用本次调用的剩余总预算。即使反序列化超过 500ms，Watchdog 也不会把正在处理请求的 worker 标为空闲。

**每个 worker 串行执行。** 即使 Driver 在协程中让出了执行权，该 worker 也会等当前任务处理结束，再接收下一条连接。等待中的任务保存在调用方，没有持久化队列。

### 调用协程被取消时会怎样

- 发送前，客户端在等待空闲 worker、编码完成和连接完成时检查取消状态。检测到取消，就停止投递、释放本次预约，并返回 `TransportError`，提示 `Call canceled before delivery`。
- 一旦开始发送，取消调用协程就不能保证任务没有执行。worker 已接单的任务仍按原有超时规则处理。取消本身不会触发强杀，库也不会自动重投。

## 超时与强杀

### 超时从什么时候开始算

`invoke(float $timeout = 15.0)` 的参数单位是**秒**，支持小数。省略时默认 15 秒。请传大于 0 的有限数值，不能传 `null`。传入 0、负数、`INF` 或 `NAN` 会抛出 `InvalidArgumentException`。

客户端在调用具体业务方法时，用本机单调时钟算出截止时间 `expireTime`，自动随请求发送。等待空闲 worker、编码、连接、发送、执行和接收结果共用同一份时间预算。比如总预算为 500ms，排队和传输已花掉 350ms，执行和返回结果就只剩约 150ms。业务代码无需传入 `expireTime`。若本地序列化等同步操作长时间阻塞，客户端只能在操作返回后再次检查时间，实际等待可能更久。

| 超时时任务在哪里 | 普通调用（`/slow`） | 开启 `limitWorkerLife()`（`/limit`） |
| --- | --- | --- |
| 还在等空闲 worker | 直接返回，未投递任务 | 同样返回，不会终止正在执行其他任务的 worker |
| 已预约，worker 尚未确认接单 | 预约失效后跳过请求 | 只回收过期预约，不发强杀信号 |
| 已接单，正在读包体或反序列化 | 读包受投递截止时间限制，解码后若已超时则跳过业务 | 同样处理，此时尚未登记强杀 |
| 正在执行 Driver、序列化或释放返回值 | 客户端停止等待，worker 继续执行 | 客户端停止等待，Watchdog 扫描到仍在执行的过期任务时终止该 worker |
| 已经开始写回响应 | 回写失败时丢弃响应 | 登记已清除，不再强杀 |

**收到 `Timeout` 不能证明任务没有执行。** 例如，订单已经写入数据库，客户端却没能及时收到响应。强杀也无法撤销已经发生的写入。涉及扣款、发消息或写文件时，重试前应先查业务状态，或使用同一个业务唯一键去重。

### Watchdog 如何避免误杀

以示例的 `/limit` 为例，下面展示 `slow()` 一直执行到 Watchdog 发现超时的情况。

```mermaid
sequenceDiagram
    participant C as 业务协程
    participant W as 同步 worker
    participant R as WorkerSlot
    participant D as Watchdog
    C->>R: 预约一个空闲 worker
    C->>W: 通过该 worker 的 Socket 投递 slow，预算 200ms
    W->>R: 读完请求头，确认预约并标记忙碌
    Note over W: 收齐包体，解码，检查任务时间
    W->>R: 登记执行序号和截止时间
    Note over W: 执行 slow
    Note over C: 约 200ms 后返回 Timeout，关闭连接
    D->>R: 扫描过期任务，核对当前进程和执行序号
    alt 仍在执行同一任务，标记成功
        R-->>D: 返回该 worker 的 PID
        D->>W: 发送 SIGKILL
        Note over W: Swoole 拉起替代进程
    else 任务已完成，或已开始下一笔
        R-->>D: 标记失败
        Note over D: 跳过，不发送信号
    end
```

- 每个 Invoker 启动一个独立的 Watchdog，默认每 **50ms** 检查一次。扫描间隔不延长客户端的等待时间。对于 200ms 的超时，通常在 200～250ms 之间发现超时，系统调度可能带来额外延迟。
- Watchdog 会回收过期但尚未接单的预约。例如调用方预约成功后意外退出，worker 仍能在预约过期后重新接单。回收操作只对原预约 ID 生效。
- 只有启用 `limitWorkerLife()` 的任务才登记执行超时。worker 在执行前分配自己的执行序号。Watchdog 按 worker 编号和执行序号核对任务，原子标记成功后才发信号。执行结束或异常时清除当前登记，替代进程启动时重置登记但沿用递增序号，防止旧超时误杀新任务。若任务在下一次扫描之前已结束并清除了登记，worker 可以继续服务。
- worker 序列化结果并释放本次调用的局部返回值后，才清除登记。如果释放时触发了阻塞的析构函数，Watchdog 仍能处理超时。其他地方还持有引用时，对象可能在之后才析构，这部分不受本次超时保护。
- 调用方进程意外退出也不会中断 Watchdog 的检查。如果 worker 已经接单，调用方断开连接不会自动取消执行。
- `SIGKILL` 会跳过 worker 内的 `finally`、析构函数和进程退出回调。仅对可以中断、能够承受进程重启的操作开启此选项。

`limitWorkerLife()` 返回一个新的客户端副本。下面两个调用各有自己的 2 秒预算，只有第二次开启强杀。

```php
$client = $invoker->invoke(2.0);
$normal = $client->plus(1, 2);
$limited = $client->limitWorkerLife()->slow();
```

### worker 退出时，后面排队的任务怎么办

假设只有一个同步 worker。它正在执行 A，B 还在调用方等待空闲 worker。只要服务继续运行且 B 还有足够时间，A 所在进程退出后，B 可以预约新进程。

| A 的情况 | A 的调用方 | 尚未预约的 B |
| --- | --- | --- |
| 普通调用超时，A 随后完成 | 收到 `Timeout` | 原 worker 继续处理 B |
| A 超时后被 Watchdog 强杀 | 收到 `Timeout` | 新 worker 可接收 B |
| A 因 `pcntl_alarm()` 等原因导致进程异常退出 | 连接中断，通常收到 `TransportError` | 新 worker 可接收 B |
| A 达到 `maxExecuteNum` 的上限 | worker 先尝试回复 A，成功送达时收到 `Ok` | 新 worker 可接收 B |

如果有其他空闲 worker，B 也可以预约它。B 的截止时间始终不变，等待期间预算耗尽时，调用方收到 `Timeout`。

**库不会自动重投。** 如果 B 已经预约并开始投递，目标进程却在返回结果前退出，B 通常收到 `TransportError`。如果总预算先耗尽，则收到 `Timeout`。只有尚未预约的调用才会继续寻找空闲 worker。

普通任务永久阻塞时，执行它的 worker 会一直繁忙。`maxExecuteNum` 只能在当前任务结束后触发回收。

## 编写 Driver

把示例里的 `sleep(1)` 替换为同步 SDK 调用时，注意以下几点。

1. 继承 `AbstractDriver`，把允许调用的业务方法声明为 `public`。如果自定义构造函数，记得调用 `parent::__construct()`，让基类登记可调用的方法。辅助方法可以用 `private` 或 `protected`。以 `__` 开头的方法和基类自己的方法不会对外开放。
2. 用 `$this->response($value)` 设置业务结果。只写 `return $value` 不会把值发给客户端。没有设置响应时，正常完成的调用得到 `Ok` 和 `null`。
3. 每个同步 worker 复用自己的 Driver。框架会清除内部的请求和响应引用，业务自己定义的属性会保留。把单次请求的数据放在局部变量里，跨进程共享的数据存入数据库、Redis 或共享表。
4. 参数和返回值要能用 PHP 的 `serialize()` 和 `unserialize()` 传输。优先传 ID、字符串和数组。不要传闭包、文件句柄或数据库连接。

### Driver 里可以创建子协程吗

可以，但**业务方法返回前要等所有子协程结束**。worker 串行调用 Driver，框架不会自动等待 Driver 自己创建的子协程。

例如，请求 A 创建子协程后立即返回。等请求 B 开始执行，A 的子协程再调用 `$this->response()` 就可能覆盖 B 的结果，调用 `$this->getRequest()` 也可能读到 B 的请求。未结束的子协程还可能延迟 `maxExecuteNum` 触发的进程回收，让等待空闲 worker 的调用超时。

把子协程需要的参数复制到局部变量，由父协程等待并汇总所有结果，最后统一调用 `$this->response()`。异常路径也要等子协程结束。需要在请求返回后继续运行的任务，建议交给独立进程或 Task 组件。

### 生命周期和异常处理

| 钩子 | 何时调用 |
| --- | --- |
| `onRequest(Command $command): bool` | 分发前调用。返回 `false` 可提前结束，本次不会调用业务方法和 `afterRequest()`。 |
| `actionNotFound()` | 找不到可调用的方法时触发。默认抛出异常，可用 `$this->getRequest()->getAction()` 和 `$this->getRequest()->getArg()` 查看方法名和参数。 |
| `afterRequest()` | 业务方法或 `actionNotFound()` 正常完成后调用。 |
| `onException($throwable)` | 接收上述流程中抛出的原始异常。默认重新抛出，可能导致 worker 退出。客户端等待超时不会触发它。 |

如果希望把业务异常转换为可识别的结果，可以在 Driver 类内覆盖下面的方法。此时调用方收到 `Ok` 后，还要检查 `result['success']`。

```php
protected function onException(\Throwable $throwable): void
{
    error_log($throwable->getMessage());
    $this->response(['success' => false, 'error' => '处理失败']);
}
```

## 配置参考

在 `attachServer()` 前完成配置，并且只挂载一次。没有设置 Driver 时，挂载会抛出 `LogicException`。挂载时会确定进程数量和各 worker 的 Socket 路径。修改配置后重启服务使其生效。

所有 worker 和 Watchdog 都挂载成功后，才能获取进程注册表和调用客户端。若挂载中途失败，部分进程可能已添加到 Swoole Server。此时应终止本次启动，修复问题后重新启动服务。

| 配置方法 | 默认值 | 用途 |
| --- | --- | --- |
| `setDriver()` | 需设置 | 传入一个 `AbstractDriver` 子类实例。 |
| `setWorkerNum()` | `3` | 同步 worker 数量，允许 1～256。额外的 Watchdog 不计入这个数量。 |
| `setMaxExecuteNum()` | `0` | 每个 worker 最多执行多少次任务。0 表示不限制，正整数可用于定期回收进程。 |
| `setWatchdogInterval()` | `50` | Watchdog 扫描间隔，单位为**毫秒**，范围为 1～2147483647。影响过期预约回收和超时强杀。客户端重试间隔最长为 50ms，投递预算为 500ms，这两项不随该配置变化。 |
| `setServerName()` | `EasySwoole` | 用于进程名和 Socket 文件名，只允许非空 ASCII 字母和数字。同一 Socket 目录内同时运行的实例名称必须唯一。 |
| `setTempDir()` | `sys_get_temp_dir()` | 存放 Unix Socket 的目录。确保运行服务的用户能在其中创建文件。 |
| `setOnWorkerStart()` | `null` | 每个同步 worker 启动后、创建监听 Socket 前执行一次。 |

**定期回收。** 例如 `$config->setMaxExecuteNum(1000)` 表示每个 worker 在执行第 1000 笔任务后尝试回复并关闭连接，随后直接退出，不再标为空闲。只有进入 Driver 的任务才计数，排队过期的请求不计数。新 worker 从零开始计数。

### Socket 路径与多实例部署

每个 worker 使用固定路径 `<tempDir>/SyncInvoker.<serverName>.<worker编号>.sock`，编号从 `0` 开始。例如，目录为 `/tmp`、服务名为 `Demo` 时，第一个 worker 监听 `/tmp/SyncInvoker.Demo.0.sock`。

- **同一服务重启**时，Process 组件会在绑定前清理原路径上残留的 Socket。worker 被强杀后重新拉起时也会复用该路径。普通文件或符号链接占用该路径时，worker 会拒绝启动。
- **多个实例同时运行**时，请分别设置不同的 `serverName`（例如 `Orders` 和 `Reports`），或使用不同的 `tempDir`。在不区分大小写的文件系统上，服务名也不要仅靠大小写区分。如果目录和名称都相同，后启动的实例可能覆盖仍在使用的 Socket，导致请求发给错误的 worker。新旧实例并行部署时也要遵守这一点。
- **从随机后缀版本升级**时，新版本只处理自己的固定路径。旧版残留的 Socket 文件需要在确认对应进程已退出后另行清理。

### 初始化连接

在同步 worker 里创建该进程独享的 SDK 或数据库连接，避免在父进程打开连接再通过 fork 继承。可以把下面的代码放到入门示例的 `attachServer()` 之前。

```php
$config->setOnWorkerStart(static function (\EasySwoole\SyncInvoker\Process\Worker $worker): void {
    $index = $worker->getConfig()->getArg()['workerIndex'];
    error_log("同步 worker {$index} 启动");
    // 在这里初始化当前进程独享的连接。
});
```

`Worker::getArg()` 已移除。启动回调通过 `$worker->getConfig()->getArg()` 读取进程参数，其中 `workerIndex` 是从 0 开始的编号，`config` 是当前 SyncInvoker 的配置对象。需要操作原生 `Swoole\Process` 时，使用 `$worker->getSwooleProcess()`。

## 常见问题

### 如何看哪些 worker 在忙

```php
$workers = $invoker->workerInfo();
// [
//     ['isAvailable' => 1, 'pId' => 12345],
//     ['isAvailable' => 0, 'pId' => 12346],
// ]
```

`pId` 是进程 ID。`isAvailable` 为 `1` 表示空闲，`0` 表示已被预约、正在处理请求或正在退出。这个列表是已登记同步 worker 的状态快照，不包含 Watchdog。列表下标不能当作 worker 编号，空闲状态也不能保证下一次请求无需排队。

### 如何查看进程心跳和重启次数

```php
$processes = $invoker->getProcessRegistry();
$worker = $processes?->getProcessInfo('worker/0');
$watchdog = $processes?->getProcessInfo('watchdog');
```

挂载前 `getProcessRegistry()` 返回 `null`。挂载后，按 `worker/0`、`worker/1` 等编号或 `watchdog` 查询。进程首次登记前，`getProcessInfo()` 返回 `null`。登记后可查看 `pid`、最近心跳时间 `lastHeartbeatAt` 和正常退出时间 `shutdownAt`。同一次服务运行中，`generation` 从 1 开始，每次重新拉起该进程时加 1。

同步阻塞的业务代码可能延迟心跳。判断 worker 是否空闲请查看 `workerInfo()`。

### 为什么收到 TransportError

先查看 `$reply->msg`，再对照服务日志和 `workerInfo()` 排查。

- 出现 `Call canceled before delivery` 时，检查调用方是否在投递前取消了协程。
- 连接失败时，检查服务是否已经挂载、Socket 路径长度、目录权限及对应的监听文件是否仍然存在。
- 发送或接收中断时，检查进程是否异常退出、被 Watchdog 终止或达到回收次数。
- 编码或解码失败时，检查参数和结果能否序列化，相关类能否在两端加载。

### 大请求有大小限制吗

库不提供额外的包大小上限配置。请求和响应都用 4 字节无符号整数记录包体长度，最大可表示 4 GiB 减 1 字节。实际传输还受 PHP 内存和调用预算限制。

请求头由 4 字节包体长度和 8 字节预约 ID 组成，响应头只有 4 字节包体长度。即使总预算很长，请求也需要在预约后的 500ms 内传完。投递超时且总预算尚未用完时，客户端通常收到 `TransportError`。大参数建议改为传递 ID 或文件路径。

## 源码与测试

可以沿着一次请求的顺序阅读源码。

| 关注点 | 入口 |
| --- | --- |
| 配置与挂载 | [Config](src/Config.php)、[SyncInvoker](src/SyncInvoker.php) |
| 客户端调用与超时 | [Client](src/Client/Client.php)、[Deadline](src/Support/Deadline.php) |
| 消息编码与传输 | [Protocol](src/Protocol/Protocol.php)、[UnixClient](src/Transport/UnixClient.php)、[PacketReader](src/Transport/PacketReader.php) |
| 执行与回复 | [Worker](src/Process/Worker.php)、[AbstractDriver](src/Driver/AbstractDriver.php) |
| 进程池与空闲选择 | [WorkerRegistry](src/Process/WorkerRegistry.php) |
| 预约、执行状态和超时监管 | [WorkerSlot](src/Process/WorkerSlot.php)、[Watchdog](src/Process/Watchdog.php) |

在本仓库根目录运行测试。串行执行和排队过期见 [WorkerQueueTest](tests/Integration/WorkerQueueTest.php)，多进程接单、进程回收和 Watchdog 超时处理见 [WorkerLifeTest](tests/Integration/WorkerLifeTest.php)。

```bash
composer install
composer test
```
