export type Role = 'owner' | 'admin' | 'staff';
export type AdvanceRule = 'off' | 'ask' | 'required';

export interface Business { id: number; name: string; role: Role }
export interface ShopLink { id: number; name: string }
export interface ActiveBusiness { id: number; role: Role; can_manage: boolean }

/** All the server ever tells about a stored secret. */
export interface SecretPreview { is_set: boolean; last_four: string | null }

export interface ShopDetails { id: number; name: string; timezone: string; currency: string }

export type PaymentMethod = 'bkash' | 'nagad' | 'rocket';
export type PaymentType = 'send_money' | 'payment' | 'cash_out';
export interface PaymentAccount { method: PaymentMethod; type: PaymentType; number: string }

export interface Policy {
  refund_policy_text: string | null;
  handoff_timeout_minutes: number | null;
  cod_enabled: boolean;
  cod_fee: string | null;
  free_delivery_enabled: boolean | null;
  free_delivery_threshold: string | null;
  advance_rule: AdvanceRule | null;
  advance_amount: string | null;
  payment_accounts: PaymentAccount[] | null;
  payment_note: string | null;
}

export interface DeliveryZone { id: number; name: string; charge: string; is_active: boolean }

export interface Channel {
  id: number;
  type: 'website' | 'messenger' | 'whatsapp';
  account_id?: string | null;
  name: string;
  external_identifier: string;
  status: 'active' | 'inactive';
  access_token: SecretPreview;
  connection: 'unconfirmed' | 'confirmed' | 'needs_reconnect';
  connection_label: string;
  /** One or two sentences from the server. Null when it works. */
  problem: string | null;
  /** Of a website only. */
  allowed_addresses?: string[];
  embed_code?: string;
}

export interface StatusRow { key: string; label: string; is_missing: boolean; default: string; blocks: string | null }

export interface AiProvider {
  name: string;
  label: string;
  default_model: string;
}

export interface ShopSetup {
  shop: ShopDetails;
  policy: Policy;
  delivery_zones: DeliveryZone[];
  channels: Channel[];
  ai_key: SecretPreview & { provider: string; model: string | null };
  ai_providers: AiProvider[];
  /** The last failure of the shop's AI, until an answer succeeds or the key is changed. */
  ai_failure: { message: string; since: string } | null;
  status: StatusRow[];
  /** Whole sentences from the server. Empty when it works. */
  server_problems: string[];
}

export interface Member { id: number; role: Role; scope_type: string; shop_scopes: { shop_id: number }[]; user: { id: number; name: string; email: string } }
export interface Invitation { id: number; email: string; role: Role; status: 'pending' | 'accepted' | 'withdrawn' | 'expired' }
export interface NewInvitation extends Invitation { email_sent: boolean; link: string }
