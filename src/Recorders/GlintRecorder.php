<?php

declare(strict_types=1);

namespace Cybernerdie\Glint\Recorders;

use Cybernerdie\Glint\Aggregates\GenerationAggregateRecorder;
use Cybernerdie\Glint\Context\TraceContext;
use Cybernerdie\Glint\Enums\RecordStatus;
use Cybernerdie\Glint\Enums\SpanType;
use Cybernerdie\Glint\Events\LlmCallFailed;
use Cybernerdie\Glint\Events\LlmCallFinished;
use Cybernerdie\Glint\Events\LlmCallStarted;
use Cybernerdie\Glint\Events\LlmToolCalled;
use Cybernerdie\Glint\Filtering\FilterEntry;
use Cybernerdie\Glint\Filtering\GlintFilterRegistry;
use Cybernerdie\Glint\Models\GlintGeneration;
use Cybernerdie\Glint\Models\GlintSpan;
use Cybernerdie\Glint\Models\GlintTrace;
use Cybernerdie\Glint\Pricing\PricingRegistry;
use Cybernerdie\Glint\Support\Redactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

final readonly class GlintRecorder
{
    private const DedupeKeyMetadata = 'glint_dedupe_key';

    private const AliasCachePrefix = 'glint:generation-alias:';

    public function __construct(
        private TraceContext $context,
        private PricingRegistry $pricing,
        private GlintFilterRegistry $filters,
        private Redactor $redactor,
        private GenerationAggregateRecorder $aggregates,
    ) {}

    public function handleLlmCallStarted(LlmCallStarted $event, bool $filterChecked = false): void
    {
        $this->safeWrite('LlmCallStarted', function () use ($event, $filterChecked) {
            $traceId = $event->traceId ?? $this->context->traceId();

            if (! $filterChecked && ! $this->filters->shouldRecord(new FilterEntry(
                provider: $event->provider,
                model: $event->model,
                traceId: $traceId,
                metadata: $event->metadata,
            ))) {
                return;
            }

            $dedupeKey = $this->dedupeKeyFromMetadata($event->metadata);
            $driver = $event->metadata['glint_driver'] ?? null;

            if ($dedupeKey !== null && $traceId !== null && is_string($driver) && filled($driver)) {
                $duplicate = GlintGeneration::query()
                    ->where('dedupe_key', $dedupeKey)
                    ->where('trace_id', $traceId)
                    ->where('metadata->glint_driver', '!=', $driver)
                    ->where('status', RecordStatus::Pending)
                    ->where('started_at', '>=', now()->subSeconds(30))
                    ->first();

                if ($duplicate !== null) {
                    Cache::put(self::AliasCachePrefix.$event->generationId, $duplicate->id, now()->addMinutes(10));
                    $this->context->registerGeneration($event->generationId, $duplicate->trace_id);

                    return;
                }
            }

            if ($traceId === null) {
                $traceId = (string) Str::ulid();

                GlintTrace::create([
                    'id' => $traceId,
                    'name' => 'auto:'.$event->provider.'/'.$event->model,
                    'metadata' => ['glint_auto_trace' => true],
                    'status' => RecordStatus::Pending,
                    'started_at' => now(),
                ]);

                $this->context->registerAutoTrace($event->generationId, $traceId);
            }

            $this->context->materializeTrace($traceId);

            GlintGeneration::firstOrCreate(
                ['id' => $event->generationId],
                [
                    'trace_id' => $traceId,
                    'parent_span_id' => $event->parentSpanId,
                    'name' => $event->name,
                    'provider' => $event->provider,
                    'model' => $event->model,
                    'dedupe_key' => $dedupeKey,
                    'prompt' => Config::boolean('glint.recording.store_bodies', true) && $event->messages !== null
                        ? $this->redactor->metadata($event->messages)
                        : null,
                    'temperature' => $event->temperature,
                    'max_tokens' => $event->maxTokens,
                    'top_p' => $event->topP,
                    'is_streaming' => $event->isStreaming,
                    'metadata' => $this->redactedMetadata($event->metadata),
                    'status' => RecordStatus::Pending,
                    'started_at' => now(),
                ]
            );

            $this->context->registerGeneration($event->generationId, $traceId);
        });
    }

    public function handleLlmCallFinished(LlmCallFinished $event): void
    {
        $this->safeWrite('LlmCallFinished', function () use ($event) {
            $generation = $this->findGenerationForTerminalEvent($event->generationId);

            if ($generation === null) {
                return;
            }

            if ($generation->status !== RecordStatus::Pending) {
                return;
            }

            $provider = is_string($event->metadata['response_provider'] ?? null) && filled($event->metadata['response_provider'])
                ? $event->metadata['response_provider']
                : $generation->provider;
            $model = is_string($event->metadata['response_model'] ?? null) && filled($event->metadata['response_model'])
                ? $event->metadata['response_model']
                : $generation->model;
            $laravelAi = $event->metadata['laravel_ai'] ?? [];
            $usage = is_array($laravelAi) ? ($laravelAi['usage'] ?? []) : [];
            $cacheRead = is_array($usage) ? ($usage['cache_read_input_tokens'] ?? null) : null;
            $cacheWrite = is_array($usage) ? ($usage['cache_write_input_tokens'] ?? null) : null;
            $cacheReadTokens = is_numeric($cacheRead) ? (int) $cacheRead : 0;
            $cacheWriteTokens = is_numeric($cacheWrite) ? (int) $cacheWrite : 0;
            $costUsd = $this->pricing->costFor(
                $provider,
                $model,
                $event->promptTokens,
                $event->completionTokens,
                $cacheReadTokens,
                $cacheWriteTokens,
            );

            $generation->update([
                'completion' => Config::boolean('glint.recording.store_bodies', true)
                    ? $this->truncate($this->redactor->string($event->completion))
                    : null,
                'prompt_tokens' => $event->promptTokens,
                'provider' => $provider,
                'model' => $model,
                'completion_tokens' => $event->completionTokens,
                'total_tokens' => $event->promptTokens + $event->completionTokens,
                'cost_usd' => $costUsd,
                'finish_reason' => $event->finishReason,
                'duration_ms' => $event->durationMs,
                'status' => RecordStatus::Success,
                'metadata' => $this->mergedMetadata($generation, $event->metadata),
                'ended_at' => now(),
            ]);

            $this->aggregates->record($generation);
            $this->closeAutoTrace($event->generationId, RecordStatus::Success, $generation);
        });
    }

    public function handleLlmCallFailed(LlmCallFailed $event): void
    {
        $this->safeWrite('LlmCallFailed', function () use ($event) {
            $generation = $this->findGenerationForTerminalEvent($event->generationId);

            if ($generation === null) {
                return;
            }

            if ($generation->status !== RecordStatus::Pending) {
                return;
            }

            $generation->update([
                'status' => RecordStatus::Error,
                'error_message' => $this->truncate($this->redactor->string($event->errorMessage)),
                'duration_ms' => $event->durationMs,
                'metadata' => $this->mergedMetadata($generation, ['error_class' => $event->errorClass, ...$event->metadata]),
                'ended_at' => now(),
            ]);

            $this->aggregates->record($generation);
            $this->closeAutoTrace($event->generationId, RecordStatus::Error, $generation);
        });
    }

    public function handleLlmToolCalled(LlmToolCalled $event): void
    {
        $this->safeWrite('LlmToolCalled', function () use ($event) {
            $traceId = $event->traceId;

            if ($traceId === $event->spanId) {
                if ($event->parentSpanId === null) {
                    return;
                }

                $traceId = GlintGeneration::where('id', $event->parentSpanId)->value('trace_id');

                if (! is_string($traceId) || blank($traceId)) {
                    return;
                }
            }

            $this->context->materializeTrace($traceId);

            GlintSpan::firstOrCreate(
                ['id' => $event->spanId],
                [
                    'trace_id' => $traceId,
                    'parent_span_id' => $event->parentSpanId,
                    'name' => $event->toolName,
                    'type' => SpanType::ToolCall,
                    'input' => Config::boolean('glint.recording.store_bodies', true)
                        ? json_encode($this->redactor->metadata($event->arguments))
                        : null,
                    'output' => Config::boolean('glint.recording.store_bodies', true)
                        ? json_encode($this->redactor->value($event->result))
                        : null,
                    'metadata' => $this->redactedMetadata($event->metadata),
                    'status' => RecordStatus::Success,
                    'duration_ms' => $event->durationMs,
                    'started_at' => now()->subMilliseconds($event->durationMs),
                    'ended_at' => now(),
                ]
            );
        });
    }

    private function closeAutoTrace(string $generationId, RecordStatus $status, ?GlintGeneration $generation = null): void
    {
        $traceId = $this->context->autoTraceIdForGeneration($generationId);

        if ($traceId === null) {
            $traceId = $this->autoTraceIdFromGeneration($generation);
        }

        if ($traceId === null) {
            return;
        }

        $trace = GlintTrace::select(['id', 'started_at'])->find($traceId);

        if ($trace === null) {
            $this->context->clearAutoTrace($generationId);

            return;
        }

        $endedAt = now();
        $durationMs = (int) $trace->started_at->diffInMilliseconds($endedAt);

        $trace->update([
            'status' => $status,
            'duration_ms' => $durationMs,
            'ended_at' => $endedAt,
        ]);

        $this->context->clearAutoTrace($generationId);
    }

    private function findGenerationForTerminalEvent(string $generationId): ?GlintGeneration
    {
        $generation = GlintGeneration::where('id', $generationId)->first();

        if ($generation !== null) {
            return $generation;
        }

        $canonicalGenerationId = Cache::get(self::AliasCachePrefix.$generationId);

        if (! is_string($canonicalGenerationId) || blank($canonicalGenerationId)) {
            return null;
        }

        return GlintGeneration::where('id', $canonicalGenerationId)->first();
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function dedupeKeyFromMetadata(array $metadata): ?string
    {
        $dedupeKey = $metadata[self::DedupeKeyMetadata] ?? null;

        return is_string($dedupeKey) && filled($dedupeKey) ? $dedupeKey : null;
    }

    private function autoTraceIdFromGeneration(?GlintGeneration $generation): ?string
    {
        if ($generation === null) {
            return null;
        }

        $trace = GlintTrace::select(['id', 'metadata'])
            ->where('id', $generation->trace_id)
            ->first();

        if ($trace === null) {
            return null;
        }

        /** @var array<string, mixed> $metadata */
        $metadata = (array) ($trace->metadata ?? []);

        return ($metadata['glint_auto_trace'] ?? false) === true ? $trace->id : null;
    }

    private function truncate(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $limit = Config::integer('glint.recording.max_completion_chars', 65535);

        if ($limit <= 0 || mb_strlen($value) <= $limit) {
            return $value;
        }

        return mb_substr($value, 0, $limit);
    }

    /**
     * @param  array<array-key, mixed>  $metadata
     * @return array<array-key, mixed>|null
     */
    private function redactedMetadata(array $metadata): ?array
    {
        if ($metadata === []) {
            return null;
        }

        $redacted = $this->redactor->metadata($metadata) ?? [];

        return $redacted;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<array-key, mixed>|null
     */
    private function mergedMetadata(GlintGeneration $generation, array $metadata): ?array
    {
        $stored = $generation->metadata;

        return $this->redactedMetadata(array_replace_recursive(is_array($stored) ? $stored : [], $metadata));
    }

    private function safeWrite(string $context, callable $callback): void
    {
        if (Config::boolean('glint.throw_on_exceptions', false)) {
            $callback();

            return;
        }

        rescue($callback, fn (\Throwable $e) => logger()->warning("[Glint] Failed to record {$context}: ".$e->getMessage()));
    }
}
