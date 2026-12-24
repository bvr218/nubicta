<?php

namespace App\Services\Ai;

use App\Services\Mail\CompanyMailer;
use App\Services\Sales\CollectionAutomation;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Cliente de chat compatible con la API de OpenAI (/chat/completions), configurado en
 * Configuracion > General > Inteligencia artificial (app_settings, clave "ia").
 */
class AiClient
{
    private const MAX_DIAGNOSTIC_CONTENT_LENGTH = 100_000;

    private ?array $lastResponseDetails = null;

    public function __construct(private readonly array $settings) {}

    public static function forCurrentCompany(): self
    {
        return new self(CollectionAutomation::settings('ia'));
    }

    public function enabled(): bool
    {
        return (bool) ($this->settings['enabled'] ?? false) && $this->configured();
    }

    public function configured(): bool
    {
        return filled($this->settings['url'] ?? null) && filled($this->settings['token'] ?? null) && filled($this->settings['model'] ?? null);
    }

    public function model(): string
    {
        return trim((string) ($this->settings['model'] ?? ''));
    }

    public function minConfidence(): int
    {
        return max(0, min(100, (int) ($this->settings['min_confidence'] ?? 70)));
    }

    /** @return array<string, mixed>|null */
    public function lastResponseDetails(): ?array
    {
        return $this->lastResponseDetails;
    }

    /** @param list<array{role:string, content:string|list<array<string, mixed>>}> $messages */
    public function chat(array $messages, ?int $timeout = null): string
    {
        $this->lastResponseDetails = null;
        $timeout ??= max(10, (int) ($this->settings['timeout'] ?? 90));
        @set_time_limit($timeout + 30);

        $response = Http::withToken(CompanyMailer::reveal((string) $this->settings['token']))
            ->acceptJson()->timeout($timeout)->connectTimeout(10)
            ->retry(3, fn (int $attempt, Throwable $e) => $e instanceof RequestException
                ? 1000 * min(30, max((int) $e->response->header('Retry-After'), 5 * $attempt)) : 0,
                fn (Throwable $e) => $e instanceof RequestException && $e->response->status() === 429, throw: false)
            ->post($this->endpoint(), ['model' => $this->model(), 'messages' => $messages, 'temperature' => 0]);

        $payload = $response->json();
        $payload = is_array($payload) ? $payload : [];
        $choices = is_array($payload['choices'] ?? null) ? $payload['choices'] : [];
        $choice = is_array($choices[0] ?? null) ? $choices[0] : [];
        $message = is_array($choice) ? ($choice['message'] ?? []) : [];
        $rawContent = is_array($message) ? ($message['content'] ?? null) : null;
        $diagnosticContent = is_string($rawContent) ? preg_replace('/<think>.*?<\/think>/s', '[razonamiento omitido]', $rawContent) : null;
        if ($diagnosticContent === null && is_string($rawContent)) {
            $diagnosticContent = '[No se pudo filtrar el bloque de razonamiento de la respuesta.]';
        }
        $contentTruncated = is_string($diagnosticContent) && mb_strlen($diagnosticContent) > self::MAX_DIAGNOSTIC_CONTENT_LENGTH;
        $providerError = $payload['error'] ?? null;
        $this->lastResponseDetails = [
            'http_status' => $response->status(),
            'response_id' => is_string($payload['id'] ?? null) ? $payload['id'] : null,
            'model' => is_string($payload['model'] ?? null) ? $payload['model'] : null,
            'finish_reason' => is_string($choice['finish_reason'] ?? null) ? $choice['finish_reason'] : null,
            'usage' => is_array($payload['usage'] ?? null) ? $payload['usage'] : null,
            'content_type' => get_debug_type($rawContent),
            'content' => is_string($diagnosticContent)
                ? ($contentTruncated ? mb_substr($diagnosticContent, 0, self::MAX_DIAGNOSTIC_CONTENT_LENGTH) : $diagnosticContent)
                : null,
            'content_truncated' => $contentTruncated,
            'provider_error' => is_array($providerError) ? [
                'type' => is_string($providerError['type'] ?? null) ? $providerError['type'] : null,
                'code' => is_string($providerError['code'] ?? null) ? $providerError['code'] : null,
                'message' => is_string($providerError['message'] ?? null) ? mb_substr($providerError['message'], 0, 1000) : null,
            ] : null,
        ];

        if ($response->status() === 429) {
            throw new RuntimeException('El proveedor de IA rechazó la solicitud por límite de uso (HTTP 429). Espera un momento e intenta de nuevo; los modelos gratuitos permiten pocas solicitudes por minuto.');
        }
        if ($response->failed()) {
            $error = data_get($payload, 'error.message') ?? data_get($payload, 'message') ?? mb_substr($response->body(), 0, 300);
            throw new RuntimeException("HTTP {$response->status()}: ".(is_string($error) ? $error : json_encode($error)));
        }
        $content = $rawContent;
        if (! is_string($content) || trim($content) === '') {
            throw new RuntimeException('La IA respondió sin contenido');
        }

        return $content;
    }

    /** Pide una respuesta JSON y la decodifica (tolera bloques ```json y razonamientos <think>). */
    public function json(array $messages): array
    {
        $text = preg_replace('/<think>.*?<\/think>/s', '', $this->chat($messages));
        if (preg_match('/```(?:json)?\s*(.*?)```/s', $text, $m)) {
            $text = $m[1];
        }
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $data = $start !== false && $end > $start ? json_decode(substr($text, $start, $end - $start + 1), true) : null;
        if (! is_array($data)) {
            throw new RuntimeException('La IA no devolvió un JSON válido');
        }

        return $data;
    }

    private function endpoint(): string
    {
        $url = rtrim(trim((string) $this->settings['url']), '/');

        return str_ends_with($url, '/chat/completions') ? $url : "$url/chat/completions";
    }
}
