"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { toast } from "sonner";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { Button } from "@/components/ui/button";
import { api, isApiError } from "@/lib/api/client";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { Permission } from "@/lib/permissions";
import { type SalesAction, type SalesKind, availableSalesActions, salesKinds } from "@/lib/sales";
import type { SalesDocument } from "@/lib/sales-types";

/**
 * Workflow buttons for a sales document. Only actions the user may take in the
 * current state are shown; the API re-checks permission, state and maker-checker
 * on every call. Submitting an order over the credit limit asks for an override
 * reason when the user holds the override permission.
 */
export function SalesWorkflowActions({ kind, doc }: { kind: SalesKind; doc: SalesDocument }) {
  const config = salesKinds[kind];
  const { can } = useAuth();
  const router = useRouter();
  const queryClient = useQueryClient();
  const [dialog, setDialog] = useState<(SalesAction & { override?: boolean }) | null>(null);

  const mutation = useMutation({
    mutationFn: ({ action, body }: { action: SalesAction; body?: Record<string, string> }) =>
      api.post<{ message?: string; data?: { id?: string } }>(`${config.path}/${doc.id}/${action.action}`, body),
    onSuccess: (response, { action }) => {
      toast.success(response.message ?? "Saved.");
      setDialog(null);
      void queryClient.invalidateQueries({ queryKey: ["sales"] });
      if (kind === "quotations" && action.action === "convert" && response.data?.id) router.push(`/sales/orders/${response.data.id}`);
    },
    onError: (error, { action }) => {
      if (action.action === "submit" && kind === "orders" && isApiError(error) && error.code === "CREDIT_LIMIT_EXCEEDED" && can(Permission.SalesOrdersOverrideCredit)) {
        toast.info("This order is over the customer's credit limit. Give the reason you are overriding it.");
        setDialog({ ...action, reasonKey: "credit_override_reason", override: true });
        return;
      }
      setDialog(null);
      toast.error(errorMessage(error));
    },
  });

  const actions = availableSalesActions(kind, doc.status, can);
  if (actions.length === 0) return null;

  return (
    <>
      {actions.map((action) => (
        <Button
          key={action.action}
          variant={action.danger ? "secondary" : "primary"}
          loading={mutation.isPending && mutation.variables?.action.action === action.action}
          onClick={() => (action.reasonKey ? setDialog(action) : mutation.mutate({ action }))}
        >
          {action.label}
        </Button>
      ))}
      {dialog && dialog.reasonKey && (
        <ReasonDialog
          title={`${dialog.label}: ${doc.number}`}
          description={dialog.override ? "An authorised credit override is stored on the order and in the audit log." : "The reason is stored in the document history and the audit log."}
          confirmLabel={dialog.label}
          tone={dialog.danger ? "danger" : "primary"}
          loading={mutation.isPending}
          onConfirm={(reason) => mutation.mutate({ action: dialog, body: { [dialog.reasonKey as string]: reason } })}
          onClose={() => setDialog(null)}
        />
      )}
    </>
  );
}
