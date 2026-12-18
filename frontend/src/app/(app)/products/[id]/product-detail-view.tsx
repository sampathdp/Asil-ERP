"use client";

import { useQuery } from "@tanstack/react-query";
import { Pencil } from "lucide-react";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { ActiveToggle } from "@/components/master-data/active-toggle";
import { DetailList, orDash } from "@/components/master-data/detail-list";
import { RecordHistory } from "@/components/master-data/record-history";
import { ActiveBadge } from "@/components/master-data/status";
import { Button } from "@/components/ui/button";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiItem, Product } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";
import { formatDateTime } from "@/lib/utils";
import { ProductFormDialog } from "../product-form-dialog";
import { PriceHistoryCard, ProductPricesCard } from "./product-prices";

export function ProductDetailView({ id }: { id: string }) {
  return (
    <RequirePermission anyOf={[Permission.ProductsView]}>
      <ProductDetail id={id} />
    </RequirePermission>
  );
}

function ProductDetail({ id }: { id: string }) {
  const { can } = useAuth();
  const [editing, setEditing] = useState(false);
  const product = useQuery({
    queryKey: ["products", "detail", id],
    queryFn: () => api.get<ApiItem<Product>>(`/products/${id}`).then((r) => r.data),
  });

  if (product.isPending) return <Spinner label="Loading product" />;
  if (product.error) return <ErrorState error={product.error} onRetry={() => product.refetch()} />;
  const data = product.data;

  return (
    <>
      <PageHeader
        title={data.part_number}
        description={data.description}
        actions={
          <div className="flex flex-wrap gap-2">
            {can(Permission.ProductsChangeStatus) && (
              <ActiveToggle
                basePath={`/products/${id}`}
                active={data.is_active}
                invalidate={["products"]}
                recordLabel="product"
                deactivateNote="The product will not be offered for new sales or opening stock. Its prices and history are kept."
              />
            )}
            {can(Permission.ProductsUpdate) && (
              <Button variant="secondary" icon={<Pencil className="size-4" />} onClick={() => setEditing(true)}>Edit</Button>
            )}
          </div>
        }
      />
      <div className="grid gap-6 lg:grid-cols-3">
        <div className="space-y-6 lg:col-span-2">
          <Card>
            <CardHeader title="Details" actions={<ActiveBadge active={data.is_active} />} />
            <DetailList
              items={[
                { label: "Part number", value: <span className="font-mono">{data.part_number}</span> },
                { label: "Category", value: data.category ? `${data.category.name} (${data.category.code})` : "—" },
                { label: "Unit of measure", value: data.unit ? `${data.unit.name} (${data.unit.code})${data.unit.allows_decimal ? ", decimal quantities" : ""}` : "—" },
                { label: "Barcode / QR value", value: data.barcode ? <span className="font-mono">{data.barcode}</span> : "—" },
                { label: "Created", value: formatDateTime(data.created_at) },
                { label: "Last updated", value: formatDateTime(data.updated_at) },
              ]}
            />
            {data.details && (
              <div className="border-t border-border px-5 py-4">
                <h3 className="text-xs font-medium text-muted">Details</h3>
                <p className="mt-1 whitespace-pre-line text-sm text-ink-soft">{orDash(data.details)}</p>
              </div>
            )}
          </Card>
          {can(Permission.PricesView) && (
            <>
              <ProductPricesCard productId={id} productLabel={data.part_number} />
              <PriceHistoryCard productId={id} />
            </>
          )}
        </div>
        <RecordHistory path={`/products/${id}/history`} queryKey={["products", "detail", id]} />
      </div>
      {editing && <ProductFormDialog product={data} onClose={() => setEditing(false)} />}
    </>
  );
}
