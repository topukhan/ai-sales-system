<?php

declare(strict_types=1);

namespace App\Http\Controllers\ChatWidget;

use App\Application\Widget\WidgetInbox;
use App\Application\Widget\WidgetMessages;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The messages of a visitor's chat. The widget and the visitor are already checked. */
final class ChatMessagesController extends Controller
{
    public function __construct(private readonly WidgetInbox $inbox, private readonly WidgetMessages $messages) {}

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:64'],
            'text' => ['required_without:button', 'prohibits:button', 'string', 'max:4000'],
            'button' => ['required_without:text', 'string', 'max:100'],
            'seen_through' => ['nullable', 'integer', 'min:0'],
        ]);
        $key = $this->inbox->accept(
            $request->attributes->get('widget'), $request->attributes->get('visitor'), $data['client_id'],
            $data['text'] ?? null, $data['button'] ?? null, isset($data['seen_through']) ? (int) $data['seen_through'] : null,
        );

        return response()->json(['key' => $key], 202);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['after' => ['nullable', 'integer', 'min:0']]);

        return response()->json($this->messages->after($request->attributes->get('visitor'), (int) ($data['after'] ?? 0)));
    }

    public function seen(Request $request): Response
    {
        $data = $request->validate(['through' => ['required', 'integer', 'min:0']]);
        $this->messages->seen($request->attributes->get('visitor'), (int) $data['through']);

        return response()->noContent();
    }
}
