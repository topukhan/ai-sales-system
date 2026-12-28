{!! $tenantName !!} invited you to join their team on {!! config('app.name') !!}.

Open this link to accept:
{!! $link !!}

Log in, or create an account, with the email address this message was sent to.
The link works once and until {{ $expiresAt->format('j F Y, H:i') }} UTC.

If you did not expect this, ignore this message.
