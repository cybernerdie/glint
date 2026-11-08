<?php

declare(strict_types=1);

use Cybernerdie\Glint\Context\TraceContext;
use Cybernerdie\Glint\Events\LlmCallFailed;
use Cybernerdie\Glint\Events\LlmCallFinished;
use Cybernerdie\Glint\Events\LlmCallStarted;
use Cybernerdie\Glint\Events\LlmToolCalled;
use Cybernerdie\Glint\Instrumentation\LaravelAi\GlintPromptMiddleware;
use Cybernerdie\Glint\Instrumentation\LaravelAiInstrumentation;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\AgentPrompt;
use Laravel\Ai\AgentResponse;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Meta;
use Laravel\Ai\Prompts\AgentPrompt as MiddlewarePrompt;
use Laravel\Ai\Responses\Data\Meta as StreamMeta;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\Error as StreamError;
use Laravel\Ai\Usage;

it('isAvailable returns true when the AI stub class exists', function () {
    $instrumentation = new LaravelAiInstrumentation(new TraceContext);

    expect($instrumentation->isAvailable())->toBeTrue();
});

it('register attaches event listeners without throwing', function () {
    $instrumentation = new LaravelAiInstrumentation(new TraceContext);

    expect(fn () => $instrumentation->register())->not->toThrow(Throwable::class);
});

it('keeps invocation state in the current scoped listener', function (): void {
    Event::fake([LlmCallStarted::class, LlmCallFinished::class]);
    app(LaravelAiInstrumentation::class)->register();

    $prompt = new AgentPrompt(prompt: 'Hello', model: 'gpt-4o');
    Event::dispatch(new PromptingAgent('scoped-invocation', $prompt));
    Event::dispatch(new AgentPrompted(
        'scoped-invocation',
        $prompt,
        new AgentResponse(
            text: 'Answer',
            usage: new Usage(promptTokens: 10, completionTokens: 5),
            meta: new Meta,
        ),
    ));

    Event::assertDispatched(LlmCallStarted::class);
    Event::assertDispatched(LlmCallFinished::class);
});

it('onPrompting fires LlmCallStarted with resolved provider and model', function () {
    Event::fake();

    $context = new TraceContext;
    $context->openTrace('trace-xyz');

    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(
        prompt: 'Summarise this document',
        model: 'gpt-4o',
        agent: null,
        providerClass: 'OpenAiProvider',
    );

    $instrumentation->onPrompting(new PromptingAgent('inv-001', $prompt));

    Event::assertDispatched(LlmCallStarted::class, function (LlmCallStarted $e) {
        return $e->provider === 'openai'
            && $e->model === 'gpt-4o'
            && $e->traceId === 'trace-xyz'
            && $e->isStreaming === false;
    });
});

it('onPrompting sets isStreaming true for StreamingAgent events', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'Stream this', model: 'claude-3-5-sonnet');

    $instrumentation->onPrompting(new StreamingAgent('inv-002', $prompt));

    Event::assertDispatched(LlmCallStarted::class, function (LlmCallStarted $e) {
        return $e->isStreaming === true;
    });
});

it('onPrompting stores messages when store_bodies is true', function () {
    Event::fake();
    config()->set('glint.recording.store_bodies', true);

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'What is AI?', model: 'gpt-4o');

    $instrumentation->onPrompting(new PromptingAgent('inv-003', $prompt));

    Event::assertDispatched(LlmCallStarted::class, function (LlmCallStarted $e) {
        return $e->messages === [['role' => 'user', 'content' => 'What is AI?']];
    });
});

it('onPrompting uses unknown when model is null', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'Hello', model: null);

    $instrumentation->onPrompting(new PromptingAgent('inv-004', $prompt));

    Event::assertDispatched(LlmCallStarted::class, function (LlmCallStarted $e) {
        return $e->model === 'unknown';
    });
});

it('onPrompting sets agent class name as the generation name', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $agentStub = new class {};
    $prompt = new AgentPrompt(prompt: 'Hello', model: 'gpt-4o', agent: $agentStub);

    $instrumentation->onPrompting(new PromptingAgent('inv-005', $prompt));

    Event::assertDispatched(LlmCallStarted::class, function (LlmCallStarted $e) {
        return is_string($e->name);
    });
});

