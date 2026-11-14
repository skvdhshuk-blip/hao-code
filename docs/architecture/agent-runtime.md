# Agent runtime 领域划分

这份文档约束 `app/Services/Agent` 与 `app/Services/Compact` 的职责边界。
它参考 weaveforge 的 `crates/agent` / `crates/server-agent` 分层：运行时只懂
turn、tool、context 和 event；宿主组合、持久化和产品策略留在外层。

## 1. 分层

```mermaid
flowchart LR
  SDK["app/Sdk<br/>组合根 / 公共 API"] --> Runtime["AgentRuntime<br/>loop / turn / context / tool execution"]
  Runtime --> Contracts["app/Contracts<br/>Tool / RunTerminationReason"]
  Runtime --> Services["Settings / Session / Run / Cost / Hooks / Telemetry"]
  Runtime --> Tools["app/Tools<br/>built-in tools"]
  Runtime -. "禁止" .-> SDK
```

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
│   ├── AgentTurnLoop.php         # 单轮 ReAct/turn 引擎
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
| `AgentTurnLoop` | 一轮模型请求、流式收集、工具批次调度、turn 级重试/压缩边界 | durable 存储、公共 API |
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

`AgentTurnLoop`、`AgentRunSnapshots`、`ToolInvocationPipeline`、
`ToolRunRecorder`、`AbortedToolResults`、`BackgroundAgentCapacity`、
`BackgroundAgentStateMutator`、`BasicCompactionSummary`、
`PreservedCompactionBands` 目前仍以 trait 形式挂在聚合类上，但每个文件只承担
一个领域角色，不再按行数拆分。它们与聚合类共享同一份可变状态，所以优先保持
trait；当依赖可以显式传参、状态可以抽成 value object 时，再机械地提升为独立
类，不改变外部 API。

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
Agent -> Sdk\HaoCode
Agent -> SdkRuntime
Tools -> AgentLoop
Services/Run -> AgentLoop
```

`scripts/runtime-dependency-check.php` 负责检查前两条；tool 实现通过
`ToolUseContext` 反向访问 run 资源，不能直接依赖 loop。

## 5. 变更检查清单

1. 新行为先问“它属于 turn、tool、snapshot、context、host 中的哪一个”，
   再决定放在哪个模块。
2. 不要为了行数把方法搬进新的 `*Concern`；先判断它是否是一个独立协作者。
3. 修改 `app/Services/Agent` 的公共方法后，跑定向 PHPUnit；修改
   `app/Sdk` 的公开 API 后，跑 `php scripts/sdk-bc-check.php --verify`。
4. 运行 `composer run quality:file-size`、`quality:dependency-direction`、
   `quality:aggregate-size`；全量行为用 `composer test`。

## Steer and queue

A host can hand a running turn more user text through `RunSteer`.

- `steer` stops the current model stream. The partial reply is not replayed.
- `queue` does not interrupt. It is read only when the model would otherwise stop.
- Both become their own user message at a safe point: before the next model call, after a tool batch is recorded, or after a text reply.
- Text is never inserted between a tool call and its tool result. Tool notices still use `TurnInjectionQueue` and stay on the tool-result message.

