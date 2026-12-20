import type { MoneyValue } from "@/lib/api/types";

/** The parts of a sales document the screens read (the API returns a little more). */
export interface SalesRef {
  id: string;
  code?: string;
  name?: string;
  number?: string;
  status?: string;
  customer?: string | null;
  customer_reference?: string | null;
}

export interface SalesLine {
  id: string;
  line_no: number;
  order_line_id?: string | null;
  dispatch_line_id?: string | null;
  dispatch_number?: string | null;
  product: { id: string | null; part_number: string; description: string };
  unit_code: string | null;
  price_type?: string;
  list_price?: MoneyValue | null;
  unit_price?: MoneyValue | null;
  price_overridden?: boolean;
  override_reason?: string | null;
  /** Quotation lines */
  quantity?: string;
  /** Order lines */
  quantity_requested?: string;
  quantity_approved?: string;
  quantity_reserved?: string;
  quantity_dispatched?: string;
  quantity_invoiced?: string;
  quantity_returned?: string;
  /** Pick lines */
  quantity_to_pick?: string;
  quantity_picked?: string;
  quantity_short?: string;
  location?: { id: string; code: string; name?: string } | null;
  unit_cost?: MoneyValue | null;
  total_cost?: MoneyValue | null;
  line_total?: MoneyValue | null;
  notes?: string | null;
}

export interface SalesDocument {
  id: string;
  number: string;
  status: string;
  status_label?: string;
  status_reason?: string | null;
  customer?: { id?: string | null; code: string; name: string; billing_address?: string | null } | null;
  order?: SalesRef | null;
  sales_order?: { id: string; number: string } | null;
  sales_representative?: { id: string; code: string; name: string } | null;
  warehouse?: { id: string; code: string; name: string } | null;
  sales_channel?: string;
  payment_terms?: string;
  delivery_address?: string | null;
  billing_address?: string | null;
  order_date?: string;
  required_date?: string | null;
  quotation_date?: string;
  valid_until?: string;
  dispatch_date?: string;
  invoice_date?: string;
  due_date?: string | null;
  credit_period_days?: number;
  customer_reference?: string | null;
  transport_method?: string | null;
  vehicle_number?: string | null;
  driver_name?: string | null;
  delivery_reference?: string | null;
  currency_code?: string;
  subtotal?: MoneyValue | null;
  tax_total?: MoneyValue | null;
  total?: MoneyValue | null;
  notes?: string | null;
  terms?: string | null;
  revision_no?: number;
  credit_check?: string | null;
  credit_override_reason?: string | null;
  financial_posting_status?: string;
  posting?: { id: string; reference_number: string } | null;
  lines?: SalesLine[];
  line_count?: number;
  created_at: string;
}

export interface SalesHistoryEntry {
  id: string;
  action: string;
  from_status: string | null;
  to_status: string | null;
  reason: string | null;
  actor?: { id: string; name: string } | null;
  created_at: string;
}

export interface CustomerOption {
  id: string;
  code: string;
  shop_name: string;
  delivery_address: string;
  status: string;
  sales_representative: { id: string; code: string; name: string } | null;
}

export interface SalesReportResponse {
  data: Record<string, string | number | boolean | null>[];
  meta?: { pagination?: { current_page: number; last_page: number; total: number; per_page: number; from: number | null; to: number | null }; totals?: Record<string, string | null> };
}
