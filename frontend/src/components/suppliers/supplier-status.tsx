import { Badge } from "@/components/ui/surface";
import type { SupplierStatus } from "@/lib/api/types";

const tones: Record<SupplierStatus, "neutral" | "warning" | "primary" | "danger" | "success"> = {
  draft: "neutral",
  pending_approval: "warning",
  approved: "primary",
  rejected: "danger",
  active: "success",
  inactive: "neutral",
};

export const supplierStatusLabels: Record<SupplierStatus, string> = {
  draft: "Draft",
  pending_approval: "Pending approval",
  approved: "Approved",
  rejected: "Rejected",
  active: "Active",
  inactive: "Inactive",
};

export const supplierStatusOptions = (Object.keys(supplierStatusLabels) as SupplierStatus[]).map((value) => ({
  value,
  label: supplierStatusLabels[value],
}));

export const supplierTypeOptions = [
  { value: "local", label: "Local supplier" },
  { value: "foreign", label: "Foreign supplier" },
  { value: "manufacturer", label: "Manufacturer" },
  { value: "distributor", label: "Distributor" },
  { value: "import_agent", label: "Import agent" },
  { value: "other", label: "Other" },
] as const;

export function SupplierStatusBadge({ status }: { status: SupplierStatus }) {
  return <Badge tone={tones[status]}>{supplierStatusLabels[status]}</Badge>;
}

export type SupplierAction = "submit" | "resubmit" | "approve" | "reject" | "activate" | "deactivate";

export interface SupplierActionPermissions {
  submit: boolean;
  approve: boolean;
  reject: boolean;
  changeStatus: boolean;
}

/**
 * Workflow actions offered from a status, filtered by what the user may do.
 * Mirrors SupplierStatus on the API, which enforces the transitions again.
 */
export function supplierActions(status: SupplierStatus, allowed: SupplierActionPermissions): SupplierAction[] {
  switch (status) {
    case "draft":
      return allowed.submit ? ["submit"] : [];
    case "pending_approval":
      return [...(allowed.approve ? (["approve"] as const) : []), ...(allowed.reject ? (["reject"] as const) : [])];
    case "rejected":
      return allowed.submit ? ["resubmit"] : [];
    case "approved":
      return allowed.changeStatus ? ["activate"] : [];
    case "active":
      return allowed.changeStatus ? ["deactivate"] : [];
    case "inactive":
      return allowed.changeStatus ? ["activate"] : [];
  }
}

export const supplierActionLabels: Record<SupplierAction, string> = {
  submit: "Submit for approval",
  resubmit: "Resubmit for approval",
  approve: "Approve",
  reject: "Reject",
  activate: "Activate",
  deactivate: "Deactivate",
};

/** Reject and deactivate must be justified; the API requires the reason too. */
export const supplierReasonRequired: Record<SupplierAction, boolean> = {
  submit: false,
  resubmit: false,
  approve: false,
  reject: true,
  activate: false,
  deactivate: true,
};

export const paymentTermsOptions = [
  { value: "cash_before_delivery", label: "Cash before delivery" },
  { value: "cash_on_delivery", label: "Cash on delivery" },
  { value: "credit", label: "Credit" },
  { value: "advance_payment", label: "Advance payment" },
  { value: "custom", label: "Custom terms" },
] as const;

export const paymentMethodOptions = [
  { value: "cash", label: "Cash" },
  { value: "cheque", label: "Cheque" },
  { value: "bank_transfer", label: "Bank transfer" },
  { value: "telegraphic_transfer", label: "Telegraphic transfer" },
  { value: "letter_of_credit", label: "Letter of credit" },
  { value: "card", label: "Card" },
  { value: "other", label: "Other" },
] as const;

export const documentTypeOptions = [
  { value: "business_registration", label: "Business registration certificate" },
  { value: "tax_registration", label: "Tax registration document" },
  { value: "agreement", label: "Supplier agreement" },
  { value: "bank_confirmation", label: "Bank account confirmation" },
  { value: "product_catalogue", label: "Product catalogue" },
  { value: "price_list", label: "Price list" },
  { value: "other", label: "Other supporting document" },
] as const;
