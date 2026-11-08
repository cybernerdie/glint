<?php

declare(strict_types=1);

namespace Cybernerdie\Glint\Instrumentation;

use Cybernerdie\Glint\Context\TraceContext;
use Cybernerdie\Glint\Contracts\InstrumentationDriver;
use Cybernerdie\Glint\Events\LlmCallFailed;
use Cybernerdie\Glint\Events\LlmCallFinished;
use Cybernerdie\Glint\Events\LlmCallStarted;
use Cybernerdie\Glint\Events\LlmToolCalled;
use Cybernerdie\Glint\Support\GenerationFingerprint;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use JsonSerializable;
use Laravel\Ai\Gateway\TextGenerationOptions;

/**
 * @phpstan-type PendingGeneration array{generationId: string, startedAt: Carbon, provider: string, model: string, traceId: string|null, prompt: object}
 * @phpstan-type PendingTool array{spanId: string, startedAt: Carbon, toolName: string, invocationId: string}
 */
final class LaravelAiInstrumentation implements InstrumentationDriver
{
    private const AiClasses = [
        'Laravel\\Ai\\Ai',
    ];

    private const EventClassPairs = [
        'prompting' => [
            'Laravel\\Ai\\Events\\PromptingAgent',
        ],
        'streaming' => [
            'Laravel\\Ai\\Events\\StreamingAgent',
        ],
        'prompted' => [
            'Laravel\\Ai\\Events\\AgentPrompted',
        ],
        'streamed' => [
            'Laravel\\Ai\\Events\\AgentStreamed',
        ],
        'invokingTool' => [
            'Laravel\\Ai\\Events\\InvokingTool',
        ],
        'toolInvoked' => [
            'Laravel\\Ai\\Events\\ToolInvoked',
        ],
        'agentFailedOver' => ['Laravel\\Ai\\Events\\AgentFailedOver'],
    ];

    /** @var array<string, PendingGeneration> */
    private array $pending = [];

    /** @var array<string, PendingTool> */
    private array $toolStartTimes = [];

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $failovers = [];

    public function __construct(private readonly TraceContext $context) {}

