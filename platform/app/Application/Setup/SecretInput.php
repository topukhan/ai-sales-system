<?php

declare(strict_types=1);

namespace App\Application\Setup;

/**
 * One rule for every secret in a form: an empty field keeps the stored value, because the page cannot show it.
 * Removing it is a field of its own, "remove_" and the name.
 */
final class SecretInput
{
    /** @return array<string, list<string>> */
    public static function rules(string $field): array
    {
        return [
            // Visible characters only: a line break or space is a copying mistake, and no provider accepts it.
            $field => ['nullable', 'string', 'max:1024', 'regex:/^[\x21-\x7E]+$/D', "prohibited_if_accepted:remove_{$field}"],
            "remove_{$field}" => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(string $field): array
    {
        return [
            "{$field}.regex" => 'Copy the value again. It must not contain spaces or line breaks.',
            "{$field}.prohibited_if_accepted" => 'Enter a new value or remove the stored one, not both.',
        ];
    }

    /**
     * What to store, as an array to merge into the model's attributes. Empty when the stored value stays.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, ?string>
     */
    public static function change(array $data, string $field, string $column): array
    {
        return match (true) {
            (bool) ($data["remove_{$field}"] ?? false) => [$column => null],
            isset($data[$field]) => [$column => $data[$field]],
            default => [],
        };
    }
}
