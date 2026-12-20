import type { MoneyValue } from "@/lib/api/types";

export interface ReturnReason {
  id: string;
  code: string;
  name: string;
  is_active: boolean;
}

export interface ReturnDisposition {
  id: string;
  disposition: string;
  quantity: string;
  location: { id: string; code: string; name: string } | null;
  total_value: MoneyValue | null;
  posted: boolean;
}

export interface ReturnLine {
  id: string;
  line_no: number;
  invoice_line_id: string | null;
  product: { id: string | null; part_number: string; description: string };
  unit_code: string | null;
  reason: { id: string; code: string; name: string } | null;
  quantity_requested: string;
  quantity_received: string;
  quantity_rejected: string;
  quantity_credited: string;
  unit_price: MoneyValue | null;
  unit_cost: MoneyValue | null;
  condition_notes: string | null;
  inspection_notes: string | null;
  warranty_claim: boolean;
  supplier_return_reference: string | null;
  dispositions: ReturnDisposition[];
}

export interface CustomerReturn {
  id: string;
  number: string;
  customer: { code: string; name: string };
  invoice?: { id: string; number: string };
  order?: { id: string; number: string };
  warehouse?: { id: string; code: string; name: string };
  return_date: string;
  notes: string | null;
  status: string;
  status_label: string;
  status_reason: string | null;
  created_by?: { id: string; name: string } | null;
  approved_by?: { id: string; name: string } | null;
  inspected_by?: { id: string; name: string } | null;
  received_at: string | null;
  inspected_at: string | null;
  completed_at: string | null;
  stock_adjustment_id?: string | null;
  line_count?: number;
  lines?: ReturnLine[];
  created_at: string;
}

export interface CreditNoteLine {
  id: string;
  line_no: number;
  return_line_id: string | null;
  product: { id: string | null; part_number: string; description: string };
  quantity: string;
  unit_price: MoneyValue;
  line_total: MoneyValue;
}

export interface CustomerCreditNote {
  id: string;
  number: string;
  customer: { code: string; name: string };
  customer_return?: { id: string; number: string };
  invoice?: { id: string; number: string };
  credit_date: string;
  subtotal: MoneyValue;
  tax_total: MoneyValue;
  total: MoneyValue;
  notes: string | null;
  status: string;
  status_label: string;
  status_reason: string | null;
  financial_posting_status: string;
  lines?: CreditNoteLine[];
  created_at: string;
}

/** Either kind of document; list and detail screens read the fields they need. */
export type ReturnsDocument = CustomerReturn & CustomerCreditNote;

export interface ReturnInvoiceOption {
  id: string;
  number: string;
  customer: string;
  invoice_date: string;
}

export interface EligibleLine {
  id: string;
  line_no: number;
  part_number: string;
  description: string;
  unit_code: string | null;
  quantity_invoiced: string;
  quantity_returned: string;
  quantity_returnable: string;
}
