"use client";

import { useQuery } from "@tanstack/react-query";
import { Pencil } from "lucide-react";
import Link from "next/link";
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
import type { ApiItem, Warehouse } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";
import { formatDateTime } from "@/lib/utils";
import { WarehouseFormDialog } from "../warehouse-form-dialog";
import { WarehouseLocationsCard } from "./warehouse-locations";

export function WarehouseDetailView({ id }: { id: string }) {
  return (
    <RequirePermission anyOf={[Permission.WarehousesView]}>
      <WarehouseDetail id={id} />
    </RequirePermission>
  );
}

function WarehouseDetail({ id }: { id: string }) {
  const { can } = useAuth();
  const [editing, setEditing] = useState(false);
  const warehouse = useQuery({
    queryKey: ["warehouses", "detail", id],
    queryFn: () => api.get<ApiItem<Warehouse>>(`/warehouses/${id}`).then((r) => r.data),
  });

  if (warehouse.isPending) return <Spinner label="Loading warehouse" />;
  if (warehouse.error) return <ErrorState error={warehouse.error} onRetry={() => warehouse.refetch()} />;
  const data = warehouse.data;

  return (
    <>
      <PageHeader
        title={data.name}
        description={`${data.code} · ${data.branch?.name ?? ""}`}
        actions={
          <div className="flex flex-wrap gap-2">
            {can(Permission.WarehousesChangeStatus) && (
              <ActiveToggle
                basePath={`/warehouses/${id}`}
                active={data.is_active}
                invalidate={["warehouses"]}
                recordLabel="warehouse"
                deactivateNote="New opening stock batches cannot be started for an inactive warehouse. Its locations and history are kept."
              />
            )}
            {can(Permission.WarehousesUpdate) && (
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
                { label: "Branch", value: data.branch ? `${data.branch.name} (${data.branch.code})` : "—" },
                { label: "Phone", value: orDash(data.phone) },
                { label: "Address", value: [data.address_line1, data.address_line2].filter(Boolean).join(", ") || "—" },
                { label: "City / district", value: [data.city, data.district].filter(Boolean).join(", ") || "—" },
                { label: "Notes", value: orDash(data.notes) },
                { label: "Created", value: formatDateTime(data.created_at) },
              ]}
            />
            {can(Permission.WarehousesView) && (
              <p className="border-t border-border px-5 py-3 text-sm">
                <Link href={`/opening-stock?warehouse=${id}`} className="text-primary hover:underline">View opening stock batches for this warehouse</Link>
              </p>
            )}
          </Card>
          <WarehouseLocationsCard warehouseId={id} canManage={can(Permission.WarehousesManageLocations)} />
        </div>
        <RecordHistory path={`/warehouses/${id}/history`} queryKey={["warehouses", "detail", id]} />
      </div>
      {editing && <WarehouseFormDialog warehouse={data} onClose={() => setEditing(false)} />}
    </>
  );
}
