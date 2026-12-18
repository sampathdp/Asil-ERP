"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { MovementTypeBadge, SignedQuantity } from "@/components/inventory/inventory-badges";
import { RequirePermission } from "@/components/layout/require-permission";
import { DetailList, orDash } from "@/components/master-data/detail-list";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiItem, StockPosting } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { formatMoney, formatQuantity } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { formatDate, formatDateTime } from "@/lib/utils";

/** Where the document behind a posting is shown. */
export function sourceHref(source: StockPosting["source"]): string | null {
  switch (source.type) {
    case "opening_stock_batch":
      return `/opening-stock/${source.id}`;
    case "stock_adjustment":
      return `/stock-adjustments/${source.id}`;
    case "stock_transfer":
      return `/stock-transfers/${source.id}`;
    default:
      return null; // a transfer receipt: reached through its transfer
  }
}

export function StockPostingView({ id }: { id: string }) {
  return (
    <RequirePermission anyOf={[Permission.InventoryViewLedger]}>
      <PostingDetail id={id} />
    </RequirePermission>
  );
}

function PostingDetail({ id }: { id: string }) {
  const { can } = useAuth();
  const posting = useQuery({
    queryKey: ["inventory", "posting", id],
    queryFn: () => api.get<ApiItem<StockPosting>>(`/stock-postings/${id}`).then((response) => response.data),
  });

  if (posting.isPending) return <Spinner label="Loading posting" />;
  if (posting.error) return <ErrorState error={posting.error} onRetry={() => posting.refetch()} />;
  const data = posting.data;
  const movements = data.movements ?? [];
  const showCosts = can(Permission.InventoryViewCosts);
  const href = sourceHref(data.source);

  return (
    <>
      <PageHeader title={`${data.posting_type_label} ${data.reference_number}`} description="A posted stock transaction. It cannot be edited or deleted." />
      <div className="space-y-6">
        <Card>
          <CardHeader title="Posting" />
          <DetailList
            items={[
              { label: "Reference", value: <span className="font-mono">{data.reference_number}</span> },
              { label: "Type", value: data.posting_type_label },
              { label: "Transaction date", value: formatDate(data.transaction_date) },
              { label: "Posted", value: `${formatDateTime(data.posted_at)}${data.posted_by ? ` by ${data.posted_by.name}` : ""}` },
              { label: "Warehouse", value: data.warehouse ? `${data.warehouse.name} (${data.warehouse.code})` : "—" },
              { label: "Branch", value: data.branch?.name ?? "—" },
              {
                label: "Document",
                value: href ? (
                  <Link href={href} className="font-medium text-primary hover:underline">Open document</Link>
                ) : (
                  "Transfer receipt"
                ),
              },
              ...(showCosts ? [{ label: "Total value", value: formatMoney(data.total_value) }] : []),
              ...(data.reverses
                ? [{ label: "Reverses", value: <Link href={`/inventory/postings/${data.reverses.id}`} className="font-mono text-primary hover:underline">{data.reverses.reference_number}</Link> }]
                : []),
              ...(data.reversed_by
                ? [{ label: "Reversed by", value: <Link href={`/inventory/postings/${data.reversed_by.id}`} className="font-mono text-primary hover:underline">{data.reversed_by.reference_number}</Link> }]
                : []),
              { label: "Notes", value: orDash(data.notes) },
            ]}
          />
        </Card>
        <Card>
          <CardHeader title={`Movements (${movements.length})`} />
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-surface-muted text-left text-xs text-muted">
                <tr>
                  <th className="px-5 py-2 font-medium">Movement</th>
                  <th className="px-3 py-2 font-medium">Product</th>
                  <th className="px-3 py-2 font-medium">Warehouse / location</th>
                  <th className="px-3 py-2 text-right font-medium">Quantity</th>
                  <th className="px-3 py-2 text-right font-medium">Balance after</th>
                  {showCosts && <th className="px-3 py-2 text-right font-medium">Unit cost</th>}
                  {showCosts && <th className="px-5 py-2 text-right font-medium">Value</th>}
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {movements.map((movement) => (
                  <tr key={movement.id}>
                    <td className="px-5 py-2"><MovementTypeBadge type={movement.movement_type} label={movement.movement_type_label} /></td>
                    <td className="px-3 py-2">
                      <span className="font-mono font-medium">{movement.product?.part_number}</span>
                      <p className="text-xs text-muted">{movement.product?.description}</p>
                    </td>
                    <td className="px-3 py-2 whitespace-nowrap">
                      {movement.warehouse?.code}
                      {movement.location && <span className="text-muted"> · {movement.location.code}</span>}
                    </td>
                    <td className="px-3 py-2 text-right">
                      <SignedQuantity quantityIn={movement.quantity_in} quantityOut={movement.quantity_out} unit={movement.product?.unit_code} />
                    </td>
                    <td className="px-3 py-2 text-right tabular-nums">
                      {movement.balance_quantity_after === null ? "—" : formatQuantity(movement.balance_quantity_after)}
                    </td>
                    {showCosts && <td className="px-3 py-2 text-right tabular-nums whitespace-nowrap">{formatMoney(movement.unit_cost)}</td>}
                    {showCosts && <td className="px-5 py-2 text-right tabular-nums whitespace-nowrap">{formatMoney(movement.total_value)}</td>}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      </div>
    </>
  );
}
