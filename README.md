# Sync Invoker

把会阻塞的 PHP 方法交给独立进程执行，让 Swoole 的业务进程在等待结果时还能处理其他请求。

假设一个同步 SDK 需要 1 秒才能返回。把这段代码封装在 `Driver` 的 `slow()` 方法里，HTTP 请求的协程就能用一行代码调用它。

```php
$reply = $invoker->invoke(2.0)->slow();
```

当前协程会等待结果，其他协程可以继续运行。`2.0` 表示调用方愿意等 **2 秒**，排队时间也算在内。

[快速开始](#快速开始) · [读取结果](#读取结果) · [调用流程](#调用流程) · [超时与强杀](#超时与强杀) · [编写 Driver](#编写-driver) · [配置参考](#配置参考) · [常见问题](#常见问题)

## 快速开始

### 1. 安装

需要 PHP CLI 8.1+、Swoole 扩展 5.1+、Composer，以及支持 Unix Socket 和进程信号的操作系统。先确认命令行使用的 PHP 已加载 Swoole。

```bash
php -v
php --ri swoole
```

在自己的 PHP 项目中，进入项目根目录，用 Composer 安装 Sync Invoker。

```bash
composer require easyswoole/sync-invoker
```

如果你已经在本仓库的源码目录里，改用 `composer install` 即可。

> **`limitWorkerLife()` 仅在 `2.2.5` 之后的版本中提供。**可用 `composer show easyswoole/sync-invoker` 查看项目中安装的版本。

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

一次调用涉及三个角色。**业务进程**发出请求并等待结果，**同步 worker** 执行 Driver 方法，**Watchdog** 独立检查开启了超时强杀的任务。普通调用的请求和响应直接在前两个进程之间传输。

```mermaid
flowchart TD
    A["业务协程调用 plus(20, 22)"] --> B["客户端计算截止时间，查看 worker 状态"]
    B --> C{"有空闲 worker 吗？"}
    C -->|有| D["随机选择一个空闲 worker"]
    C -->|全部繁忙| E["随机选择一个繁忙 worker"]
    D --> F["连接所选 worker 的 Unix Socket 并发送请求"]
    E --> F
    F --> G["worker 处理完前一个连接，再接收本次请求"]
    G --> H{"开始执行前已过期？"}
    H -->|是| I["关闭连接，跳过业务方法"]
    H -->|否| J["调用 Driver 的 plus 方法"]
    J --> K{"还有时间，且响应写回成功？"}
    K -->|是| L["客户端解码并返回调用结果"]
    K -->|否| M["丢弃响应，结束本次处理"]
```

- **选 worker。** 同步 worker 监听成功后把进程 ID 和空闲状态写入共享表。只有 worker 修改自己的空闲状态。多个客户端可能同时选中同一个空闲 worker。如果所有 worker 都还没就绪或正在被终止，客户端会在剩余时间内等待。
- **排队。** Unix Socket 是同一台机器上两个进程通信的通道。每个 worker 有自己的监听队列。客户端连接成功时，worker 可能还在执行上一个任务。请求一旦分配，就不会因其他 worker 空闲而转移。
- **串行执行。** 同一个 worker 先完成当前任务、尝试回复并关闭连接，再调用 `accept()` 接收下一条连接。两个 worker 可以同时执行两个任务，单个 worker 同一时间只执行一个。

## 超时与强杀

### 超时从什么时候开始算

`invoke(float $timeout = 15.0)` 的参数单位是**秒**，支持小数。省略时默认 15 秒。请传大于 0 的有限数值，不能传 `null`。传入 0、负数、`INF` 或 `NAN` 会抛出 `InvalidArgumentException`。

客户端在调用具体业务方法时，用本机单调时钟算出截止时间 `expireTime`，自动随请求发送。等待 worker、编码、连接、发送、排队、执行和接收结果共用同一份时间预算。比如总预算为 500ms，排队和传输已花掉 350ms，执行和返回结果就只剩约 150ms。业务代码无需传入 `expireTime`。若本地序列化等同步操作长时间阻塞，客户端只能在操作返回后再次检查时间，实际等待可能更久。

| 超时时任务在哪里 | 普通调用（`/slow`） | 开启 `limitWorkerLife()`（`/limit`） |
| --- | --- | --- |
| 还在排队 | 轮到它时检查截止时间，过期就跳过 | 同样跳过，不会终止正在执行上一笔任务的 worker |
| 正在执行 Driver 或序列化结果 | 客户端停止等待，worker 继续执行 | 客户端停止等待，Watchdog 扫描到仍在执行的过期任务时终止该 worker |
| 已经开始写回响应 | 回写失败时丢弃响应 | 登记已清除，不再强杀 |

**收到 `Timeout` 不能证明任务没有执行。** 例如，订单已经写入数据库，客户端却没能及时收到响应。强杀也无法撤销已经发生的写入。涉及扣款、发消息或写文件时，重试前应先查业务状态，或使用同一个业务唯一键去重。

### Watchdog 如何避免误杀

以示例的 `/limit` 为例，下面展示 `slow()` 一直执行到 Watchdog 发现超时的情况。

```mermaid
sequenceDiagram
    participant C as 业务协程
    participant W as 同步 worker
    participant R as 共享任务表
    participant D as Watchdog
    C->>W: 投递 slow，预算 200ms
    W->>R: 登记任务 ID 和截止时间
    Note over W: 执行 slow
    Note over C: 约 200ms 后返回 Timeout，关闭连接
    D->>R: 扫描过期任务，核对 ID 并尝试标记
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
- 只有启用 `limitWorkerLife()` 的任务才登记。每个 worker 复用两个原子整数保存任务 ID 和截止时间。执行结束或异常时清理，强杀后由替代进程启动时重置。若任务在下一次扫描之前已结束并清除了登记，worker 可以继续服务。
- 调用方进程意外退出也不会中断 Watchdog 的检查。断开连接不会立即取消已投递的请求，排队请求只要轮到执行时还没过期，就仍有可能执行。
- `SIGKILL` 会跳过 worker 内的 `finally`、析构函数和进程退出回调。仅对可以中断、能够承受进程重启的操作开启此选项。

`limitWorkerLife()` 返回一个新的客户端副本。下面两个调用各有自己的 2 秒预算，只有第二次开启强杀。

```php
$client = $invoker->invoke(2.0);
$normal = $client->plus(1, 2);
$limited = $client->limitWorkerLife()->slow();
```

### worker 退出时，后面排队的任务怎么办

假设 A 正在执行，B 已连接到同一个 worker，等待它接收连接。

| A 的情况 | A 的调用方 | 已排队的 B |
| --- | --- | --- |
| 普通调用超时，A 随后完成 | 收到 `Timeout` | worker 继续处理 B，若 B 已过期就跳过 |
| A 被 Watchdog 强杀 | 预算用尽后收到 `Timeout` | 连接断开，通常收到 `TransportError` |
| A 因 `pcntl_alarm()` 等原因导致进程异常退出 | 通常收到 `TransportError` | 连接断开，通常收到 `TransportError` |
| A 是达到 `maxExecuteNum` 的最后一笔任务 | worker 先尝试回复 A，成功送达时收到 `Ok` | worker 回收，B 通常收到 `TransportError` |

如果调用方先耗尽自己的预算，就会收到 `Timeout`。**新 worker 只接收新连接，旧队列不会转移，库不会自动重投。** 如果一个普通任务永久阻塞，该 worker 会一直繁忙。`maxExecuteNum` 只能在当前任务结束后触发回收。

## 编写 Driver

把示例里的 `sleep(1)` 替换为同步 SDK 调用时，注意以下几点。

1. 继承 `AbstractDriver`，把允许调用的业务方法声明为 `public`。如果自定义构造函数，记得调用 `parent::__construct()`，让基类登记可调用的方法。辅助方法可以用 `private` 或 `protected`。以 `__` 开头的方法和基类自己的方法不会对外开放。
2. 用 `$this->response($value)` 设置业务结果。只写 `return $value` 不会把值发给客户端。没有设置响应时，正常完成的调用得到 `Ok` 和 `null`。
3. 每个同步 worker 复用自己的 Driver。框架会清除内部的请求和响应引用，业务自己定义的属性会保留。把单次请求的数据放在局部变量里，跨进程共享的数据存入数据库、Redis 或共享表。
4. 参数和返回值要能用 PHP 的 `serialize()` 和 `unserialize()` 传输。优先传 ID、字符串和数组。不要传闭包、文件句柄或数据库连接。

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

在 `attachServer()` 前完成配置，并且只挂载一次。挂载时会确定进程数量、共享任务表大小和 Socket 路径。修改配置后重启服务使其生效。

| 配置方法 | 默认值 | 用途 |
| --- | --- | --- |
| `setDriver()` | 需设置 | 传入一个 `AbstractDriver` 子类实例。 |
| `setWorkerNum()` | `3` | 同步 worker 数量，允许 1～256。额外的 Watchdog 不计入这个数量。 |
| `setMaxExecuteNum()` | `0` | 每个 worker 最多执行多少次任务。0 表示不限制，正整数可用于定期回收进程。 |
| `setWatchdogInterval()` | `50` | Watchdog 扫描间隔，单位为**毫秒**，范围为 1～2147483647。 |
| `setServerName()` | `EasySwoole` | 区分同一目录下的多个 Invoker，只允许非空 ASCII 字母和数字。 |
| `setTempDir()` | `sys_get_temp_dir()` | 存放 Unix Socket 的目录。确保运行服务的用户能在其中创建文件。 |
| `setOnWorkerStart()` | `null` | 每个同步 worker 启动时、监听 Socket 前执行的回调。 |

**定期回收。** 例如 `$config->setMaxExecuteNum(1000)` 表示每个 worker 在执行第 1000 笔任务后尝试回复并关闭连接，随后直接退出，不再标为空闲。只有进入 Driver 的任务才计数，排队过期的请求不计数。新 worker 从零开始计数。

**多个实例。** Socket 文件名为 `SyncInvoker.<serverName>.<workerIndex>.sock`。同一目录下的两个实例可分别使用 `Orders` 和 `Reports`。名称重复会造成 Socket 路径冲突。在不区分大小写的文件系统上，名称还应有大小写以外的区别。

**初始化连接。** 在同步 worker 里创建该进程独享的 SDK 或数据库连接，避免在父进程打开连接再通过 fork 继承。可以把下面的代码放到入门示例的 `attachServer()` 之前。

```php
$config->setOnWorkerStart(static function (\EasySwoole\SyncInvoker\Process\Worker $worker): void {
    $index = $worker->getArg()['workerIndex'];
    error_log("同步 worker {$index} 启动");
    // 在这里初始化当前进程独享的连接。
});
```

## 常见问题

### 如何看哪些 worker 在忙

```php
$workers = $invoker->workerInfo();
// [
//     ['isAvailable' => 1, 'pId' => 12345],
//     ['isAvailable' => 0, 'pId' => 12346],
// ]
```

`pId` 是进程 ID。`isAvailable` 为 `1` 表示空闲，`0` 表示正在处理连接。这个列表是已登记同步 worker 的状态快照，不包含 Watchdog。列表下标不能当作 worker 编号，空闲状态也不能保证下一次请求无需排队。

### 为什么收到 TransportError

先查看 `$reply->msg`，再对照服务日志和 `workerInfo()` 排查。

- 连接失败时，检查 Socket 目录、写入权限、实例名称冲突，以及 worker 是否正在重启。
- 发送或接收中断时，检查进程是否异常退出、被 Watchdog 终止或达到回收次数。
- 编码或解码失败时，检查参数和结果能否序列化，相关类能否在两端加载。
- 若消息是 `limitWorkerLife requires a synchronous worker with asyncAccept=false`，说明 worker 无法启用超时强杀。标准挂载流程固定关闭异步接收。自定义 worker 若启用了异步接收，会在执行 Driver 前拒绝这类请求。

### 大请求有大小限制吗

库不提供额外的包大小上限配置。请求和响应都用 4 字节无符号整数记录包体长度，最大可表示 4 GiB 减 1 字节。实际传输还受 PHP 内存和调用预算限制。

worker 读完包体后才知道 `expireTime`。收包时连续 1 秒没有收到新数据，它会关闭连接并继续处理下一笔。持续有数据到达时，传输可以超过 1 秒。

## 源码与测试

可以沿着一次请求的顺序阅读源码。

| 关注点 | 入口 |
| --- | --- |
| 配置与挂载 | [Config](src/Config.php)、[SyncInvoker](src/SyncInvoker.php) |
| 投递与选择进程 | [Client](src/Client/Client.php)、[WorkerPool](src/Process/WorkerPool.php)、[Deadline](src/Support/Deadline.php) |
| 编解码与传输 | [Protocol](src/Protocol/Protocol.php)、[UnixClient](src/Transport/UnixClient.php)、[PacketReader](src/Transport/PacketReader.php) |
| 执行与回复 | [Worker](src/Process/Worker.php)、[AbstractDriver](src/Driver/AbstractDriver.php) |
| 任务登记与超时强杀 | [TaskRegistry](src/Process/TaskRegistry.php)、[Watchdog](src/Process/Watchdog.php) |

在本仓库根目录运行测试。串行执行和排队过期见 [WorkerQueueTest](tests/Integration/WorkerQueueTest.php)，调用方退出和 Watchdog 接管见 [WorkerLifeTest](tests/Integration/WorkerLifeTest.php)。

```bash
composer install
composer test
```
