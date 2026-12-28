<?php

declare(strict_types=1);

namespace App\Application\Channels;

use App\Domain\Channels\Meta\MetaErrors;

/** The reason Meta gave, for people: its number and what we know about it. */
final class MetaCodeText
{
    public static function of(string $code): string
    {
        return match (true) {
            preg_match('#^-?\d+(/\d+)?$#D', $code) === 1 => trim((MetaErrors::explain($code) ?? '')." (Meta error {$code})"),
            $code === 'timeout' => 'Meta did not answer in time.',
            $code === 'no_connection' => 'This server could not connect to Meta.',
            $code === 'no_answer' => 'The connection to Meta broke before the answer.',
            str_starts_with($code, 'http_') => 'Meta answered with HTTP '.substr($code, 5).' and no reason.',
            default => "Meta gave an answer that cannot be read. ({$code})",
        };
    }
}
