export type OfficialReportType =
  | 'dashboard'
  | 'bank-book'
  | 'general-journal'
  | 'general-ledger'
  | 'trial-balance'
  | 'receivables'
  | 'receivable-aging'
  | 'fund-allocations'
  | 'bank-reconciliations'
  | 'balance-sheet'
  | 'cash-flow'
  | 'real-cash-breakdown';

export type DrillDownTargetType =
  | 'account'
  | 'journal_entry'
  | 'journal_line'
  | 'bank_transaction'
  | 'fund'
  | 'receivable';

export interface OfficialReportMeta {
  type: OfficialReportType;
  label: string;
  category: 'Ringkasan' | 'Buku & Jurnal' | 'Subledger' | 'Laporan Utama';
  description: string;
  usesAsOfDate?: boolean;
  usesBankFilter?: boolean;
  usesAccountFilter?: boolean;
}

export const OFFICIAL_REPORTS_CATALOG: OfficialReportMeta[] = [
  {
    type: 'balance-sheet',
    label: 'Neraca (Laporan Posisi Keuangan)',
    category: 'Laporan Utama',
    description: 'Posisi Aset, Kewajiban, dan Aset Neto (Dana Terikat vs Tidak Terikat) per tanggal.',
    usesAsOfDate: true,
  },
  {
    type: 'cash-flow',
    label: 'Laporan Arus Kas',
    category: 'Laporan Utama',
    description: 'Arus kas masuk dan keluar aktivitas operasi, program, serta transfer internal.',
  },
  {
    type: 'real-cash-breakdown',
    label: 'Rincian Kas Riil',
    category: 'Laporan Utama',
    description: 'Rincian kas per rekening BRI dan alokasi dana riil sesuai kebijakan AD-P04.',
    usesAsOfDate: true,
  },
  {
    type: 'trial-balance',
    label: 'Neraca Saldo (Trial Balance)',
    category: 'Buku & Jurnal',
    description: 'Saldo awal, mutasi debit/kredit periode berjalan, dan saldo akhir per akun COA.',
  },
  {
    type: 'general-journal',
    label: 'Laporan Jurnal Umum',
    category: 'Buku & Jurnal',
    description: 'Daftar lengkap jurnal posted terfilter periode, akun, dan jenis entri.',
  },
  {
    type: 'general-ledger',
    label: 'Laporan Buku Besar',
    category: 'Buku & Jurnal',
    description: 'Mutasi dan saldo berjalan akun COA dengan tautan drill-down forensik.',
    usesAccountFilter: true,
  },
  {
    type: 'bank-book',
    label: 'Laporan Buku Bank',
    category: 'Buku & Jurnal',
    description: 'Mutasi kas/bank per rekening BRI dengan tie-out terhadap akun GL 11xx.',
    usesBankFilter: true,
  },
  {
    type: 'receivables',
    label: 'Laporan Piutang Madrasah',
    category: 'Subledger',
    description: 'Ringkasan tagihan madrasah, pelunasan, waiver, dan saldo piutang GL 1210.',
  },
  {
    type: 'receivable-aging',
    label: 'Laporan Aging Piutang Madrasah',
    category: 'Subledger',
    description: 'Analisis umur piutang 5 bucket (Current hingga >90 hari) per madrasah.',
    usesAsOfDate: true,
  },
  {
    type: 'fund-allocations',
    label: 'Laporan Alokasi & Posisi Dana',
    category: 'Subledger',
    description: 'Alokasi, komitmen, realisasi, pengembalian, dan sisa dana program GL 21xx.',
  },
  {
    type: 'bank-reconciliations',
    label: 'Laporan Ringkasan Rekonsiliasi Bank',
    category: 'Subledger',
    description: 'Ringkasan status rekonsiliasi saldo rekening koran terhadap buku bank.',
    usesBankFilter: true,
  },
  {
    type: 'dashboard',
    label: 'Ringkasan Eksekutif Keuangan',
    category: 'Ringkasan',
    description: 'Snapshot KPI kas, piutang, dana terikat, dan arus kas organisasi.',
  },
];

export interface ReportFilterParams {
  fiscal_period_id?: number;
  date_from?: string;
  date_to?: string;
  as_of_date?: string;
  account_id?: number;
  bank_account_id?: number;
  fund_id?: number;
  include_zero_balance?: boolean;
}

export interface DrillDownResultPayload {
  target?: {
    type?: string;
    id?: number;
    label?: string;
    [key: string]: unknown;
  };
  levels?: Record<string, unknown>;
  journal_entries?: Array<Record<string, unknown>>;
  sources?: Array<Record<string, unknown>>;
  bank_transactions?: Array<Record<string, unknown>>;
  raw_sources?: Array<Record<string, unknown>>;
  [key: string]: unknown;
}
