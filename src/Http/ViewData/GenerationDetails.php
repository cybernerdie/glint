<?php

declare(strict_types=1);

namespace Cybernerdie\Glint\Http\ViewData;

use Cybernerdie\Glint\Models\GlintGeneration;
use Illuminate\Support\Str;

final readonly class GenerationDetails
{
    /**
     * @param  list<array{label: string, value: string}>  $usage
     * @param  list<array{role: string, content: string}>  $messages
     * @param  list<array{label: string, value: mixed}>  $request
     * @param  list<array{number: int, provider: string, model: string, finishReason: string, promptTokens: int|null, completionTokens: int|null, usage: list<array{label: string, value: string}>, tools: list<array{name: string, arguments: string|null, result: string|null}>, text: string|null, fields: list<array{label: string, value: mixed}>}>  $steps
     * @param  list<array{label: string, value: mixed}>  $response
     * @param  list<array{label: string, value: mixed}>  $diagnostics
     * @param  list<array{label: string, value: mixed}>  $other
     */
    private function __construct(
        public array $usage,
        public array $messages,
        public array $request,
        public array $steps,
        public array $response,
        public array $diagnostics,
        public array $other,
        public ?string $errorClass,
        public ?string $operation,
        public ?string $output,
    ) {}

    public static function from(GlintGeneration $generation): self
    {
        $metadata = $generation->metadata ?? [];
        $driver = $metadata['glint_driver'] ?? null;
        $namespace = is_string($driver) ? str_replace('-', '_', $driver) : null;
        $details = $metadata;

        if ($namespace !== null && is_array($details[$namespace] ?? null)) {
            $driverDetails = $details[$namespace];
            unset($details[$namespace]);
            $details = array_replace($details, $driverDetails);
        }

        $operation = is_string($details['glint_call_type'] ?? null)
            ? Str::headline($details['glint_call_type'])
            : null;
        $errorClass = is_string($details['error_class'] ?? null) ? $details['error_class'] : null;

        unset(
            $details['glint_driver'],
            $details['glint_call_type'],
            $details['glint_dedupe_key'],
            $details['response_provider'],
            $details['response_model'],
            $details['error_class'],
        );

        $usage = self::metrics(is_array($details['usage'] ?? null) ? $details['usage'] : []);
        $steps = [];

        foreach (is_array($details['steps'] ?? null) ? $details['steps'] : [] as $step) {
            if (! is_array($step)) {
                continue;
            }

            $stepUsage = is_array($step['usage'] ?? null) ? $step['usage'] : [];
            $steps[] = [
                'number' => count($steps) + 1,
                'provider' => is_string($step['provider'] ?? null) ? $step['provider'] : $generation->provider,
                'model' => is_string($step['model'] ?? null) ? $step['model'] : $generation->model,
                'finishReason' => is_string($step['finish_reason'] ?? null) ? $step['finish_reason'] : '—',
                'promptTokens' => is_numeric($stepUsage['prompt_tokens'] ?? null) ? (int) $stepUsage['prompt_tokens'] : null,
                'completionTokens' => is_numeric($stepUsage['completion_tokens'] ?? null) ? (int) $stepUsage['completion_tokens'] : null,
                'usage' => self::metrics(array_filter($stepUsage, static fn (mixed $value, int|string $key): bool => ! in_array($key, ['prompt_tokens', 'completion_tokens'], true) && is_numeric($value) && (float) $value > 0, ARRAY_FILTER_USE_BOTH)),
                'tools' => self::tools($step['tool_calls'] ?? [], $step['tool_results'] ?? []),
                'text' => is_string($step['text'] ?? null) && $step['text'] !== '' ? $step['text'] : null,
                'fields' => self::fields(array_diff_key($step, array_flip(['provider', 'model', 'finish_reason', 'usage', 'tool_calls', 'tool_results', 'text']))),
            ];
        }
        unset($details['usage'], $details['steps']);

        $request = self::take($details, ['request_options', 'tools', 'schema', 'approval_decisions']);
        if ($steps !== []) {
            unset($details['tool_results']);
        }
        $output = $generation->completion;

        if (is_array($details['structured'] ?? null) && is_string($output) && json_decode($output, true) === $details['structured']) {
            $output = null;
        }

        $response = self::take($details, ['structured', 'citations', 'reasoning', 'pending_approvals', 'tool_results', 'raw_response']);
        $diagnostics = self::take($details, ['failover_attempts']);

        return new self($usage, self::messages($generation->prompt), $request, $steps, $response, $diagnostics, self::fields($details), $errorClass, $operation, $output);
    }

    /**
     * @param  array<array-key, mixed>  $usage
     * @return list<array{label: string, value: string}>
     */
    private static function metrics(array $usage): array
    {
        $metrics = [];

        foreach ($usage as $name => $value) {
            $metrics[] = [
                'label' => Str::headline((string) $name),
                'value' => is_numeric($value) ? number_format((int) $value) : (is_scalar($value) ? (string) $value : '—'),
            ];
        }

        return $metrics;
    }

    /**
     * @return list<array{name: string, arguments: string|null, result: string|null}>
     */
    private static function tools(mixed $calls, mixed $results): array
    {
        $calls = is_array($calls) ? $calls : [];
        $results = is_array($results) ? array_values(array_filter($results, 'is_array')) : [];
        $tools = [];

        foreach ($calls as $call) {
            if (! is_array($call)) {
                continue;
            }

            $match = null;

            foreach ($results as $index => $result) {
                if (($call['id'] ?? null) !== null && in_array($call['id'], [$result['id'] ?? null, $result['result_id'] ?? null], true)) {
                    $match = $result;
                    unset($results[$index]);
                    break;
                }
            }

            $tools[] = [
                'name' => is_string($call['name'] ?? null) ? $call['name'] : 'Tool call',
                'arguments' => self::displayValue($call['arguments'] ?? null),
                'result' => self::displayValue($match['result'] ?? null),
            ];
        }

        foreach ($results as $result) {
            $tools[] = [
                'name' => is_string($result['name'] ?? null) ? $result['name'] : 'Tool result',
                'arguments' => self::displayValue($result['arguments'] ?? null),
                'result' => self::displayValue($result['result'] ?? null),
            ];
        }

        return $tools;
    }

    private static function displayValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_array($value) && count($value) === 1) {
            $key = array_key_first($value);
            $single = $value[$key];

            if (is_scalar($single)) {
                return Str::headline((string) $key).': '.(string) $single;
            }
        }

        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param  array<int, mixed>|null  $prompt
     * @return list<array{role: string, content: string}>
     */
    private static function messages(?array $prompt): array
    {
        $messages = [];

        foreach ($prompt ?? [] as $message) {
            $role = is_array($message) && is_string($message['role'] ?? null) ? $message['role'] : 'message';
            $content = is_array($message) ? ($message['content'] ?? $message) : $message;
            $messages[] = [
                'role' => $role,
                'content' => is_string($content) ? $content : (string) json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            ];
        }

        return $messages;
    }

    /**
     * @param  array<array-key, mixed>  $details
     * @param  list<string>  $keys
     * @return list<array{label: string, value: mixed}>
     */
    private static function take(array &$details, array $keys): array
    {
        $selected = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $details)) {
                $selected[$key] = $details[$key];
                unset($details[$key]);
            }
        }

        return self::fields($selected);
    }

    /**
     * @param  array<array-key, mixed>  $details
     * @return list<array{label: string, value: mixed}>
     */
    private static function fields(array $details): array
    {
        $fields = [];

        foreach ($details as $key => $value) {
            if ($value === null || $value === [] || $value === '') {
                continue;
            }

            $fields[] = ['label' => Str::headline((string) $key), 'value' => $value];
        }

        return $fields;
    }
}
