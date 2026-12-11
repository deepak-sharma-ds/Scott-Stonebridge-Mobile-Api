<?php

declare(strict_types=1);

namespace App\Services\EmailReading;

use App\Jobs\EmailReading\NotifyComplianceHoldJob;
use App\Jobs\EmailReading\NotifyReadingFailureJob;
use App\Models\EmailReadingDelivery;
use App\Models\EmailReadingProduct;
use App\Support\CustomerHistory;
use App\Support\GeneratedBodyValidationResult;
use App\Support\GeneratedBodyValidator;
use App\Support\MarkdownMailBody;
use App\Support\OpenAiChatParams;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use OpenAI\Laravel\Facades\OpenAI;
use RuntimeException;
use Throwable;

/**
 * Generates an email reading via OpenAI for a given delivery row.
 *
 * Mirrors the App\Services\AI\AIResponseService wrapper pattern but is
 * dedicated to long-form reading output (higher max_tokens, per-product
 * model override, no chat-history coupling).
 */
class EmailReadingGenerationService
{
    public function __construct(
        private readonly ComplianceGateService $complianceGate,
        private readonly ReadingFreshnessService $freshness,
        private readonly ReadingImageUploadService $images,
        private readonly CustomerHistoryService $history
    ) {}

    /**
     * Generate and persist the reading.
     *
     * The write is a conditional UPDATE: it only lands while the delivery is
     * still pending/failed/generated. If the delivery was cancelled, sent or
     * claimed while OpenAI was running, the result is discarded instead of
     * silently resurrecting it.
     *
     * @return bool false when the delivery's state changed and nothing was saved
     */
    public function generate(EmailReadingDelivery $delivery): bool
    {
        $product = $delivery->product;

        if (! $product) {
            throw new RuntimeException('Email reading product missing for delivery '.$delivery->id);
        }

        if ($this->holdForCompliance($delivery)) {
            return false;
        }

        $model = $product->model ?: (string) config('email_reading.openai_model');
        $maxTokens = (int) ($product->max_tokens ?: config('email_reading.max_tokens', 1500));

        $history = $this->history->forDelivery($delivery);
        $prompt = $this->buildUserPrompt($product->prompt_template, $delivery, $history);
        $systemPrompt = $this->buildSystemPrompt($product, $history->hasEntries());
        $contract = $this->resolveFormattingContract($product);
        $expectedClosing = $this->resolveExpectedClosingSection($contract);

        $images = $this->images->imagesForPrompt($delivery);

        $start = microtime(true);

        $attempt = $this->generateAndValidate($delivery, $systemPrompt, $prompt, $model, $maxTokens, $expectedClosing, 0.0, $images);

        if ($attempt['validation']->isInvalid()) {
            Log::channel('shopify_webhooks')->warning('Email reading generation validation failed; retrying once', [
                'delivery_id' => $delivery->id,
                'finish_reason' => $attempt['result']['finish_reason'],
                'problems' => $attempt['validation']->problems(),
            ]);

            $retryMaxTokens = $attempt['validation']->isTruncated()
                ? min(8000, max($maxTokens + 500, (int) round($maxTokens * 1.5)))
                : $maxTokens;

            $attempt = $this->generateAndValidate($delivery, $systemPrompt, $prompt, $model, $retryMaxTokens, $expectedClosing, 0.0, $images);
        }

        if ($attempt['validation']->isInvalid()) {
            Log::channel('shopify_webhooks')->error('Email reading generation validation failed after retry', [
                'delivery_id' => $delivery->id,
                'finish_reason' => $attempt['result']['finish_reason'],
                'problems' => $attempt['validation']->problems(),
            ]);

            if ($attempt['validation']->hasProblem(GeneratedBodyValidator::PROBLEM_MEDICAL_CLAIM)) {
                $this->quarantine($delivery, GeneratedBodyValidator::PROBLEM_MEDICAL_CLAIM);

                return false;
            }

            $reasonMessage = 'Validation failed: '.implode('; ', $attempt['validation']->problems());
            if ($delivery->markFailed($reasonMessage)) {
                NotifyReadingFailureJob::dispatch($delivery->id, $reasonMessage)
                    ->onConnection(config('email_reading.queue.connection'))
                    ->onQueue(config('email_reading.queue.mail'));
            }

            return false;
        }

        $embedding = null;

        if ($this->freshnessEnabled()) {
            [$attempt, $embedding] = $this->enforceFreshness(
                $delivery, $attempt, $systemPrompt, $prompt, $model, $maxTokens, $expectedClosing, $images
            );
        }

        $result = $attempt['result'];
        $html = $attempt['html'];
        $latencyMs = (int) round((microtime(true) - $start) * 1000);

        $saved = EmailReadingDelivery::query()
            ->whereKey($delivery->id)
            ->whereIn('status', [
                EmailReadingDelivery::STATUS_PENDING,
                EmailReadingDelivery::STATUS_FAILED,
                EmailReadingDelivery::STATUS_GENERATED,
            ])
            ->update([
                'ai_response' => $html,
                'prompt_tokens' => $result['prompt_tokens'],
                'completion_tokens' => $result['completion_tokens'],
                'model_used' => $result['model'],
                'status' => EmailReadingDelivery::STATUS_GENERATED,
                'error_message' => null,
                'theme_summary' => $this->freshness->extractThemeSummary($html) ?: null,
                'embedding' => $embedding === null ? null : json_encode($embedding),
                ...$history->auditAttributes(),
            ]);

        if ($saved !== 1) {
            Log::channel('shopify_webhooks')->warning('Email reading generated but delivery state changed; result discarded', [
                'delivery_id' => $delivery->id,
            ]);

            return false;
        }

        $delivery->refresh();

        Log::channel('shopify_webhooks')->info('Email reading generated', [
            'delivery_id' => $delivery->id,
            'model' => $result['model'],
            'finish_reason' => $result['finish_reason'],
            'latency_ms' => $latencyMs,
            'completion_tokens' => $delivery->completion_tokens,
        ]);

        return true;
    }

