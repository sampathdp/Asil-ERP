import type { MoneyValue } from "@/lib/api/types";
import { Permission, type PermissionName } from "@/lib/permissions";

/**
 * Purchasing document kinds, shared by the list, detail and create screens.
 * The route segment is the `kind` in /purchasing/[kind].
 */
export type PurchasingKind = "orders" | "receipts" | "invoices" | "payments" | "credit-notes";

export interface KindConfig {
  kind: PurchasingKind;
  title: string;
  singular: string;
  /** API collection path under /purchasing */
  path: string;
  view: PermissionName;
  create: PermissionName;
  statuses: { value: string; label: string }[];
}

export const kinds: Record<PurchasingKind, KindConfig> = {
  orders: {
    kind: "orders",
    title: "Purchase orders",
    singular: "purchase order",
    path: "/purchasing/purchase-orders",
    view: Permission.PurchaseOrdersView,
    create: Permission.PurchaseOrdersCreate,
    statuses: [
      { value: "draft", label: "Draft" },
      { value: "pending_approval", label: "Pending approval" },
      { value: "approved", label: "Approved" },
      { value: "rejected", label: "Rejected" },
      { value: "partially_received", label: "Partially received" },
      { value: "fully_received", label: "Fully received" },
      { value: "cancelled", label: "Cancelled" },
      { value: "closed", label: "Closed" },
    ],
  },
  receipts: {
    kind: "receipts",
    title: "Goods received notes",
    singular: "goods received note",
    path: "/purchasing/goods-received-notes",
    view: Permission.GoodsReceiptsView,
    create: Permission.GoodsReceiptsCreate,
    statuses: [
      { value: "draft", label: "Draft" },
      { value: "submitted", label: "Submitted" },
      { value: "approved", label: "Approved" },
      { value: "posted", label: "Posted" },
      { value: "cancelled", label: "Cancelled" },
      { value: "reversed", label: "Reversed" },
    ],
  },
  invoices: {
    kind: "invoices",
    title: "Supplier invoices",
    singular: "supplier invoice",
    path: "/purchasing/supplier-invoices",
    view: Permission.SupplierInvoicesView,
    create: Permission.SupplierInvoicesCreate,
    statuses: [
      { value: "draft", label: "Draft" },
      { value: "pending_approval", label: "Pending approval" },
      { value: "approved", label: "Approved" },
      { value: "rejected", label: "Rejected" },
      { value: "posted", label: "Posted" },
      { value: "partially_paid", label: "Partially paid" },
      { value: "fully_paid", label: "Fully paid" },
      { value: "cancelled", label: "Cancelled" },
      { value: "reversed", label: "Reversed" },
    ],
  },
  payments: {
    kind: "payments",
    title: "Supplier payments",
    singular: "supplier payment",
    path: "/purchasing/supplier-payments",
    view: Permission.SupplierPaymentsView,
    create: Permission.SupplierPaymentsCreate,
    statuses: [
      { value: "draft", label: "Draft" },
      { value: "approved", label: "Approved" },
      { value: "posted", label: "Posted" },
      { value: "cancelled", label: "Cancelled" },
      { value: "reversed", label: "Reversed" },
    ],
  },
  "credit-notes": {
    kind: "credit-notes",
    title: "Supplier credit notes",
    singular: "supplier credit note",
    path: "/purchasing/supplier-credit-notes",
    view: Permission.SupplierCreditNotesView,
    create: Permission.SupplierCreditNotesCreate,
    statuses: [
      { value: "draft", label: "Draft" },
      { value: "pending_approval", label: "Pending approval" },
      { value: "approved", label: "Approved" },
      { value: "rejected", label: "Rejected" },
      { value: "posted", label: "Posted" },
      { value: "cancelled", label: "Cancelled" },
      { value: "reversed", label: "Reversed" },
    ],
  },
};

export function isKind(value: string): value is PurchasingKind {
  return value in kinds;
}

/** A workflow button: POST {path}/{id}/{action}. The API enforces the transition again. */
export interface WorkflowAction {
  action: string;
  label: string;
  /** Statuses (or cheque statuses for cheque actions) the button appears in. */
  when: string[];
  permission: PermissionName;
  /** Body key the reason is sent under; absent = no dialog. */
  reasonKey?: "reason" | "exception_reason";
  reasonRequired?: boolean;
  danger?: boolean;
  /** Match against the cheque status instead of the document status. */
  cheque?: boolean;
  /** Only for cheque payments / only for other payments. */
  onlyCheque?: boolean;
  notCheque?: boolean;
}