    public function isAvailable(): bool
    {
        foreach (self::AiClasses as $class) {
            if (class_exists($class)) {
                return true;
            }
        }

        foreach (self::EventClassPairs as $eventClasses) {
            foreach ($eventClasses as $eventClass) {
                if (class_exists($eventClass)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function register(): void
    {
        foreach (self::EventClassPairs['prompting'] as $eventClass) {
            if (class_exists($eventClass)) {
                Event::listen($eventClass, [self::class, 'onPrompting']);
            }
        }

        foreach (self::EventClassPairs['streaming'] as $eventClass) {
            if (class_exists($eventClass)) {
                Event::listen($eventClass, [self::class, 'onPrompting']);
            }
        }

        foreach (self::EventClassPairs['prompted'] as $eventClass) {
            if (class_exists($eventClass)) {
                Event::listen($eventClass, [self::class, 'onAgentPrompted']);
            }
        }

        foreach (self::EventClassPairs['streamed'] as $eventClass) {
            if (class_exists($eventClass)) {
                Event::listen($eventClass, [self::class, 'onAgentPrompted']);
            }
        }

        foreach (self::EventClassPairs['invokingTool'] as $eventClass) {
            if (class_exists($eventClass)) {
                Event::listen($eventClass, [self::class, 'onInvokingTool']);
            }
        }

        foreach (self::EventClassPairs['toolInvoked'] as $eventClass) {
            if (class_exists($eventClass)) {
                Event::listen($eventClass, [self::class, 'onToolInvoked']);
            }
        }

        foreach (self::EventClassPairs['agentFailedOver'] as $eventClass) {
            if (class_exists($eventClass)) {
                Event::listen($eventClass, [self::class, 'onAgentFailedOver']);
            }
        }
    }

    public function onPrompting(object $event): void
    {
        $prompt = $this->objectValue($event, 'prompt');
        $invocationId = $this->stringValue($this->objectValue($event, 'invocationId'));

        if (! is_object($prompt) || $invocationId === null) {
            return;
        }

        $generationId = (string) Str::ulid();
        $provider = $this->resolveProvider($this->providerHint($prompt));
        $modelRaw = $this->objectValue($prompt, 'model');
        $model = is_string($modelRaw) && filled($modelRaw)
            ? $modelRaw
            : 'unknown';
        $promptText = $this->stringValue($this->objectValue($prompt, 'prompt')) ?? '';
        $agent = $this->objectValue($prompt, 'agent');
        $options = $this->requestOptions($agent, $provider);
        $temperature = $this->floatValue($options['temperature'] ?? null);
        $maxTokens = $this->nullableIntValue($options['max_tokens'] ?? null);
        $topP = $this->floatValue($options['top_p'] ?? null);

        $storeBody = Config::boolean('glint.recording.store_bodies', true);
        $messages = $this->inputMessages($prompt, $agent, $promptText);
        $isStreaming = $this->isStreamingEvent($event);
        $dedupeKey = GenerationFingerprint::make(
            provider: $provider,
            model: $model,
            messages: $messages,
            temperature: $temperature,
            maxTokens: $maxTokens,
            isStreaming: $isStreaming,
        );

        $this->pending[$invocationId] = [
            'generationId' => $generationId,
            'startedAt' => now(),
            'provider' => $provider,
            'model' => $model,
            'traceId' => $this->context->traceId(),
            'prompt' => $prompt,
        ];

        event(new LlmCallStarted(
            generationId: $generationId,
            provider: $provider,
            model: $model,
            messages: $storeBody ? $messages : null,
            temperature: $temperature,
            maxTokens: $maxTokens,
            isStreaming: $isStreaming,
            traceId: $this->context->traceId(),
            parentSpanId: $this->context->activeSpanId(),
            metadata: [
                'glint_driver' => 'laravel-ai',
                'glint_dedupe_key' => $dedupeKey,
                'laravel_ai' => [
                    'request_options' => $options,
                    'failover_attempts' => is_object($agent) ? ($this->failovers[spl_object_id($agent)] ?? []) : [],
                    ...($storeBody ? [
                        'tools' => $this->toolDefinitions($agent),
                        'schema' => $this->schema($agent),
                        'approval_decisions' => $this->approvalDecisions($prompt),
                    ] : []),
                ],
            ],
            name: $this->resolveAgentName($this->objectValue($prompt, 'agent')),
            topP: $topP,
        ));
    }

    public function onAgentPrompted(object $event): void
    {
        $invocationId = $this->stringValue($this->objectValue($event, 'invocationId'));

        if ($invocationId === null) {
            return;
        }

        $pending = $this->pending[$invocationId] ?? null;

        if ($pending === null) {
            return;
        }

        unset($this->pending[$invocationId]);

        $response = $this->objectValue($event, 'response');
        $usage = is_object($response) ? $this->objectValue($response, 'usage') : null;
        $promptTokens = is_object($usage) ? $this->intValue($this->objectValue($usage, 'promptTokens')) : 0;
        $completionTokens = is_object($usage) ? $this->intValue($this->objectValue($usage, 'completionTokens')) : 0;
        $completion = is_object($response) ? $this->stringValue($this->objectValue($response, 'text')) : null;
        $meta = is_object($response) ? $this->objectValue($response, 'meta') : null;
        $responseProvider = is_object($meta) ? $this->stringValue($this->objectValue($meta, 'provider')) : null;
        $responseModel = is_object($meta) ? $this->stringValue($this->objectValue($meta, 'model')) : null;
        $steps = is_object($response) ? $this->iterableValue($this->objectValue($response, 'steps')) : [];
        $lastStep = $steps === [] ? null : $steps[array_key_last($steps)];
        $finishReason = is_object($lastStep) ? $this->enumValue($this->objectValue($lastStep, 'finishReason')) : null;
        $streamEvents = is_object($response) ? $this->iterableValue($this->objectValue($response, 'events')) : [];

        foreach ($streamEvents as $streamEvent) {
            if (is_object($streamEvent) && class_basename($streamEvent) === 'StreamEnd') {
                $finishReason = $this->stringValue($this->objectValue($streamEvent, 'reason')) ?? $finishReason;
            }
        }

        $storeBody = Config::boolean('glint.recording.store_bodies', true);
        $responseMetadata = [
            'usage' => [
                'cache_read_input_tokens' => is_object($usage) ? $this->intValue($this->objectValue($usage, 'cacheReadInputTokens')) : 0,
                'cache_write_input_tokens' => is_object($usage) ? $this->intValue($this->objectValue($usage, 'cacheWriteInputTokens')) : 0,
                'reasoning_tokens' => is_object($usage) ? $this->intValue($this->objectValue($usage, 'reasoningTokens')) : 0,
            ],
            'steps' => array_map(fn (mixed $step): array => $this->stepData($step, $storeBody), $steps),
            'citations' => $storeBody && is_object($meta) ? $this->normalize($this->objectValue($meta, 'citations')) : [],
            'failover_attempts' => $this->failoverAttempts($pending['prompt']),
        ];

        if ($storeBody && is_object($response)) {
            $structured = $this->objectValue($response, 'structured');

            if (is_array($structured)) {
                $responseMetadata['structured'] = $this->normalize($structured);
            }

            $responseMetadata['pending_approvals'] = $this->normalize($this->objectValue($response, 'pendingApprovals'));
            $responseMetadata['tool_results'] = $this->normalize($this->objectValue($response, 'toolResults'));
            $responseMetadata['reasoning'] = $this->reasoningEvents($streamEvents);
        }

        $agent = $this->objectValue($pending['prompt'], 'agent');

        if (is_object($agent)) {
            unset($this->failovers[spl_object_id($agent)]);
        }

        if ($storeBody && Config::boolean('glint.recording.store_ai_raw_responses', false) && is_object($response)) {
            $responseMetadata['raw_response'] = $this->rawResponse($this->objectValue($response, 'raw'));
        }

        event(new LlmCallFinished(
            generationId: $pending['generationId'],
            completion: $storeBody ? $completion : null,
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            finishReason: $finishReason ?? 'unknown',
            durationMs: (int) $pending['startedAt']->diffInMilliseconds(now()),
            metadata: [
                'laravel_ai' => $responseMetadata,
                'response_provider' => $responseProvider,
                'response_model' => $responseModel,
            ],
        ));
    }

    public function onPromptFailed(object $prompt, \Throwable $exception): void
    {
        $this->failPrompt($prompt, $exception->getMessage(), $exception::class);
    }

    public function onStreamFailed(object $prompt, string $message, string $type): void
    {
        $this->failPrompt($prompt, $message, 'LaravelAiStreamError', ['stream_error_type' => $type]);
    }

    /** @param  array<string, mixed>  $metadata */
    private function failPrompt(object $prompt, string $message, string $errorClass, array $metadata = []): void
    {
        foreach ($this->pending as $invocationId => $pending) {
            if ($pending['prompt'] !== $prompt) {
                continue;
            }

            unset($this->pending[$invocationId]);

            foreach ($this->toolStartTimes as $toolInvocationId => $tool) {
                if ($tool['invocationId'] === $invocationId) {
                    unset($this->toolStartTimes[$toolInvocationId]);
                }
            }

            event(new LlmCallFailed(
                generationId: $pending['generationId'],
                errorMessage: $message,
                errorClass: $errorClass,
                durationMs: (int) $pending['startedAt']->diffInMilliseconds(now()),
                metadata: $metadata,
            ));
        }
    }

    public function onInvokingTool(object $event): void
    {
        $toolInvocationId = $this->stringValue($this->objectValue($event, 'toolInvocationId'));
        $toolName = $this->toolName($this->objectValue($event, 'tool'));
        $invocationId = $this->stringValue($this->objectValue($event, 'invocationId'));

        if ($toolInvocationId === null || $toolName === null || $invocationId === null) {
            return;
        }

        $this->toolStartTimes[$toolInvocationId] = [
            'spanId' => (string) Str::ulid(),
            'startedAt' => now(),
            'toolName' => $toolName,
            'invocationId' => $invocationId,
        ];
    }

    public function onAgentFailedOver(object $event): void
    {
        $agent = $this->objectValue($event, 'agent');
        $exception = $this->objectValue($event, 'exception');

        if (! is_object($agent)) {
            return;
        }

        $this->failovers[spl_object_id($agent)][] = [
            'provider' => $this->resolveProvider($this->objectValue($event, 'provider')),
            'model' => $this->objectValue($event, 'model'),
            'error_class' => is_object($exception) ? $exception::class : null,
            'error_message' => $exception instanceof \Throwable ? $exception->getMessage() : null,
        ];
    }

    public function onToolInvoked(object $event): void
    {
        $toolInvocationId = $this->stringValue($this->objectValue($event, 'toolInvocationId'));

        if ($toolInvocationId === null) {
            return;
        }

        $toolData = $this->toolStartTimes[$toolInvocationId] ?? null;

        if ($toolData === null) {
            return;
        }

        unset($this->toolStartTimes[$toolInvocationId]);

        $pending = $this->pending[$toolData['invocationId']] ?? null;

        $traceId = ($pending !== null ? $pending['traceId'] : null)
            ?? $this->context->traceId()
            ?? $toolData['spanId'];

        $parentSpanId = $pending !== null ? $pending['generationId'] : $this->context->activeSpanId();

        event(new LlmToolCalled(
            spanId: $toolData['spanId'],
            traceId: $traceId,
            parentSpanId: $parentSpanId,
            toolName: $toolData['toolName'],
            arguments: $this->arrayValue($this->objectValue($event, 'arguments')),
            result: $this->objectValue($event, 'result'),
            durationMs: (int) $toolData['startedAt']->diffInMilliseconds(now()),
        ));
    }

    /**
     * Normalise a provider hint to a lowercase slug.
     *
     * Accepts:
     * - a FQCN like "Laravel\Ai\Providers\OpenAiProvider"
     * - a class basename like "OpenAiProvider" or "AnthropicProvider"
     * - a plain string like "openai"
     */
    private function resolveProvider(mixed $hint): string
    {
        if (is_object($hint)) {
            try {
                $hint = method_exists($hint, 'name') ? $hint->name() : get_class($hint);
            } catch (\Throwable) {
                $hint = get_class($hint);
            }
        }

        if (! is_string($hint) || blank($hint)) {
            return 'unknown';
        }

        $basename = class_basename($hint);

        if (str_ends_with($basename, 'Provider')) {
            return strtolower(substr($basename, 0, -8));
        }

        return strtolower($hint);
    }

    private function resolveAgentName(mixed $agent): string
    {
        if (is_object($agent)) {
            return class_basename($agent);
        }

        if (is_string($agent) && filled($agent)) {
            return class_basename($agent);
        }

        return '';
    }

    private function isStreamingEvent(object $event): bool
    {
        foreach (self::EventClassPairs['streaming'] as $eventClass) {
            if (is_a($event, $eventClass)) {
                return true;
            }
        }

        return false;
    }

    private function providerHint(object $prompt): mixed
    {
        if (method_exists($prompt, 'provider')) {
            $provider = $prompt->provider();

            if (is_object($provider) && method_exists($provider, 'name')) {
                return $provider->name();
            }

            return $provider;
        }

        return $this->objectValue($prompt, 'provider');
    }

    private function objectValue(object $object, string $property): mixed
    {
        return get_object_vars($object)[$property] ?? null;
    }

    private function stringValue(mixed $value): ?string
    {
        if (is_string($value) && filled($value)) {
            return $value;
        }

        return null;
    }

    private function intValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function nullableIntValue(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function floatValue(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /** @return array<string, mixed> */
    private function requestOptions(mixed $agent, string $provider): array
    {
        if (! is_object($agent) || ! class_exists('Laravel\\Ai\\Gateway\\TextGenerationOptions')) {
            return [];
        }

        try {
            $options = TextGenerationOptions::forAgent($agent);

            $providerOptions = $options->providerOptions($provider);

            return array_filter([
                'temperature' => $this->objectValue($options, 'temperature'),
                'max_tokens' => $this->objectValue($options, 'maxTokens'),
                'top_p' => $this->objectValue($options, 'topP'),
                'max_steps' => $this->objectValue($options, 'maxSteps'),
                'tool_choice' => $this->normalize($this->objectValue($options, 'toolChoice')),
                'provider_options' => $this->normalize($providerOptions),
            ], static fn (mixed $value): bool => $value !== null && $value !== []);
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function failoverAttempts(object $prompt): array
    {
        $agent = $this->objectValue($prompt, 'agent');

        return is_object($agent) ? ($this->failovers[spl_object_id($agent)] ?? []) : [];
    }

    /** @return array<int, array<string, mixed>> */
    private function inputMessages(object $prompt, mixed $agent, string $promptText): array
    {
        $messages = [];

        if (is_object($agent) && method_exists($agent, 'instructions')) {
            try {
                $instructions = $agent->instructions();

                if (is_string($instructions) || $instructions instanceof \Stringable) {
                    $messages[] = ['role' => 'system', 'content' => (string) $instructions];
                }
            } catch (\Throwable) {
                // Instrumentation must not interrupt the request.
            }
        }

        if (is_object($agent) && method_exists($agent, 'messages')) {
            try {
                $history = $agent->messages();

                if (is_iterable($history)) {
                    foreach ($history as $message) {
                        $value = $this->messageData($message);

                        if ($value !== null) {
                            $messages[] = $value;
                        }
                    }
                }
            } catch (\Throwable) {
                // The agent may resolve conversation state later in its pipeline.
            }
        }

        if (method_exists($prompt, 'hasApprovalDecisions') && $prompt->hasApprovalDecisions()) {
            return $messages;
        }

        $current = ['role' => 'user', 'content' => $promptText];
        $attachments = $this->iterableValue($this->objectValue($prompt, 'attachments'));

        if ($attachments !== []) {
            $current['attachments'] = array_map(fn (mixed $attachment): array => $this->attachmentData($attachment), $attachments);
        }

        $messages[] = $current;

        return $messages;
    }

    /** @return array<string, mixed>|null */
    private function messageData(mixed $message): ?array
    {
        if (! is_object($message) && ! is_array($message)) {
            return null;
        }

        $value = is_object($message) ? get_object_vars($message) : $message;
        $data = $this->arrayValue($value);
        $role = $data['role'] ?? null;

        if ($role instanceof \BackedEnum) {
            $data['role'] = $role->value;
        }

        if (isset($data['attachments'])) {
            $data['attachments'] = array_map($this->attachmentData(...), $this->iterableValue($data['attachments']));
        }

        $normalized = $this->normalize($data);

        return is_array($normalized) ? $this->arrayValue($normalized) : null;
    }

    /** @return array<string, mixed> */
    private function attachmentData(mixed $attachment): array
    {
        if (is_array($attachment)) {
            return ['type' => 'array', ...$this->arrayValue($attachment)];
        }

        if (! is_object($attachment)) {
            return ['type' => get_debug_type($attachment)];
        }

        $data = ['type' => class_basename($attachment)];

        if ($attachment instanceof Arrayable) {
            $serialized = $attachment->toArray();
            $data = ['type' => class_basename($attachment), ...$this->arrayValue($serialized)];
        }

        if (is_string($data['base64'] ?? null)) {
            $data['content_sha256'] = hash('sha256', $data['base64']);
            $data['content_base64_bytes'] = strlen($data['base64']);
            unset($data['base64']);
        }

        foreach (['name', 'filename', 'mimeType', 'url'] as $property) {
            $value = $this->objectValue($attachment, $property);

            if (is_string($value)) {
                $data[$property] = $value;
            }
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function approvalDecisions(object $prompt): array
    {
        $decisions = $this->objectValue($prompt, 'approvalDecisions');

        if (! is_object($decisions) || ! method_exists($decisions, 'all')) {
            return [];
        }

        $result = [];

        $all = $decisions->all();

        if (! is_iterable($all)) {
            return [];
        }

        foreach ($all as $id => $decision) {
            if (! is_string($id) || ! is_object($decision)) {
                continue;
            }

            $result[$id] = [
                'action' => $this->objectValue($decision, 'action'),
                'result' => $this->objectValue($decision, 'result'),
                'arguments' => $this->normalize($this->objectValue($decision, 'arguments')),
            ];
        }

        return $result;
    }

    /** @return array<int, array<string, mixed>> */
    private function toolDefinitions(mixed $agent): array
    {
        if (! is_object($agent) || ! method_exists($agent, 'tools')) {
            return [];
        }

        try {
            $tools = [];

            $available = $agent->tools();

            if (! is_iterable($available)) {
                return [];
            }

            foreach ($available as $tool) {
                $data = ['name' => $this->toolName($tool)];

                if (is_object($tool) && method_exists($tool, 'description')) {
                    $description = $tool->description();

                    if (is_string($description) || $description instanceof \Stringable) {
                        $data['description'] = (string) $description;
                    }
                }

                if (is_object($tool) && method_exists($tool, 'schema') && class_exists('Illuminate\\JsonSchema\\JsonSchemaTypeFactory')) {
                    $data['schema'] = $this->normalize($tool->schema(new JsonSchemaTypeFactory));
                }

                $tools[] = $data;
            }

            return $tools;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed>|null */
    private function schema(mixed $agent): ?array
    {
        if (! is_object($agent) || ! method_exists($agent, 'schema') || ! class_exists('Illuminate\\JsonSchema\\JsonSchemaTypeFactory')) {
            return null;
        }

        try {
            $schema = $this->normalize($agent->schema(new JsonSchemaTypeFactory));

            return is_array($schema) ? $this->arrayValue($schema) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function toolName(mixed $tool): ?string
    {
        if (is_string($tool)) {
            return $this->stringValue($tool);
        }

        if (! is_object($tool)) {
            return null;
        }

        if (method_exists($tool, 'name')) {
            try {
                return $this->stringValue($tool->name());
            } catch (\Throwable) {
                // Fall back to the tool class.
            }
        }

        return class_basename($tool);
    }

    /** @return array<string, mixed> */
    private function stepData(mixed $step, bool $storeBody): array
    {
        if (! is_object($step)) {
            return [];
        }

        $usage = $this->objectValue($step, 'usage');
        $meta = $this->objectValue($step, 'meta');
        $data = [
            'finish_reason' => $this->enumValue($this->objectValue($step, 'finishReason')),
            'usage' => $this->normalize($usage),
            'provider' => is_object($meta) ? $this->objectValue($meta, 'provider') : null,
            'model' => is_object($meta) ? $this->objectValue($meta, 'model') : null,
        ];

        if ($storeBody) {
            $data['text'] = $this->objectValue($step, 'text');
            $data['tool_calls'] = $this->normalize($this->objectValue($step, 'toolCalls'));
            $data['tool_results'] = $this->normalize($this->objectValue($step, 'toolResults'));
            $data['structured'] = $this->normalize($this->objectValue($step, 'structured'));
        }

        if ($storeBody && Config::boolean('glint.recording.store_ai_raw_responses', false)) {
            $data['raw_response'] = $this->rawResponse($this->objectValue($step, 'raw'));
        }

        return $data;
    }

    private function enumValue(mixed $value): ?string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        return is_string($value) ? $value : null;
    }

    /** @return array<int, mixed> */
    private function iterableValue(mixed $value): array
    {
        if ($value instanceof Collection) {
            return $value->values()->all();
        }

        return is_array($value) ? array_values($value) : [];
    }

    private function normalize(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof Arrayable || $value instanceof JsonSerializable) {
            return $this->normalize($value instanceof Arrayable ? $value->toArray() : $value->jsonSerialize());
        }

        if ($value instanceof Collection) {
            return $this->normalize($value->all());
        }

        if (is_object($value) && method_exists($value, 'toArray')) {
            try {
                return $this->normalize($value->toArray());
            } catch (\Throwable) {
                return null;
            }
        }

        if (is_array($value)) {
            return array_map($this->normalize(...), $value);
        }

        if (is_object($value)) {
            return $this->normalize(get_object_vars($value));
        }

        return is_scalar($value) || $value === null ? $value : null;
    }

    /** @return array<string, mixed>|null */
    private function rawResponse(mixed $raw): ?array
    {
        if (! is_object($raw) || ! method_exists($raw, 'status') || ! method_exists($raw, 'body')) {
            return null;
        }

        try {
            $body = $raw->body();

            if (! is_string($body)) {
                return null;
            }

            $limit = max(1, Config::integer('glint.recording.max_ai_raw_response_chars', 65535));

            return ['status' => $raw->status(), 'body' => mb_substr($body, 0, $limit)];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, mixed>  $events
     * @return array<int, array<string, mixed>>
     */
    private function reasoningEvents(array $events): array
    {
        $reasoning = [];

        foreach ($events as $event) {
            if (! is_object($event) || ! in_array(class_basename($event), ['ReasoningDelta', 'ReasoningEnd'], true)) {
                continue;
            }

            $reasoning[] = [
                'type' => class_basename($event),
                'reasoning_id' => $this->objectValue($event, 'reasoningId'),
                'delta' => $this->objectValue($event, 'delta'),
                'summary' => $this->normalize($this->objectValue($event, 'summary')),
            ];
        }

        return $reasoning;
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayValue(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $result[$key] = $item;
            }
        }

        return $result;
    }
}
