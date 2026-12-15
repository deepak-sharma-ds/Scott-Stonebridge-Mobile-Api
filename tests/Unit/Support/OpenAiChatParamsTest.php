<?php

namespace Tests\Unit\Support;

use App\Support\OpenAiChatParams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OpenAiChatParamsTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function reasoningModels(): array
    {
        return [
            'gpt-5' => ['gpt-5'],
            'gpt-5-mini' => ['gpt-5-mini'],
            'gpt-6.1-terra' => ['gpt-6.1-terra'],
            'o3-mini' => ['o3-mini'],
            'o1' => ['o1'],
            'prefixed' => ['openai/gpt-5.1'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function classicModels(): array
    {
        return [
            'gpt-4o' => ['gpt-4o'],
            'gpt-4.1-mini' => ['gpt-4.1-mini'],
            'gpt-3.5-turbo' => ['gpt-3.5-turbo'],
            'empty' => [''],
        ];
    }

    #[DataProvider('reasoningModels')]
    public function test_reasoning_models_get_completion_tokens_and_no_sampling(string $model): void
    {
        $result = OpenAiChatParams::adapt([
            'model' => $model,
            'messages' => [],
            'temperature' => 0.7,
            'presence_penalty' => 0.5,
            'max_tokens' => 2400,
        ]);

        $this->assertSame(2400, $result['max_completion_tokens']);
        $this->assertArrayNotHasKey('max_tokens', $result);
        $this->assertArrayNotHasKey('temperature', $result);
        $this->assertArrayNotHasKey('presence_penalty', $result);
        $this->assertSame($model, $result['model']);
    }

    #[DataProvider('classicModels')]
    public function test_classic_models_are_untouched(string $model): void
    {
        $payload = ['model' => $model, 'temperature' => 0.7, 'max_tokens' => 100];

        $this->assertSame($payload, OpenAiChatParams::adapt($payload));
    }

    public function test_reasoning_model_without_max_tokens_gets_none_added(): void
    {
        $result = OpenAiChatParams::adapt(['model' => 'gpt-5', 'temperature' => 0]);

        $this->assertSame(['model' => 'gpt-5'], $result);
    }
}
