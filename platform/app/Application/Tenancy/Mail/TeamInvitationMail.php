<?php

declare(strict_types=1);

namespace App\Application\Tenancy\Mail;

use DateTimeInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use SensitiveParameter;

final class TeamInvitationMail extends Mailable
{
    public function __construct(
        public readonly string $tenantName,
        #[SensitiveParameter] public readonly string $link,
        public readonly DateTimeInterface $expiresAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "You are invited to join {$this->tenantName}");
    }

    public function content(): Content
    {
        return new Content(text: 'emails.team-invitation');
    }
}
