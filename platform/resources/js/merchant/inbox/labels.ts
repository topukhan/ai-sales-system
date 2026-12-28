import type { AdReference, ApologyStatus, AttachmentType, ConversationSummary, Message, MessageRole } from './types';

const STATUS: Record<ConversationSummary['inbox_status'], string> = {
  open: 'Open',
  waiting_customer: 'Waiting for the customer',
  waiting_merchant: 'Waiting for you',
  closed: 'Closed',
};

const WAITING: Record<string, string> = {
  auto_reply_off: 'No automatic replies. Take over to answer.',
  reply_failed: 'The automatic reply failed several times. Take over to answer.',
  delivery_failed: 'A message could not be sent. See the reason below.',
  delivery_unknown: 'Nobody knows if a message arrived. Look in the channel’s own inbox.',
  window_closed: 'A message was not sent, because the customer last wrote more than 24 hours ago.',
  channel_off: 'A message was not sent, because the channel is switched off.',
  channel_cannot_send: 'This channel cannot send messages yet.',
};

const HANDOFF: Record<string, string> = {
  manual_takeover: 'Somebody in the team took it over.',
  refund_ambiguous: 'The customer asks about a refund.',
  policy_missing: 'The customer asks about refunds, and the shop has no text for that yet.',
  unknown_query: 'The AI did not know the answer.',
  output_guard_rejected: 'The answer of the AI was not safe to send.',
  catalog_source_unavailable: 'The products could not be read.',
  ai_missing_credentials: 'The AI has no key.',
  ai_gateway_unavailable: 'The AI could not be reached.',
};

const APOLOGY: Record<ApologyStatus, string> = {
  disabled: '',
  pending: '',
  human_replied: '',
  apology_sent: 'Nobody answered in time. The customer got an apology.',
  apology_not_sent: 'Nobody answered in time. The apology could not be sent.',
  apology_unclear: 'Nobody answered in time. Nobody knows if the apology arrived.',
};

const ATTACHMENT: Record<AttachmentType, string> = {
  image: 'Image',
  audio: 'Voice note or audio',
  video: 'Video',
  file: 'File',
  sticker: 'Sticker',
  location: 'Location',
  unknown: 'Something this inbox cannot show',
};

const ROLE: Record<MessageRole, string> = { customer: 'Customer', assistant: 'Automatic reply', merchant: 'Your team', system: 'Automatic notice' };

export const statusLabel = (chat: ConversationSummary): string => STATUS[chat.inbox_status];
const waitingLabel = (chat: ConversationSummary): string => (chat.waiting_reason === null ? '' : WAITING[chat.waiting_reason] ?? 'Waiting for you.');
/** One line for each thing somebody should know before opening the chat. */
export const reasonLabels = (chat: ConversationSummary): string[] => [
  waitingLabel(chat),
  chat.handoff_reason === null ? '' : HANDOFF[chat.handoff_reason] ?? 'The AI passed it to a person.',
  APOLOGY[chat.timeout_apology_status],
].filter((text) => text !== '');
export const timeLabel = (at: string): string => new Date(at).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
/** It did not arrive, or nobody knows. An automatic message that was not needed any more is no trouble. */
export const isTrouble = ({ role, delivery }: Message): boolean =>
  delivery !== null && (['unknown', 'failed_permanent'].includes(delivery.state) || (role === 'merchant' && delivery.state === 'skipped'));
export const attachmentLabel = (type: AttachmentType): string => ATTACHMENT[type];
export const roleLabel = (role: MessageRole): string => ROLE[role];
export const adLabel = (ad: AdReference): string => ad.title ?? ad.ref ?? ad.ad_id ?? ad.source ?? 'a link';
