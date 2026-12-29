<?php

declare(strict_types=1);

namespace App\Infrastructure\Ai;

use App\Domain\Ai\DTOs\AiMessage;
use App\Domain\Ai\DTOs\AiRequest;
use App\Domain\Ai\DTOs\ToolDefinition;
use App\Domain\Ai\DTOs\ToolExchange;

/** Our request in the form of Gemini's generateContent. */
final class GeminiPayload
{
    /** How a message of the shop that the model did not write itself begins. */
    private const WRITTEN_BY = [AiMessage::PERSON => '[written by a person of the shop] ', AiMessage::SYSTEM => '[automatic notice of the shop] '];

    /** @return array<string, mixed> */
    public static function of(AiRequest $request): array
    {
        $calling = ['mode' => 'ANY'] + ($request->mustAnswer ? ['allowedFunctionNames' => [$request->answer->name]] : []);

        return [
            'systemInstruction' => ['parts' => [['text' => $request->system]]],
            'contents' => [...self::messages($request->messages), ...self::rounds($request->rounds)],
            'tools' => [['functionDeclarations' => array_map(self::declaration(...), [...$request->tools, $request->answer])]],
            // ANY: the model always calls a function, so the answer to the customer arrives in a form too.
            'toolConfig' => ['functionCallingConfig' => $calling],
        ];
    }

    /** @return array<string, mixed> */
    private static function declaration(ToolDefinition $tool): array
    {
        // A tool without input has no parameters at all: Gemini takes no empty list of them.
        return ['name' => $tool->name, 'description' => $tool->description]
            + ($tool->rules->fields === [] ? [] : ['parameters' => $tool->rules->schema()]);
    }

    /**
     * @param  list<AiMessage>  $messages
     * @return list<array{role: string, parts: list<array{text: string}>}>
     */
    private static function messages(array $messages): array
    {
        $contents = [];
        foreach ($messages as $message) {
            $role = $message->from === AiMessage::CUSTOMER ? 'user' : 'model';
            $part = ['text' => (self::WRITTEN_BY[$message->from] ?? '').$message->text];
            $last = count($contents) - 1;
            if ($last >= 0 && $contents[$last]['role'] === $role) {
                $contents[$last]['parts'][] = $part;
            } else {
                $contents[] = ['role' => $role, 'parts' => [$part]];
            }
        }

        return $contents;
    }

    /**
     * Each round: the parts of the model exactly as they came, with their thought signatures, then all results.
     *
     * @param  list<list<ToolExchange>>  $rounds
     * @return list<array<string, mixed>>
     */
    private static function rounds(array $rounds): array
    {
        $contents = [];
        foreach ($rounds as $round) {
            $calls = $results = [];
            foreach ($round as $exchange) {
                [$call, $result] = [$exchange->call, $exchange->result];
                $part = json_decode((string) $call->providerValue);
                $id = $part->functionCall->id ?? null;
                $response = ['ok' => $result->ok, 'code' => $result->code, 'data' => (object) $result->data];
                $calls[] = $part;
                $results[] = ['functionResponse' => ($id === null ? [] : ['id' => $id]) + ['name' => $call->name, 'response' => $response]];
            }
            $contents[] = ['role' => 'model', 'parts' => $calls];
            $contents[] = ['role' => 'user', 'parts' => $results];
        }

        return $contents;
    }
}
