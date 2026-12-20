"use client";

import { Badge } from "@/components/ui/surface";
import { arMoney, chequeStatusTone, invoiceStatusTone, paymentStatusTone } from "@/lib/accounts-receivable";
import { humanize } from "@/lib/purchasing";

export function PaymentStatusBadge({ status, label }: { status: string; label?: string }) {
  return <Badge tone={paymentStatusTone(status)}>{label ?? humanize(status)}</Badge>;
}

export function ChequeStatusBadge({ status, label }: { status: string; label?: string }) {
  return <Badge tone={chequeStatusTone(status)}>{label ?? humanize(status)}</Badge>;
}

export function InvoiceStatusBadge({ status }: { status: string }) {
  return <Badge tone={invoiceStatusTone(status)}>{humanize(status)}</Badge>;
}

export function Money({ value, currency }: { value: string | null | undefined; currency?: string }) {
  return <span className="tabular-nums">{arMoney(value, currency)}</span>;
}
