import type { Pagination } from "@/lib/api/types";

/** The parts of import records the screens read (the API returns the same shapes, see docs/api/openapi.json). */

export interface Ref {
  id: string;
  name?: string;
  code?: string;
  number?: string;
}

export interface ShipmentReceiving {
  quantity_received: string | null;
  quantity_rejected: string | null;
  quantity_damaged: string | null;
  quantity_outstanding: string | null;
  quantity_excess: string | null;
}

export interface ShipmentItem extends ShipmentReceiving {
  id: string;
  line_no: number;
  product?: { id: string; part_number: string };
  purchase_order_line_id?: string;
  purchase_order?: string | null;
  supplier_invoice_id?: string | null;
  part_number: string;
  description: string;
  supplier_product_reference: string | null;
  unit_code: string;
  quantity_ordered: string;
  quantity_shipped: string;
  currency_code: string;
  /** null when the user may not see financials. */
  unit_price: string | null;
  line_value: string | null;
  package_info: string | null;
  weight_kg: string | null;
  volume_cbm: string | null;
  notes: string | null;
}

export interface ShipmentOrderLink {
  id: string;
  number: string;
  status: string;
  currency_code: string;
  exchange_rate: string | null;
  exchange_rate_id: string | null;
}

export interface ShipmentInvoiceLink {
  id: string;
  internal_reference: string;
  invoice_number: string;
  status: string;
  currency_code: string;
  total: string;
  exchange_rate: string | null;
  total_base: string;
}

export interface ShipmentReceiptLink {
  id: string;
  number: string;
  status: string;
  received_date: string;
  purchase_order: string;
}

export interface Shipment {
  id: string;
  number: string;
  name: string;
  status: string;
  status_label: string;
  status_reason: string | null;
  shipment_type: string;
  shipment_type_label: string;
  shipping_method: string | null;
  origin_country: string | null;
  origin_port: string | null;
  destination_country: string | null;
  destination_port: string | null;
  booking_date: string | null;
  dispatch_date: string | null;
  estimated_arrival_date: string | null;
  actual_arrival_date: string | null;
  customs_clearance_date: string | null;
  freight_forwarder: string | null;
  shipping_agent: string | null;
  tracking_reference: string | null;
  bill_of_lading_number: string | null;
  airway_bill_number: string | null;
  container_number: string | null;
  notes: string | null;
  internal_remarks: string | null;
  supplier?: Ref;
  warehouse?: Ref;
  purchase_orders?: ShipmentOrderLink[];
  invoices?: ShipmentInvoiceLink[];
  items?: ShipmentItem[];
  receipts?: ShipmentReceiptLink[];
  item_count?: number;
  financials_visible: boolean;
  created_by?: { id: string; name: string } | null;
  approved_by?: { id: string; name: string } | null;
  approved_at: string | null;
  created_at: string;
  updated_at: string;
}

export interface ShipmentHistoryEntry {
  id: string;
  action: string;
  from_status: string | null;
  to_status: string | null;
  reason: string | null;
  actor?: { id: string; name: string } | null;
  created_at: string;
}

export interface CostCategory {
  id: string;
  code: string;
  name: string;
  cost_group: string;
  capitalization_class: string;
  capitalization_class_label: string;
  enters_inventory_cost: boolean;
  default_allocation_method: string;
  is_active: boolean;
  is_system: boolean;
}

export interface ShipmentCost {
  id: string;
  category?: { id: string; code: string; name: string; cost_group: string };
  description: string;
  vendor_name: string | null;
  invoice_reference: string | null;
  reference_document: string | null;
  cost_date: string;
  amount: string;
  currency_code: string;
  exchange_rate: string | null;
  base_amount: string;
  capitalization_class: string;
  capitalization_class_label: string;
  enters_inventory_cost: boolean;
  classification_reviewed: boolean;
  classification_note: string | null;
  allocation_method: string;
  is_estimate: boolean;
  assessment_reference: string | null;
  status: string;
  calculation?: { id: string; number: string; status: string } | null;
  notes: string | null;
  created_at: string;
}

export interface ExchangeRate {
  id: string;
  currency_code: string;
  base_currency_code: string;
  rate: string;
  effective_date: string;
  rate_type: string;
  rate_type_label: string;
  source: string;
  reference: string | null;
  status: string;
  status_label: string;
  status_reason: string | null;
  created_by?: { id: string; name: string } | null;
  approved_by?: { id: string; name: string } | null;
  approved_at: string | null;
  created_at: string;
}

export interface CalculationLine {
  item_id: string;
  line_no: number;
  product: { id: string; part_number: string; description: string };
  quantity: string;
  purchase_cost: string;
  purchase_unit_cost: string;
  allocated_freight: string;
  allocated_customs: string;
  allocated_insurance: string;
  allocated_other: string;
  allocated_total: string;
  excluded_total: string;
  total_landed_cost: string;
  landed_unit_cost: string;
  received_quantity: string | null;
  posted_value: string | null;
  unabsorbed_value: string | null;
}

export interface CalculationAllocation {
  cost_id: string;
  cost: string;
  item_id: string;
  part_number: string;
  method: string;
  basis_value: string;
  amount: string;
  rounding_adjustment: string;
  capitalized: boolean;
}

export interface Issue {
  code?: string;
  message: string;
}

export interface Calculation {
  id: string;
  number: string;
  status: string;
  status_label: string;
  status_reason: string | null;
  shipment?: { id: string; number: string; name: string; status: string };
  currency_code: string;
  purchase_total: string;
  capitalized_total: string;
  excluded_total: string;
  rounding_total: string;
  posted_total: string | null;
  unabsorbed_total: string | null;
  total_landed_cost: string;
  warnings: Issue[];
  blockers: Issue[] | null;
  live_warnings: Issue[] | null;
  lines?: CalculationLine[];
  allocations?: CalculationAllocation[];
  postings?: { id: string; kind: string; number: string; total_value: string; unabsorbed_value: string; reason: string | null; created_at: string }[];
  created_by?: { id: string; name: string } | null;
  approved_by?: { id: string; name: string } | null;
  created_at: string;
}

export interface Attachment {
  id: string;
  document_type: string;
  document_type_label: string;
  cost_id?: string | null;
  notes: string | null;
  file_name: string;
  mime_type: string;
  size: number;
  removed_at: string | null;
  created_at: string;
}

export interface ImportsDashboard {
  total_shipments: number;
  draft: number;
  pending_approval: number;
  in_transit: number;
  arrived: number;
  pending_customs: number;
  customs_cleared: number;
  partially_received: number;
  fully_received: number;
  arrivals: { id: string; number: string; name: string; supplier: string; status: string; estimated_arrival_date: string; is_overdue: boolean }[];
  recent: { id: string; number: string; name: string; supplier: string; status: string; updated_at: string }[];
  pending_landed_cost_reviews?: number;
  unposted_landed_cost?: number;
  cost_overview?: { cost_group: string; charges: number; base_amount: string; estimated_amount: string }[];
}

export interface ReportResponse {
  success: true;
  data: Record<string, string | number | boolean | null>[];
  meta?: {
    report: string;
    financials_visible: boolean;
    totals?: Record<string, string | null>;
    pagination?: Pagination;
  };
}