const P = Permission;

export const workflows: Record<PurchasingKind, WorkflowAction[]> = {
  orders: [
    { action: "submit", label: "Submit for approval", when: ["draft"], permission: P.PurchaseOrdersSubmit },
    { action: "approve", label: "Approve", when: ["pending_approval"], permission: P.PurchaseOrdersApprove },
    { action: "reject", label: "Reject", when: ["pending_approval"], permission: P.PurchaseOrdersReject, reasonKey: "reason", reasonRequired: true, danger: true },
    { action: "cancel", label: "Cancel order", when: ["draft", "pending_approval", "approved"], permission: P.PurchaseOrdersCancel, reasonKey: "reason", danger: true },
    { action: "close", label: "Close order", when: ["partially_received", "fully_received"], permission: P.PurchaseOrdersCancel, reasonKey: "reason" },
  ],
  receipts: [
    { action: "submit", label: "Submit", when: ["draft"], permission: P.GoodsReceiptsSubmit },
    { action: "approve", label: "Approve", when: ["submitted"], permission: P.GoodsReceiptsApprove },
    { action: "post", label: "Post to stock", when: ["approved"], permission: P.GoodsReceiptsPost },
    { action: "cancel", label: "Cancel", when: ["draft", "submitted", "approved"], permission: P.GoodsReceiptsCreate, reasonKey: "reason", danger: true },
    { action: "reverse", label: "Reverse receipt", when: ["posted"], permission: P.GoodsReceiptsReverse, reasonKey: "reason", reasonRequired: true, danger: true },
  ],
  invoices: [
    { action: "submit", label: "Submit for approval", when: ["draft"], permission: P.SupplierInvoicesSubmit },
    { action: "approve", label: "Approve", when: ["pending_approval"], permission: P.SupplierInvoicesApprove, reasonKey: "exception_reason" },
    { action: "reject", label: "Reject", when: ["pending_approval"], permission: P.SupplierInvoicesApprove, reasonKey: "reason", reasonRequired: true, danger: true },
    { action: "post", label: "Post to supplier account", when: ["approved"], permission: P.SupplierInvoicesPost },
    { action: "cancel", label: "Cancel", when: ["draft", "pending_approval", "approved"], permission: P.SupplierInvoicesCreate, reasonKey: "reason", danger: true },
    { action: "reverse", label: "Reverse", when: ["posted"], permission: P.SupplierInvoicesReverse, reasonKey: "reason", reasonRequired: true, danger: true },
  ],
  payments: [
    { action: "approve", label: "Approve", when: ["draft"], permission: P.SupplierPaymentsApprove },
    { action: "post", label: "Post payment", when: ["approved"], permission: P.SupplierPaymentsPost, notCheque: true },
    { action: "cheque/deposit", label: "Mark cheque deposited", when: ["pending"], permission: P.SupplierPaymentsPost, cheque: true, onlyCheque: true },
    { action: "cheque/clear", label: "Cheque cleared", when: ["deposited"], permission: P.SupplierPaymentsPost, cheque: true, onlyCheque: true },
    { action: "cheque/bounce", label: "Cheque bounced", when: ["pending", "deposited", "cleared"], permission: P.SupplierPaymentsPost, cheque: true, onlyCheque: true, reasonKey: "reason", reasonRequired: true, danger: true },
    { action: "cancel", label: "Cancel", when: ["draft", "approved"], permission: P.SupplierPaymentsCreate, reasonKey: "reason", danger: true },
    { action: "reverse", label: "Reverse payment", when: ["posted"], permission: P.SupplierPaymentsReverse, reasonKey: "reason", reasonRequired: true, danger: true },
  ],
  "credit-notes": [
    { action: "submit", label: "Submit for approval", when: ["draft"], permission: P.SupplierCreditNotesCreate },
    { action: "approve", label: "Approve", when: ["pending_approval"], permission: P.SupplierCreditNotesApprove },
    { action: "reject", label: "Reject", when: ["pending_approval"], permission: P.SupplierCreditNotesApprove, reasonKey: "reason", reasonRequired: true, danger: true },
    { action: "post", label: "Post credit", when: ["approved"], permission: P.SupplierCreditNotesPost },
    { action: "cancel", label: "Cancel", when: ["draft", "pending_approval", "approved"], permission: P.SupplierCreditNotesCreate, reasonKey: "reason", danger: true },
    { action: "reverse", label: "Reverse", when: ["posted"], permission: P.SupplierCreditNotesReverse, reasonKey: "reason", reasonRequired: true, danger: true },
  ],
};