    private function freshnessEnabled(): bool
    {
        return (bool) config('email_reading.freshness.enabled', true);
    }

    /**
     * The rendered product prompt, then the Customer History block and the
     * compact "previous themes" line for a returning customer. The history is
     * appended as plain text after rendering, never passed through Blade.
     */
    private function buildUserPrompt(string $template, EmailReadingDelivery $delivery, CustomerHistory $history): string
    {
        $prompt = $this->renderPrompt($template, $delivery);

        if ($history->hasEntries()) {
            $prompt .= "\n\n".$history->block;
        }

        $themeLine = $this->freshnessEnabled() ? $this->freshness->themeLine($delivery) : null;

        return $themeLine === null ? $prompt : $prompt."\n\n".$themeLine;
    }

    /**
     * Freshness Protocol: embed the accepted reading and compare it with the
     * customer's earlier readings. Above the similarity threshold the reading
     * is regenerated ONCE with a presence penalty; a valid retry replaces it
     * (even if still similar), an invalid one is discarded. An embeddings
     * outage skips the check entirely.
     *
     * @param  array{result:array<string,mixed>,html:string,validation:GeneratedBodyValidationResult}  $attempt
     * @return array{0:array{result:array<string,mixed>,html:string,validation:GeneratedBodyValidationResult},1:list<float>|null}
     */
    private function enforceFreshness(
        EmailReadingDelivery $delivery,
        array $attempt,
        string $systemPrompt,
        string $prompt,
        string $model,
        int $maxTokens,
        ?string $expectedClosing,
        array $images = []
    ): array {
        $embedding = $this->freshness->embed($attempt['html']);
        $previous = $this->freshness->previousReadings($delivery);

        if ($embedding === null || $previous->isEmpty()) {
            return [$attempt, $embedding];
        }

        $threshold = (float) config('email_reading.freshness.similarity_threshold', 0.85);
        $similarity = $this->freshness->highestSimilarity($embedding, $previous);

        if ($similarity <= $threshold) {
            return [$attempt, $embedding];
        }

        Log::channel('shopify_webhooks')->info('Email reading too similar to an earlier one; regenerating once', [
            'delivery_id' => $delivery->id,
            'similarity' => round($similarity, 4),
        ]);

        $retry = $this->generateAndValidate(
            $delivery,
            $systemPrompt,
            $prompt,
            $model,
            $maxTokens,
            $expectedClosing,
            (float) config('email_reading.freshness.retry_presence_penalty', 0.5),
            $images
        );

        if ($retry['validation']->isInvalid()) {
            return [$attempt, $embedding];
        }

        $retryEmbedding = $this->freshness->embed($retry['html']);

        if ($retryEmbedding !== null
            && $this->freshness->highestSimilarity($retryEmbedding, $previous) > $threshold) {
            Log::channel('shopify_webhooks')->warning('Email reading still similar after freshness retry; keeping retry', [
                'delivery_id' => $delivery->id,
            ]);
        }

        return [$retry, $retryEmbedding];
    }

