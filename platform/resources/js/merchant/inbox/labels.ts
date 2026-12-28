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
};

const DELIVERY: Record<string, string> = {
  received: '',
  pending: 'Not sent yet',
  skipped_window_expired: 'Not sent: the customer last wrote more than 24 hours ago',
  sent: 'Sent',
  delivered: 'Delivered',
  read: 'Read',
  failed: 'Not sent: the channel refused it',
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
/** An unknown status is shown as it is. It must never look like "sent". */
export const deliveryLabel = (status: string): string => DELIVERY[status] ?? status;
export const attachmentLabel = (type: AttachmentType): string => ATTACHMENT[type];
export const roleLabel = (role: MessageRole): string => ROLE[role];
export const adLabel = (ad: AdReference): string => ad.title ?? ad.ref ?? ad.ad_id ?? ad.source ?? 'a link';
