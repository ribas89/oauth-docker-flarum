<?php

namespace aniNya\I18n\Service\Engine;

use aniNya\I18n\Service\LanguageNames;
use aniNya\I18n\Service\LegacyTranslationEnvelope;

use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;
use RuntimeException;
use Throwable;

class OpenAI implements EngineInterface
{
    protected Client $client;
    protected string $apiKey;
    protected string $model;
    protected string $baseUrl;

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
        $this->apiKey = trim((string) $this->settings->get('ani-nya-i18n.openai_key'));
        $this->model = (string) ($this->settings->get('ani-nya-i18n.openai_model') ?: 'gpt-4o-mini');
        $this->baseUrl = rtrim(
            (string) ($this->settings->get('ani-nya-i18n.openai_base_url') ?: 'https://api.openai.com/v1'),
            '/'
        );

        $this->client = new Client([
            'base_uri' => $this->baseUrl . '/',
            'headers' => [
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Content-Type' => 'application/json',
            ],
            // Some OpenAI-compatible local gateways (including ChatMock)
            // can need several minutes for a complete non-streaming reply.
            // Allow up to ten minutes while failing quickly on connection issues.
            'timeout' => 600,
            'connect_timeout' => 10,
        ]);
    }

    public function translate(string $text, string $targetLang, string $sourceLang = 'auto'): ?string
    {
        if ($this->apiKey === '') {
            throw new EngineException('OpenAI API key is not configured.');
        }

        $template = trim((string) $this->settings->get('ani-nya-i18n.openai_prompt'));
        if ($template === '') {
            $template = "Translate the following text into {target_lang}.\n\n"
                . "Preserve the original meaning, formatting, Markdown, links, code blocks, "
                . "HTML/BBCode placeholders, line breaks, names, URLs and technical identifiers. "
                . "Do not add explanations or commentary.\n\n"
                . "Text:\n{text}";
        }

        $prompt = str_replace(
            ['{target_lang}', '{text}'],
            [LanguageNames::displayName($targetLang), $text],
            $template
        );

        try {
            // Do not start this path with a slash: the configured base URL usually
            // ends in /v1 and a leading slash would discard that path segment.
            $response = $this->client->post('chat/completions', [
                'json' => [
                    'model' => $this->model,
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => 'You are a professional translator. Translate the supplied text into the requested target language by following the user instructions exactly. Do not identify, name, or report the source language. Return only the translated text, preserving all supplied content and formatting. Do not wrap the translation in JSON, Markdown fences, or commentary.'
                                . ($sourceLang === 'auto' ? '' : ' The supplied source text is in ' . LanguageNames::displayName($sourceLang) . '.'),
                        ],
                        [
                            'role' => 'user',
                            'content' => $prompt,
                        ],
                    ],
                    'temperature' => 0.2,
                    'max_tokens' => 4096,
                ],
            ]);

            $body = json_decode((string) $response->getBody(), true);

            if (!is_array($body)) {
                throw new RuntimeException('The API returned invalid JSON.');
            }

            if (!empty($body['error'])) {
                $message = is_array($body['error'])
                    ? ($body['error']['message'] ?? json_encode($body['error']))
                    : (string) $body['error'];

                throw new RuntimeException($message);
            }

            $content = $body['choices'][0]['message']['content'] ?? null;

            if (is_array($content)) {
                $content = implode('', array_map(
                    static fn ($part) => is_array($part) ? ($part['text'] ?? '') : '',
                    $content
                ));
            }

            if (!is_string($content) || trim($content) === '') {
                $reason = $body['choices'][0]['finish_reason'] ?? 'unknown';
                throw new RuntimeException('The API returned no translation (finish reason: ' . $reason . ').');
            }

            // Recover legacy metadata envelopes from older gateway configurations,
            // but deliberately ignore all source-language metadata. New responses
            // are expected to be plain translated text.
            return LegacyTranslationEnvelope::extract($content) ?? trim($content);
        } catch (Throwable $e) {
            throw EngineException::wrap('OpenAI', $e);
        }
    }


    public function getName(): string
    {
        return 'openai';
    }
}
