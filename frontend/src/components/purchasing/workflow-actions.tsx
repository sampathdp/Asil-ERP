"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { toast } from "sonner";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { Button } from "@/components/ui/button";
import { api, isApiError } from "@/lib/api/client";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { type KindConfig, type PurchasingKind, type WorkflowAction, availableActions } from "@/lib/purchasing";
import type { PurchasingDocument } from "@/lib/purchasing-types";

/**
 * Workflow buttons for a purchasing document. Only actions the user may take
 * in the current state are shown; the API re-checks permission, state and
 * maker-checker on every call. Invoice approval retries with an exception
 * reason when the API says the match has variances.
 */
export function WorkflowActions({ config, doc }: { config: KindConfig; doc: PurchasingDocument }) {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const [dialog, setDialog] = useState<WorkflowAction | null>(null);

  const mutation = useMutation({
    mutationFn: ({ action, body }: { action: WorkflowAction; body?: Record<string, string> }) =>
      api.post<{ message?: string }>(`${config.path}/${doc.id}/${action.action}`, body),
    onSuccess: (response) => {
      toast.success(response.message ?? "Saved.");
      setDialog(null);
      void queryClient.invalidateQueries({ queryKey: ["purchasing"] });
    },
    onError: (error, { action }) => {
      if (action.reasonKey === "exception_reason" && isApiError(error) && error.status === 422) {
        toast.info("This invoice has matching variances. Give the reason you are accepting them.");
        setDialog({ ...action, reasonRequired: true });
        return;
      }
      setDialog(null);
      toast.error(errorMessage(error));
    },
  });

  const actions = availableActions(config.kind as PurchasingKind, doc, can);
  if (actions.length === 0) return null;

  const run = (action: WorkflowAction) => {
    if (action.reasonKey === "reason") {
      setDialog(action);
    } else {
      mutation.mutate({ action });
    }
  };

  return (
    <>
      {actions.map((action) => (
        <Button
          key={action.action}
          variant={action.danger ? "secondary" : "primary"}
          loading={mutation.isPending && mutation.variables?.action.action === action.action}
          onClick={() => run(action)}
        >
          {action.label}
        </Button>
      ))}
      {dialog && dialog.reasonKey && (
        <ReasonDialog
          title={`${dialog.label}: ${doc.number ?? doc.internal_reference ?? config.singular}`}
          description="The reason is stored in the document history and the audit log."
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
