<?php

declare(strict_types=1);

namespace App\Domain\Ai\DTOs;

/**
 * What a tool takes. The same list describes it to the model and checks what comes back. A field is
 * {type: text|number|texts, description: string, options?: list<string>}; every field is required.
 */
final readonly class InputRules
{
    private const MAXIMUM_TEXTS = 10;

    /** @param  array<string, array{type: string, description: string, options?: list<string>}>  $fields */
    public function __construct(public array $fields) {}

    /** @return array<string, mixed> As a JSON Schema. */
    public function schema(): array
    {
        $properties = [];
        foreach ($this->fields as $name => $field) {
            $properties[$name] = ['description' => $field['description']] + match ($field['type']) {
                'number' => ['type' => 'integer'],
                'texts' => ['type' => 'array', 'items' => ['type' => 'string']],
                default => ['type' => 'string'] + (isset($field['options']) ? ['enum' => $field['options']] : []),
            };
        }

        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($this->fields)];
    }

    /** @param  array<array-key, mixed>  $arguments */
    public function accepts(array $arguments): bool
    {
        if (array_diff_key($arguments, $this->fields) !== [] || array_diff_key($this->fields, $arguments) !== []) {
            return false;
        }
        foreach ($this->fields as $name => $field) {
            $value = $arguments[$name];
            $isRight = match ($field['type']) {
                'number' => is_int($value),
                'texts' => is_array($value) && array_is_list($value) && $value !== [] && count($value) <= self::MAXIMUM_TEXTS
                    && count(array_filter($value, self::isText(...))) === count($value),
                default => self::isText($value) && (! isset($field['options']) || in_array($value, $field['options'], true)),
            };
            if (! $isRight) {
                return false;
            }
        }

        return true;
    }

    private static function isText(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
