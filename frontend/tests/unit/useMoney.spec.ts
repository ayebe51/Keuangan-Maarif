import { describe, expect, it } from 'vitest';
import {
  addMoney,
  compareMoney,
  formatRupiah,
  isZeroMoney,
  parseMoneyToCents,
  subMoney,
  sumMoney,
} from '@/composables/useMoney';

describe('useMoney (DECIMAL(18,2) fixed-point precision)', () => {
  it('preserves exact precision above Rp 95 Triliun without IEEE-754 drift', () => {
    const huge = '95123456789012.73';
    expect(parseMoneyToCents(huge)).toBe(9512345678901273n);
    expect(formatRupiah(huge)).toBe('Rp 95.123.456.789.012,73');
    expect(addMoney(huge, '0.27')).toBe('95123456789013.00');
    expect(subMoney('95123456789013.00', '0.27')).toBe(huge);
  });

  it('handles classic 0.1 + 0.2 floating point pitfall accurately', () => {
    expect(addMoney('0.10', '0.20')).toBe('0.30');
    expect(sumMoney(['852000.00', '148000.50', '-0.50'])).toBe('1000000.00');
    expect(compareMoney('100.00', '99.99')).toBe(1);
    expect(isZeroMoney('0.00')).toBe(true);
  });

  it('formats negative and positive values cleanly in Rupiah', () => {
    expect(formatRupiah('-5539.00')).toBe('-Rp 5.539,00');
    expect(formatRupiah('852000.00', { showPlus: true })).toBe('+Rp 852.000,00');
    expect(formatRupiah('81197552.20', { withPrefix: false })).toBe('81.197.552,20');
  });

  it('throws on malformed monetary input', () => {
    expect(() => parseMoneyToCents('abc')).toThrow();
  });
});
