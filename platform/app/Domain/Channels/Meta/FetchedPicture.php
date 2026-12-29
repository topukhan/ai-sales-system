<?php

declare(strict_types=1);

namespace App\Domain\Channels\Meta;

/** What became of asking for the picture of an attachment. */
final readonly class FetchedPicture
{
    private function __construct(public ?string $bytes, public string $extension, public bool $mayWorkLater) {}

    public static function received(string $bytes, string $extension): self
    {
        return new self($bytes, $extension, false);
    }

    /** Refused, expired or not a picture: asking again will not help. */
    public static function refused(): self
    {
        return new self(null, '', false);
    }

    public static function tryLater(): self
    {
        return new self(null, '', true);
    }
}
