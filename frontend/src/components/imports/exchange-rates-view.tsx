"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { ErrorSummary, LField, StatusBadge } from "@/components/imports/imports-bits";
import { RequirePermission } from "@/components/layout/require-permission";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { DataTable, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Input, Select } from "@/components/ui/form-controls";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api, isApiError } from "@/lib/api/client";
import type { ApiItem, ApiList } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { isRate, rateTypes } from "@/lib/imports";
import type { ExchangeRate } from "@/lib/imports-types";
import { Permission } from "@/lib/permissions";

const today = () => new Date().toISOString().slice(0, 10);

function RateForm({ onDone }: { onDone: () => void }) {
  const queryClient = useQueryClient();
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [currency, setCurrency] = useState("");
  const [rate, setRate] = useState("");
  const [date, setDate] = useState(today());
  const [type, setType] = useState("purchase_order");
  const [source, setSource] = useState("");
  const [reference, setReference] = useState("");
  const [local, setLocal] = useState<string | undefined>();

  const mutation = useMutation({
    mutationFn: (body: unknown) => api.post<ApiItem<ExchangeRate>>("/imports/exchange-rates", body),
    onSuccess: (response) => {
      toast.success(response.message ?? "Exchange rate recorded.");
      void queryClient.invalidateQueries({ queryKey: ["imports", "rates"] });
      onDone();
    },
    onError: (error) => {
      if (isApiError(error) && error.status === 422) setErrors(error.errors);
      else toast.error(errorMessage(error));
    },
  });

  const submit = () => {
    setErrors({});
    setLocal(undefined);
    if (!/^[A-Za-z]{3}$/.test(currency)) return setLocal("Enter a 3-letter currency code, for example USD.");
    if (!isRate(rate)) return setLocal("Enter a rate greater than zero (up to 8 decimals): units of base currency per 1 unit of foreign currency.");
    if (source.trim() === "") return setLocal("State where the rate comes from.");
    mutation.mutate({ currency_code: currency.toUpperCase(), rate, effective_date: date, rate_type: type, source: source.trim(), reference: reference.trim() || null });
  };

  return (
    <Card>
      <CardHeader title="Record an exchange rate" description="A rate must be approved by another person before a shipment can use it. Approved rates cannot be edited." />
      <div className="grid gap-4 p-5 sm:grid-cols-3">
        <LField label="Currency" required><Input value={currency} maxLength={3} placeholder="USD" onChange={(e) => setCurrency(e.target.value)} /></LField>
        <LField label="Rate (base per 1 unit)" required><Input inputMode="decimal" value={rate} onChange={(e) => setRate(e.target.value)} /></LField>
        <LField label="Effective date" required><Input type="date" value={date} onChange={(e) => setDate(e.target.value)} /></LField>
        <LField label="Used for" required>
          <Select value={type} onChange={(e) => setType(e.target.value)}>{rateTypes.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}</Select>
        </LField>
        <LField label="Source" required hint="For example: central bank, bank advice, customs notice."><Input value={source} maxLength={150} onChange={(e) => setSource(e.target.value)} /></LField>
        <LField label="Reference"><Input value={reference} maxLength={100} onChange={(e) => setReference(e.target.value)} /></LField>
      </div>
      <div className="space-y-3 border-t border-border p-5">
        {local && <p className="text-sm text-danger" role="alert">{local}</p>}
        <ErrorSummary errors={errors} />
        <div className="flex gap-2">
          <Button loading={mutation.isPending} onClick={submit}>Record rate</Button>
          <Button variant="secondary" onClick={onDone}>Cancel</Button>
        </div>
      </div>
    </Card>
  );
}

export function ExchangeRatesView() {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState("");
  const [creating, setCreating] = useState(false);
  const [rejecting, setRejecting] = useState<ExchangeRate | null>(null);

  const rates = useQuery({
    queryKey: ["imports", "rates", page, status],
    queryFn: () => api.get<ApiList<ExchangeRate>>("/imports/exchange-rates", { query: { page, per_page: 25, sort: "-effective_date", filter: { status: status || undefined } } }),
    placeholderData: (previous) => previous,
  });

  const act = useMutation({
    mutationFn: ({ rate, action, reason }: { rate: ExchangeRate; action: "approve" | "reject"; reason?: string }) =>
      api.post<{ message?: string }>(`/imports/exchange-rates/${rate.id}/${action}`, reason ? { reason } : undefined),
    onSuccess: (response) => {
      toast.success(response.message ?? "Saved.");
      setRejecting(null);
      void queryClient.invalidateQueries({ queryKey: ["imports", "rates"] });
    },
    onError: (error) => {
      setRejecting(null);
      toast.error(errorMessage(error));
    },
  });

  const columns: Column<ExchangeRate>[] = [
    { key: "currency", header: "Currency", cell: (r) => <span className="font-medium">{r.currency_code}</span> },
    { key: "rate", header: "Rate", className: "text-right", cell: (r) => <span className="tabular-nums">{r.rate} {r.base_currency_code}</span> },
    { key: "date", header: "Effective", sortKey: "effective_date", cell: (r) => r.effective_date },
    { key: "type", header: "Used for", cell: (r) => r.rate_type_label },
    { key: "source", header: "Source", cell: (r) => r.source },
    { key: "status", header: "Status", cell: (r) => <StatusBadge status={r.status} label={r.status_label} /> },
    {
      key: "actions", header: "", className: "text-right",
      cell: (r) => r.status === "pending_approval" && can(Permission.ImportRatesApprove) ? (
        <span className="flex justify-end gap-2">
          <Button size="sm" loading={act.isPending && act.variables?.rate.id === r.id} onClick={() => act.mutate({ rate: r, action: "approve" })}>Approve</Button>
          <Button size="sm" variant="secondary" onClick={() => setRejecting(r)}>Reject</Button>
        </span>
      ) : null,
    },
  ];

  return (
    <RequirePermission anyOf={[Permission.ImportRatesView]}>
      <PageHeader
        title="Exchange rates"
        description="Approved, dated rates used to value foreign-currency imports. Each shipment keeps a snapshot of the rate it used."
        actions={can(Permission.ImportRatesManage) && !creating && <Button icon={<Plus className="size-4" />} onClick={() => setCreating(true)}>Record rate</Button>}
      />
      <div className="space-y-6">
        {creating && <RateForm onDone={() => setCreating(false)} />}
        <Card>
          <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
            <Select aria-label="Filter by status" className="w-48" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
              <option value="">All statuses</option>
              <option value="pending_approval">Pending approval</option>
              <option value="approved">Approved</option>
              <option value="rejected">Rejected</option>
            </Select>
          </div>
          <DataTable
            columns={columns}
            rows={rates.data?.data}
            rowKey={(r) => r.id}
            isLoading={rates.isPending}
            error={rates.error}
            onRetry={() => rates.refetch()}
            emptyTitle="No exchange rates"
            emptyDescription="Record a rate for each foreign currency you import in."
          />
          <TablePagination pagination={rates.data?.meta?.pagination} onPageChange={setPage} />
        </Card>
      </div>
      {rejecting && (
        <ReasonDialog
          title={`Reject ${rejecting.currency_code} rate`}
          confirmLabel="Reject"
          loading={act.isPending}
          onConfirm={(reason) => act.mutate({ rate: rejecting, action: "reject", reason })}
          onClose={() => setRejecting(null)}
        />
      )}
    </RequirePermission>
  );
}
