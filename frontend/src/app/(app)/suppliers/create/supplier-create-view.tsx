"use client";

import { RequirePermission } from "@/components/layout/require-permission";
import { PageHeader } from "@/components/ui/surface";
import { Permission } from "@/lib/permissions";
import { SupplierForm } from "../supplier-form";

export function SupplierCreateView() {
  return (
    <RequirePermission anyOf={[Permission.SuppliersCreate]}>
      <PageHeader title="Register supplier" description="Saved as a draft. Submit it for approval once the details, a contact and the commercial terms are complete." />
      <SupplierForm supplier={null} />
    </RequirePermission>
  );
}
