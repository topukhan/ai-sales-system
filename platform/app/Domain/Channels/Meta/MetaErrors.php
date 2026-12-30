<?php

declare(strict_types=1);

namespace App\Domain\Channels\Meta;

use App\Domain\Channels\Sending\SendOutcome;

/**
 * What the error numbers of Meta mean for a message, and what to tell a person. The texts Meta sends are never shown
 * or stored, because they can repeat what was in the request.
 *
 * TryLater is only for answers that prove Meta did not take the message. A number that is not listed is Refused when Meta
 * blames the request (HTTP 4xx): the message was not taken, but nothing says that trying again would help.
 */
final class MetaErrors
{
    private const BUSY = 'Meta allows no more requests for now.';

    private const WINDOW = 'More than 24 hours have passed since the customer wrote.';

    private const NOT_REVIEWED = 'The app is in development mode, so only people with a role in the app can get messages.';

    private const PAYMENT = 'The WhatsApp account has a problem with its payment method.';

    /** @var array<string, array{SendOutcome, string}> "code/subcode" comes before "code". */
    private const KNOWN = [
        '0' => [SendOutcome::NeedsReconnect, 'The access token is not valid any more.'],
        '1' => [SendOutcome::Unclear, 'Meta had an internal error.'],
        '2' => [SendOutcome::Unclear, 'Meta was out of service for a moment.'],
        '4' => [SendOutcome::TryLater, self::BUSY],
        '17' => [SendOutcome::TryLater, self::BUSY],
        '32' => [SendOutcome::TryLater, self::BUSY],
        '613' => [SendOutcome::TryLater, self::BUSY],
        '613/2018338' => [SendOutcome::Refused, 'Meta warns that messages of this page annoy people.'],
        '1200' => [SendOutcome::TryLater, 'Meta could not send it at that moment.'],
        '80006' => [SendOutcome::TryLater, self::BUSY],
        '80007' => [SendOutcome::TryLater, self::BUSY],
        '10' => [SendOutcome::Refused, 'The app has no permission to send messages for this page or number.'],
        '10/2018065' => [SendOutcome::WindowClosed, self::WINDOW],
        '10/2018278' => [SendOutcome::WindowClosed, self::WINDOW],
        '10/1893063' => [SendOutcome::Refused, 'Meta does not let this page send messages for now.'],
        '100' => [SendOutcome::Refused, 'Meta did not accept the request.'],
        '100/2018001' => [SendOutcome::Refused, 'This customer does not belong to this page.'],
        '102' => [SendOutcome::NeedsReconnect, 'The access token is not valid any more.'],
        '190' => [SendOutcome::NeedsReconnect, 'The access token has expired or was withdrawn.'],
        '200' => [SendOutcome::Refused, 'The app has no permission to send messages for this page or number.'],
        '200/2018028' => [SendOutcome::Refused, self::NOT_REVIEWED],
        '10/2018028' => [SendOutcome::Refused, self::NOT_REVIEWED],
        '368' => [SendOutcome::Refused, 'Meta blocked this page or account for breaking its rules.'],
        '551' => [SendOutcome::Refused, 'This person cannot get messages from the page right now.'],
        '130429' => [SendOutcome::TryLater, self::BUSY],
        '131000' => [SendOutcome::Unclear, 'Meta had an internal error.'],
        '131016' => [SendOutcome::Unclear, 'Meta was out of service for a moment.'],
        '131042' => [SendOutcome::Refused, self::PAYMENT],
        '131047' => [SendOutcome::WindowClosed, self::WINDOW],
        '131056' => [SendOutcome::TryLater, 'Too many messages went to this customer in a short time.'],
    ];

    public static function outcome(string $code, int $httpStatus): SendOutcome
    {
        return self::find($code)[0] ?? ($httpStatus >= 500 ? SendOutcome::Unclear : SendOutcome::Refused);
    }

    /** @return ?string One sentence. Null for a number we do not know. */
    public static function explain(?string $code): ?string
    {
        return $code === null ? null : self::find($code)[1] ?? null;
    }

    /** @return ?array{SendOutcome, string} */
    private static function find(string $code): ?array
    {
        return self::KNOWN[$code] ?? self::KNOWN[strtok($code, '/')] ?? null;
    }
}
