<?php

declare(strict_types=1);

namespace Laravel\Ai\Gateway;

class TextGenerationOptions
{
    public function __construct(
        public ?float $temperature = null,
        public ?int $maxTokens = null,
        public ?float $topP = null,
        public ?int $maxSteps = null,
        public mixed $toolChoice = null,
        private array $providerOptions = [],
    ) {}

    public static function forAgent(object $agent): self
    {
        return new self(
            temperature: method_exists($agent, 'temperature') ? $agent->temperature() : null,
            maxTokens: method_exists($agent, 'maxTokens') ? $agent->maxTokens() : null,
            topP: method_exists($agent, 'topP') ? $agent->topP() : null,
            maxSteps: method_exists($agent, 'maxSteps') ? $agent->maxSteps() : null,
            providerOptions: method_exists($agent, 'providerOptions') ? $agent->providerOptions('gemini') : [],
        );
    }

    public function providerOptions(string $provider): array
    {
        return $this->providerOptions;
    }
}
