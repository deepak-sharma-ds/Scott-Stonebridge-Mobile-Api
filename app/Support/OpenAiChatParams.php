<?php

namespace App\Support;

/**
 * Adapts chat-completion payloads to the parameter set the target model accepts.
 *
 * Newer OpenAI models (GPT-5+, o-series) reject `max_tokens` (they require
 * `max_completion_tokens`) and only support default sampling, so `temperature`,
 * `presence_penalty`, `frequency_penalty` and `top_p` are dropped for them.
 */
final class OpenAiChatParams
{
    /**
     * @var list<string>
     */
    private const UNSUPPORTED_SAMPLING_KEYS = [
        'temperature',
        'top_p',
        'presence_penalty',
        'frequency_penalty',
    ];

    public static function usesCompletionTokensParameter(string $model): bool
    {
        $model = strtolower(trim($model));

        // Strip an optional provider prefix such as "openai/".
        if (str_contains($model, '/')) {
            $model = substr($model, strrpos($model, '/') + 1);
        }

        if (preg_match('/^o\d/', $model) === 1) {
            return true;
        }

        return preg_match('/^gpt-(\d+)/', $model, $matches) === 1 && (int) $matches[1] >= 5;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function adapt(array $payload): array
    {
        $model = (string) ($payload['model'] ?? '');

        if (! self::usesCompletionTokensParameter($model)) {
            return $payload;
        }

        if (array_key_exists('max_tokens', $payload)) {
            $payload['max_completion_tokens'] = $payload['max_tokens'];
            unset($payload['max_tokens']);
        }

        foreach (self::UNSUPPORTED_SAMPLING_KEYS as $key) {
            unset($payload[$key]);
        }

        return $payload;
    }
}
