<?php
declare(strict_types=1);

/** Minimal client for the Anthropic Messages API, using PHP's built-in cURL. */
final class ClaudeClient
{
    public function __construct(
        private string $apiKey,
        private string $model = 'claude-sonnet-5-5',
        private int $timeout = 60,
    ) {}

    /** @return string the text of Claude's reply */
    public function complete(string $system, string $user): string
    {
        $body = json_encode([
            'model' => $this->model,
            'max_tokens' => 1200,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
        ], JSON_THROW_ON_ERROR);

        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => [
                'content-type: application/json',
                'x-api-key: ' . $this->apiKey,
                'anthropic-version: 2023-06-01',
            ],
            CURLOPT_POSTFIELDS => $body,
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new RuntimeException('Could not reach the AI service: ' . $err);
        }
        $data = json_decode((string)$raw, true);
        if ($status !== 200) {
            $msg = $data['error']['message'] ?? ('HTTP ' . $status);
            throw new RuntimeException('The AI service returned an error: ' . $msg);
        }
        $text = '';
        foreach ($data['content'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'];
            }
        }
        return $text;
    }
}
