<?php

declare(strict_types=1);

namespace App\Infrastructure\Meta;

/** What came back from one request to Meta, without the texts of Meta. */
final readonly class MetaAnswer
{
    /**
     * @param  array<array-key, mixed>  $data  Empty unless Meta said yes.
     * @param  ?string  $error  Meta's error number, for example "190/463". Null when Meta gave none.
     * @param  ?int  $status  Null: no answer came.
     * @param  bool  $neverLeft  Certain that Meta did not get the request.
     * @param  ?string  $trouble  Short name of a failed connection, for example "timeout".
     */
    public function __construct(
        public array $data = [],
        public ?string $error = null,
        public ?int $status = null,
        public bool $neverLeft = false,
        public ?string $trouble = null,
    ) {}

    public function isOk(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300 && $this->error === null;
    }

    /** For people and logs. */
    public function code(): ?string
    {
        return $this->error ?? $this->trouble ?? ($this->isOk() ? null : "http_{$this->status}");
    }
}
