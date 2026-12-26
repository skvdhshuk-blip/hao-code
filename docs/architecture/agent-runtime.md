# Agent runtime 领域划分

这份文档约束 `app/Services/Agent` 与 `app/Services/Compact` 的职责边界。
它参考 weaveforge 的 `crates/agent` / `crates/server-agent` 分层：运行时只懂
turn、tool、context 和 event；宿主组合、持久化和产品策略留在外层。

## 1. 分层

```mermaid
flowchart LR
  SDK["app/Sdk<br/>组合根 / 公共 API"] --> Runtime["AgentLoop / AgentTurnLoop<br/>宿主策略与工具执行"]
  Runtime --> Core["hao-agent-core<br/>TurnLoop / Inbox"]
  Runtime --> Query["QueryEngine / StreamingClient"]
  Query --> AI["hao-ai<br/>模型协议 / 流式事件 / 用量"]
  Standalone["HaoAgent Core Agent<br/>独立 PHP 应用"] --> Core
  Standalone -. "可选 HaoAiModel" .-> AI
  Runtime --> Contracts["app/Contracts<br/>Tool / RunTerminationReason"]
  Runtime --> Services["Settings / Session / Run / Cost / Hooks / Telemetry"]
  Runtime --> Tools["app/Tools<br/>built-in tools"]
  Runtime -. "禁止" .-> SDK
```

- **`sk-wang/hao-agent-core`** 只依赖 PHP。`HaoAgent\Core\Agent` 和 SDK
  共用 `HaoAgent\Core\Loop\TurnLoop`。独立应用可以实现 `ModelInterface`，
  也可以通过 `Bridge\HaoAiModel` 使用 `hao-ai`。
  独立内核的 JSON 快照只保存已结算的对话与待处理消息。SDK 的审批、工具
  执行记录和沙箱租约继续由宿主管理，两种恢复入口不能混用。
- **`sk-wang/hao-ai`** 负责模型请求、流式协议、工具参数解析和用量统计。
  SDK 通过 `StreamingClient` 选择适配器，保留自己的凭据池和运行时设置。
- **`app/Services/Agent`**：一次 agent run 的运行时。它可以依赖 Settings、
  Session、Run、Cost、Hooks、Telemetry、ToolRegistry，但不能读取
  `SdkRuntime` 全局容器，也不能调用 `HaoCode` facade。
- **`app/Sdk`**：组合根。读取 `HaoCodeConfig`，创建 `AgentRunContext`，
  装配 `AgentLoop`，把 `AgentRunOutcome` 翻译成 `QueryResult` / `Message`。
  只有这里知道公共 API。
- **`app/Services/Run`**：durable execution 的存储契约（journal、lease、
  checkpoint、idempotency）。Agent 只通过接口调用它。
- **`app/Services/Compact`**：上下文压缩。它消费 `MessageHistory`，不拥有
  agent loop，也不决定何时开始一轮 run。
- **`app/Tools`**：工具实现。工具只通过 `ToolUseContext` 访问 run 资源。

## 2. 目录形态

```text
app/Services/Agent/
├── AgentLoop.php                 # run 生命周期 / 控制面
├── AgentLoopBuilder.php          # 组合根（SDK 侧调用）
├── Runtime/
│   ├── AgentTurnLoop.php         # 将 SDK 请求、答复和工具回调交给 TurnLoop
│   ├── AgentTurnState.php        # 单次运行的重试计数与工具资源
│   ├── AgentRunSnapshots.php     # snapshot / checkpoint / metrics
│   ├── AgentLoopToolProjection.php
│   └── RevealedTools.php
├── Execution/
│   ├── ToolInvocationPipeline.php
│   ├── ToolRunRecorder.php
│   └── AbortedToolResults.php
├── Background/
│   ├── BackgroundAgentCapacity.php
│   └── BackgroundAgentStateMutator.php
├── ToolOrchestrator.php          # tool 批次 / review 门面
├── StreamingToolExecutor.php     # 流式 early execution 门面
├── QueryEngine.php / ContextBuilder.php / MessageHistory.php
└── ...
```

The root still holds the aggregate classes; domain aspects live in the
subdirectory that names the responsibility. A trait is used when it shares the
aggregate's mutable state; an independent piece of state becomes a class.

## 3. Agent 内部职责

| 模块 | 拥有 | 不拥有 |
|---|---|---|
| `AgentLoop` | run 生命周期、公开控制面、一次 run 的入口/出口、metrics 门面 | 单轮 ReAct 细节、tool 执行细节、snapshot 编码 |
| `HaoAgent\Core\Loop\TurnLoop` | 轮次计数、取消、重试、答复与工具分支、消息投递时机 | SDK 配置、权限、会话存储 |
| `AgentTurnLoop` | 模型请求、流式收集、答复校验、工具批次调度、重试与压缩策略 | 通用轮次循环、公共 API |
| `AgentTurnState` | 一次运行的重试计数、当前提示与工具执行器、每次请求后的资源释放 | 跨运行持久化 |
| `AgentRunSnapshots` | run snapshot / checkpoint 的构建与恢复、token/cost 计数 | tool 执行、prompt 组装 |
| `AgentLoopToolProjection` | 本轮向模型暴露哪些工具（skill scope、deferred reveal、submit tool） | 工具执行、权限判定 |
| `AgentRunContext` | 一次 run 的不可变配置与共享资源 | 可变的 loop 状态 |
| `ToolOrchestrator` | tool 批次、并行/顺序、human review 编排 | 单次工具调用的细节 |
| `ToolInvocationPipeline` | 单次 tool 的校验、hook、权限、执行、结果后处理 | 批次调度、durable 结算 |
| `ToolRunRecorder` | run journal、durable claim/finish、tool span 生命周期 | 工具业务逻辑 |
| `StreamingToolExecutor` | 流式期间的 early execution 与结果收集门面 | 工具协议、权限策略 |
| `AbortedToolResults` | 中止/超时结果的统一形状 | 调度 |
| `BackgroundAgentManager` | 后台 agent 的启动、状态、容量、回收门面 | agent loop 内部 |
| `ContextCompactor` | 压缩决策、summary、preserved bands、history 重写 | 何时调用模型（由 loop 决定） |