it('onAgentPrompted fires LlmCallFinished for a tracked invocation', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'Hello', model: 'gpt-4o', providerClass: 'OpenAiProvider');
    $instrumentation->onPrompting(new PromptingAgent('inv-010', $prompt));

    Event::assertDispatched(LlmCallStarted::class);

    $response = new AgentResponse(
        text: 'World',
        usage: new Usage(promptTokens: 12, completionTokens: 8),
        meta: new Meta(provider: 'openai', model: 'gpt-4o'),
    );

    $instrumentation->onAgentPrompted(new AgentPrompted('inv-010', $prompt, $response));

    Event::assertDispatched(LlmCallFinished::class, function (LlmCallFinished $e) {
        return $e->promptTokens === 12
            && $e->completionTokens === 8
            && $e->finishReason === 'unknown'
            && $e->completion === 'World';
    });
});

it('onAgentPrompted stores completion text when store_bodies is true', function () {
    Event::fake();
    config()->set('glint.recording.store_bodies', true);

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'Hello', model: 'gpt-4o');
    $instrumentation->onPrompting(new PromptingAgent('inv-011', $prompt));

    $response = new AgentResponse(
        text: 'Secret answer',
        usage: new Usage(promptTokens: 5, completionTokens: 3),
        meta: new Meta,
    );

    $instrumentation->onAgentPrompted(new AgentPrompted('inv-011', $prompt, $response));

    Event::assertDispatched(LlmCallFinished::class, function (LlmCallFinished $e) {
        return $e->completion === 'Secret answer';
    });
});

it('onAgentPrompted does nothing for untracked invocation IDs', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'Hello', model: 'gpt-4o');
    $response = new AgentResponse(text: 'Hi', usage: new Usage, meta: new Meta);

    $instrumentation->onAgentPrompted(new AgentPrompted('inv-unknown', $prompt, $response));

    Event::assertNotDispatched(LlmCallFinished::class);
});

it('records the actual exception for the matching Laravel AI prompt', function () {
    Event::fake();

    $instrumentation = new LaravelAiInstrumentation(new TraceContext);
    $middleware = new GlintPromptMiddleware($instrumentation);
    $prompt = new MiddlewarePrompt(prompt: 'Hello', model: 'gpt-4o');
    $otherPrompt = new MiddlewarePrompt(prompt: 'Other', model: 'gpt-4o');
    $error = new RuntimeException('Provider rejected request');

    $instrumentation->onPrompting(new PromptingAgent('invocation', $prompt));
    $instrumentation->onPrompting(new PromptingAgent('other-invocation', $otherPrompt));

    expect(fn () => $middleware->handle($prompt, fn () => throw $error))->toThrow($error);

    Event::assertDispatchedTimes(LlmCallFailed::class, 1);
    Event::assertDispatched(LlmCallFailed::class, fn (LlmCallFailed $event) => $event->errorMessage === 'Provider rejected request'
        && $event->errorClass === RuntimeException::class);

    $instrumentation->onPromptFailed($prompt, $error);
    Event::assertDispatchedTimes(LlmCallFailed::class, 1);

    $instrumentation->onAgentPrompted(new AgentPrompted('other-invocation', $otherPrompt, new AgentResponse(
        text: 'Done',
        usage: new Usage,
        meta: new Meta,
    )));

    Event::assertDispatchedTimes(LlmCallFinished::class, 1);
});

it('records a streaming exception when the response is consumed', function () {
    Event::fake();

    $instrumentation = new LaravelAiInstrumentation(new TraceContext);
    $middleware = new GlintPromptMiddleware($instrumentation);
    $provider = new class
    {
        public function name(): string
        {
            return 'openai';
        }
    };
    $prompt = new MiddlewarePrompt(prompt: 'Stream', model: 'gpt-4o', providerClass: $provider);
    $exception = new RuntimeException('Stream disconnected');
    $response = new StreamableAgentResponse('stream-invocation', function () use ($instrumentation, $prompt, $exception) {
        $instrumentation->onPrompting(new StreamingAgent('stream-invocation', $prompt));

        yield 'first chunk';

        throw $exception;
    }, new StreamMeta('openai', 'gpt-4o'));

    $wrapped = $middleware->handle($prompt, fn () => $response);

    expect($wrapped)->toBeInstanceOf(StreamableAgentResponse::class)
        ->and(fn () => iterator_to_array($wrapped))->toThrow($exception);

    Event::assertDispatchedTimes(LlmCallFailed::class, 1);
    Event::assertDispatched(LlmCallFailed::class, fn (LlmCallFailed $event) => $event->errorMessage === 'Stream disconnected');
});

