# Drivers

A driver is the mechanism that detects outgoing LLM calls and fires the internal Glint events. Set one or more drivers via `GLINT_DRIVERS` (comma-separated).

## Available drivers

| Driver | Package | Status |
|--------|---------|--------|
| `http` | *(built-in)* | ✅ Ready |
| `prism` | `echolabsdev/prism` | ✅ Ready |
| `neuron-ai` | `useiconic/neuron-ai` | ✅ Ready |
| `laravel-ai` | `laravel/ai` | ✅ Ready |

---

## `http` — Laravel HTTP client

Hooks into Laravel's HTTP client events (`RequestSending`, `ResponseReceived`). LLM calls that use Laravel's HTTP client are captured, including custom integrations built on the `Http` facade.

Use this when your application sends LLM requests through Laravel's `Http` facade/client, or through a package that internally uses Laravel's HTTP client.

This driver does not see HTTP traffic sent through unrelated clients such as raw Guzzle clients, PSR-18 clients, cURL, or official SDKs that bring their own transport layer. For those paths, use a native Glint driver when one exists, or wrap the call with [manual tracing](manual-tracing.md).

```env
GLINT_DRIVERS=http
```

Known LLM hosts are configured in `config/glint.php`. Glint only records calls to these hosts, ignoring all other outgoing HTTP requests:

```php
'llm_hosts' => [
    'api.openai.com'                      => 'openai',
    'api.anthropic.com'                   => 'anthropic',
    'generativelanguage.googleapis.com'   => 'gemini',
    'api.groq.com'                        => 'groq',
    'api.mistral.ai'                      => 'mistral',
    'openrouter.ai'                       => 'openrouter',
    'localhost:11434'                     => 'ollama',
    '127.0.0.1:11434'                    => 'ollama',
],
```

To add a custom host (e.g. a proxy or a self-hosted model):

```php
// config/glint.php
'llm_hosts' => [
    ...
    'my-llm-proxy.internal' => 'openai',
],
```

---

## `prism` — Prism SDK driver

Wraps Prism's provider manager at the SDK layer. Captures structured message arrays, token counts, request options, completion text, and errors without parsing raw HTTP bodies.

Requires `echolabsdev/prism` to be installed.

```env
GLINT_DRIVERS=prism
```

---

## Running multiple drivers

You can run multiple drivers simultaneously. For example, if your app uses both Prism and raw HTTP calls:

```env
GLINT_DRIVERS=http,prism
```

---

## `laravel-ai` — Laravel AI driver

Listens to `laravel/ai`'s agent, tool, and failover events. Captures agent settings, provider options, instructions, conversation messages, attachment descriptors, tool definitions, structured-output schema, token breakdowns, step outputs, citations, structured responses, approvals, and tool spans. It records the actual response provider and model after failover. Raw provider response bodies require `GLINT_STORE_AI_RAW_RESPONSES=true` and `GLINT_STORE_BODIES=true`.

Requires `laravel/ai`.

```env
GLINT_DRIVERS=laravel-ai
```

Provider names come from the provider's reported name when available. Tool calls are captured as `ToolCall` spans linked to their parent generation. Step data is stored under `metadata.laravel_ai.steps`; Laravel AI does not expose each step's input or latency through these events. Attachments are recorded as descriptors; base64 payloads are represented by a hash and size. Embedding, reranking, image, audio, and transcription operations are not yet captured by this agent driver.

---

## `neuron-ai` — NeuronAI driver

Registers a global observer with NeuronAI's `EventBus`. Standard NeuronAI agents that emit observability events are traced without changes to the agent code.

Captures inference start/stop, tool calls, RAG retrieval, and errors. Token counts are taken directly from the response `Usage` object.

Requires `useiconic/neuron-ai` to be installed.

```env
GLINT_DRIVERS=neuron-ai
```

Provider name and model are resolved via reflection on the agent's internal provider object (e.g. `OpenAI` → `openai`).

---

## Unsupported SDKs and custom clients

Glint ships native drivers for Laravel HTTP client, Prism, Laravel AI, and NeuronAI. Calls made through other transports are not automatically captured unless the SDK itself uses Laravel's HTTP client.

Common examples that may need manual tracing or a future native driver:

- official provider SDKs that use their own PSR/Guzzle transport;
- direct Guzzle or PSR-18 clients;
- custom cURL integrations;
- streaming clients where token usage is only known after the final stream event.

For these cases, use `Glint::trace()` / `Glint::generation()` around the call so the dashboard still receives tokens, cost, latency, and error status. See [Manual Tracing](manual-tracing.md).
