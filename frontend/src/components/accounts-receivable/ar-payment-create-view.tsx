"use client";

import { useMutation, useQuery } from "@tanstack/react-query";
import { useRouter, useSearchParams } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { RequirePermission } from "@/components/layout/require-permission";
import { LField } from "@/components/purchasing/purchasing-bits";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { type ArPayment, paymentMethods } from "@/lib/accounts-receivable";
import { api, isApiError, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, ApiList } from "@/lib/api/types";
import { errorMessage } from "@/lib/forms";
import { Permission } from "@/lib/permissions";
import { isDecimal } from "@/lib/purchasing";

const today = () => new Date().toISOString().slice(0, 10);

interface CustomerOption { id: string; code: string; shop_name: string }

/** Records a payment as a draft. Cash and transfers wait for verification; a cheque waits for clearance. */
export function ArPaymentCreateView() {
  const router = useRouter();
  const [customerId, setCustomerId] = useState(useSearchParams().get("customer") ?? "");
  const [method, setMethod] = useState("cash");
  const [amount, setAmount] = useState("");
  const [date, setDate] = useState(today());
  const [reference, setReference] = useState("");
  const [bankName, setBankName] = useState("");
  const [transferDate, setTransferDate] = useState("");
  const [chequeNumber, setChequeNumber] = useState("");
  const [chequeDate, setChequeDate] = useState(today());
  const [notes, setNotes] = useState("");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [idempotencyKey] = useState(newIdempotencyKey);

  const customers = useQuery({
    queryKey: ["accounts-receivable", "customer-options"],
    queryFn: () => api.get<ApiList<CustomerOption>>("/customers", { query: { per_page: "100" } }).then((r) => r.data),
  });

  const mutation = useMutation({
    mutationFn: () =>
      api.post<ApiItem<ArPayment>>(
        "/accounts-receivable/payments",
        {
          customer_id: customerId,
          method,
          amount,
          collection_date: date,
          reference: reference || null,
          bank_name: method === "bank_transfer" ? bankName || null : null,
          transfer_date: method === "bank_transfer" ? transferDate || null : null,
          notes: notes || null,
          cheque: method === "cheque" ? { cheque_number: chequeNumber, bank_name: bankName, cheque_date: chequeDate } : undefined,
        },
        { idempotencyKey },
      ),
    onSuccess: (response) => {
      toast.success(response.message ?? "Payment recorded.");
      router.push(`/accounts-receivable/payments/${response.data.id}`);
    },
    onError: (error) => {
      if (isApiError(error) && error.status === 422) setErrors(error.errors);
      else toast.error(errorMessage(error));
    },
  });

  const valid = customerId !== "" && isDecimal(amount) && Number(amount) > 0 && (method !== "cheque" || (chequeNumber !== "" && bankName !== ""));

  return (
    <RequirePermission anyOf={[Permission.CustomerPaymentsCreate]}>
      <PageHeader title="Record payment" description="The payment is saved as a draft. Submit it for verification afterwards." />
      <Card>
        <CardHeader title="Payment" />
        <div className="grid gap-4 p-5 sm:grid-cols-2">
          <LField label="Customer" required>
            <Select value={customerId} onChange={(e) => setCustomerId(e.target.value)}>
              <option value="">Choose a customer</option>
              {(customers.data ?? []).map((c) => <option key={c.id} value={c.id}>{c.shop_name} ({c.code})</option>)}
            </Select>
          </LField>
          <LField label="Method" required>
            <Select value={method} onChange={(e) => setMethod(e.target.value)}>{paymentMethods.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}</Select>
          </LField>
          <LField label="Amount" required><Input inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} /></LField>
          <LField label="Collection date" required><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></LField>
          {method === "bank_transfer" && (
            <>
              <LField label="Bank"><Input value={bankName} onChange={(e) => setBankName(e.target.value)} /></LField>
              <LField label="Transfer date"><Input type="date" value={transferDate} onChange={(e) => setTransferDate(e.target.value)} /></LField>
            </>
          )}
          {method === "cheque" && (
            <>
              <LField label="Cheque number" required><Input value={chequeNumber} onChange={(e) => setChequeNumber(e.target.value)} /></LField>
              <LField label="Bank" required><Input value={bankName} onChange={(e) => setBankName(e.target.value)} /></LField>
              <LField label="Cheque date" required><Input type="date" value={chequeDate} onChange={(e) => setChequeDate(e.target.value)} /></LField>
            </>
          )}
          <LField label={method === "bank_transfer" ? "Transfer reference" : "Reference"}><Input value={reference} onChange={(e) => setReference(e.target.value)} /></LField>
          <LField label="Notes"><Input value={notes} maxLength={2000} onChange={(e) => setNotes(e.target.value)} /></LField>
        </div>
      </Card>
      {Object.keys(errors).length > 0 && (
        <ul className="mt-4 rounded-control border border-danger/30 bg-danger-soft p-3 text-sm text-danger" role="alert">
          {Object.entries(errors).map(([field, messages]) => <li key={field}>{messages[0]}</li>)}
        </ul>
      )}
      <div className="mt-4 flex justify-end">
        <Button disabled={!valid} loading={mutation.isPending} onClick={() => { setErrors({}); mutation.mutate(); }}>Save draft payment</Button>
      </div>
    </RequirePermission>
  );
}
