import { parseMoneyToCents } from '@/composables/useMoney';
import type { ReceivableRecord } from '@/types/receivables';

export interface InvoiceStatusBadge {
  label: string;
  tone: 'good' | 'warn' | 'bad' | 'info' | 'neutral';
  isOverdue: boolean;
}

/**
 * Determines whether an invoice is overdue using both persisted backend `InvoiceStatus::OVERDUE`
 * and the canonical due_date < today && outstanding_amount > 0 rule (F-M1).
 */
export function isInvoicePastDue(
  inv: Pick<ReceivableRecord, 'status' | 'due_date' | 'outstanding_amount'>,
  todayIso?: string
): boolean {
  if (inv.status === 'paid' || inv.status === 'cancelled' || inv.status === 'reversed' || inv.status === 'draft') {
    return false;
  }
  if (inv.status === 'overdue') {
    return true;
  }
  if (!inv.due_date) {
    return false;
  }
  const today = todayIso ?? new Date().toISOString().slice(0, 10);
  try {
    return inv.due_date < today && parseMoneyToCents(inv.outstanding_amount ?? '0.00') > 0n;
  } catch {
    return false;
  }
}

/**
 * Single authoritative frontend badge mapping aligned 1:1 with backend `InvoiceStatus` enum (F-M1).
 */
export function resolveInvoiceStatusBadge(
  inv: Pick<ReceivableRecord, 'status' | 'due_date' | 'outstanding_amount'>,
  todayIso?: string
): InvoiceStatusBadge {
  const overdue = isInvoicePastDue(inv, todayIso);

  switch (inv.status) {
    case 'paid':
      return { label: 'Lunas', tone: 'good', isOverdue: false };
    case 'cancelled':
      return { label: 'Dibatalkan', tone: 'bad', isOverdue: false };
    case 'reversed':
      return { label: 'Dibalik (Reversed)', tone: 'neutral', isOverdue: false };
    case 'draft':
      return { label: 'Draf', tone: 'neutral', isOverdue: false };
    case 'pending_approval':
      return { label: 'Menunggu Persetujuan', tone: 'warn', isOverdue: false };
    case 'approved':
      return { label: 'Disetujui', tone: 'info', isOverdue: false };
    case 'overdue':
      return { label: 'Jatuh Tempo', tone: 'bad', isOverdue: true };
    case 'partially_paid':
      return overdue
        ? { label: 'Dibayar Sebagian · Jatuh Tempo', tone: 'bad', isOverdue: true }
        : { label: 'Dibayar Sebagian', tone: 'warn', isOverdue: false };
    case 'issued':
    case 'outstanding':
      return overdue
        ? { label: 'Jatuh Tempo', tone: 'bad', isOverdue: true }
        : { label: 'Belum Lunas', tone: 'neutral', isOverdue: false };
    default:
      return { label: inv.status, tone: 'neutral', isOverdue: false };
  }
}
