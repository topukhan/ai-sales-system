<?php

declare(strict_types=1);

namespace App\Http\Middleware\Widget;

use App\Domain\Channels\Models\Channel;
use App\Domain\Channels\Web\WebsiteAddress;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The widget of a shop's website: a channel that is switched on, asked from a website on its list. Tenant and shop come from the
 * channel alone. Only a listed website may read an answer, and no cookie is involved.
 */
final class ResolveWidget
{
    public function __construct(private readonly WebsiteAddress $addresses) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        // A browser's fetch does not ask for JSON by itself, and a refusal must not be a redirect.
        $request->headers->set('Accept', 'application/json');
        $channel = $this->channel((string) $request->route('publicId'));
        $origin = $request->headers->get('Origin');
        $listed = (array) ($channel->config_json['allowed_addresses'] ?? []);
        abort_unless($this->addresses->isListed($origin, $listed), 403, 'This website may not use this chat.');

        // Only a listed website learns that the chat is off. A preflight must pass, or the browser hides the answer.
        if ($channel->active_identifier === null && ! $request->isMethod('OPTIONS')) {
            return response()->json(['message' => 'This chat is switched off.'], 403, $this->headers((string) $origin));
        }

        $request->attributes->set('widget', $channel);
        $response = $next($request);
        $response->headers->add($this->headers((string) $origin));

        return $response;
    }

    private function channel(string $publicId): Channel
    {
        $websites = Channel::query()->where('type', 'website');

        $channel = (clone $websites)->where('active_identifier', $publicId)->first()
            ?? $websites->where('external_identifier', $publicId)->orderBy('id')->first();

        // The database ignores case and trailing spaces. The limits do not, so only the exact ID counts.
        return $channel?->external_identifier === $publicId ? $channel : abort(404, 'There is no such chat.');
    }

    /** @return array<string, string> */
    private function headers(string $origin): array
    {
        return [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type',
            'Access-Control-Max-Age' => '600',
            'Vary' => 'Origin',
            'Cache-Control' => 'no-store, private',
        ];
    }
}
