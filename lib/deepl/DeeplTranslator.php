<?php

class DeeplTranslator
{
    private string $apiKey;
    private string $apiUrl;
    private ?string $lastError = null;

    public function __construct(string $apiKey, string $apiUrl = 'https://api-free.deepl.com/v2/translate')
    {
        $this->apiKey = $apiKey;
        $this->apiUrl = $apiUrl;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function translate(string $text, string $targetLang, ?string $sourceLang = null, ?string $context = null): ?string
    {
        $this->lastError = null;

        $trimmed = trim($text);
        if ($trimmed === '') {
            return '';
        }

        $params = [
            'text'        => $trimmed,
            'target_lang' => strtoupper($targetLang),
        ];

        if (!empty($sourceLang)) {
            $params['source_lang'] = strtoupper($sourceLang);
        }

        if (!empty($context)) {
            $params['context'] = $context;
        }

        $ch = curl_init($this->apiUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_HTTPHEADER     => [
                'Authorization: DeepL-Auth-Key ' . $this->apiKey,
                'Content-Type: application/x-www-form-urlencoded',
            ],
            CURLOPT_TIMEOUT        => 15,
        ]);

        $response = curl_exec($ch);
        if ($response === false) {
            $this->lastError = 'cURL error while calling DeepL API.';
            // Explicitly close the handle on PHP versions lower than 8.4.
            if (defined('PHP_VERSION_ID') && PHP_VERSION_ID < 80400) {
                curl_close($ch);
            }
            return null;
        }

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // On PHP < 8.4 we close the handle manually; on newer versions
        // we rely on CurlHandle being closed automatically on destruction.
        if (defined('PHP_VERSION_ID') && PHP_VERSION_ID < 80400) {
            curl_close($ch);
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $snippet = substr($response, 0, 500);
            if ($httpCode === 429 && ($snippet === '' || $snippet === false)) {
                $this->lastError = 'DeepL HTTP error 429 (Too Many Requests / rate limit exceeded).';
            } else {
                $this->lastError = 'DeepL HTTP error ' . $httpCode . ' with response: ' . $snippet;
            }
            return null;
        }

        $data = json_decode($response, true);
        if (!is_array($data) || empty($data['translations'][0]['text'])) {
            $this->lastError = 'DeepL response JSON could not be parsed or contained no translations.';
            return null;
        }

        return trim((string) $data['translations'][0]['text']);
    }
}
