<?php
namespace App\Ai;
use App\Models\Merchant;
interface AiProvider { public function reply(Merchant $merchant, string $message): string; }
