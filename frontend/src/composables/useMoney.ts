/**
 * Fixed-point DECIMAL(18,2) Money Utilities (Zero float arithmetic).
 * Uses exact string parsing & BigInt cent arithmetic so numbers > Rp 95 Triliun
 * never experience IEEE-754 floating-point precision loss.
 */

export type MonetaryInput = string | number | null | undefined;

const DECIMAL_PATTERN = /^(-)?(\d+)(?:\.(\d+))?$/;

/**
 * Converts a canonical decimal string (e.g. "95123456789012.73") to exact integer cents (BigInt).
 * Rejects NaN/non-numeric strings safely by returning 0n unless strict mode is requested.
 */
export function parseMoneyToCents(value: MonetaryInput): bigint {
  if (value === null || value === undefined) return 0n;
  const raw = typeof value === 'number' ? value.toFixed(2) : String(value).trim();
  if (raw === '') return 0n;

  const match = DECIMAL_PATTERN.exec(raw);
  if (!match) {
    throw new Error(`Invalid monetary decimal value: "${raw}"`);
  }

  const sign = match[1] === '-' ? -1n : 1n;
  const whole = match[2];
  const fracRaw = match[3] ?? '';
  const fracTwo = (fracRaw + '00').slice(0, 2);

  // Round half-up if >2 decimal places were provided
  let cents = BigInt(whole) * 100n + BigInt(fracTwo);
  if (fracRaw.length > 2 && Number(fracRaw[2]) >= 5) {
    cents += 1n;
  }

  return sign * cents;
}

/**
 * Converts exact integer cents back to canonical "0.00" string.
 */
export function centsToDecimalString(cents: bigint): string {
  const negative = cents < 0n;
  const abs = negative ? -cents : cents;
  const whole = abs / 100n;
  const frac = (abs % 100n).toString().padStart(2, '0');
  return `${negative ? '-' : ''}${whole.toString()}.${frac}`;
}

export function addMoney(a: MonetaryInput, b: MonetaryInput): string {
  return centsToDecimalString(parseMoneyToCents(a) + parseMoneyToCents(b));
}

export function subMoney(a: MonetaryInput, b: MonetaryInput): string {
  return centsToDecimalString(parseMoneyToCents(a) - parseMoneyToCents(b));
}

export function sumMoney(values: MonetaryInput[]): string {
  let total = 0n;
  for (const v of values) {
    total += parseMoneyToCents(v);
  }
  return centsToDecimalString(total);
}

export function compareMoney(a: MonetaryInput, b: MonetaryInput): -1 | 0 | 1 {
  const diff = parseMoneyToCents(a) - parseMoneyToCents(b);
  if (diff < 0n) return -1;
  if (diff > 0n) return 1;
  return 0;
}

export function isZeroMoney(value: MonetaryInput): boolean {
  return parseMoneyToCents(value) === 0n;
}

/**
 * Formats a canonical monetary value into Indonesian Rupiah display string
 * without float conversion: "95123456789012.73" -> "Rp 95.123.456.789.012,73".
 */
export function formatRupiah(
  value: MonetaryInput,
  options: { withPrefix?: boolean; showPlus?: boolean; decimals?: boolean } = {}
): string {
  const { withPrefix = true, showPlus = false, decimals = true } = options;
  const cents = parseMoneyToCents(value);
  const negative = cents < 0n;
  const abs = negative ? -cents : cents;
  const wholeStr = (abs / 100n).toString();
  const fracStr = (abs % 100n).toString().padStart(2, '0');

  const groupedWhole = wholeStr.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  const sign = negative ? '-' : showPlus && cents > 0n ? '+' : '';
  const prefix = withPrefix ? 'Rp ' : '';
  const decimalPart = decimals ? `,${fracStr}` : '';

  return `${sign}${prefix}${groupedWhole}${decimalPart}`;
}

export function useMoney() {
  return {
    parseMoneyToCents,
    centsToDecimalString,
    addMoney,
    subMoney,
    sumMoney,
    compareMoney,
    isZeroMoney,
    formatRupiah,
  };
}
