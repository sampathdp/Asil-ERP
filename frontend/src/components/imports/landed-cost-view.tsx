"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Calculator } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { toast } from "sonner";
import { Amount, StatusBadge } from "@/components/imports/imports-bits";
import { useShipment } from "@/components/imports/shipment-costs";
import { RequirePermission } from "@/components/layout/require-permission";
import { DetailList } from "@/components/master-data/detail-list";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Select } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiItem, ApiList } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { type CalculationAction, availableCalculationActions, humanize } from "@/lib/imports";
import type { Calculation } from "@/lib/imports-types";
import { formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";

const OPEN = new Set(["draft", "pending_review", "approved"]);

/** The latest open (or posted) calculation of one shipment, in full, with its workflow buttons. */
export function LandedCostView({ id, reviewMode = false }: { id: string; reviewMode?: boolean }) {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const shipment = useShipment(id);
  const [dialog, setDialog] = useState<CalculationAction | null>(null);

  const list = useQuery({
    queryKey: ["imports", "landed", id],
    queryFn: () => api.get<ApiList<Calculation>>(`/imports/shipments/${id}/landed-costs`).then((r) => r.data),
  });
  const current = list.data?.find((c) => OPEN.has(c.status)) ?? list.data?.find((c) => c.status === "posted") ?? list.data?.[0];
  const detail = useQuery({
    queryKey: ["imports", "landed", id, current?.id, current?.status],
    queryFn: () => api.get<ApiItem<Calculation>>(`/imports/shipments/${id}/landed-costs/${current?.id}`).then((r) => r.data),
    enabled: Boolean(current),
  });

  const refresh = () => void queryClient.invalidateQueries({ queryKey: ["imports"] });
  const create = useMutation({
    mutationFn: () => api.post<ApiItem<Calculation>>(`/imports/shipments/${id}/landed-costs`, {}),
    onSuccess: (r) => { toast.success(r.message ?? "Calculation prepared."); refresh(); },
    onError: (e) => toast.error(errorMessage(e)),
  });
  const act = useMutation({
    mutationFn: ({ action, reason }: { action: CalculationAction; reason?: string }) =>
      api.post<{ message?: string }>(`/imports/shipments/${id}/landed-costs/${current?.id}/${action.action}`, reason ? { reason } : undefined),
    onSuccess: (r) => { toast.success(r.message ?? "Saved."); setDialog(null); refresh(); },
    onError: (e) => { setDialog(null); toast.error(errorMessage(e)); },
  });

  const calc = detail.data;
  const actions = calc ? availableCalculationActions(calc.status, can) : [];
  const run = (action: CalculationAction) => (action.reason ? setDialog(action) : act.mutate({ action }));
  const hasOpen = list.data?.some((c) => OPEN.has(c.status)) ?? false;
  const posted = calc?.status === "posted";

  return (
    <RequirePermission anyOf={[Permission.LandedCostsView]}>
      {shipment.isPending || list.isPending ? (
        <Spinner label="Loading" />
      ) : shipment.error ? (
        <ErrorState error={shipment.error} onRetry={() => shipment.refetch()} />
      ) : list.error ? (
        <ErrorState error={list.error} onRetry={() => list.refetch()} />
      ) : (
        <>
          <PageHeader
            title={`${reviewMode ? "Review landed cost" : "Landed cost"} · ${shipment.data.number}`}
            description="Charges treated as inventory cost are shared across the shipment items. Posting changes product cost only for stock still on hand."
            actions={
              <>
                {can(Permission.LandedCostsCreate) && !hasOpen && (
                  <Button icon={<Calculator className="size-4" />} loading={create.isPending} onClick={() => create.mutate()}>Prepare calculation</Button>
                )}
                {actions.map((a) => (
                  <Button key={a.action} variant={a.danger ? "secondary" : "primary"} loading={act.isPending && act.variables?.action.action === a.action} onClick={() => run(a)}>{a.label}</Button>
                ))}
              </>
            }
          />
          {!calc ? (
            <Card className="p-5 text-sm text-muted">No landed-cost calculation yet. Record and review the shipment charges, then prepare a calculation.</Card>
          ) : (
            <div className="space-y-6">
              <Card>
                <CardHeader title={calc.number} description="Rounding uses the largest-remainder method, so the shares add up to each charge exactly." actions={<StatusBadge status={calc.status} label={calc.status_label} />} />
                <div className="p-5">
                  <DetailList
                    items={[
                      { label: "Purchase value", value: <Amount value={calc.purchase_total} /> },
                      { label: "Added to inventory cost", value: <Amount value={calc.capitalized_total} /> },
                      { label: "Total landed cost", value: <Amount value={calc.total_landed_cost} /> },
                      { label: "Not inventory cost (excluded)", value: <Amount value={calc.excluded_total} /> },
                      { label: "Rounding adjustments", value: <Amount value={calc.rounding_total} /> },
                      ...(posted ? [{ label: "Posted to product cost", value: <Amount value={calc.posted_total} /> }, { label: "Unabsorbed (already sold)", value: <Amount value={calc.unabsorbed_total} /> }] : []),
                      { label: "Prepared by", value: calc.created_by?.name ?? "—" },
                      { label: "Approved by", value: calc.approved_by?.name ?? "—" },
                    ]}
                  />
                </div>
                {calc.status_reason && <p className="border-t border-border px-5 py-3 text-sm text-muted">Reason: {calc.status_reason}</p>}
              </Card>

              {(calc.blockers?.length || calc.live_warnings?.length || calc.warnings.length > 0) ? (
                <Card>
                  <CardHeader title="Checks" description="Blockers stop submission or posting; warnings need your judgement." />
                  <ul className="divide-y divide-border text-sm">
                    {calc.blockers?.map((b, i) => <li key={`b${i}`} className="px-5 py-2 text-danger">Blocker: {b.message}</li>)}
                    {(calc.live_warnings ?? calc.warnings).map((w, i) => <li key={`w${i}`} className="px-5 py-2 text-warning">Warning: {w.message}</li>)}
                  </ul>
                </Card>
              ) : null}

              <Card>
                <CardHeader title="Landed cost per product" />
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead className="border-b border-border text-left text-xs uppercase text-muted">
                      <tr>
                        <th className="px-4 py-2">Product</th><th className="px-4 py-2 text-right">Qty</th><th className="px-4 py-2 text-right">Purchase</th>
                        <th className="px-4 py-2 text-right">Freight</th><th className="px-4 py-2 text-right">Customs</th><th className="px-4 py-2 text-right">Insurance</th><th className="px-4 py-2 text-right">Other</th>
                        <th className="px-4 py-2 text-right">Total landed</th><th className="px-4 py-2 text-right">Unit landed</th>
                        {posted && <th className="px-4 py-2 text-right">Posted</th>}
                        {posted && <th className="px-4 py-2 text-right">Unabsorbed</th>}
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-border">
                      {calc.lines?.map((l) => (
                        <tr key={l.item_id}>
                          <td className="px-4 py-2"><span className="font-mono text-xs">{l.product.part_number}</span> {l.product.description}</td>
                          <td className="px-4 py-2 text-right tabular-nums">{formatQuantity(l.quantity)}</td>
                          <td className="px-4 py-2 text-right"><Amount value={l.purchase_cost} /></td>
                          <td className="px-4 py-2 text-right"><Amount value={l.allocated_freight} /></td>
                          <td className="px-4 py-2 text-right"><Amount value={l.allocated_customs} /></td>
                          <td className="px-4 py-2 text-right"><Amount value={l.allocated_insurance} /></td>
                          <td className="px-4 py-2 text-right"><Amount value={l.allocated_other} /></td>
                          <td className="px-4 py-2 text-right font-medium"><Amount value={l.total_landed_cost} /></td>
                          <td className="px-4 py-2 text-right font-medium"><Amount value={l.landed_unit_cost} /></td>
                          {posted && <td className="px-4 py-2 text-right"><Amount value={l.posted_value} /></td>}
                          {posted && <td className="px-4 py-2 text-right"><Amount value={l.unabsorbed_value} /></td>}
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </Card>

              {reviewMode && (
                <Card>
                  <CardHeader title="Allocation detail" description="How each charge was shared. Check the method and basis before approving." />
                  <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                      <thead className="border-b border-border text-left text-xs uppercase text-muted">
                        <tr><th className="px-4 py-2">Charge</th><th className="px-4 py-2">Product</th><th className="px-4 py-2">Method</th><th className="px-4 py-2 text-right">Basis</th><th className="px-4 py-2 text-right">Share</th><th className="px-4 py-2 text-right">Rounding</th><th className="px-4 py-2">Treatment</th></tr>
                      </thead>
                      <tbody className="divide-y divide-border">
                        {calc.allocations?.map((a) => (
                          <tr key={`${a.cost_id}-${a.item_id}`}>
                            <td className="px-4 py-2">{a.cost}</td>
                            <td className="px-4 py-2 font-mono text-xs">{a.part_number}</td>
                            <td className="px-4 py-2">{humanize(a.method)}</td>
                            <td className="px-4 py-2 text-right tabular-nums">{a.basis_value}</td>
                            <td className="px-4 py-2 text-right"><Amount value={a.amount} /></td>
                            <td className="px-4 py-2 text-right tabular-nums">{a.rounding_adjustment}</td>
                            <td className="px-4 py-2">{a.capitalized ? "Inventory cost" : "Excluded"}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </Card>
              )}

              {calc.postings && calc.postings.length > 0 && (
                <Card>
                  <CardHeader title="Postings" description="Value-only entries in the stock ledger. No accounting entries are created." />
                  <ul className="divide-y divide-border text-sm">
                    {calc.postings.map((p) => (
                      <li key={p.id} className="flex items-center justify-between px-5 py-2">
                        <span>{humanize(p.kind)} · <span className="font-mono text-xs">{p.number}</span>{p.reason && <span className="text-muted"> — {p.reason}</span>}</span>
                        <Amount value={p.total_value} />
                      </li>
                    ))}
                  </ul>
                </Card>
              )}
              {!reviewMode && calc.status === "pending_review" && can(Permission.LandedCostsApprove) && (
                <p className="text-sm text-muted"><Link className="text-primary hover:underline" href={`/imports/shipments/${id}/landed-cost/review`}>Open the detailed review</Link> to check allocations before approving.</p>
              )}
            </div>
          )}
          {dialog && (
            <ReasonDialog
              title={`${dialog.label}: ${calc?.number ?? ""}`}
              confirmLabel={dialog.label}
              tone={dialog.danger ? "danger" : "primary"}
              loading={act.isPending}
              onConfirm={(reason) => act.mutate({ action: dialog, reason })}
              onClose={() => setDialog(null)}
            />
          )}
        </>
      )}
    </RequirePermission>
  );
}

export function LandedCostsListView() {
  const list = useListState({ sort: "-created_at" });
  const query = useQuery({
    queryKey: ["imports", "landed-all", list.params],
    queryFn: () => api.get<ApiList<Calculation>>("/imports/landed-costs", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });
  const columns: Column<Calculation>[] = [
    { key: "number", header: "Calculation", sortKey: "number", cell: (c) => <Link href={`/imports/shipments/${c.shipment?.id}/landed-cost`} className="font-mono text-xs font-medium hover:text-primary hover:underline">{c.number}</Link> },
    { key: "shipment", header: "Shipment", cell: (c) => (c.shipment ? `${c.shipment.number} · ${c.shipment.name}` : "—") },
    { key: "purchase", header: "Purchase value", className: "text-right", cell: (c) => <Amount value={c.purchase_total} /> },
    { key: "landed", header: "Total landed", className: "text-right", cell: (c) => <Amount value={c.total_landed_cost} /> },
    { key: "status", header: "Status", cell: (c) => <StatusBadge status={c.status} label={c.status_label} /> },
  ];
  return (
    <RequirePermission anyOf={[Permission.LandedCostsView]}>
      <PageHeader title="Landed-cost calculations" description="All calculations across shipments." />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search by calculation number" />
          <Select aria-label="Filter by status" className="w-48" value={list.filter.status ?? ""} onChange={(e) => list.setFilter("status", e.target.value)}>
            <option value="">All statuses</option>
            {["draft", "pending_review", "approved", "posted", "reversed", "cancelled"].map((s) => <option key={s} value={s}>{humanize(s)}</option>)}
          </Select>
        </div>
        <DataTable columns={columns} rows={query.data?.data} rowKey={(c) => c.id} isLoading={query.isPending} error={query.error} onRetry={() => query.refetch()} sort={list.sort} onSortChange={list.setSort} emptyTitle="No calculations yet" emptyDescription="Open a shipment and prepare its landed-cost calculation." />
        <TablePagination pagination={query.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>
    </RequirePermission>
  );
}
