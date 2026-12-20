import { Permission, type PermissionName } from "@/lib/permissions";

export const shipmentStatuses: { value: string; label: string }[] = [
  { value: "draft", label: "Draft" },
  { value: "pending_approval", label: "Pending approval" },
  { value: "approved", label: "Approved" },
  { value: "booked", label: "Booked" },
  { value: "in_transit", label: "In transit" },
  { value: "arrived", label: "Arrived" },
  { value: "customs_processing", label: "Customs processing" },
  { value: "customs_cleared", label: "Customs cleared" },
  { value: "partially_received", label: "Partially received" },
  { value: "fully_received", label: "Fully received" },
  { value: "closed", label: "Closed" },
  { value: "cancelled", label: "Cancelled" },
];

/** Statuses a user may move a shipment to by hand (the API enforces the real transition rules and reasons). */
const NEXT: Record<string, string[]> = {
  approved: ["booked", "cancelled"],
  booked: ["in_transit", "cancelled"],
  in_transit: ["arrived"],
  arrived: ["customs_processing", "customs_cleared"],
  customs_processing: ["customs_cleared"],
  customs_cleared: ["partially_received", "fully_received"],
  partially_received: ["fully_received", "closed"],
  fully_received: ["closed"],
};

export function nextStatuses(status: string): { value: string; label: string }[] {
  return (NEXT[status] ?? []).map((value) => shipmentStatuses.find((s) => s.value === value)!);
}

/** Cancelling and closing carry a reason in the history. */
export const reasonStatuses = new Set(["cancelled", "closed"]);

export const shipmentTypes = [
  { value: "sea", label: "Sea freight" },
  { value: "air", label: "Air freight" },
  { value: "road", label: "Road" },
  { value: "other", label: "Other" },
];

export const allocationMethods = [
  { value: "value", label: "By value" },
  { value: "quantity", label: "By quantity" },
  { value: "weight", label: "By weight" },
  { value: "volume", label: "By volume" },
  { value: "equal", label: "Equally" },
  { value: "manual", label: "Manual" },
];

export const capitalizationClasses = [
  { value: "capitalized", label: "Added to inventory cost" },
  { value: "non_recoverable_tax", label: "Non-recoverable tax (added to inventory cost)" },
  { value: "recoverable_tax", label: "Recoverable tax (not inventory cost)" },
  { value: "financial", label: "Financial / bank charge" },
  { value: "expense", label: "Expense (not inventory cost)" },
];

export const rateTypes = [
  { value: "purchase_order", label: "Purchase order" },
  { value: "supplier_invoice", label: "Supplier invoice" },
  { value: "customs", label: "Customs" },
  { value: "freight", label: "Freight" },
  { value: "payment", label: "Payment" },
  { value: "general", label: "General" },
];

export const documentTypes = [
  { value: "commercial_invoice", label: "Commercial invoice" },
  { value: "packing_list", label: "Packing list" },
  { value: "bill_of_lading", label: "Bill of lading" },
  { value: "airway_bill", label: "Airway bill" },
  { value: "customs_declaration", label: "Customs declaration" },
  { value: "customs_assessment", label: "Customs assessment" },
  { value: "payment_receipt", label: "Payment receipt" },
  { value: "freight_invoice", label: "Freight invoice" },
  { value: "insurance_document", label: "Insurance document" },
  { value: "clearing_agent_invoice", label: "Clearing agent invoice" },
  { value: "inspection_certificate", label: "Inspection certificate" },
  { value: "other", label: "Other" },
];

export const importReports: { slug: string; label: string; financial?: boolean }[] = [
  { slug: "shipment-register", label: "Shipment register" },
  { slug: "in-transit", label: "Shipments in transit" },
  { slug: "arrived", label: "Arrived shipments" },
  { slug: "customs-clearance", label: "Customs clearance status" },
  { slug: "shipment-items", label: "Shipment items" },
  { slug: "cost-summary", label: "Import cost summary", financial: true },
  { slug: "freight-expenses", label: "Freight expenses", financial: true },
  { slug: "customs-expenses", label: "Customs expenses", financial: true },
  { slug: "other-charges", label: "Other import charges", financial: true },
  { slug: "exchange-rate-variance", label: "Exchange-rate variance", financial: true },
  { slug: "landed-cost", label: "Landed cost", financial: true },
  { slug: "product-landed-cost", label: "Landed cost by product", financial: true },
  { slug: "costs-by-supplier", label: "Costs by supplier", financial: true },
  { slug: "costs-by-shipment", label: "Costs by shipment", financial: true },
  { slug: "costs-by-date", label: "Costs by date", financial: true },
  { slug: "unallocated-charges", label: "Unallocated charges", financial: true },
  { slug: "pending-landed-cost-approvals", label: "Landed costs awaiting approval", financial: true },
  { slug: "landed-cost-adjustments", label: "Landed-cost adjustments", financial: true },
];

export interface CalculationAction {
  action: string;
  label: string;
  when: string[];
  permission: PermissionName;
  reason?: "required" | "optional";
  danger?: boolean;
}

/** Landed-cost workflow buttons. Each call is checked again by the API (state, permission, maker-checker). */
export const calculationActions: CalculationAction[] = [
  { action: "recalculate", label: "Recalculate", when: ["draft"], permission: Permission.LandedCostsCreate },
  { action: "submit", label: "Submit for review", when: ["draft"], permission: Permission.LandedCostsSubmit },
  { action: "approve", label: "Approve", when: ["pending_review"], permission: Permission.LandedCostsApprove },
  { action: "reject", label: "Send back", when: ["pending_review"], permission: Permission.LandedCostsApprove, reason: "required", danger: true },
  { action: "post", label: "Post to inventory cost", when: ["approved"], permission: Permission.LandedCostsPost },
  { action: "cancel", label: "Cancel", when: ["draft", "pending_review", "approved"], permission: Permission.LandedCostsCreate, reason: "optional", danger: true },
  { action: "reverse", label: "Reverse posting", when: ["posted"], permission: Permission.LandedCostsReverse, reason: "required", danger: true },
];

export function availableCalculationActions(status: string, can: (permission: PermissionName) => boolean): CalculationAction[] {
  return calculationActions.filter((a) => a.when.includes(status) && can(a.permission));
}

const TONES: Record<string, "neutral" | "warning" | "primary" | "danger" | "success"> = {
  draft: "neutral",
  pending_approval: "warning",
  pending_review: "warning",
  approved: "primary",
  booked: "primary",
  in_transit: "primary",
  arrived: "primary",
  customs_processing: "warning",
  customs_cleared: "primary",
  partially_received: "primary",
  fully_received: "success",
  posted: "success",
  closed: "neutral",
  cancelled: "neutral",
  rejected: "danger",
  reversed: "danger",
  active: "success",
};

export function importTone(status: string) {
  return TONES[status] ?? "neutral";
}

export function humanize(value: string): string {
  const text = value.replace(/_/g, " ");
  return text.charAt(0).toUpperCase() + text.slice(1);
}

/** A rate is a positive decimal with up to 8 places. */
export function isRate(value: string): boolean {
  return /^\d{1,11}(\.\d{1,8})?$/.test(value.trim()) && Number(value) > 0;
}
