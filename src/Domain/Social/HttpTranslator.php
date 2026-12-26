<?php

declare(strict_types=1);

namespace Everrond\Domain\Social;

use Everrond\Config\AppConfig;

/**
 * HTTP translation adapter supporting LibreTranslate & DeepL, with safe zero-cost fallback
 * when no external API key is configured.
 */
final readonly class HttpTranslator implements TranslatorInterface
{
    public function __construct(private AppConfig $config) {}

    public function providerName(): string
    {
        return $this->config->getString('translation', 'provider', 'none');
    }

    public function translate(string $text, string $sourceLang, string $targetLang): string
    {
        if ($sourceLang === $targetLang || trim($text) === '') {
            return $text;
        }

        $provider = $this->providerName();
        $endpoint = $this->config->getString('translation', 'endpoint', '');
        $apiKey = $this->config->getString('translation', 'api_key', '');

        if ($provider === 'libretranslate' && $endpoint !== '' && function_exists('curl_init')) {
            $payload = json_encode([
                'q' => $text,
                'source' => $sourceLang,
                'target' => $targetLang,
                'format' => 'text',
                'api_key' => $apiKey,
            ], JSON_THROW_ON_ERROR);

            $translated = $this->postJson($endpoint, $payload, ['Content-Type: application/json']);
            if (is_array($translated) && is_string($translated['translatedText'] ?? null)) {
                return $translated['translatedText'];
            }
        }

        if ($provider === 'deepl' && $endpoint !== '' && $apiKey !== '' && function_exists('curl_init')) {
            $payload = json_encode([
                'text' => [$text],
                'source_lang' => strtoupper($sourceLang),
                'target_lang' => strtoupper($targetLang),
            ], JSON_THROW_ON_ERROR);

            $translated = $this->postJson($endpoint, $payload, [
                'Content-Type: application/json',
                'Authorization: DeepL-Auth-Key ' . $apiKey,
            ]);
            if (is_array($translated) && is_array($translated['translations'] ?? null)) {
                $first = $translated['translations'][0] ?? null;
                if (is_array($first) && is_string($first['text'] ?? null)) {
                    return $first['text'];
                }
            }
        }

        // Safe deterministic fallback when external provider is not configured
        return sprintf('[%s->%s] %s', strtoupper($sourceLang), strtoupper($targetLang), $text);
    }

    /**
     * @param list<string> $headers
     * @return array<string, mixed>|null
     */
    private function postJson(string $url, string $body, array $headers): ?array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
