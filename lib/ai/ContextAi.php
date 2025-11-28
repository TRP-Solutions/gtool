<?php

class ContextAi
{
    private string $defaultSourceLanguage;
    private string $defaultDomain;

    public function __construct(string $defaultSourceLanguage = 'en', string $defaultDomain = 'web UI')
    {
        $this->defaultSourceLanguage = $defaultSourceLanguage;
        $this->defaultDomain = $defaultDomain;
    }

    public function generateContext(string $text, ?string $sourceLanguage = null, ?string $domain = null, ?string $extraContext = null): array
    {
        $sourceLanguage = $sourceLanguage ?? $this->defaultSourceLanguage;
        $domain = $domain ?? $this->defaultDomain;

        $description = $this->buildDescriptionWithOpenAi($text, $sourceLanguage, $domain, $extraContext);
        if ($description === null) {
            $description = $this->buildHeuristicDescription($text, $sourceLanguage, $domain, $extraContext);
        }

        return [
            'text' => $text,
            'source_language' => $sourceLanguage,
            'domain' => $domain,
            'extra_context' => $extraContext,
            'description' => $description,
        ];
    }

    private function buildDescriptionWithOpenAi(string $text, string $sourceLanguage, string $domain, ?string $extraContext): ?string
    {
        if (!defined('OPENAI_API_KEY') || OPENAI_API_KEY === '') {
            return null;
        }

        $trimmed = trim($text);
        if ($trimmed === '') {
            return '';
        }

        $isSentence = preg_match('/\s/', $trimmed) === 1;
        $type = $isSentence ? 'sentence' : 'term';

        $promptParts = [];
        $promptParts[] = "You are helping a translation system understand the exact meaning of a $type used in an order management system for car paint shops and auto repair workshops.";
        $promptParts[] = "Source language: $sourceLanguage.";
        $promptParts[] = "Domain / module: $domain.";
        if (!empty($extraContext)) {
            $promptParts[] = "Additional context: $extraContext.";
        }
        $promptParts[] = "Input $type: \"$trimmed\".";
        $promptParts[] = "Return a short English description (maximum about 300 characters) that explains what this $type represents in the order workflow, how it is typically used by body shops / paint shops, and any important nuances. Do not include anything else.";

        $prompt = implode(' ', $promptParts);

        $payload = [
            'model' => 'gpt-4.1-mini',
            'messages' => [
                ['role' => 'system', 'content' => 'You generate concise contextual descriptions of terms or sentences used in an order management system for car paint shops and auto repair workshops. Your descriptions help translation systems choose correct translations. Respond in English.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => 0.2,
        ];

        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . OPENAI_API_KEY,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT => 15,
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
        if (!is_array($data) || empty($data['choices'][0]['message']['content'])) {
            return null;
        }

        return trim((string) $data['choices'][0]['message']['content']);
    }

    private function buildHeuristicDescription(string $text, string $sourceLanguage, string $domain, ?string $extraContext): string
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return '';
        }

        $isSentence = preg_match('/\s/', $trimmed) === 1;
        $type = $isSentence ? 'sentence' : 'term';

        $parts = [];
        $parts[] = "The $type \"$trimmed\" is used in an order management system for car paint shops and auto repair workshops.";
        if (!empty($domain)) {
            $parts[] = "Module or area: $domain.";
        }
        if (!empty($extraContext)) {
            $parts[] = "Extra context: $extraContext.";
        }
        $parts[] = "Use this to pick a translation that fits how body shops and paint shops handle orders and repairs.";

        return implode(' ', $parts);
    }
}
