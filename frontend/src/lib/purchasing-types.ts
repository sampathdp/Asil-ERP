import type { MoneyValue } from "@/lib/api/types";

/** The parts of a purchasing document the screens read (the API returns more). */
export interface PartyRef {
  id: string;
  name?: string;
  code?: string;
  number?: string;
  internal_reference?: string;
  invoice_number?: string;
}

export interface DocumentLine {
  id: string;
  line_no: number;
  part_number?: string;
  description?: string;
  unit_code?: string;
  quantity?: string;
  quantity_ordered?: string;
  quantity_received?: string;
  quantity_outstanding?: string;
  quantity_accepted?: string;
  quantity_rejected?: string;
  quantity_damaged?: string;
  quantity_pending_inspection?: string;
  unit_price?: MoneyValue | null;
  unit_cost?: MoneyValue | null;
  tax_rate?: string | null;
  subtotal?: MoneyValue | null;
  tax_amount?: MoneyValue | null;
  total?: MoneyValue | null;
  purchase_order_line_id?: string | null;
  inspection_notes?: string | null;
}

export interface MatchFinding {
  id: string;
  code: string;
  message: string;
  expected: string | null;
  actual: string | null;
}

export interface Allocation {
  id: string;
  invoice: PartyRef;
  amount: MoneyValue | null;
  status: string;
}

export interface PurchasingDocument {
  id: string;
  number?: string;
  internal_reference?: string;
  invoice_number?: string;
  credit_note_number?: string;
  status: string;
  status_label?: string;
  status_reason?: string | null;
  match_status?: string;
  exception_reason?: string | null;
  supplier?: PartyRef;
  purchase_order?: PartyRef | null;
  invoice?: PartyRef | null;
  warehouse?: { id: string; name: string; code?: string } | null;
  currency_code?: string;
  order_date?: string;
  expected_delivery_date?: string | null;
  received_date?: string;
  invoice_date?: string;
  due_date?: string;
  payment_date?: string;
  credit_date?: string;
  method?: string;
  method_label?: string;
  reason_type?: string;
  reason_label?: string;
  bank_account_reference?: string | null;
  transaction_reference?: string | null;
  cheque_number?: string | null;
  cheque_date?: string | null;
  cheque_status?: string | null;
  cheque_status_reason?: string | null;
  notes?: string | null;
  subtotal?: MoneyValue | null;
  tax_total?: MoneyValue | null;
  total?: MoneyValue | null;
  amount?: MoneyValue | null;
  allocated_amount?: MoneyValue | null;
  unallocated_amount?: MoneyValue | null;
  amount_settled?: MoneyValue | null;
  outstanding?: MoneyValue | null;
  is_overdue?: boolean;
  lines?: DocumentLine[];
  matches?: MatchFinding[];
  allocations?: Allocation[];
  created_at?: string;
}

export interface HistoryEntry {
  id: string;
  action: string;
  from_status: string | null;
  to_status: string | null;
  reason: string | null;
  actor: { id: string; name: string } | null;
  created_at: string;
}

export interface ReportResponse {
  success: true;
  data: Record<string, string | number | boolean | null>[];
  meta?: {
    pagination?: { current_page: number; per_page: number; total: number | null; last_page: number | null; from: number | null; to: number | null };
    totals?: Record<string, string | null>;
  };
}
