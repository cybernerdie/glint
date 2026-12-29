<?php

declare(strict_types=1);

use Cybernerdie\Glint\Pricing\PricingRegistry;

it('calculates cost correctly for a known provider and model', function () {
    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    $cost = $registry->costFor('openai', 'gpt-4o', 1_000_000, 1_000_000);

    expect($cost)->toBe(12.5);
});

it('calculates partial token costs correctly', function () {
    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    $cost = $registry->costFor('openai', 'gpt-4o', 100, 50);

    $expected = round((100 / 1_000_000 * 2.50) + (50 / 1_000_000 * 10.00), 8);

    expect($cost)->toBe($expected);
});

it('uses separate cache rates when configured', function () {
    config()->set('glint.pricing_overrides', [
        'custom' => ['cached-model' => [
            'input' => 2.0,
            'output' => 8.0,
            'cache_read' => 0.5,
            'cache_write' => 2.5,
        ]],
    ]);

    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    expect($registry->costFor('custom', 'cached-model', 1_000_000, 100_000, 200_000, 100_000))->toBe(2.55);
});

it('returns null for an unknown provider', function () {
    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    expect($registry->costFor('unknown-provider', 'some-model', 1000, 500))->toBeNull();
});

it('returns null for an unknown model', function () {
    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    expect($registry->costFor('openai', 'gpt-99-ultra', 1000, 500))->toBeNull();
});

it('returns null when the pricing file does not exist', function () {
    $registry = new PricingRegistry('/non/existent/path.json');

    expect($registry->costFor('openai', 'gpt-4o', 1000, 500))->toBeNull();
});

it('returns all pricing data', function () {
    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    $all = $registry->all();

    expect($all)
        ->toBeArray()
        ->toHaveKey('openai')
        ->toHaveKey('anthropic')
        ->toHaveKey('gemini');
});

it('returns pricing data for a single provider', function () {
    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    $openai = $registry->forProvider('openai');

    expect($openai)
        ->toBeArray()
        ->toHaveKey('gpt-4o')
        ->toHaveKey('gpt-4o-mini');
});

it('returns an empty array for an unknown provider', function () {
    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    expect($registry->forProvider('unknown'))->toBe([]);
});

it('correctly identifies whether a provider + model combination exists', function () {
    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    expect($registry->has('openai', 'gpt-4o'))->toBeTrue();
    expect($registry->has('openai', 'gpt-99-ultra'))->toBeFalse();
    expect($registry->has('unknown', 'gpt-4o'))->toBeFalse();
});

it('applies app-level pricing overrides', function () {
    config()->set('glint.pricing_overrides', [
        'openai' => [
            'gpt-4o' => ['input' => 1.00, 'output' => 2.00],
        ],
        'custom' => [
            'my-model' => ['input' => 3.00, 'output' => 4.00],
        ],
    ]);

    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    expect($registry->costFor('openai', 'gpt-4o', 1_000_000, 1_000_000))->toBe(3.0)
        ->and($registry->costFor('custom', 'my-model', 1_000_000, 1_000_000))->toBe(7.0);
});

it('calculates cost for anthropic models', function () {
    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    $cost = $registry->costFor('anthropic', 'claude-sonnet-4-5', 500, 250);

    $expected = round((500 / 1_000_000 * 3.00) + (250 / 1_000_000 * 15.00), 8);

    expect($cost)->toBe($expected);
});

it('loads pricing lazily — file is not read until first use', function () {
    $registry = new PricingRegistry('/non/existent/path.json');

    expect($registry)->toBeInstanceOf(PricingRegistry::class)
        ->and($registry->costFor('openai', 'gpt-4o', 100, 50))->toBeNull();

});

it('returns null when pricing file contains invalid JSON', function () {
    $tmpFile = tempnam(sys_get_temp_dir(), 'glint_pricing_test_');
    file_put_contents($tmpFile, 'not valid json }{');

    $registry = new PricingRegistry($tmpFile);

    expect($registry->costFor('openai', 'gpt-4o', 100, 50))->toBeNull();

    unlink($tmpFile);
});

it('returns null when pricing file contains a non-object JSON value', function () {
    $tmpFile = tempnam(sys_get_temp_dir(), 'glint_pricing_noobj_');
    file_put_contents($tmpFile, 'null');

    $registry = new PricingRegistry($tmpFile);

    expect($registry->costFor('openai', 'gpt-4o', 100, 50))->toBeNull();

    unlink($tmpFile);
});

it('returns null when pricing file exists but cannot be read', function () {
    $tmpFile = tempnam(sys_get_temp_dir(), 'glint_pricing_noperm_');
    file_put_contents($tmpFile, '{"openai":{"gpt-4o":{"input":2.5,"output":10.0}}}');
    chmod($tmpFile, 0000);

    $registry = new PricingRegistry($tmpFile);

    set_error_handler(fn () => true);
    $cost = $registry->costFor('openai', 'gpt-4o', 1000, 500);
    restore_error_handler();

    expect($cost)->toBeNull();

    chmod($tmpFile, 0644);
    unlink($tmpFile);
})->skip(fn () => posix_getuid() === 0, 'Skipped when running as root');

it('prices claude models on bedrock at the anthropic rate', function (string $bedrockModel, string $claudeModel) {
    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    expect($registry->has('bedrock', $bedrockModel))->toBeTrue()
        ->and($registry->costFor('bedrock', $bedrockModel, 1000, 500))
        ->toBe($registry->costFor('anthropic', $claudeModel, 1000, 500));
})->with([
    ['anthropic.claude-haiku-5-5', 'claude-haiku-5-5'],
    ['global.anthropic.claude-haiku-5-5', 'claude-haiku-5-5'],
    ['us.anthropic.claude-haiku-4-5-20251001-v1:0', 'claude-haiku-4-5-20251001'],
    ['arn:aws:bedrock:us-east-1:123456789012:inference-profile/eu.anthropic.claude-haiku-5-5', 'claude-haiku-5-5'],
]);

it('prefers an explicit bedrock price and leaves other bedrock models unpriced', function () {
    config()->set('glint.pricing_overrides', [
        'bedrock' => ['us.anthropic.claude-haiku-5-5' => ['input' => 1.0, 'output' => 2.0]],
    ]);

    $registry = new PricingRegistry(__DIR__.'/../../../pricing/providers.json');

    expect($registry->costFor('bedrock', 'us.anthropic.claude-haiku-5-5', 1_000_000, 1_000_000))->toBe(3.0)
        ->and($registry->costFor('bedrock', 'amazon.nova-2-lite-v1:0', 1000, 500))->toBeNull();
});