it('marks a terminal Laravel AI stream error event as failed', function () {
    Event::fake();

    $instrumentation = new LaravelAiInstrumentation(new TraceContext);
    $middleware = new GlintPromptMiddleware($instrumentation);
    $provider = new class
    {
        public function name(): string
        {
            return 'openai';
        }
    };
    $prompt = new MiddlewarePrompt(prompt: 'Stream', model: 'gpt-4o', providerClass: $provider);
    $response = new StreamableAgentResponse('error-invocation', function () use ($instrumentation, $prompt) {
        $instrumentation->onPrompting(new StreamingAgent('error-invocation', $prompt));

        yield new StreamError('Provider refused stream', 'provider_error');
    }, new StreamMeta('openai', 'gpt-4o'));

    $wrapped = $middleware->handle($prompt, fn () => $response);
    iterator_to_array($wrapped);

    Event::assertDispatched(LlmCallFailed::class, fn (LlmCallFailed $event) => $event->errorMessage === 'Provider refused stream'
        && $event->errorClass === 'LaravelAiStreamError'
        && $event->metadata['stream_error_type'] === 'provider_error');
});

it('preserves successful stream events and provider metadata', function () {
    Event::fake();

    $instrumentation = new LaravelAiInstrumentation(new TraceContext);
    $middleware = new GlintPromptMiddleware($instrumentation);
    $prompt = new MiddlewarePrompt(prompt: 'Stream', model: 'gpt-4o');
    $response = new StreamableAgentResponse('successful-stream', function () {
        yield 'first chunk';
        yield 'second chunk';
    }, new StreamMeta('openai', 'gpt-4o'));

    $wrapped = $middleware->handle($prompt, fn () => $response);
    $events = iterator_to_array($wrapped);

    expect($events)->toBe(['first chunk', 'second chunk'])
        ->and($wrapped->meta->provider)->toBe('openai')
        ->and($wrapped->meta->model)->toBe('gpt-4o');

    Event::assertNotDispatched(LlmCallFailed::class);
});

it('onAgentPrompted works for AgentStreamed events', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'Stream', model: 'claude-3-5-sonnet');
    $instrumentation->onPrompting(new StreamingAgent('inv-012', $prompt));

    $response = new AgentResponse(
        text: 'Streamed text',
        usage: new Usage(promptTokens: 20, completionTokens: 10),
        meta: new Meta,
    );

    $instrumentation->onAgentPrompted(new AgentStreamed('inv-012', $prompt, $response));

    Event::assertDispatched(LlmCallFinished::class, function (LlmCallFinished $e) {
        return $e->promptTokens === 20 && $e->completionTokens === 10;
    });
});

it('onToolInvoked fires LlmToolCalled with correct tool name and duration', function () {
    Event::fake();

    $context = new TraceContext;
    $context->openTrace('trace-tool');
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'Use the tool', model: 'gpt-4o');
    $instrumentation->onPrompting(new PromptingAgent('inv-020', $prompt));

    $instrumentation->onInvokingTool(new InvokingTool(
        invocationId: 'inv-020',
        toolInvocationId: 'tool-001',
        agent: null,
        tool: 'search_web',
        arguments: ['query' => 'Laravel'],
    ));

    $instrumentation->onToolInvoked(new ToolInvoked(
        invocationId: 'inv-020',
        toolInvocationId: 'tool-001',
        agent: null,
        tool: 'search_web',
        arguments: ['query' => 'Laravel'],
        result: ['results' => ['Laravel docs']],
    ));

    Event::assertDispatched(LlmToolCalled::class, function (LlmToolCalled $e) {
        return $e->toolName === 'search_web'
            && $e->arguments === ['query' => 'Laravel']
            && $e->result === ['results' => ['Laravel docs']]
            && $e->durationMs >= 0;
    });
});

