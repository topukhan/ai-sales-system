<?php
namespace App\Ai;
use App\Models\Merchant;
/**
 * Structured extraction ONLY. The AI proposes; the backend validates and
 * authorizes (product, availability, pricing, phone, address) before any
 * order exists. Returns null when no order intent is detected, else:
 * ['intent'=>bool,'product_id'=>?int,'quantity'=>int,
 *  'customer_name'=>?string,'phone'=>?string,'address'=>?string,
 *  'intent_type'=>'order|negotiate|cancel|modify|handoff|confirm|question',
 *  'conditional_cancel'=>bool,'negotiate_kind'=>?string,
 *  'requested_discount'=>?string,'modify_address'=>?string,
 *  'modify_phone'=>?string,'modify_quantity'=>?int,'response'=>?string]
 * Prices/totals from the model are never part of this contract.
 */
interface OrderExtractor {
 public function extractOrder(Merchant $merchant, array $history): ?array;
}
