"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { toast } from "sonner";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { Button } from "@/components/ui/button";
import { api } from "@/lib/api/client";
import { useAuth } from "@/lib/auth/auth-context";
import { type ReturnsAction, type ReturnsKind, availableReturnsActions, returnsKinds } from "@/lib/customer-returns";
import { errorMessage } from "@/lib/forms";

/**
 * Workflow buttons for a return or credit note. Only actions the user may take in the
 * current state are shown; the API re-checks permission, state and maker-checker every time.
 */
export function ReturnsWorkflowActions({ kind, id, number, status }: { kind: ReturnsKind; id: string; number: string; status: string }) {
  const config = returnsKinds[kind];
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const [dialog, setDialog] = useState<ReturnsAction | null>(null);

  const mutation = useMutation({
    mutationFn: ({ action, body }: { action: ReturnsAction; body?: Record<string, string> }) =>
      api.post<{ message?: string }>(`${config.path}/${id}/${action.action}`, body),
    onSuccess: (response) => {
      toast.success(response.message ?? "Saved.");
      setDialog(null);
      void queryClient.invalidateQueries({ queryKey: ["customer-returns"] });
    },
    onError: (error) => {
      setDialog(null);
      toast.error(errorMessage(error));
    },
  });

  const actions = availableReturnsActions(kind, status, can);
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
      {dialog?.reasonKey && (
        <ReasonDialog
          title={`${dialog.label}: ${number}`}
          description="The reason is stored in the document history and the audit log."
          confirmLabel={dialog.label}
          tone={dialog.danger ? "danger" : "primary"}
          loading={mutation.isPending}
          onConfirm={(reason) => mutation.mutate({ action: dialog, body: { reason } })}
          onClose={() => setDialog(null)}
        />
      )}
    </>
  );
}
