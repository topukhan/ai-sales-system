<?php

declare(strict_types=1);

namespace App\Application\Tenancy;

use App\Application\Tenancy\Mail\TeamInvitationMail;
use App\Domain\Tenancy\Models\TenantInvitation;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use SensitiveParameter;
use Throwable;

/** Sends the link right away and never through the queue, because a queued mail would store the token in the jobs table. */
final class InvitationMailer
{
    /**
     * The token follows a #, a part of the address that browsers keep to themselves: it reaches no server log and no
     * referrer. The host comes from APP_URL, not from the request, so a forged Host header cannot redirect the link.
     */
    public function link(#[SensitiveParameter] string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/invitation#'.$token;
    }

    /** False when nothing was sent. The invitation stays valid and the inviter can pass the link on. */
    public function send(TenantInvitation $invitation, #[SensitiveParameter] string $link): bool
    {
        if ($this->writesToLog((string) config('mail.default'))) {
            return false;
        }

        try {
            Mail::to($invitation->email)->send(new TeamInvitationMail((string) $invitation->tenant->name, $link, $invitation->expires_at));

            return true;
        } catch (Throwable $failure) {
            // Only the type: a mail error can quote the message, and with it the link.
            Log::warning('An invitation email could not be sent.', ['invitation_id' => $invitation->id, 'error' => $failure::class]);

            return false;
        }
    }

    /** The "log" mailer would write the link to the log file. A chain of mailers may end in it. */
    private function writesToLog(string $mailer): bool
    {
        $config = (array) config("mail.mailers.{$mailer}");

        foreach ((array) ($config['mailers'] ?? []) as $next) {
            if ($this->writesToLog((string) $next)) {
                return true;
            }
        }

        return ($config['transport'] ?? null) === 'log';
    }
}
