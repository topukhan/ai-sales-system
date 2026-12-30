<?php

declare(strict_types=1);

namespace App\Http\Middleware\Widget;

use App\Application\Widget\WidgetSessions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The visitor behind the token in the Authorization header. Runs after the widget is known. */
final class ResolveVisitor
{
    public function __construct(private readonly WidgetSessions $sessions) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $visitor = $this->sessions->visitor($request->attributes->get('widget'), $request->bearerToken());
        abort_if($visitor === null, 404, 'This chat has ended. Start a new one.');
        $request->attributes->set('visitor', $visitor);

        return $next($request);
    }
}
