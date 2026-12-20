"use client";

import { useQuery } from "@tanstack/react-query";
import { Pencil } from "lucide-react";
import Link from "next/link";
import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { DetailList, orDash } from "@/components/master-data/detail-list";
import { SupplierActions } from "@/components/suppliers/supplier-actions";
import { SupplierStatusBadge } from "@/components/suppliers/supplier-status";
import { Button } from "@/components/ui/button";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, Supplier } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";
import { cn, formatDateTime } from "@/lib/utils";
import { SupplierAccountPanel } from "./supplier-account-panel";
import { SupplierApprovalHistory, SupplierAuditHistory } from "./supplier-history";
import { SupplierBankPanel } from "./supplier-bank-panel";
import { SupplierContactsPanel } from "./supplier-contacts-panel";
import { SupplierDocumentsPanel } from "./supplier-documents-panel";
import { SupplierTermsPanel } from "./supplier-terms-panel";
import { SupplierTransactionsPanel } from "./supplier-transactions-panel";

type TabKey = "overview" | "contacts" | "documents" | "terms" | "account" | "transactions" | "audit";

export function SupplierDetailView({ id }: { id: string }) {
  return (
    <RequirePermission anyOf={[Permission.SuppliersView]}>
      <Content id={id} />
    </RequirePermission>
  );
}

function Content({ id }: { id: string }) {
  const { can } = useAuth();
  const [tab, setTab] = useState<TabKey>("overview");
  const supplier = useQuery({
    queryKey: ["suppliers", id],
    queryFn: () => api.get<ApiItem<Supplier>>(`/suppliers/${id}`).then((response) => response.data),
  });

  if (supplier.isPending) return <Spinner label="Loading supplier" />;
  if (supplier.isError) return <Card><ErrorState error={supplier.error} onRetry={() => supplier.refetch()} /></Card>;

  const data = supplier.data;
  const tabs: { key: TabKey; label: string; show: boolean }[] = [
    { key: "overview", label: "Overview", show: true },
    { key: "contacts", label: "Contacts", show: can(Permission.SuppliersViewContacts) },
    { key: "documents", label: "Documents", show: can(Permission.SuppliersViewDocuments) },
    { key: "terms", label: "Commercial terms", show: can(Permission.SuppliersViewTerms) },
    { key: "account", label: "Supplier account", show: can(Permission.SuppliersViewAccounts) },
    { key: "transactions", label: "Transaction history", show: can(Permission.SuppliersViewTransactions) },
    { key: "audit", label: "Audit history", show: true },
  ];
  const visible = tabs.filter((candidate) => candidate.show);
  const active = visible.find((candidate) => candidate.key === tab) ?? visible[0];
  const canEdit = can(data.status === "approved" || data.status === "active" || data.status === "inactive" ? Permission.SuppliersUpdateApproved : Permission.SuppliersUpdate)
    && data.status !== "pending_approval";

  return (
    <>
      <PageHeader
        title={data.name}
        description={`${data.code} · ${data.supplier_type_label}`}
        actions={
          <div className="flex flex-wrap gap-2">
            <SupplierActions
              supplier={data}
              allowed={{
                submit: can(Permission.SuppliersSubmit),
                approve: can(Permission.SuppliersApprove),
                reject: can(Permission.SuppliersReject),
                changeStatus: can(Permission.SuppliersChangeStatus),
              }}
            />
            {canEdit && (
              <Link href={`/suppliers/${id}/edit`}><Button variant="secondary" icon={<Pencil className="size-4" />}>Edit</Button></Link>
            )}
          </div>
        }
      />
      <div className="mb-4 flex gap-1 overflow-x-auto rounded-lg border border-border bg-surface p-1" role="tablist" aria-label="Supplier sections">
        {visible.map((candidate) => (
          <button
            key={candidate.key}
            type="button"
            role="tab"
            aria-selected={candidate.key === active.key}
            onClick={() => setTab(candidate.key)}
            className={cn(
              "shrink-0 rounded-md px-3 py-1.5 text-sm font-medium whitespace-nowrap",
              candidate.key === active.key ? "bg-primary-soft text-primary" : "text-ink-soft hover:bg-surface-muted",
            )}
          >
            {candidate.label}
          </button>
        ))}
      </div>
      <div role="tabpanel" aria-label={active.label} className="space-y-6">
        {active.key === "overview" && <Overview supplier={data} />}
        {active.key === "contacts" && <SupplierContactsPanel supplier={data} />}
        {active.key === "documents" && <SupplierDocumentsPanel supplier={data} />}
        {active.key === "terms" && <SupplierTermsPanel supplier={data} />}
        {active.key === "account" && <SupplierAccountPanel supplier={data} />}
        {active.key === "transactions" && <SupplierTransactionsPanel supplier={data} />}
        {active.key === "audit" && (
          <>
            <SupplierApprovalHistory supplierId={id} />
            <SupplierAuditHistory supplierId={id} />
          </>
        )}
      </div>
    </>
  );
}

function Overview({ supplier }: { supplier: Supplier }) {
  const { can } = useAuth();
  return (
    <>
      <Card>
        <CardHeader title="Supplier details" actions={<SupplierStatusBadge status={supplier.status} />} />
        {supplier.status_reason && (
          <p role="status" className="mx-5 mt-4 rounded-control bg-warning-soft px-3 py-2 text-sm text-warning">
            {supplier.status === "rejected" ? "Rejected" : "Reason"}: {supplier.status_reason}
          </p>
        )}
        {!supplier.is_usable_for_purchasing && (
          <p className="mx-5 mt-4 rounded-control bg-surface-muted px-3 py-2 text-sm text-ink-soft">
            Not available for purchasing. Only active suppliers can be used on new purchasing documents.
          </p>
        )}
        <DetailList
          items={[
            { label: "Business registration no.", value: orDash(supplier.business_registration_number) },
            { label: "Tax registration no.", value: orDash(supplier.tax_registration_number) },
            { label: "Contact person", value: orDash(supplier.contact_person) },
            { label: "Email", value: orDash(supplier.email) },
            { label: "Phone", value: orDash(supplier.phone) },
            { label: "Secondary phone", value: orDash(supplier.secondary_phone) },
            { label: "Website", value: orDash(supplier.website) },
            { label: "Address", value: [supplier.address_line1, supplier.address_line2].filter(Boolean).join(", ") || "—" },
            { label: "City / region", value: [supplier.city, supplier.state_region, supplier.postal_code].filter(Boolean).join(", ") || "—" },
            { label: "Country", value: supplier.country_code },
            { label: "Primary contact", value: supplier.primary_contact ? supplier.primary_contact.name : "—" },
            { label: "Approved by", value: supplier.approved_by ? `${supplier.approved_by.name}, ${formatDateTime(supplier.approved_at)}` : "—" },
            { label: "Notes", value: orDash(supplier.notes) },
            { label: "Internal description", value: orDash(supplier.internal_description) },
            { label: "Registered", value: formatDateTime(supplier.created_at) },
          ]}
        />
      </Card>
      {can(Permission.SuppliersViewBankDetails) && <SupplierBankPanel supplier={supplier} />}
    </>
  );
}
