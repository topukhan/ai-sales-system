export type InboxStatus = 'open' | 'waiting_customer' | 'waiting_merchant' | 'closed';
export type HandlingMode = 'ai' | 'human';
export type MessageRole = 'customer' | 'assistant' | 'merchant' | 'system';
export type AttachmentType = 'image' | 'audio' | 'video' | 'file' | 'sticker' | 'location' | 'unknown';
/** `unassigned`: not closed, and nobody takes care of it. */
export type StatusFilter = '' | 'open' | 'human' | 'waiting_merchant' | 'unassigned' | 'closed';
export type ApologyStatus = 'disabled' | 'pending' | 'apology_sent' | 'apology_not_sent' | 'apology_unclear' | 'human_replied';

export interface ConversationSummary {
  id: number;
  channel_type: string;
  customer_label: string;
  inbox_status: InboxStatus;
  handling_mode: HandlingMode;
  assigned_user_id: number | null;
  assigned_to: string | null;
  waiting_reason: string | null;
  /** Why the AI cannot answer this chat at the moment. */
  ai_outage_reason: string | null;
  open_questions: number;
  pending_orders: number;
  can_retry: boolean;
  /** Why the chat went to a person. Null when no handover is open. */
  handoff_reason: string | null;
  takeover_status: string;
  timeout_apology_status: ApologyStatus;
  last_customer_message_at: string | null;
}

export interface AdReference { source: string | null; ad_id: string | null; title: string | null; ref: string | null }
export interface Delivery { state: string; label: string }
export interface Message {
  id: number;
  role: MessageRole;
  body: string;
  attachments: { type: AttachmentType }[];
  /** Null for messages of the customer. The label comes from the server. */
  delivery: Delivery | null;
  created_at: string;
  /** Set when the message was taken as a claim of a payment. */
  claim?: { id: number; order_id: number | null; status: string } | null;
}
/** Something the AI did not know and asked the shop. */
export interface Question {
  id: number;
  question: string;
  state: 'open' | 'answered';
  answer: string | null;
  answered_by: string | null;
  answered_at: string | null;
  /** Why an answer given now would not reach the customer. */
  blocked: string | null;
  /** What became of the answer. */
  delivery: string | null;
}
export interface Assignee { user_id: number; name: string; role: string }

export interface ConversationDetail {
  conversation: ConversationSummary & { ad_reference: AdReference | null };
  messages: Message[];
  authorized_assignees: Assignee[];
  questions: Question[];
}

export interface PageInfo { current_page: number; last_page: number; total: number }
export interface ConversationPage {
  unanswered_handoff_count: number;
  unprocessed_messages: number;
  /** The worker or the scheduler stopped. That concerns every shop on the server. */
  server_problems: string[];
  channel_problems: string[];
  data: ConversationSummary[];
  meta: PageInfo;
}
