/** Amounts come as text with two decimals. Null means not set, which is never the same as zero. */
export type Money = string | null;
export type OrderStatus = 'PENDING' | 'CONFIRMED' | 'CANCELLED' | 'pending' | 'confirmed' | 'cancelled';
export interface Warning { code: string; message: string }

export interface OrderItem { id: number; product_name_snapshot: string; unit_price: string; quantity: number; line_total: string }

export interface Claim {
  id: number;
  order_id: number | null;
  status: 'submitted' | 'verified' | 'rejected' | 'removed';
  flag: 'after_approval' | 'order_cancelled' | null;
  method: string;
  reference: string | null;
  submitted_amount: Money;
  verified_amount: Money;
  rejection_reason: string | null;
  created_at: string | null;
  picture: 'pending' | 'stored' | 'unavailable' | null;
  picture_note: string | null;
  warnings: Warning[];
}

export interface OrderRow {
  id: number;
  status: OrderStatus;
  version: number;
  customer_name: string;
  normalized_phone: string;
  grand_total: Money;
  advance_paid: Money;
  payment_method: 'cod' | 'prepaid';
  duplicate_phone_warning: boolean;
  created_at: string;
  items: OrderItem[];
  warnings: Warning[];
}

export interface OrderPage { data: OrderRow[]; meta: { current_page: number; last_page: number; total: number } }

export interface Sent { body: string; at: string }

export interface OrderDetail extends OrderRow {
  conversation_id: number | null;
  delivery_address: string;
  delivery_zone_name: string | null;
  subtotal: string;
  delivery_charge: Money;
  cod_fee: Money;
  due_amount: Money;
  overpaid_amount: Money;
  advance_amount: Money;
  advance_at_approval: 'not_asked' | 'received' | 'part_received' | 'not_received' | null;
  approved_at: string | null;
  approved_by: string | null;
  approval_note: string | null;
  cancelled_at: string | null;
  cancelled_by: string | null;
  cancellation_code: 'merchant' | 'customer_request' | 'replaced' | null;
  cancellation_reason: string | null;
  replaces_order_id: number | null;
  replaced_by_order_id: number | null;
  yes: {
    source: 'button' | 'message' | 'member';
    at: string | null;
    member: string | null;
    note: string | null;
    message: Sent | null;
    quote: Sent | null;
    quote_delivery: string | null;
    total_was_unknown: boolean;
  } | null;
  total_sent: { label: string; arrived: boolean; needs_agreement: boolean } | null;
  total_told_at: string | null;
  total_told_by: string | null;
  total_told_note: string | null;
  claims: Claim[];
}

export interface Choice { id: number; name: string }
export interface DraftItem { product_id: number; quantity: number }

export interface Quote {
  id: number;
  draft_version: number;
  result: 'open' | 'accepted' | 'replaced' | 'outdated';
  facts: {
    items: { name: string; quantity: number; unit_price: string; line_total: string }[];
    subtotal: string;
    delivery_charge: Money;
    cod_fee: Money;
    grand_total: Money;
    advance_amount: Money;
    payment_method: 'cod' | 'prepaid';
    replaces_order_id: number | null;
  };
  pressed: { button: 'confirm' | 'change'; message_id: number } | null;
  delivery: { state: string; label: string } | null;
  not_sent?: string | null;
}

export interface Draft {
  draft: {
    version: number;
    items: DraftItem[];
    customer_name: string | null;
    phone: string | null;
    delivery_address: string | null;
    area: string | null;
    delivery_zone_id: number | null;
    payment_method: 'cod' | 'prepaid' | null;
    replaces_order_id: number | null;
  };
  missing: string[];
  stage: 'collecting_details' | 'ready_for_summary' | 'waiting_for_yes' | 'ordered';
  quote: Quote | null;
  products: (Choice & { price: string })[];
  zones: (Choice & { charge: string })[];
  orders: { id: number; status: OrderStatus; grand_total: Money }[];
}
