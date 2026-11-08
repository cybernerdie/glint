<?php

declare(strict_types=1);

use Cybernerdie\Glint\Models\GlintGeneration;

beforeEach(function () {
    config()->set('glint.enabled', true);
});

it('returns 200 on generations index', function () {
    $this->get(route('glint.generations.index'))
        ->assertStatus(200);
});

it('returns 404 for unknown generation', function () {
    $this->get(route('glint.generations.show', 'non-existent-generation-id'))
        ->assertStatus(404);
});

it('shows generation detail', function () {
    $generation = GlintGeneration::factory()->create([
        'name' => 'My Generation',
        'provider' => 'openai',
        'model' => 'gpt-4o',
    ]);

    $this->get(route('glint.generations.show', $generation->id))
        ->assertStatus(200)
        ->assertSee('openai')
        ->assertSee('gpt-4o');
});

it('shows saved details without requiring a specific driver', function () {
    $generation = GlintGeneration::factory()->create([
        'provider' => 'example-provider',
        'model' => 'example-model-with-a-long-name',
        'prompt' => [['role' => 'user', 'content' => 'Explain this']],
        'completion' => 'Done',
        'metadata' => [
            'glint_driver' => 'example-driver',
            'example_driver' => [
                'usage' => ['cached_tokens' => 12],
                'request_options' => ['seed' => 42],
                'steps' => [[
                    'provider' => 'example-provider',
                    'model' => 'example-model-with-a-long-name',
                    'finish_reason' => 'tool_calls',
                    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2],
                    'tool_calls' => [['id' => 'call-1', 'name' => 'lookup', 'arguments' => ['code' => 'ping']]],
                    'tool_results' => [['id' => 'call-1', 'name' => 'lookup', 'result' => 'pong']],
                ]],
                'structured' => ['answer' => 'Done'],
                'custom_detail' => 'visible',
            ],
        ],
    ]);

    $this->get(route('glint.generations.show', $generation->id))
        ->assertOk()
        ->assertSee('title="example-model-with-a-long-name"', false)
        ->assertSee('Input messages')
        ->assertSee('Cached Tokens')
        ->assertSee('Request Options')
        ->assertSee('Model steps')
        ->assertSee('10 in · 2 out')
        ->assertSee('Code: ping')
        ->assertSee('pong')
        ->assertSee('Structured')
        ->assertSee('Custom Detail')
        ->assertSee('Raw metadata');
});

it('filters generations by provider', function () {
    GlintGeneration::factory()->create(['name' => 'OpenAI gen', 'provider' => 'openai']);
    GlintGeneration::factory()->create(['name' => 'Anthropic gen', 'provider' => 'anthropic', 'model' => 'claude-3-5-sonnet-20241022']);

    $this->get(route('glint.generations.index', ['provider' => 'openai']))
        ->assertStatus(200)
        ->assertSee('openai');
});

it('filters generations by model', function () {
    GlintGeneration::factory()->create(['name' => 'GPT4 gen', 'model' => 'gpt-4o']);

    $this->get(route('glint.generations.index', ['model' => 'gpt-4o']))
        ->assertStatus(200)
        ->assertSee('gpt-4o');
});

it('filters generations by status', function () {
    GlintGeneration::factory()->create(['provider' => 'openai', 'model' => 'gpt-4o']);
    GlintGeneration::factory()->failed()->create(['provider' => 'openai', 'model' => 'gpt-4o']);

    $this->get(route('glint.generations.index', ['status' => 'success']))
        ->assertStatus(200);
});

it('returns 200 for 7d period', function () {
    $this->get(route('glint.generations.index', ['period' => '7d']))
        ->assertStatus(200);
});

it('returns 200 for custom period with valid dates', function () {
    $this->get(route('glint.generations.index', [
        'period' => 'custom',
        'from' => '2026-01-01',
        'to' => '2026-06-01',
    ]))->assertStatus(200);
});
