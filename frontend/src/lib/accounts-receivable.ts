import { Permission, type PermissionName } from "@/lib/permissions";
import { formatAmount } from "@/lib/money";

/** Accounts receivable: shared helpers. Money in this API is a plain decimal string in the customer's currency. */

export function arMoney(value: string | null | undefined, currency = "LKR"): string {
  return value === null || value === undefined ? "—" : `${currency} ${formatAmount(value)}`;
}

export type Tone = "neutral" | "success" | "warning" | "danger";

export function paymentStatusTone(status: string): Tone {
  switch (status) {
    case "verified":
      return "success";
    case "submitted":
    case "pending_clearance":
      return "warning";
    case "rejected":
    case "reversed":
      return "danger";
    default:
      return "neutral";
  }
}

export function chequeStatusTone(status: string): Tone {
  switch (status) {
    case "cleared":
      return "success";
    case "received":
    case "deposited":
      return "warning";
    case "dishonoured":
    case "cancelled":
    case "reversed":
      return "danger";
    default:
      return "neutral";
  }
}

export function invoiceStatusTone(status: string): Tone {
  switch (status) {
    case "paid":
      return "success";
    case "overdue":
    case "disputed":
      return "danger";
    case "partially_paid":
      return "warning";
    default:
      return "neutral";
  }
}

export const paymentMethods = [
  { value: "cash", label: "Cash" },
  { value: "bank_transfer", label: "Bank transfer" },
  { value: "cheque", label: "Cheque" },
  { value: "other", label: "Other" },
] as const;

export const paymentStatuses = [
  { value: "draft", label: "Draft" },
  { value: "submitted", label: "Submitted" },
  { value: "pending_clearance", label: "Pending clearance" },
  { value: "verified", label: "Verified" },
  { value: "rejected", label: "Rejected" },
  { value: "reversed", label: "Reversed" },
] as const;

export interface ArPayment {
  id: string;
  number: string;
  customer: { id: string; code: string; name: string };
  method: string;
  method_label: string;
  currency_code: string;
  amount: string;
  reported_amount: string;
  allocated_amount: string;
  unallocated_amount: string;
  collection_date: string;
  reference: string | null;
  bank_name: string | null;
  account_reference: string | null;
  transfer_date: string | null;
  has_slip: boolean;
  status: string;
  status_label: string;
  status_reason: string | null;
  representative: string | null;
  notes?: string | null;
  cheque?: ArCheque | null;
  allocations?: ArAllocation[];
  discrepancy?: { id: string; reported_amount: string; received_amount: string; difference: string; status: string; resolution: string | null } | null;
}

export interface ArCheque {
  id: string;
  cheque_number: string;
  bank_name: string;
  bank_branch: string | null;
  cheque_date: string;
  received_date: string;
  amount: string;
  status: string;
  status_label: string;
  status_reason: string | null;
  deposit_account: string | null;
  deposit_reference: string | null;
  deposited_on: string | null;
  cleared_on: string | null;
  dishonoured_on: string | null;
  payment: { id: string; number: string };
  customer: { name: string };
}

export interface ArAllocation {
  id: string;
  amount: string;
  status: string;
  invoice: { id: string; number: string };
  source: string;
  released_at: string | null;
  release_reason: string | null;
}

export interface ArAccount {
  customer_id: string;
  code: string;
  shop_name: string;
  owner_name: string;
  representative: string | null;
  currency_code: string;
  credit_limit: string;
  credit_period_days: number;
  total_invoiced: string;
  total_credited: string;
  total_collected: string;
  outstanding_balance: string;
  invoice_outstanding: string;
  unallocated_credit: string;
  overdue_balance: string;
  available_credit: string;
}

export interface ArInvoiceRow {
  number: string;
  sales_invoice_id: number;
  invoice_date: string;
  due_date: string;
  total: string;
  outstanding: string;
  days_overdue: number;
  bucket: string;
  payment_status: string;
  currency_code: string;
  customer_name: string;
  customer_id: string;
}