it('onToolInvoked does nothing for untracked tool invocation IDs', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $instrumentation->onToolInvoked(new ToolInvoked(
        invocationId: 'inv-999',
        toolInvocationId: 'tool-999',
        agent: null,
        tool: 'missing_tool',
        arguments: [],
        result: null,
    ));

    Event::assertNotDispatched(LlmToolCalled::class);
});

it('onToolInvoked uses spanId as traceId fallback when no trace context is open', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'No trace', model: 'gpt-4o');
    $instrumentation->onPrompting(new PromptingAgent('inv-030', $prompt));

    $instrumentation->onInvokingTool(new InvokingTool(
        invocationId: 'inv-030',
        toolInvocationId: 'tool-030',
        agent: null,
        tool: 'get_time',
        arguments: [],
    ));

    $instrumentation->onToolInvoked(new ToolInvoked(
        invocationId: 'inv-030',
        toolInvocationId: 'tool-030',
        agent: null,
        tool: 'get_time',
        arguments: [],
        result: '12:00',
    ));

    Event::assertDispatched(LlmToolCalled::class, function (LlmToolCalled $e) {
        return $e->toolName === 'get_time' && $e->traceId !== '';
    });
});

it('resolves FQCN provider strings correctly', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(
        prompt: 'Hello',
        model: 'claude-3-5-sonnet',
        providerClass: 'Laravel\\Ai\\Providers\\AnthropicProvider',
    );

    $instrumentation->onPrompting(new PromptingAgent('inv-fqcn', $prompt));

    Event::assertDispatched(LlmCallStarted::class, function (LlmCallStarted $e) {
        return $e->provider === 'anthropic';
    });
});

it('resolves plain lowercase provider strings correctly', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'Hello', model: 'gemini-pro', providerClass: 'gemini');

    $instrumentation->onPrompting(new PromptingAgent('inv-plain', $prompt));

    Event::assertDispatched(LlmCallStarted::class, function (LlmCallStarted $e) {
        return $e->provider === 'gemini';
    });
});

it('onPrompting sets messages to null when store_bodies is false', function () {
    Event::fake();
    config()->set('glint.recording.store_bodies', false);

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'What is AI?', model: 'gpt-4o');

    $instrumentation->onPrompting(new PromptingAgent('inv-nobody', $prompt));

    Event::assertDispatched(LlmCallStarted::class, function (LlmCallStarted $e) {
        return $e->messages === null;
    });
});

it('resolveAgentName returns class_basename for a string agent name', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(
        prompt: 'Hello',
        model: 'gpt-4o',
        agent: 'App\\Agents\\SummaryAgent',
    );

    $instrumentation->onPrompting(new PromptingAgent('inv-str-agent', $prompt));

    Event::assertDispatched(LlmCallStarted::class, function (LlmCallStarted $e) {
        return $e->name === 'SummaryAgent';
    });
});

it('uses unknown provider when provider hint is null', function () {
    Event::fake();

    $context = new TraceContext;
    $instrumentation = new LaravelAiInstrumentation($context);

    $prompt = new AgentPrompt(prompt: 'Hello', model: 'gpt-4o', providerClass: null);

    $instrumentation->onPrompting(new PromptingAgent('inv-null-prov', $prompt));

    Event::assertDispatched(LlmCallStarted::class, function (LlmCallStarted $e) {
        return $e->provider === 'unknown';
    });
});

