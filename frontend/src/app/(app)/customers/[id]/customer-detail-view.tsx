"use client";

import { useQuery } from "@tanstack/react-query";
import { ArrowRightLeft, CreditCard, MapPin, Pencil } from "lucide-react";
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
import type { ApiItem, ApiList, Customer, CustomerAssignment } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { formatMoney } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { formatDateTime } from "@/lib/utils";
import { CreditTermsDialog, ReassignDialog } from "../customer-dialogs";
import { CustomerFormDialog } from "../customer-form-dialog";

type OpenDialog = "edit" | "credit" | "reassign" | null;

export function CustomerDetailView({ id }: { id: string }) {
  return (
    <RequirePermission anyOf={[Permission.CustomersView]}>
      <CustomerDetail id={id} />
    </RequirePermission>
  );
}

function CustomerDetail({ id }: { id: string }) {
  const { can } = useAuth();
  const [dialog, setDialog] = useState<OpenDialog>(null);
  const customer = useQuery({
    queryKey: ["customers", "detail", id],
    queryFn: () => api.get<ApiItem<Customer>>(`/customers/${id}`).then((r) => r.data),
  });
  const assignments = useQuery({
    queryKey: ["customers", "detail", id, "assignments"],
    queryFn: () => api.get<ApiList<CustomerAssignment>>(`/customers/${id}/assignments`, { query: { per_page: 50 } }).then((r) => r.data),
  });

  if (customer.isPending) return <Spinner label="Loading customer" />;
  if (customer.error) return <ErrorState error={customer.error} onRetry={() => customer.refetch()} />;

  const data = customer.data;
  const approved = data.status === "active" || data.status === "inactive";
  // Approved records are locked to holders of customers.update_approved.
  const canEdit = approved ? can(Permission.CustomersUpdateApproved) : can(Permission.CustomersUpdate);
  const missingDocuments = [!data.br_document && "BR copy", !data.owner_nic_document && "owner NIC copy"].filter(Boolean);
  const mapUrl =
    data.latitude && data.longitude
      ? `https://www.openstreetmap.org/?mlat=${encodeURIComponent(data.latitude)}&mlon=${encodeURIComponent(data.longitude)}#map=17/${data.latitude}/${data.longitude}`
      : null;

  return (
    <>
      <PageHeader
        title={data.shop_name}
        description={`${data.code} · Owner ${data.owner_name}`}
        actions={
          <div className="flex flex-wrap gap-2">
            <ApprovalActions
              basePath={`/customers/${id}`}
              status={data.status}
              allowed={{
                approve: can(Permission.CustomersApprove),
                resubmit: can(Permission.CustomersUpdate),
                changeStatus: can(Permission.CustomersChangeStatus),
              }}
              invalidate={["customers"]}
              recordLabel="customer"
            />
            {canEdit && (
              <Button variant="secondary" icon={<Pencil className="size-4" />} onClick={() => setDialog("edit")}>Edit</Button>
            )}
          </div>
        }
      />
      <div className="grid gap-6 lg:grid-cols-3">
        <div className="space-y-6 lg:col-span-2">
          <Card>
            <CardHeader title="Shop details" actions={<ApprovalStatusBadge status={data.status} />} />
            {data.status_reason && (
              <p role="status" className="mx-5 mt-4 rounded-control bg-warning-soft px-3 py-2 text-sm text-warning">
                {data.status === "rejected" ? "Rejected" : "Deactivated"}: {data.status_reason}
              </p>
            )}
            {data.status === "pending_approval" && missingDocuments.length > 0 && (
              <p role="status" className="mx-5 mt-4 rounded-control bg-surface-muted px-3 py-2 text-sm text-ink-soft">
                Not yet attached: {missingDocuments.join(" and ")}. Check before approving.
              </p>
            )}
            <DetailList
              items={[
                { label: "Phone", value: data.phone },
                { label: "WhatsApp", value: orDash(data.whatsapp_number) },
                { label: "Email", value: orDash(data.email) },
                { label: "BR number", value: orDash(data.br_number) },
                { label: "Owner NIC", value: orDash(data.owner_nic_number) },
                { label: "Address", value: [data.address_line1, data.address_line2].filter(Boolean).join(", ") },
                { label: "City / district", value: [data.city, data.district].filter(Boolean).join(", ") || "—" },
                {
                  label: "Location",
                  value: mapUrl ? (
                    <a href={mapUrl} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-primary hover:underline">
                      <MapPin className="size-3.5" aria-hidden />
                      {data.latitude}, {data.longitude}
                    </a>
                  ) : (
                    "—"
                  ),
                },
                { label: "BR copy", value: <DocumentLink file={data.br_document ?? null} /> },
                { label: "Owner NIC copy", value: <DocumentLink file={data.owner_nic_document ?? null} /> },
                { label: "Approved by", value: data.approved_by ? `${data.approved_by.name}, ${formatDateTime(data.approved_at)}` : "—" },
                { label: "Registered", value: formatDateTime(data.created_at) },
              ]}
            />
          </Card>

          <Card>
            <CardHeader
              title="Credit terms"
              description="Future sales must check these; nothing is enforced silently."
              actions={
                can(Permission.CustomersManageCredit) && (
                  <Button variant="secondary" size="sm" icon={<CreditCard className="size-4" />} onClick={() => setDialog("credit")}>
                    Change
                  </Button>
                )
              }
            />
            <DetailList
              items={[
                { label: "Credit limit", value: data.credit_limit.amount.match(/^0+(\.0+)?$/) ? "No credit" : formatMoney(data.credit_limit) },
                { label: "Credit period", value: `${data.credit_period_days} days` },
              ]}
            />
          </Card>

          <Card>
            <CardHeader
              title="Sales representative"
              description={data.sales_representative ? `${data.sales_representative.name} (${data.sales_representative.code})` : "Not assigned"}
              actions={
                can(Permission.CustomersReassign) && (
                  <Button variant="secondary" size="sm" icon={<ArrowRightLeft className="size-4" />} onClick={() => setDialog("reassign")}>
                    Reassign
                  </Button>
                )
              }
            />
            {assignments.isPending ? (
              <Spinner label="Loading assignments" />
            ) : assignments.error ? (
              <ErrorState error={assignments.error} onRetry={() => assignments.refetch()} />
            ) : (
              <ol className="divide-y divide-border">
                {assignments.data.map((entry) => (
                  <li key={entry.id} className="px-5 py-3 text-sm">
                    <p className="font-medium">
                      {entry.from?.name ?? "Unassigned"} → {entry.to?.name ?? "Unassigned"}
                    </p>
                    <p className="text-ink-soft">{entry.reason}</p>
                    <p className="text-xs text-muted">
                      {entry.assigned_by?.name ?? "System"} · {formatDateTime(entry.created_at)}
                    </p>
                  </li>
                ))}
              </ol>
            )}
          </Card>
        </div>
        <RecordHistory path={`/customers/${id}/history`} queryKey={["customers", "detail", id]} />
      </div>
      {dialog === "edit" && <CustomerFormDialog customer={data} onClose={() => setDialog(null)} />}
      {dialog === "credit" && <CreditTermsDialog customer={data} onClose={() => setDialog(null)} />}
      {dialog === "reassign" && <ReassignDialog customer={data} onClose={() => setDialog(null)} />}
    </>
  );
}
