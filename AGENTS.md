# AGENTS.md — hao-code

## 1. 项目定位

`sk-wang/hao-code` 是无框架 PHP Agent SDK。PHP、Symfony、PHPUnit 版本以 `composer.json` 为准，`policies/laravel-dev.yml` 只是一份策略示例。通用轮次循环归 `hao-agent-core`，模型协议归 `hao-ai`，本仓负责 SDK、配置、工具、审批和持久化。

## 2. 命令

| 目的 | 命令 |
| --- | --- |
| 安装、定向验证 | `composer install`、`./vendor/bin/phpunit tests/Unit/RunSpecTest.php` |
| 语法、依赖方向 | `composer run lint`、`composer run quality:dependency-direction` |
| 全量离线检查、场景验证 | `composer test`、`php scripts/eval-agent.php` |
| 修改 SDK 构造函数、公开方法或 readonly 属性后 | `php scripts/sdk-bc-check.php --verify` |
| 发布前或改动锁文件后 | `composer validate --strict`、`composer test`、`composer audit --format=plain` |

## 3. 修改入口

- `app/Sdk/` 的 `HaoCode` 和 `Conversation` 直接传递 `HaoCodeConfig`。`Runner` 在 `RunSpec` 合并 `Agent` 和 `RunOptions`。新增配置要在 `RunSpecTest` 用非默认值检查转换，未传入的选项沿用设置。
- `app/Support/Runtime/SdkRuntime.php` 装配容器和 `config/haocode.php` 默认值。内置工具实现在 `app/Tools/`，统一在 `app/Sdk/Sandbox/SandboxToolPolicy.php` 声明。仅宿主工具须经专门设计才能在沙箱开放，Bash 需 `full` 模式。
- `app/Services/Agent/AgentLoop.php` 管理运行生命周期。按[运行时职责](docs/architecture/agent-runtime.md)划分协作者，避免按行数拆 `*Concern`。[依赖方向](docs/architecture/runtime-dependencies.md)由 `composer test` 检查。
- `app/Services/Api/StreamingClient` 负责协议分发。支持的类型和预设见 [SDK 配置](docs/SDK.md#api-connection)。`streamMessages()` 保持 Anthropic 形状，供应商报文留在适配层。

## 4. 接口契约

- `@api` 遵循[兼容策略](docs/sdk-bc-policy.md)。删除、改签名、改 readonly 类型属于破坏性变更。确认新增兼容接口后用 `php scripts/sdk-bc-check.php --write` 生成并提交快照，禁止手改。公开行为变化同步 `README.md`、`docs/SDK.md`、`examples/sdk-suite/`。
- 自定义工具继承 `SdkTool`，默认按可写工具处理。纯查询须显式让 `isReadOnly(array $input)` 返回 `true`。Skill 在提示里只列描述，调用 `SkillTool` 时再读 `SKILL.md`，相对路径按 `${HAOCODE_SKILL_DIR}` 解析。

## 5. 工作流

- 按边界改动和验证，依赖升级限必要范围。本地实验目录、其他人的改动不纳入提交和发布。账号和密钥只走环境变量，禁止写入代码、文档或提交记录。
- 更换源仓库时同步 `homepage`、`support.issues`、`support.source` 和锁文件校验值。保留 Composer 包名，不填 `version`。版本看 Git tag 和 Packagist。
- 发布时核对目标提交的 `composer.json`，创建带注释的 SemVer tag，用 `git sp` 推送分支和标签到 Packagist 实际抓取的源。用 `git ls-remote <remote> refs/tags/<tag> refs/tags/<tag>^{}` 核对标签及提交，再确认 Packagist 收录。版本冲突修复后发新补丁版本，勿重打旧标签。

## 6. 易错点

- `OpenAiChatProvider` 默认用 PHP 原生流读取 SSE，避免某些分块网关提前断流。更换传输方式前先覆盖该场景。改协议时跑 `tests/Provider` 的纯文本、工具调用、多轮工具、思考和失败样例。
- 真实 AgentRun 验证需配置 `AGENTRUN_ACCOUNT_ID`、`AGENTRUN_API_KEY`、`AGENTRUN_TEMPLATE_NAME` 后运行 `php scripts/agentrun-verify.php`。代码解释器示例使用 `/tmp/workspace`。