### 当前形态

`AgentLoop::runOutcome()` 和审批恢复后的 `resumeInterruptOutcome()`
都通过 `runInternal()` 进入同一个 `TurnLoop`。审批中断时由 SDK 保存检查点，
恢复时先把已审批的工具结果写入历史，再继续请求模型。内核不保存第二份会话。

`AgentTurnLoop`、`AgentRunSnapshots`、`ToolInvocationPipeline`、
`ToolRunRecorder`、`AbortedToolResults`、`BackgroundAgentCapacity`、
`BackgroundAgentStateMutator`、`BasicCompactionSummary`、
`PreservedCompactionBands` 目前仍以 trait 形式挂在聚合类上，但每个文件只承担
一个领域角色，不再按行数拆分。它们与聚合类共享同一份可变状态，所以优先保持
trait；当依赖可以显式传参、状态可以抽成 value object 时，再机械地提升为独立
类，不改变外部 API。

### 模型事件与用量

```mermaid
flowchart LR
  Adapter["模型协议适配器"] --> Parser["HaoAi StreamProcessor"]
  Parser --> Event["ModelEvent"]
  Event --> Client["HaoAi Client"]
  Client --> Bridge["HaoAiModel"]
  Bridge --> Core["独立 Agent 的每轮消息与本次用量"]
  Event --> SDK["SDK StreamProcessor"]
  SDK --> Callback["文本、思考与工具回调"]
  Parser --> Usage["HaoAi Usage"]
  Usage --> Journal["运行记录和追踪"]
  Usage --> Cost["CostTracker"]
```

工具参数收齐时按内容块编号发出一次事件。工具完成顺序可以与模型声明的顺序不同。
SDK 保留编号，由 `StreamingToolExecutor` 判断是否允许提前执行。独立内核收到
完整回复后再调用工具。`hao-ai` v0.1.0 仍使用原有的三个回调，兼容处理集中在
SDK 的 `StreamProcessor`。

输入计费使用 `inputTokens`，上下文占用使用 `contextInputTokens`。恢复会话后
每次调用只计入新请求，历史消息保留原有用量。

### 命名规则

- 一个文件只承担一个领域角色。文件名使用领域名（`AgentTurnLoop`、
  `ToolInvocationPipeline`），不要用 `*Concern` 掩盖职责。
- `*Concern` 不是禁止词，但它不能是“为了把文件压到 500 行”的容器。
  新增行为优先提取成协作者类；只有真正横切同一对象状态的正交方面才用
  trait。
- 一个类最多 4 个 direct traits，class + transitively used traits 最多
  1600 行；单个文件最多 800 行。这些是边界护栏，不是拆分目标。

## 4. 依赖方向

允许：

```
Sdk -> Agent -> {Contracts, Tools, Settings, Session, Run, Cost, Hooks, Telemetry}
Agent -> Compact -> Agent(MessageHistory/QueryEngine)
```

禁止：

```
{Services, Tools} -> {Sdk\HaoCode, SdkRuntime, app(), config(), storage_path()}
{Tools, Services/Run} -> AgentLoop
Services/Agent -> 具体模型协议适配器
```

`composer run quality:dependency-direction` 解析 PHP 命名空间和别名后检查上述依赖。
工具通过 `ToolUseContext` 访问本次运行的资源，需要创建子任务时注入
`AgentLoopFactory`。模型请求通过 `LlmProvider` 发出，由 `StreamingClient` 选择协议。

## 5. 变更检查清单

1. 新行为先问“它属于 turn、tool、snapshot、context、host 中的哪一个”，
   再决定放在哪个模块。
2. 不要为了行数把方法搬进新的 `*Concern`；先判断它是否是一个独立协作者。
3. 修改 `app/Services/Agent` 的公共方法后，跑定向 PHPUnit；修改
   `app/Sdk` 的公开 API 后，跑 `php scripts/sdk-bc-check.php --verify`。
4. 运行 `composer run quality:file-size`、`quality:dependency-direction`、
   `quality:aggregate-size`；全量行为用 `composer test`。

## Steer and queue

A host can hand a running turn more user text through `RunSteer`. It implements
the core `Inbox` contract. Both the SDK and the standalone agent use
`QueuesMessages` to hold pending input and `TurnLoop` to deliver it.

- `steer` stops the current model stream. The partial reply is not replayed.
- `queue` does not interrupt. It is read only when the model would otherwise stop.
- Both become their own user message at a safe point: before the next model call, after a tool batch is recorded, or after a text reply.
- Text is never inserted between a tool call and its tool result. Tool notices still use `TurnInjectionQueue` and stay on the tool-result message.

