import type { MoneyValue } from "@/lib/api/types";

/**
 * Money arrives from the API as decimal strings ({ amount: "1250.5000",
 * currency: "LKR" }). These helpers format them for display without ever
 * converting to a floating-point number, so 0.1 + 0.2 problems cannot occur.
 */

/** Mirrors the API rule: non-negative, up to 15 integer digits and 4 decimals. */
export const AMOUNT_PATTERN = /^\d{1,15}(\.\d{1,4})?$/;

/** Rounds a decimal string half-up to `decimals` places (display only). */
export function roundAmount(amount: string, decimals = 2): string {
  const trimmed = amount.trim();
  const negative = trimmed.startsWith("-");
  const [integerPart = "0", fraction = ""] = trimmed.replace(/^[-+]/, "").split(".");
  if (!/^\d+$/.test(integerPart) || !/^\d*$/.test(fraction)) return amount;

  const digits = (fraction + "0".repeat(decimals + 1)).slice(0, decimals + 1);
  let scaled = BigInt(integerPart + digits.slice(0, decimals));
  if (Number(digits[decimals]) >= 5) scaled += BigInt(1);

  const text = scaled.toString().padStart(decimals + 1, "0");
  const whole = text.slice(0, text.length - decimals);
  const cents = text.slice(text.length - decimals);
  const isZero = scaled === BigInt(0);
  return `${negative && !isZero ? "-" : ""}${whole}${decimals > 0 ? `.${cents}` : ""}`;
}

/** "1234567.5" -> "1,234,567.50" */
export function formatAmount(amount: string, decimals = 2): string {
  const rounded = roundAmount(amount, decimals);
  const [whole = "0", cents] = rounded.split(".");
  const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ",");
  return cents === undefined ? grouped : `${grouped}.${cents}`;
}

/** { amount: "1250.5", currency: "LKR" } -> "LKR 1,250.50"; null -> "—" */
export function formatMoney(value: MoneyValue | null | undefined): string {
  if (!value) return "—";
  return `${value.currency} ${formatAmount(value.amount)}`;
}

/** Shows a stored quantity ("12.0000") without trailing zeros ("12", "2.5"). */
export function formatQuantity(quantity: string): string {
  if (!quantity.includes(".")) return quantity;
  return quantity.replace(/\.?0+$/, "");
}
