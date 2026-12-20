import { Permission, type PermissionName } from "@/lib/permissions";

/**
 * Sales document kinds shared by the list, detail and create screens.
 * The route segment is the `kind` in /sales/[kind].
 */
export type SalesKind = "quotations" | "orders" | "picks" | "dispatches" | "invoices";

export interface SalesKindConfig {
  kind: SalesKind;
  title: string;
  singular: string;
  /** API collection path */
  path: string;
  view: PermissionName;
  create: PermissionName;
  /** Created from the sales order (not from scratch) */
  fromOrder: boolean;
  statuses: { value: string; label: string }[];
}

export const salesKinds: Record<SalesKind, SalesKindConfig> = {
  quotations: {
    kind: "quotations",
    title: "Quotations",
    singular: "quotation",
    path: "/sales/quotations",
    view: Permission.SalesQuotationsView,
    create: Permission.SalesQuotationsCreate,
    fromOrder: false,
    statuses: [
      { value: "draft", label: "Draft" },
      { value: "submitted", label: "Pending approval" },
      { value: "approved", label: "Approved" },
      { value: "sent", label: "Sent to customer" },
      { value: "accepted", label: "Accepted" },
      { value: "converted", label: "Converted to order" },
      { value: "rejected", label: "Rejected" },
      { value: "expired", label: "Expired" },
      { value: "cancelled", label: "Cancelled" },
    ],
  },
  orders: {
    kind: "orders",
    title: "Sales orders",
    singular: "sales order",
    path: "/sales/orders",
    view: Permission.SalesOrdersView,
    create: Permission.SalesOrdersCreate,
    fromOrder: false,
    statuses: [
      { value: "draft", label: "Draft" },
      { value: "submitted", label: "Pending approval" },
      { value: "approved", label: "Approved" },
      { value: "partially_reserved", label: "Partially reserved" },
      { value: "reserved", label: "Reserved" },
      { value: "picking", label: "Picking" },
      { value: "partially_dispatched", label: "Partially dispatched" },
      { value: "dispatched", label: "Dispatched" },
      { value: "partially_invoiced", label: "Partially invoiced" },
      { value: "invoiced", label: "Invoiced" },
      { value: "completed", label: "Completed" },
      { value: "rejected", label: "Rejected" },
      { value: "cancelled", label: "Cancelled" },
    ],
  },
  picks: {
    kind: "picks",
    title: "Pick lists",
    singular: "pick list",
    path: "/sales/picks",
    view: Permission.SalesPickingView,
    create: Permission.SalesPickingCreate,
    fromOrder: true,
    statuses: [
      { value: "open", label: "Open" },
      { value: "completed", label: "Completed" },
      { value: "cancelled", label: "Cancelled" },
    ],
  },
  dispatches: {
    kind: "dispatches",
    title: "Dispatches",
    singular: "dispatch",
    path: "/sales/dispatches",
    view: Permission.SalesDispatchesView,
    create: Permission.SalesDispatchesCreate,
    fromOrder: true,
    statuses: [
      { value: "draft", label: "Draft" },
      { value: "posted", label: "Posted" },
      { value: "cancelled", label: "Cancelled" },
      { value: "reversed", label: "Reversed" },
    ],
  },
  invoices: {
    kind: "invoices",
    title: "Sales invoices",
    singular: "sales invoice",
    path: "/sales/invoices",
    view: Permission.SalesInvoicesView,
    create: Permission.SalesInvoicesCreate,
    fromOrder: true,
    statuses: [
      { value: "draft", label: "Draft" },
      { value: "issued", label: "Issued" },
      { value: "cancelled", label: "Cancelled" },
    ],
  },
};

export function isSalesKind(value: string): value is SalesKind {
  return value in salesKinds;
}

/** A workflow button: POST {path}/{id}/{action}. The API enforces the transition, permission and maker-checker again. */
export interface SalesAction {
  action: string;
  label: string;
  when: string[];
  permission: PermissionName;
  /** Body key the reason is sent under; absent = no dialog. */
  reasonKey?: "reason" | "credit_override_reason";
  danger?: boolean;
  /** Only when the order was blocked by the credit limit and the user may override. */
  needsCreditOverride?: boolean;
}

const P = Permission;

