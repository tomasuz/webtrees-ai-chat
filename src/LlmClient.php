<?php

/**
 * webtrees AI chat
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

declare(strict_types=1);

namespace Tomasuz\WebtreesAiChat;

use GuzzleHttp\Client;
use JsonException;
use RuntimeException;

use function is_array;
use function is_string;
use function json_decode;
use function rtrim;

/**
 * Minimal client for an OpenAI-compatible chat completions API.
 */
final class LlmClient
{
    public function __construct(
        private readonly string $base_url,
        private readonly string $api_key,
        private readonly string $model,
        private readonly int $timeout,
    ) {
    }

    /**
     * @return list<string> Model identifiers offered by the server.
     */
    public function models(int $timeout = 5): array
    {
        $response = $this->client($timeout)->get('models');
        $data     = $this->decode((string) $response->getBody());
        $models   = [];

        foreach ($data['data'] ?? [] as $model) {
            if (is_array($model) && is_string($model['id'] ?? null)) {
                $models[] = $model['id'];
            }
        }

        return $models;
    }

    /**
     * @param list<array<string,mixed>> $messages
     * @param list<array<string,mixed>> $tools
     * @param bool|null                 $thinking null = server default
     *
     * @return array{message:array<string,mixed>,model:string,prompt_tokens:int,completion_tokens:int}
     *         The assistant message (content and/or tool_calls), the model used and token counts.
     */
    public function chat(array $messages, array $tools, int $max_tokens, float $temperature, bool|null $thinking): array
    {
        $model = $this->model;

        if ($model === '') {
            $model = $this->models()[0] ?? throw new RuntimeException('The server does not offer any model.');
        }

        $body = [
            'model'       => $model,
            'messages'    => $messages,
            'max_tokens'  => $max_tokens,
            'temperature' => $temperature,
        ];

        if ($tools !== []) {
            $body['tools']       = $tools;
            $body['tool_choice'] = 'auto';
        }

        if ($thinking !== null) {
            // llama.cpp / vLLM / Strata extension, used by Qwen chat templates.
            $body['chat_template_kwargs'] = ['enable_thinking' => $thinking];
        }

        $response = $this->client($this->timeout)->post('chat/completions', ['json' => $body]);
        $data     = $this->decode((string) $response->getBody());
        $message  = $data['choices'][0]['message'] ?? null;

        if (!is_array($message)) {
            throw new RuntimeException('Unexpected response from the language model.');
        }

        return [
            'message'           => $message,
            'model'             => is_string($data['model'] ?? null) ? $data['model'] : $model,
            'prompt_tokens'     => (int) ($data['usage']['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($data['usage']['completion_tokens'] ?? 0),
        ];
    }

    private function client(int $timeout): Client
    {
        $headers = [];

        if ($this->api_key !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->api_key;
        }

        return new Client([
            'base_uri'        => rtrim($this->base_url, '/') . '/',
            'timeout'         => $timeout,
            'connect_timeout' => 5,
            'headers'         => $headers,
        ]);
    }

    /**
     * @return array<mixed>
     */
    private function decode(string $json): array
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $ex) {
            throw new RuntimeException('Invalid JSON from the language model: ' . $ex->getMessage(), 0, $ex);
        }

        if (!is_array($data)) {
            throw new RuntimeException('Unexpected response from the language model.');
        }

        return $data;
    }
}