it('captures agent settings, history, attachments, and tool definitions', function () {
    Event::fake();

    $agent = new class
    {
        public function instructions(): string
        {
            return 'Be concise';
        }

        public function messages(): array
        {
            return [['role' => 'assistant', 'content' => 'Earlier answer']];
        }

        public function temperature(): float
        {
            return 0.3;
        }

        public function maxTokens(): int
        {
            return 250;
        }

        public function topP(): float
        {
            return 0.8;
        }

        public function maxSteps(): int
        {
            return 4;
        }

        public function providerOptions(string $provider): array
        {
            return ['thinkingConfig' => ['thinkingLevel' => 'low']];
        }

        public function tools(): array
        {
            return [new class
            {
                public function name(): string
                {
                    return 'search_web';
                }
            }];
        }

        public function schema(object $schema): array
        {
            return ['answer' => $schema->string()->required()];
        }
    };

    $prompt = new class($agent) extends AgentPrompt
    {
        public array $attachments = [['name' => 'photo.png']];

        public function __construct(object $agent)
        {
            parent::__construct(prompt: 'Question', model: 'gemini-2.5-pro', agent: $agent, providerClass: 'gemini');
        }
    };

    (new LaravelAiInstrumentation(new TraceContext))->onPrompting(new PromptingAgent('rich-request', $prompt));

    Event::assertDispatched(LlmCallStarted::class, fn (LlmCallStarted $event) => $event->temperature === 0.3
        && $event->maxTokens === 250
        && $event->topP === 0.8
        && $event->messages[0] === ['role' => 'system', 'content' => 'Be concise']
        && $event->messages[1] === ['role' => 'assistant', 'content' => 'Earlier answer']
        && $event->messages[2]['attachments'][0]['type'] === 'array'
        && $event->metadata['laravel_ai']['request_options']['provider_options']['thinkingConfig']['thinkingLevel'] === 'low'
        && $event->metadata['laravel_ai']['tools'][0]['name'] === 'search_web'
        && (class_exists(JsonSchemaTypeFactory::class)
            ? ($event->metadata['laravel_ai']['schema']['answer']['type'] ?? null) === 'string'
            : ($event->metadata['laravel_ai']['schema'] ?? null) === null)
    );
});

it('carries provider failover attempts into the next generation', function () {
    Event::fake();

    $agent = new class {};
    $instrumentation = new LaravelAiInstrumentation(new TraceContext);
    $prompt = new AgentPrompt(prompt: 'Try again', model: 'second-model', agent: $agent, providerClass: 'gemini');

    $instrumentation->onAgentFailedOver((object) [
        'agent' => $agent,
        'provider' => 'openai',
        'model' => 'first-model',
        'exception' => new RuntimeException('Rate limited'),
    ]);
    $instrumentation->onPrompting(new PromptingAgent('after-failover', $prompt));

    Event::assertDispatched(LlmCallStarted::class, fn (LlmCallStarted $event) => $event->metadata['laravel_ai']['failover_attempts'][0]['provider'] === 'openai'
        && $event->metadata['laravel_ai']['failover_attempts'][0]['error_class'] === RuntimeException::class
    );
});

it('records approval decisions and resolved tool results on a resumed run', function () {
    Event::fake();

    $prompt = new class extends AgentPrompt
    {
        public object $approvalDecisions;

        public function __construct()
        {
            parent::__construct(prompt: '', model: 'gpt-4o');
            $this->approvalDecisions = new class
            {
                public function all(): array
                {
                    return ['tool-1' => (object) ['action' => 'approve', 'result' => null, 'arguments' => null]];
                }
            };
        }

        public function hasApprovalDecisions(): bool
        {
            return true;
        }
    };

    $instrumentation = new LaravelAiInstrumentation(new TraceContext);
    $instrumentation->onPrompting(new PromptingAgent('approval-run', $prompt));

    Event::assertDispatched(LlmCallStarted::class, fn (LlmCallStarted $event) => $event->messages === []
        && $event->metadata['laravel_ai']['approval_decisions']['tool-1']['action'] === 'approve');

    $response = new class extends AgentResponse
    {
        public array $toolResults = [['name' => 'search_web', 'result' => 'Found']];
    };

    $instrumentation->onAgentPrompted(new AgentPrompted('approval-run', $prompt, $response));

    Event::assertDispatched(LlmCallFinished::class, fn (LlmCallFinished $event) => $event->metadata['laravel_ai']['tool_results'][0]['result'] === 'Found'
    );
});