export const salesWorkflows: Record<SalesKind, SalesAction[]> = {
  quotations: [
    { action: "submit", label: "Submit for approval", when: ["draft"], permission: P.SalesQuotationsSubmit },
    { action: "approve", label: "Approve", when: ["submitted"], permission: P.SalesQuotationsApprove },
    { action: "reject", label: "Reject", when: ["submitted"], permission: P.SalesQuotationsReject, reasonKey: "reason", danger: true },
    { action: "send", label: "Mark as sent", when: ["approved"], permission: P.SalesQuotationsUpdate },
    { action: "accept", label: "Customer accepted", when: ["sent"], permission: P.SalesQuotationsUpdate },
    { action: "convert", label: "Convert to sales order", when: ["accepted"], permission: P.SalesQuotationsConvert },
    { action: "cancel", label: "Cancel", when: ["draft", "submitted", "approved", "sent", "accepted"], permission: P.SalesQuotationsCancel, reasonKey: "reason", danger: true },
  ],
  orders: [
    { action: "submit", label: "Submit for approval", when: ["draft"], permission: P.SalesOrdersSubmit },
    { action: "approve", label: "Approve", when: ["submitted"], permission: P.SalesOrdersApprove },
    { action: "reject", label: "Reject", when: ["submitted"], permission: P.SalesOrdersReject, reasonKey: "reason", danger: true },
    { action: "return-to-draft", label: "Return to draft", when: ["submitted", "rejected"], permission: P.SalesOrdersUpdate },
    { action: "reserve", label: "Reserve stock", when: ["approved", "partially_reserved", "picking", "partially_dispatched"], permission: P.SalesReservationsReserve },
    { action: "release", label: "Release reservation", when: ["partially_reserved", "reserved", "picking"], permission: P.SalesReservationsRelease, reasonKey: "reason" },
    { action: "complete", label: "Complete order", when: ["invoiced"], permission: P.SalesInvoicesIssue },
    { action: "cancel", label: "Cancel order", when: ["draft", "submitted", "approved", "partially_reserved", "reserved"], permission: P.SalesOrdersCancel, reasonKey: "reason", danger: true },
  ],
  picks: [
    { action: "cancel", label: "Cancel pick list", when: ["open"], permission: P.SalesPickingCreate, reasonKey: "reason", danger: true },
  ],
  dispatches: [
    { action: "post", label: "Post to stock", when: ["draft"], permission: P.SalesDispatchesPost },
    { action: "cancel", label: "Cancel", when: ["draft"], permission: P.SalesDispatchesCreate, reasonKey: "reason", danger: true },
    { action: "reverse", label: "Reverse dispatch", when: ["posted"], permission: P.SalesDispatchesReverse, reasonKey: "reason", danger: true },
  ],
  invoices: [
    { action: "issue", label: "Issue invoice", when: ["draft"], permission: P.SalesInvoicesIssue },
    { action: "cancel", label: "Cancel invoice", when: ["draft", "issued"], permission: P.SalesInvoicesCancel, reasonKey: "reason", danger: true },
  ],
};

export function availableSalesActions(kind: SalesKind, status: string, can: (permission: PermissionName) => boolean): SalesAction[] {
  return salesWorkflows[kind].filter((a) => can(a.permission) && a.when.includes(status));
}

/** Short label for a code such as sales_channel or payment_terms. */
export const channelLabels: Record<string, string> = { wholesale: "Wholesale", retail: "Retail" };
export const termsLabels: Record<string, string> = { cash: "Cash", credit: "Credit" };

export const creditCheckLabels: Record<string, string> = {
  not_required: "Not required (cash)",
  limit_only: "Credit limit checked. Outstanding balance is not yet available (Stage 2.8).",
  verified: "Verified",
  override: "Approved over the limit by an authorised override",
};

const TONES: Record<string, "neutral" | "warning" | "primary" | "danger" | "success"> = {
  draft: "neutral",
  submitted: "warning",
  open: "primary",
  approved: "primary",
  sent: "primary",
  accepted: "primary",
  converted: "success",
  partially_reserved: "warning",
  reserved: "primary",
  picking: "primary",
  partially_dispatched: "primary",
  dispatched: "primary",
  partially_invoiced: "primary",
  invoiced: "success",
  issued: "success",
  posted: "success",
  completed: "success",
  rejected: "danger",
  reversed: "danger",
  expired: "neutral",
  cancelled: "neutral",
  pending_ar_integration: "warning",
};

export function salesStatusTone(status: string) {
  return TONES[status] ?? "neutral";
}