/** Workflow buttons available for a document in its current state. */
export function availableActions(
  kind: PurchasingKind,
  doc: { status: string; method?: string; cheque_status?: string | null },
  can: (permission: PermissionName) => boolean,
): WorkflowAction[] {
  const isCheque = doc.method === "cheque";
  return workflows[kind].filter((a) => {
    if (!can(a.permission)) return false;
    if (a.onlyCheque && !isCheque) return false;
    if (a.notCheque && isCheque) return false;
    if (a.cheque) return a.when.includes(doc.cheque_status ?? "") && doc.status !== "cancelled" && doc.status !== "reversed";
    return a.when.includes(doc.status);
  });
}

const STATUS_TONES: Record<string, "neutral" | "warning" | "primary" | "danger" | "success"> = {
  draft: "neutral",
  pending_approval: "warning",
  submitted: "warning",
  approved: "primary",
  rejected: "danger",
  posted: "success",
  partially_received: "primary",
  fully_received: "success",
  partially_paid: "primary",
  fully_paid: "success",
  cancelled: "neutral",
  closed: "neutral",
  reversed: "danger",
  pending: "warning",
  deposited: "primary",
  cleared: "success",
  bounced: "danger",
  matched: "success",
  matched_with_variance: "warning",
  variance: "warning",
  pending_matching: "neutral",
};

export function statusTone(status: string) {
  return STATUS_TONES[status] ?? "neutral";
}

export function humanize(value: string): string {
  const text = value.replace(/_/g, " ");
  return text.charAt(0).toUpperCase() + text.slice(1);
}

// --- decimal-safe arithmetic for form totals (display only; the API recalculates) ---

const SCALE = 4;
const FACTOR = BigInt(10) ** BigInt(SCALE);
const DECIMAL = /^\d{1,15}(\.\d{1,4})?$/;

export function isDecimal(value: string): boolean {
  return DECIMAL.test(value.trim());
}

/** "12.5" -> 125000n (4 decimals). Invalid input counts as zero. */
export function toUnits(value: string): bigint {
  const text = value.trim();
  if (!DECIMAL.test(text)) return BigInt(0);
  const [whole = "0", fraction = ""] = text.split(".");
  return BigInt(whole) * FACTOR + BigInt((fraction + "0000").slice(0, SCALE));
}

export function fromUnits(units: bigint): string {
  const negative = units < BigInt(0);
  const abs = negative ? -units : units;
  const whole = abs / FACTOR;
  const fraction = (abs % FACTOR).toString().padStart(SCALE, "0");
  return `${negative ? "-" : ""}${whole.toString()}.${fraction}`;
}

/** Rounds half-up after multiplying two scale-4 amounts back to scale 4. */
function multiply(a: bigint, b: bigint): bigint {
  const product = a * b;
  const half = FACTOR / BigInt(2);
  return (product + half) / FACTOR;
}

export interface LineInput {
  quantity: string;
  unit_price: string;
  discount_amount?: string;
  tax_rate?: string;
}

/** Line net, tax and total as decimal strings: (qty x price - discount), tax % of net. */
export function lineAmounts(line: LineInput): { subtotal: string; tax: string; total: string } {
  const gross = multiply(toUnits(line.quantity), toUnits(line.unit_price));
  const net = gross - toUnits(line.discount_amount ?? "0");
  const tax = multiply(net > BigInt(0) ? net : BigInt(0), toUnits(line.tax_rate ?? "0")) / BigInt(100);
  return { subtotal: fromUnits(net), tax: fromUnits(tax), total: fromUnits(net + tax) };
}

export function sumAmounts(values: string[]): string {
  return fromUnits(values.reduce((sum, value) => sum + toUnits(value.startsWith("-") ? "0" : value), BigInt(0)));
}

export type { MoneyValue };
