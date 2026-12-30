<?php

declare(strict_types=1);

namespace App\Http\Controllers\ChatWidget;

use App\Application\Widget\WidgetSessions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** What the chat box on a shop's website asks. The widget is already checked. */
final class ChatWidgetController extends Controller
{
    public function __construct(private readonly WidgetSessions $sessions) {}

    public function start(Request $request): JsonResponse
    {
        $session = $this->sessions->start($request->attributes->get('widget'));

        return response()->json(['token' => $session['token'], 'expires_at' => $session['expires_at']->toIso8601String()], 201);
    }

    public function preflight(): Response
    {
        return response()->noContent();
    }
}
