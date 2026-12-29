import { RequestError } from '../api';
import type { Money, OrderStatus } from './types';

export const money = (amount: Money, currency: string): string =>
  amount === null ? 'Not set' : `${currency} ${amount.replace(/\.00$/, '')}`;

export const hasMoney = (amount: Money): boolean => amount !== null && Number(amount) > 0;

export const statusOf = (status: OrderStatus): 'pending' | 'confirmed' | 'cancelled' =>
  status.toLowerCase() as 'pending' | 'confirmed' | 'cancelled';

export const statusText = { pending: 'Waiting for approval', confirmed: 'Approved', cancelled: 'Cancelled' } as const;
export const statusBadge = { pending: 'badge-amber', confirmed: 'badge-green', cancelled: 'badge-slate' } as const;

/** How long ago an order came in. Nothing cancels an old one, so the age has to be seen. */
export function age(since: string, now: number = Date.now()): string {
  const minutes = Math.max(0, Math.floor((now - new Date(since).getTime()) / 60_000));
  const say = (count: number, unit: string): string => `${count} ${unit}${count === 1 ? '' : 's'} old`;
  if (minutes < 60) return say(minutes, 'minute');
  if (minutes < 60 * 24) return say(Math.floor(minutes / 60), 'hour');
  return say(Math.floor(minutes / (60 * 24)), 'day');
}

export const messageOf = (error: unknown): string =>
  error instanceof RequestError ? error.message : 'Something went wrong. Reload the page.';
