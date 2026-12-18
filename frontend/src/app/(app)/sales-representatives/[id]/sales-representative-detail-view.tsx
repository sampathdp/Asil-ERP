"use client";

import { useQuery } from "@tanstack/react-query";
import { Pencil } from "lucide-react";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { ApprovalActions } from "@/components/master-data/approval-actions";
import { DetailList, orDash } from "@/components/master-data/detail-list";
import { DocumentLink } from "@/components/master-data/document-field";
import { RecordHistory } from "@/components/master-data/record-history";
import { ApprovalStatusBadge } from "@/components/master-data/status";
import { Button } from "@/components/ui/button";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiItem, SalesRepresentative } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";
import { formatDateTime } from "@/lib/utils";
import { SalesRepresentativeFormDialog } from "../sales-representative-form-dialog";

export function SalesRepresentativeDetailView({ id }: { id: string }) {
  const { can } = useAuth();
  const [editing, setEditing] = useState(false);
  const rep = useQuery({
    queryKey: ["sales-representatives", "detail", id],
    queryFn: () => api.get<ApiItem<SalesRepresentative>>(`/sales-representatives/${id}`).then((r) => r.data),
  });

  return (
    <RequirePermission anyOf={[Permission.SalesRepsView]}>
      {rep.isPending ? (
        <Spinner label="Loading representative" />
      ) : rep.error ? (
        <ErrorState error={rep.error} onRetry={() => rep.refetch()} />
      ) : (
        <>
          <PageHeader
            title={rep.data.name}
            description={`${rep.data.code} · NIC ${rep.data.nic_number}`}
            actions={
              <div className="flex flex-wrap gap-2">
                <ApprovalActions
                  basePath={`/sales-representatives/${id}`}
                  status={rep.data.status}
                  allowed={{
                    approve: can(Permission.SalesRepsApprove),
                    resubmit: can(Permission.SalesRepsUpdate),
                    changeStatus: can(Permission.SalesRepsChangeStatus),
                  }}
                  invalidate={["sales-representatives"]}
                  recordLabel="representative"
                />
                {can(Permission.SalesRepsUpdate) && (
                  <Button variant="secondary" icon={<Pencil className="size-4" />} onClick={() => setEditing(true)}>Edit</Button>
                )}
              </div>
            }
          />
          <div className="grid gap-6 lg:grid-cols-3">
            <div className="space-y-6 lg:col-span-2">
              <Card>
                <CardHeader title="Details" actions={<ApprovalStatusBadge status={rep.data.status} />} />
                {rep.data.status_reason && (
                  <p role="status" className="mx-5 mt-4 rounded-control bg-warning-soft px-3 py-2 text-sm text-warning">
                    {rep.data.status === "rejected" ? "Rejected" : "Deactivated"}: {rep.data.status_reason}
                  </p>
                )}
                <DetailList
                  items={[
                    { label: "Phone", value: rep.data.phone },
                    { label: "Email", value: orDash(rep.data.email) },
                    { label: "Address", value: [rep.data.address_line1, rep.data.address_line2].filter(Boolean).join(", ") },
                    { label: "City / district", value: [rep.data.city, rep.data.district].filter(Boolean).join(", ") || "—" },
                    { label: "Login account", value: rep.data.user?.name ?? "Not linked" },
                    { label: "NIC copy", value: <DocumentLink file={rep.data.nic_document} /> },
                    { label: "Approved by", value: rep.data.approved_by ? `${rep.data.approved_by.name}, ${formatDateTime(rep.data.approved_at)}` : "—" },
                    { label: "Registered", value: formatDateTime(rep.data.created_at) },
                  ]}
                />
              </Card>
            </div>
            <RecordHistory path={`/sales-representatives/${id}/history`} queryKey={["sales-representatives", "detail", id]} />
          </div>
          {editing && <SalesRepresentativeFormDialog representative={rep.data} onClose={() => setEditing(false)} />}
        </>
      )}
    </RequirePermission>
  );
}