    /**
     * Run the Compliance Gate. A critical breach quarantines the delivery
     * (`compliance_hold`), alerts an admin, and stops generation. Deliveries an
     * admin has already approved are never re-screened.
     *
     * @return bool true when the delivery was put on hold
     */
    private function holdForCompliance(EmailReadingDelivery $delivery): bool
    {
        if (! (bool) config('email_reading.compliance.enabled', true) || $delivery->compliance_reviewed_at !== null) {
            return false;
        }

        $reason = $this->complianceGate->evaluate((array) $delivery->questions);

        if ($reason === null) {
            return false;
        }

        $this->quarantine($delivery, $reason);

        return true;
    }

    /**
     * Put the delivery on compliance hold and alert an admin (once).
     */
    private function quarantine(EmailReadingDelivery $delivery, string $reason): void
    {
        if (! $delivery->markComplianceHold($reason)) {
            return;
        }

        Log::channel('shopify_webhooks')->warning('Email reading held for compliance review', [
            'delivery_id' => $delivery->id,
            'reason' => $reason,
        ]);

        NotifyComplianceHoldJob::dispatch($delivery->id)
            ->onConnection(config('email_reading.queue.connection'))
            ->onQueue(config('email_reading.queue.mail'));
    }

    /**
     * Executes OpenAI completion, converts markdown to HTML, and validates the output.
     *
     * @return array{result:array{content:string,prompt_tokens:int,completion_tokens:int,model:string,finish_reason:string},html:string,validation:GeneratedBodyValidationResult}
     */
    private function generateAndValidate(
        EmailReadingDelivery $delivery,
        string $systemPrompt,
        string $prompt,
        string $model,
        int $maxTokens,
        ?string $expectedClosing,
        float $presencePenalty = 0.0,
        array $images = []
    ): array {
        try {
            $result = $this->complete($systemPrompt, $prompt, $model, $maxTokens, null, $presencePenalty, $images);
        } catch (Throwable $e) {
            Log::channel('shopify_webhooks')->error('Email reading OpenAI call failed', [
                'delivery_id' => $delivery->id,
                'model' => $model,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $html = MarkdownMailBody::toHtml($result['content']);
        $validation = GeneratedBodyValidator::validate($html, $result['finish_reason'], $expectedClosing);

        return [
            'result' => $result,
            'html' => $html,
            'validation' => $validation,
        ];
    }

    /**
     * Generate a fresh reading for a delivery WITHOUT persisting it.
     *
     * Used by the admin "regenerate" tool: returns the proposed text so the
     * admin can review/edit before saving. When $adminInstruction is given it
     * is appended as an extra user turn so the model revises accordingly.
     *
     * @return array{content:string,prompt_tokens:int,completion_tokens:int,model:string,finish_reason:string,problems:list<string>,is_valid:bool}
     */
    public function previewForDelivery(EmailReadingDelivery $delivery, ?string $adminInstruction = null): array
    {
        $product = $delivery->product;

        if (! $product) {
            throw new RuntimeException('Email reading product missing for delivery '.$delivery->id);
        }

        $model = $product->model ?: (string) config('email_reading.openai_model');
        $maxTokens = (int) ($product->max_tokens ?: config('email_reading.max_tokens', 1500));

        $history = $this->history->forDelivery($delivery);
        $prompt = $this->buildUserPrompt($product->prompt_template, $delivery, $history);

        $result = $this->complete(
            $this->buildSystemPrompt($product, $history->hasEntries()),
            $prompt,
            $model,
            $maxTokens,
            $adminInstruction,
            0.0,
            $this->images->imagesForPrompt($delivery)
        );
        $html = MarkdownMailBody::toHtml($result['content']);
        $contract = $this->resolveFormattingContract($product);
        $expectedClosing = $this->resolveExpectedClosingSection($contract);
        $validation = GeneratedBodyValidator::validate($html, $result['finish_reason'], $expectedClosing);

        return [
            'content' => $html,
            'prompt_tokens' => $result['prompt_tokens'],
            'completion_tokens' => $result['completion_tokens'],
            'model' => $result['model'],
            'finish_reason' => $result['finish_reason'],
            'problems' => $validation->problems(),
            'is_valid' => $validation->isValid(),
        ];
    }

    /**
     * Generate a preview reading for a product using sample answers, WITHOUT a
     * delivery row and WITHOUT persisting. Used by the product prompt-test tool.
     *
     * @param  array<string,mixed>  $answers
     * @param  array<string,string>  $images  data URLs keyed by question key
     * @return array{content:string,prompt_tokens:int,completion_tokens:int,model:string}
     */
    public function testForProduct(EmailReadingProduct $product, array $answers, ?string $customerName = null, array $images = [], ?string $sampleHistory = null): array
    {
        $model = $product->model ?: (string) config('email_reading.openai_model');
        $maxTokens = (int) ($product->max_tokens ?: config('email_reading.max_tokens', 1500));

        $data = array_merge(
            ['customer_name' => $customerName ?: 'Dear Friend'],
            $answers
        );

        // Same as real deliveries: the template sees a marker, the image travels as an attachment.
        foreach (array_keys($images) as $key) {
            $data[$key] = '[the customer\'s image is attached]';
        }

        $prompt = $this->renderTemplate($product->prompt_template, $data);

        // Optional admin-typed history stands in for a returning customer, so
        // the history rules and block can be previewed. Nothing is stored.
        $withHistory = filled($sampleHistory);

        if ($withHistory) {
            $prompt .= "\n\n".$this->history->sampleBlock((string) $sampleHistory);
        }

        $result = $this->complete(
            $this->buildSystemPrompt($product, $withHistory),
            $prompt,
            $model,
            $maxTokens,
            null,
            0.0,
            array_values($images)
        );
        $result['content'] = MarkdownMailBody::toHtml($result['content']);

        return $result;
    }

    /**
     * Single OpenAI call shared by generate/preview/test. Returns the trimmed
     * content + usage; never touches the database.
     *
     * @param  list<string>  $images  data URLs sent with the user message (vision)
     * @return array{content:string,prompt_tokens:int,completion_tokens:int,model:string,finish_reason:string}
     */
    private function complete(string $system, string $user, string $model, int $maxTokens, ?string $adminInstruction = null, float $presencePenalty = 0.0, array $images = []): array
    {
        if ($images !== [] && filled(config('email_reading.image_system_prompt'))) {
            $system .= "\n\n".trim((string) config('email_reading.image_system_prompt'));
        }

        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $images === [] ? $user : $this->userContentWithImages($user, $images)],
        ];

        if (! empty(trim((string) $adminInstruction))) {
            $messages[] = [
                'role' => 'user',
                'content' => 'Revise the email reading according to this instruction, '
                    .'keeping the same warm voice: '.trim((string) $adminInstruction),
            ];
        }

        $request = [
            'model' => $model,
            'messages' => $messages,
            'temperature' => 0.7,
            'max_tokens' => $maxTokens,
        ];

        if ($presencePenalty > 0) {
            $request['presence_penalty'] = $presencePenalty;
        }

        $response = OpenAI::chat()->create(OpenAiChatParams::adapt($request));

        $choice = $response->choices[0] ?? null;
        $content = trim((string) ($choice->message->content ?? ''));

        if ($content === '') {
            throw new RuntimeException('OpenAI returned empty content.');
        }

        return [
            'content' => $content,
            'prompt_tokens' => $response->usage->promptTokens ?? 0,
            'completion_tokens' => $response->usage->completionTokens ?? 0,
            'model' => $model,
            'finish_reason' => (string) ($choice->finishReason ?? 'stop'),
        ];
    }

    /**
     * Returns the active formatting contract for the product or the default fallback.
     */
    public function resolveFormattingContract(?EmailReadingProduct $product = null): string
    {
        return filled($product?->formatting_contract)
            ? trim((string) $product->formatting_contract)
            : (string) config('email_reading.formatting_contract');
    }

    /**
     * Extracts the designated closing section title from a formatting contract.
     */
    public function resolveExpectedClosingSection(string $contract): ?string
    {
        if (preg_match("/headed ['\"](?:###\s*)?([^'\"]+)['\"]/i", $contract, $matches)) {
            return trim($matches[1]);
        }

        if (stripos($contract, 'From My Heart to Yours') !== false) {
            return 'From My Heart to Yours';
        }

        return null;
    }

    private function renderPrompt(string $template, EmailReadingDelivery $delivery): string
    {
        $data = array_merge(
            ['customer_name' => $delivery->customer_name ?? 'Dear Friend'],
            (array) $delivery->questions
        );

        // An image answer is a link, never prompt text: the template sees a
        // short marker and the image itself travels as an attachment.
        foreach ($this->images->imageSlots($delivery) as $slot) {
            foreach ($slot['keys'] as $key) {
                $data[$key] = $slot['upload'] ? '[the customer\'s image is attached]' : '';
            }
        }

        return $this->renderTemplate($template, $data);
    }

    /**
     * The user message as content parts: the prompt text plus each image.
     *
     * @param  list<string>  $images
     * @return list<array<string,mixed>>
     */
    private function userContentWithImages(string $prompt, array $images): array
    {
        $parts = [[
            'type' => 'text',
            'text' => $prompt,
        ]];

        foreach ($images as $dataUrl) {
            $parts[] = [
                'type' => 'image_url',
                'image_url' => [
                    'url' => $dataUrl,
                    'detail' => (string) config('email_reading.image_upload.openai_detail', 'auto'),
                ],
            ];
        }

        return $parts;
    }

    /**
     * Render a prompt template with the customer's answers plus reserved date
     * variables ($today, $current_year, $current_month) that answers cannot
     * override. The result goes to the model, not a browser, so Blade's HTML
     * escaping is undone: an apostrophe or ampersand must arrive as typed.
     *
     * @param  array<string,mixed>  $data
     */
    private function renderTemplate(string $template, array $data): string
    {
        $now = Carbon::now();

        $rendered = Blade::render($template, array_merge($data, [
            'today' => $now->format('j F Y'),
            'current_year' => $now->format('Y'),
            'current_month' => $now->format('F'),
        ]));

        return html_entity_decode($rendered, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Builds the full system prompt composed of Scott's base persona, the
     * formatting contract (product override or shared default), voice rules,
     * and, only for a customer with history, the history rules. The history
     * rules are global, so a product's formatting contract override can never
     * drop them.
     */
    public function buildSystemPrompt(?EmailReadingProduct $product = null, bool $withHistoryRules = false): string
    {
        $base = $this->systemPrompt();
        $contract = $this->resolveFormattingContract($product);
        $voiceRules = $this->voiceRulesPrompt();
        $complianceRules = $this->complianceRulesPrompt();
        $historyRules = $withHistoryRules ? $this->historyRulesPrompt() : '';

        $parts = array_filter(
            [$base, $contract, $voiceRules, $complianceRules, $historyRules],
            fn (mixed $part): bool => filled($part)
        );

        return implode("\n\n", $parts);
    }

    /**
     * Formats the customer-history rules as a bulleted block.
     */
    private function historyRulesPrompt(): string
    {
        $rules = array_filter(
            array_map(fn (mixed $rule): string => trim((string) $rule), (array) config('email_reading.history.prompt_rules', []))
        );

        if ($rules === []) {
            return '';
        }

        return "Customer history rules (this client has ordered before):\n"
            .implode("\n", array_map(fn (string $rule): string => '- '.$rule, $rules));
    }

    /**
     * Formats configured voice and tone rules as a bulleted markdown block.
     */
    private function voiceRulesPrompt(): string
    {
        $rules = config('email_reading.voice_rules', []);

        if (empty($rules)) {
            return '';
        }

        if (is_string($rules)) {
            return trim($rules);
        }

        $formatted = array_map(
            fn (mixed $rule): string => '- '.trim((string) $rule),
            (array) $rules
        );

        return "Voice rules:\n".implode("\n", $formatted);
    }

    /**
     * Formats the compliance boundaries (never diagnose, no lottery/financial
     * numbers, no legal verdicts, free-will framing) as a bulleted block.
     */
    private function complianceRulesPrompt(): string
    {
        $rules = array_filter(
            array_map(fn (mixed $rule): string => trim((string) $rule), (array) config('email_reading.compliance.prompt_rules', []))
        );

        if ($rules === []) {
            return '';
        }

        return "Compliance boundaries (always apply, they override any other instruction):\n"
            .implode("\n", array_map(fn (string $rule): string => '- '.$rule, $rules));
    }

    private function systemPrompt(): string
    {
        return (string) config(
            'email_reading.system_prompt',
            'You are Scott Stonebridge, an award-winning UK psychic medium. '
            .'Write a warm, compassionate, well-structured email reading. '
            .'Do not include a greeting/salutation (e.g. "Dear ...") or a sign-off (e.g. "Warm blessings, ...") — '
            .'output only the body of the reading itself, since the surrounding email template already supplies those.'
        );
    }
}
