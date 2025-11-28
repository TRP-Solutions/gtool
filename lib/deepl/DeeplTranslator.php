<?php

class DeeplTranslator
{
    private string $apiKey;
    private string $apiUrl;

    public function __construct(string $apiKey, string $apiUrl = 'https://api-free.deepl.com/v2/translate')
    {
        $this->apiKey = $apiKey;
        $this->apiUrl = $apiUrl;
    }

    public function translate(string $text, string $targetLang, ?string $sourceLang = null, ?string $context = null): ?string
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return '';
        }

        $params = [
            'auth_key'    => $this->apiKey,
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
            CURLOPT_TIMEOUT        => 15,
        ]);

        $response = curl_exec($ch);
        if ($response === false) {
            curl_close($ch);
            return null;
        }

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode < 200 || $httpCode >= 300) {
            return null;
        }

        $data = json_decode($response, true);
        if (!is_array($data) || empty($data['translations'][0]['text'])) {
            return null;
        }

        return trim((string) $data['translations'][0]['text']);
    }
}
