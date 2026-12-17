<?php

namespace Keel\App\Services;

use Keel\Core\Env;

/**
 * Claude through the Messages API.
 *
 * Options every method takes:
 *   model      overrides ANTHROPIC_MODEL for this call
 *   maxTokens  the response ceiling (on current models thinking counts toward it)
 *   system     a system prompt
 *   effort     low, medium, high, xhigh or max (output_config.effort)
 *   timeout    seconds before giving up, fractions allowed (default 30)
 *   fallbacks  true: on a safety refusal the API runs the request again on a fallback model
 *              it picks (server-side fallbacks, beta header server-side-fallback-2026-07-01)
 */
class AiService
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';
    private const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    /** The model that answered the last call (a fallback model, after a refusal). */
    private ?string $lastModel = null;

    /** The usage block of the last successful call (input_tokens, output_tokens, ...). */
    private ?array $lastUsage = null;

    public function complete(string $prompt, array $options = []): string
    {
        $payload = $this->payload([['role' => 'user', 'content' => $prompt]], $options);

        return $this->extractText($this->request($payload, $options));
    }

    /**
     * Text that is JSON matching $schema, through structured outputs (output_config.format).
     * The schema guarantees the shape, not the content: callers still validate what they use.
     *
     * @param array $schema a JSON Schema object; every object in it needs additionalProperties: false
     * @throws \RuntimeException on a failed request or a refusal
     */
    public function completeStructured(string $prompt, array $schema, array $options = []): string
    {
        $payload = $this->payload([['role' => 'user', 'content' => $prompt]], $options);
        $payload['output_config']['format'] = ['type' => 'json_schema', 'schema' => $schema];

        return $this->extractText($this->request($payload, $options));
    }

    public function completeWithImage(string $prompt, string $imagePath, array $options = []): string
    {
        if (!is_file($imagePath)) {
            throw new \RuntimeException('Image file not found.');
        }

        $mimeType = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($imagePath);
        if (!in_array($mimeType, ['image/jpeg', 'image/png'], true)) {
            throw new \RuntimeException('Only JPEG and PNG images are supported for multimodal requests.');
        }

        $contents = file_get_contents($imagePath);
        if ($contents === false) {
            throw new \RuntimeException('Failed to read image file.');
        }

        $payload = $this->payload([[
            'role' => 'user',
            'content' => [
                [
                    'type' => 'image',
                    'source' => [
                        'type' => 'base64',
                        'media_type' => $mimeType,
                        'data' => base64_encode($contents),
                    ],
                ],
                [
                    'type' => 'text',
                    'text' => $prompt,
                ],
            ],
        ]], $options);

        return $this->extractText($this->request($payload, $options));
    }

    public function completeJson(string $prompt, array $options = []): array
    {
        $jsonPrompt = $prompt . "\n\nReturn only valid JSON. Do not include markdown fences or commentary.";
        $text = $this->complete($jsonPrompt, $options);
        $decoded = json_decode($text, true);

        if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException('Anthropic returned malformed JSON: ' . json_last_error_msg());
        }

        return $decoded;
    }

    /** The model id the API reported for the last successful call. */
    public function lastModel(): ?string
    {
        return $this->lastModel;
    }

    /** Token counts the API reported for the last successful call, as it sent them. */
    public function lastUsage(): ?array
    {
        return $this->lastUsage;
    }

    private function payload(array $messages, array $options): array
    {
        $model = trim((string) ($options['model'] ?? ''));
        $payload = [
            'model' => $model !== '' ? $model : $this->model(),
            'max_tokens' => $this->maxTokens($options),
            'messages' => $messages,
        ];

        if (($options['system'] ?? '') !== '') {
            $payload['system'] = (string) $options['system'];
        }

        if (in_array($options['effort'] ?? null, self::EFFORTS, true)) {
            $payload['output_config'] = ['effort' => $options['effort']];
        }

        if (!empty($options['fallbacks'])) {
            $payload['fallbacks'] = 'default';
        }

        return $payload;
    }

    private function request(array $payload, array $options = []): array
    {
        $apiKey = trim((string) Env::get('ANTHROPIC_API_KEY', ''));
        if ($apiKey === '') {
            throw new \RuntimeException('ANTHROPIC_API_KEY is not configured.');
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new \RuntimeException('Failed to encode Anthropic request payload.');
        }

        $headers = [
            'Content-Type: application/json',
            'x-api-key: ' . $apiKey,
            'anthropic-version: 2023-06-01',
        ];

        if (isset($payload['fallbacks'])) {
            $headers[] = 'anthropic-beta: ' . self::FALLBACK_BETA;
        }

        $timeoutMs = (int) round(1000 * max(0.5, (float) ($options['timeout'] ?? 30)));

        $handle = curl_init(self::API_URL);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, 5000),
        ]);

        $rawResponse = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $curlError = curl_error($handle);
        curl_close($handle);

        if ($rawResponse === false || $curlError !== '') {
            $this->logFailure('Anthropic request failed', ['status' => $status, 'curl_error' => $curlError]);
            throw new \RuntimeException('Anthropic request failed or timed out.');
        }

        $decoded = json_decode($rawResponse, true);

        if ($status !== 200) {
            $this->logFailure('Anthropic returned an error response', [
                'status' => $status,
                'body' => $decoded ?? $rawResponse,
            ]);
            throw new \RuntimeException('Anthropic request failed with status ' . $status . '.');
        }

        if (!is_array($decoded)) {
            throw new \RuntimeException('Anthropic returned an unreadable response.');
        }

        if (($decoded['stop_reason'] ?? null) === 'refusal') {
            $this->logFailure('Anthropic declined the request', ['category' => $decoded['stop_details']['category'] ?? null]);
            throw new \RuntimeException('Anthropic declined the request.');
        }

        $this->lastModel = isset($decoded['model']) ? (string) $decoded['model'] : null;
        $this->lastUsage = is_array($decoded['usage'] ?? null) ? $decoded['usage'] : null;

        return $decoded;
    }

    private function extractText(array $response): string
    {
        $parts = $response['content'] ?? [];

        foreach ($parts as $part) {
            if (($part['type'] ?? null) === 'text' && isset($part['text'])) {
                return trim((string) $part['text']);
            }
        }

        throw new \RuntimeException('Anthropic response did not contain any text content.');
    }

    private function model(): string
    {
        // Check this default against Anthropic's current model lineup before shipping.
        return trim((string) Env::get('ANTHROPIC_MODEL', 'claude-sonnet-4-5'));
    }

    private function maxTokens(array $options): int
    {
        return max(1, (int) ($options['maxTokens'] ?? 1024));
    }

    private function logFailure(string $message, array $context): void
    {
        if ((bool) Env::get('APP_DEBUG', false)) {
            error_log('[Keel] ' . $message . ': ' . json_encode($context));
            return;
        }

        $sanitized = $context;
        unset($sanitized['body']);
        error_log('[Keel] ' . $message . ': ' . json_encode($sanitized));
    }
}
