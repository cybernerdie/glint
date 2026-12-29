# Changelog

All notable changes to `cybernerdie/glint` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Costs for Claude models on Amazon Bedrock. Bedrock model IDs, inference profiles, and their ARNs use the matching Anthropic price unless a `bedrock` price is set.

## [1.2.0] - 2026-11-08

### Added

- Light mode for the dashboard, with a theme toggle and consistent styling across dashboard, analytics, traces, and alerts.
- Generation detail sections for request messages and settings, token breakdowns, model steps, tool activity, responses, and diagnostics. Sections are collapsible and display only data recorded for that generation.
- Laravel AI recording for provider options, full input messages, attachment descriptors, available tools, structured-output schemas, tool approvals, per-step results, cache and reasoning tokens, citations, structured output, reasoning summaries, failover attempts, and provider error classes. Raw provider responses can be stored with an explicit opt-in setting.
- Optional cache-read and cache-write rates in pricing overrides.

### Changed

- Generation provider and model reflect response metadata when Laravel AI reports a different provider or model after failover.
- Unpriced provider/model combinations have an unknown per-generation cost instead of displaying an estimated $0.
- Alert rows open their edit page when clicked outside the action buttons.

### Fixed

- Laravel AI tool events now accept tool objects and create tool spans with arguments, results, and duration.
- Successful Laravel AI generations use the reported finish reason instead of always recording `stop`.
- Alert channel checkboxes and labels align consistently in the rule form.

## [1.1.0] - 2026-10-30

### Added

- Laravel AI prompt middleware records provider exceptions and terminal stream failures against the correct generation. Agents opt in through `HasMiddleware`.
- Alert delivery uses Laravel notifications, with typed alert channels and destination checks on the alert rule.
- Pricing entries for newly available models and updated provider rates.

### Changed

- HTTP request traces are created only when an LLM generation or span is recorded during the request. Ordinary routes, including health checks, no longer fill the traces table.
- Application HTTP response bodies are excluded from traces by default. Set `GLINT_STORE_HTTP_RESPONSES=true` to opt in.

### Fixed

- Failed Laravel AI calls now close their generations and traces with the provider error, including failures during stream iteration.
- Trace, span, and generation lifecycle handling now preserves parent context and avoids duplicate or incomplete records.
- Recording, redaction, and alert dispatch now resolve their collaborators through dependency injection and use typed configuration accessors consistently.

## [1.0.1] - 2026-08-06

### Fixed

- Prism driver: calls to `structured()`, `embeddings()`, `images()`, `moderation()`, `textToSpeech()`, `speechToText()`, and `stream()` on a traced provider no longer fail with `"X is not supported by TracingProvider"`. These are now correctly delegated to the wrapped provider, same as `text()`.
- Prism driver: `structured()` and `embeddings()` now fire `LlmCallStarted`, `LlmCallFinished`, and `LlmCallFailed` events, so calls using those action types are recorded in Glint with full trace, cost, and latency data.
- Prism driver: `TracingPrismManager::extend()` parameter type corrected from `callable` to `Closure` to match the real `PrismManager` signature, preventing a fatal declaration error on boot.
- Dashboard: version display in the sidebar no longer throws `OutOfBoundsException` when the package is not registered in Composer's installed manifest (e.g. during package development).

## [1.0.0] - 2026-08-02

Initial release as `cybernerdie/glint` (renamed from `cybernerdie/laravel-glint`).

### Added

- Auto-instrumentation for the Laravel HTTP client, Prism, Laravel AI, and Neuron AI
- Manual tracing API via the `Glint` facade: `trace()`, `span()`, and `generation()`
- Token and cost tracking with a published JSON pricing registry (OpenAI, Anthropic, Google, Groq, Mistral, Ollama)
- Dashboard at `/glint` — traces, generations, cost, latency, users, and alerts
- Alert rules for cost threshold, error rate, latency spike, and token spike; delivered via mail, Slack, or webhook
- `Glint::fake()` testing helper with assertion methods for generations and tool calls
- Optional Laravel Pulse card showing daily cost, request count, and error rate
- Artisan commands: `glint:install`, `glint:publish`, `glint:prune`, `glint:clear`, `glint:verify`, `glint:pricing`, `glint:recalc-aggregates`, `glint:dispatch-alerts`
- Sync and queue recording modes (`GLINT_MODE`)
- Privacy redaction for prompts, completions, and metadata before storage
- Laravel Octane compatibility

[Unreleased]: https://github.com/cybernerdie/glint/compare/v1.2.0...HEAD
[1.2.0]: https://github.com/cybernerdie/glint/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/cybernerdie/glint/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/cybernerdie/glint/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/cybernerdie/glint/releases/tag/v1.0.0
