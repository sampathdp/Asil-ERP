import { Permission, type PermissionName } from "@/lib/permissions";

/** Customer-return screens: the route segment is the `kind` in /customer-returns/[kind]. */
export type ReturnsKind = "returns" | "credit-notes";

export interface ReturnsKindConfig {
  kind: ReturnsKind;
  title: string;
  singular: string;
  /** API collection path */
  path: string;
  view: PermissionName;
  create: PermissionName;
  statuses: { value: string; label: string }[];
}

export const returnsKinds: Record<ReturnsKind, ReturnsKindConfig> = {
  returns: {
    kind: "returns",
    title: "Customer returns",
    singular: "customer return",
    path: "/customer-returns",
    view: Permission.CustomerReturnsView,
    create: Permission.CustomerReturnsCreate,
    statuses: [
      { value: "draft", label: "Draft" },
      { value: "submitted", label: "Pending approval" },
      { value: "approved", label: "Approved, awaiting goods" },
      { value: "received", label: "Received, awaiting inspection" },
      { value: "inspected", label: "Inspected, awaiting posting" },
      { value: "completed", label: "Completed" },
      { value: "rejected", label: "Rejected" },
      { value: "cancelled", label: "Cancelled" },
    ],
  },
  "credit-notes": {
    kind: "credit-notes",
    title: "Credit notes",
    singular: "credit note",
    path: "/customer-returns/credit-notes",
    view: Permission.CustomerCreditNotesView,
    create: Permission.CustomerCreditNotesCreate,
    statuses: [
      { value: "draft", label: "Draft" },
      { value: "issued", label: "Issued" },
      { value: "cancelled", label: "Cancelled" },
    ],
  },
};

export function isReturnsKind(value: string): value is ReturnsKind {
  return value in returnsKinds;
}

/** A simple workflow button: POST {path}/{id}/{action}. The API enforces the transition, permission and maker-checker again. */
export interface ReturnsAction {
  action: string;
  label: string;
  when: string[];
  permission: PermissionName;
  reasonKey?: "reason";
  danger?: boolean;
}

const P = Permission;

export const returnsWorkflows: Record<ReturnsKind, ReturnsAction[]> = {
  returns: [
    { action: "submit", label: "Submit for approval", when: ["draft"], permission: P.CustomerReturnsSubmit },
    { action: "approve", label: "Approve", when: ["submitted"], permission: P.CustomerReturnsApprove },
    { action: "reject", label: "Reject", when: ["submitted"], permission: P.CustomerReturnsReject, reasonKey: "reason", danger: true },
    { action: "return-to-draft", label: "Return to draft", when: ["submitted", "rejected"], permission: P.CustomerReturnsUpdate },
    { action: "cancel", label: "Cancel return", when: ["draft", "submitted", "approved", "received", "inspected"], permission: P.CustomerReturnsCancel, reasonKey: "reason", danger: true },
    { action: "dispose", label: "Post to stock", when: ["inspected"], permission: P.CustomerReturnsDispose },
  ],
  "credit-notes": [
    { action: "issue", label: "Issue credit note", when: ["draft"], permission: P.CustomerCreditNotesIssue },
    { action: "cancel", label: "Cancel credit note", when: ["draft", "issued"], permission: P.CustomerCreditNotesCancel, reasonKey: "reason", danger: true },
  ],
};

export function availableReturnsActions(kind: ReturnsKind, status: string, can: (permission: PermissionName) => boolean): ReturnsAction[] {
  return returnsWorkflows[kind].filter((a) => can(a.permission) && a.when.includes(status));
}

export const dispositions: { value: Disposition; label: string; needsLocation: boolean; hint: string }[] = [
  { value: "restock", label: "Restock (saleable)", needsLocation: false, hint: "Goes back to saleable stock at the original cost." },
  { value: "quarantine", label: "Quarantine", needsLocation: true, hint: "Held in a non-saleable location until a decision is made." },
  { value: "damaged", label: "Damaged", needsLocation: true, hint: "Held in a non-saleable location as damaged stock." },
  { value: "scrap", label: "Scrap", needsLocation: true, hint: "Raises a draft stock adjustment that still needs its own approval." },
];
export type Disposition = "restock" | "quarantine" | "damaged" | "scrap";

export const dispositionLabels: Record<string, string> = Object.fromEntries(dispositions.map((d) => [d.value, d.label]));

const TONES: Record<string, "neutral" | "warning" | "primary" | "danger" | "success"> = {
  draft: "neutral",
  submitted: "warning",
  approved: "primary",
  received: "primary",
  inspected: "warning",
  completed: "success",
  issued: "success",
  rejected: "danger",
  cancelled: "neutral",
  pending_ar_integration: "warning",
};

export function returnsStatusTone(status: string) {
  return TONES[status] ?? "neutral";
}

export const returnsReports: { slug: string; label: string }[] = [
  { slug: "returns", label: "All returns" },
  { slug: "pending-approval", label: "Awaiting approval" },
  { slug: "awaiting-receipt", label: "Awaiting goods" },
  { slug: "awaiting-inspection", label: "Awaiting inspection" },
  { slug: "awaiting-disposal", label: "Awaiting posting to stock" },
  { slug: "returns-by-reason", label: "Returns by reason" },
  { slug: "returns-by-customer", label: "Returns by customer" },
  { slug: "returns-by-product", label: "Returns by product" },
  { slug: "monthly-returns", label: "Monthly returns" },
  { slug: "rejected-goods", label: "Rejected goods" },
  { slug: "dispositions", label: "Dispositions" },
  { slug: "restocked-goods", label: "Restocked goods" },
  { slug: "quarantine-stock", label: "Quarantine and damaged stock" },
  { slug: "scrap-write-offs", label: "Scrap write-offs" },
  { slug: "credit-notes", label: "Credit notes" },
  { slug: "uncredited-returns", label: "Returns not yet credited" },
  { slug: "warranty-claims", label: "Warranty claims" },
  { slug: "return-rate", label: "Return rate" },
];
