import type { AdjustmentReason, MovementType, StockAdjustmentStatus, StockTransferStatus } from "@/lib/api/types";
import { AMOUNT_PATTERN } from "@/lib/money";

/**
 * Inventory display helpers. Quantities stay decimal strings end to end; these
 * helpers only validate and label - every stock rule is enforced by the API.
 */

export const adjustmentReasonLabels: Record<AdjustmentReason, string> = {
  count_variance: "Count variance",
  damaged: "Damaged",
  expired: "Expired",
  lost_or_stolen: "Lost or stolen",
  found: "Found",
  data_correction: "Data correction",
  other: "Other (explain in notes)",
};

export const adjustmentStatusLabels: Record<StockAdjustmentStatus, string> = {
  draft: "Draft",
  submitted: "Awaiting approval",
  rejected: "Rejected",
  posted: "Posted",
  cancelled: "Cancelled",
  reversed: "Reversed",
};

export const transferStatusLabels: Record<StockTransferStatus, string> = {
  draft: "Draft",
  submitted: "Awaiting approval",
  rejected: "Rejected",
  approved: "Approved",
  cancelled: "Cancelled",
  dispatched: "In transit",
  partially_received: "Partially received",
  received: "Received",
  closed_short: "Closed short",
};

/** Movement types the engine posts today (others are reserved for later modules). */
export const movementTypeLabels: Partial<Record<MovementType, string>> = {
  opening_stock: "Opening stock",
  adjustment_in: "Adjustment (increase)",
  adjustment_out: "Adjustment (decrease)",
  transfer_out: "Transfer out",
  transfer_in: "Transfer in",
  transfer_loss: "Transfer shortage",
  reversal_in: "Reversal (in)",
  reversal_out: "Reversal (out)",
};

export type Tone = "neutral" | "success" | "warning" | "danger" | "primary";

export const adjustmentStatusTones: Record<StockAdjustmentStatus, Tone> = {
  draft: "warning",
  submitted: "primary",
  rejected: "danger",
  posted: "success",
  cancelled: "neutral",
  reversed: "neutral",
};

export const transferStatusTones: Record<StockTransferStatus, Tone> = {
  draft: "warning",
  submitted: "primary",
  rejected: "danger",
  approved: "primary",
  cancelled: "neutral",
  dispatched: "warning",
  partially_received: "warning",
  received: "success",
  closed_short: "danger",
};

/**
 * Checks a typed quantity: positive, at most 4 decimals, and a whole number
 * when the unit does not allow decimals. Returns an error message or null.
 */
export function quantityError(value: string, allowsDecimal: boolean): string | null {
  const trimmed = value.trim();
  if (!AMOUNT_PATTERN.test(trimmed)) return "A positive number, up to 4 decimals.";
  if (/^0+(\.0+)?$/.test(trimmed)) return "Must be more than zero.";
  if (!allowsDecimal && /\.\d*[1-9]/.test(trimmed)) return "Whole numbers only for this unit.";
  return null;
}

/**
 * Compares two non-negative decimal strings without floating point.
 * Returns -1, 0 or 1.
 */
export function compareQuantities(a: string, b: string): number {
  const scale = (value: string) => {
    const [whole = "0", fraction = ""] = value.trim().split(".");
    return BigInt(whole + (fraction + "0000").slice(0, 4));
  };
  const left = scale(a);
  const right = scale(b);
  return left === right ? 0 : left < right ? -1 : 1;
}

/** Today's date (YYYY-MM-DD) in Sri Lanka time, the default transaction date. */
export function todayInColombo(now: Date = new Date()): string {
  return new Intl.DateTimeFormat("en-CA", { timeZone: "Asia/Colombo", year: "numeric", month: "2-digit", day: "2-digit" }).format(now);
}

/**
 * Per-line problems a posting was refused for ("lines.1.quantity" => message),
 * as "Line 2: message" strings for display.
 */
export function lineProblems(errors: Record<string, string[]>): string[] {
  return Object.entries(errors).flatMap(([field, messages]) => {
    const match = /^lines\.(\d+)\./.exec(field);
    const prefix = match ? `Line ${Number(match[1]) + 1}: ` : "";
    return messages.map((message) => `${prefix}${message}`);
  });
}
