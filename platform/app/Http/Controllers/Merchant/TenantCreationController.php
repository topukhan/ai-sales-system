<?php

declare(strict_types=1);

namespace App\Http\Controllers\Merchant;

use App\Application\Setup\BusinessCreator;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TenantCreationController extends Controller
{
    public function __construct(private readonly BusinessCreator $creator) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'shop_name' => ['required', 'string', 'max:191'],
            'submission_key' => ['required', 'uuid'],
        ]);

        $created = $this->creator->create((int) $request->user()->id, $data['name'], $data['shop_name'], $data['submission_key']);
        $request->session()->put('active_tenant_id', $created['tenant_id']);

        return response()->json(['tenant_id' => $created['tenant_id'], 'shop_id' => $created['shop_id']], $created['is_new'] ? 201 : 200);
    }
}
