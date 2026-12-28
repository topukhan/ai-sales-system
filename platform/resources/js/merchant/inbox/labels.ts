import type { AdReference, AttachmentType, ConversationSummary, MessageRole } from './types';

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
export const waitingLabel = (chat: ConversationSummary): string => (chat.waiting_reason === null ? '' : WAITING[chat.waiting_reason] ?? 'Waiting for you.');
export const attachmentLabel = (type: AttachmentType): string => ATTACHMENT[type];
export const roleLabel = (role: MessageRole): string => ROLE[role];
export const adLabel = (ad: AdReference): string => ad.title ?? ad.ref ?? ad.ad_id ?? ad.source ?? 'a link';