it('requires a separate opt in and body storage for raw provider responses', function () {
    Event::fake();
    config()->set('glint.recording.store_ai_raw_responses', true);
    config()->set('glint.recording.max_ai_raw_response_chars', 4);

    $instrumentation = new LaravelAiInstrumentation(new TraceContext);
    $prompt = new AgentPrompt(prompt: 'Hello', model: 'gpt-4o');
    $response = new class extends AgentResponse
    {
        public object $raw;

        public function __construct()
        {
            parent::__construct(text: 'Done', usage: new Usage, meta: new Meta);
            $this->raw = new class
            {
                public function status(): int
                {
                    return 200;
                }

                public function body(): string
                {
                    return 'secret body';
                }
            };
        }
    };

    $instrumentation->onPrompting(new PromptingAgent('raw-enabled', $prompt));
    $instrumentation->onAgentPrompted(new AgentPrompted('raw-enabled', $prompt, $response));

    Event::assertDispatched(LlmCallFinished::class, fn (LlmCallFinished $event) => $event->metadata['laravel_ai']['raw_response'] === ['status' => 200, 'body' => 'secr']
    );

    Event::fake();
    config()->set('glint.recording.store_bodies', false);
    $instrumentation->onPrompting(new PromptingAgent('raw-disabled', $prompt));
    $instrumentation->onAgentPrompted(new AgentPrompted('raw-disabled', $prompt, $response));

    Event::assertDispatched(LlmCallFinished::class, fn (LlmCallFinished $event) => ! isset($event->metadata['laravel_ai']['raw_response'])
        && ! isset($event->metadata['laravel_ai']['structured'])
    );
});

it('captures response usage, steps, finish reason, structured output, and actual provider', function () {
    Event::fake();

    $instrumentation = new LaravelAiInstrumentation(new TraceContext);
    $prompt = new AgentPrompt(prompt: 'Question', model: 'first-model', providerClass: 'openai');
    $instrumentation->onPrompting(new PromptingAgent('rich-response', $prompt));

    $response = new class extends AgentResponse
    {
        public array $steps;

        public array $structured = ['answer' => 42];

        public function __construct()
        {
            parent::__construct('Done', new Usage(100, 20, 40, 10, 5), new Meta('gemini', 'final-model'));
            $this->steps = [(object) [
                'text' => 'Done',
                'finishReason' => 'length',
                'usage' => new Usage(100, 20, 40, 10, 5),
                'meta' => new Meta('gemini', 'final-model'),
                'toolCalls' => [],
                'toolResults' => [],
            ]];
        }
    };

    $instrumentation->onAgentPrompted(new AgentPrompted('rich-response', $prompt, $response));

    Event::assertDispatched(LlmCallFinished::class, fn (LlmCallFinished $event) => $event->finishReason === 'length'
        && $event->metadata['response_provider'] === 'gemini'
        && $event->metadata['response_model'] === 'final-model'
        && $event->metadata['laravel_ai']['usage']['cache_read_input_tokens'] === 40
        && $event->metadata['laravel_ai']['usage']['cache_write_input_tokens'] === 10
        && $event->metadata['laravel_ai']['usage']['reasoning_tokens'] === 5
        && $event->metadata['laravel_ai']['structured'] === ['answer' => 42]
        && $event->metadata['laravel_ai']['steps'][0]['finish_reason'] === 'length'
    );
});

it('accepts Laravel AI Tool objects in tool events', function () {
    Event::fake();

    $instrumentation = new LaravelAiInstrumentation(new TraceContext);
    $prompt = new AgentPrompt(prompt: 'Search', model: 'gpt-4o');
    $tool = new class
    {
        public function name(): string
        {
            return 'search_web';
        }
    };

    $instrumentation->onPrompting(new PromptingAgent('tool-object', $prompt));
    $instrumentation->onInvokingTool(new InvokingTool('tool-object', 'tool-call', null, $tool, ['query' => 'Laravel']));
    $instrumentation->onToolInvoked(new ToolInvoked('tool-object', 'tool-call', null, $tool, ['query' => 'Laravel'], 'Found'));

    Event::assertDispatched(LlmToolCalled::class, fn (LlmToolCalled $event) => $event->toolName === 'search_web'
        && $event->arguments === ['query' => 'Laravel']
        && $event->result === 'Found');
});
