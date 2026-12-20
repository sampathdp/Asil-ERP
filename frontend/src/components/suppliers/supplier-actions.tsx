"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { toast } from "sonner";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { Button } from "@/components/ui/button";
import { api } from "@/lib/api/client";
import type { ApiItem, Supplier } from "@/lib/api/types";
import { errorMessage } from "@/lib/forms";
import {
  type SupplierAction,
  type SupplierActionPermissions,
  supplierActionLabels,
  supplierActions,
  supplierReasonRequired,
} from "./supplier-status";

/** Submit / approve / reject / activate / deactivate buttons for a supplier. */
export function SupplierActions({ supplier, allowed }: { supplier: Supplier; allowed: SupplierActionPermissions }) {
  const queryClient = useQueryClient();
  const [pending, setPending] = useState<SupplierAction | null>(null);

  const mutation = useMutation({
    mutationFn: ({ action, reason }: { action: SupplierAction; reason?: string }) =>
      api.post<ApiItem<Supplier>>(`/suppliers/${supplier.id}/${action}`, reason ? { reason } : undefined),
    onSuccess: (response) => {
      toast.success(response.message ?? "Saved.");
      setPending(null);
      void queryClient.invalidateQueries({ queryKey: ["suppliers"] });
    },
    onError: (error) => {
      setPending(null);
      toast.error(errorMessage(error));
    },
  });

  const actions = supplierActions(supplier.status, allowed);
  if (actions.length === 0) return null;

  return (
    <>
      {actions.map((action) => (
        <Button
          key={action}
          variant={action === "reject" || action === "deactivate" ? "secondary" : "primary"}
          loading={mutation.isPending && mutation.variables?.action === action}
          onClick={() => (supplierReasonRequired[action] ? setPending(action) : mutation.mutate({ action }))}
        >
          {supplierActionLabels[action]}
        </Button>
      ))}
      {pending && (
        <ReasonDialog
          title={`${supplierActionLabels[pending]}: ${supplier.name}`}
          description="The reason is stored in the approval history and the audit log."
          confirmLabel={supplierActionLabels[pending]}
          loading={mutation.isPending}
          onConfirm={(reason) => mutation.mutate({ action: pending, reason })}
          onClose={() => setPending(null)}
        />
      )}
    </>
  );
}