export interface ArStatement {
  company: { name: string; address: string; phone: string | null; email: string | null };
  customer: { id: string; code: string; shop_name: string; owner_name: string; address: string; phone: string | null; currency_code: string };
  period: { from: string; to: string };
  mode: string;
  opening_balance: string;
  lines: { date: string; reference: string | null; type: string; description: string | null; debit: string | null; credit: string | null; balance: string }[];
  outstanding_invoices: ArInvoiceRow[];
  total_debits: string;
  total_credits: string;
  closing_balance: string;
}

/** What the user may do with a payment in its current state. The API re-checks permission, state and maker-checker. */
export interface PaymentAction {
  action: "submit" | "verify" | "reject" | "reverse";
  label: string;
  reason?: boolean;
  danger?: boolean;
}

export function availablePaymentActions(payment: Pick<ArPayment, "status" | "method">, can: (permission: PermissionName) => boolean): PaymentAction[] {
  const P = Permission;
  const actions: PaymentAction[] = [];
  const verifyAllowed = payment.method === "bank_transfer" ? can(P.BankTransfersVerify) : can(P.CustomerPaymentsVerifyCash) || can(P.CollectionsVerify);
  if (payment.status === "draft" && (can(P.CustomerPaymentsSubmit) || can(P.CollectionsSubmit))) {
    actions.push({ action: "submit", label: "Submit for verification" });
  }
  if (payment.status === "submitted") {
    if (verifyAllowed) actions.push({ action: "verify", label: payment.method === "cheque" ? "Accept cheque" : "Verify receipt" });
    if (can(P.CustomerPaymentsReject) || can(P.CollectionsVerify) || can(P.BankTransfersVerify)) actions.push({ action: "reject", label: "Reject", reason: true, danger: true });
  }
  if (payment.status === "pending_clearance" && (can(P.CustomerPaymentsReject) || can(P.CollectionsVerify))) {
    actions.push({ action: "reject", label: "Reject", reason: true, danger: true });
  }
  if (payment.status === "verified" && can(P.CustomerPaymentsReverse)) {
    actions.push({ action: "reverse", label: "Reverse payment", reason: true, danger: true });
  }
  return actions;
}

export const reportNames: { name: string; label: string }[] = [
  { name: "receivables-summary", label: "Receivables summary" },
  { name: "outstanding-invoices", label: "Outstanding invoices" },
  { name: "ageing", label: "Customer ageing" },
  { name: "overdue-balances", label: "Overdue customer balances" },
  { name: "credit-utilization", label: "Credit-limit utilization" },
  { name: "payments-by-date", label: "Payments by date" },
  { name: "payments-by-customer", label: "Payments by customer" },
  { name: "payments-by-representative", label: "Payments by representative" },
  { name: "payments-by-method", label: "Payments by method" },
  { name: "cash-collections", label: "Cash collections" },
  { name: "bank-transfer-collections", label: "Bank transfer collections" },
  { name: "cheque-collections", label: "Cheque collections" },
  { name: "pending-cheque-clearance", label: "Pending cheque clearance" },
  { name: "dishonoured-cheques", label: "Dishonoured cheques" },
  { name: "pending-bank-verification", label: "Pending bank verification" },
  { name: "unallocated-payments", label: "Unallocated customer payments" },
  { name: "customer-advances", label: "Customer advances" },
  { name: "allocation-history", label: "Payment allocation history" },
  { name: "credit-note-summary", label: "Customer credit-note summary" },
  { name: "unallocated-credits", label: "Unallocated customer credits" },
  { name: "collection-performance", label: "Representative collection performance" },
  { name: "daily-collection-summary", label: "Daily collection summary" },
  { name: "collection-discrepancies", label: "Collection discrepancies" },
  { name: "customer-adjustments", label: "Customer account adjustments" },
];
