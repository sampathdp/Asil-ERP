"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { api } from "@/lib/api/client";
import type { ApiItem, ApprovalStatus } from "@/lib/api/types";
import { errorMessage } from "@/lib/forms";
import { type ApprovalAction, actionLabels, approvalActions, reasonRequired } from "./status";
import { ReasonDialog } from "./reason-dialog";

interface ApprovalActionsProps {
  /** e.g. "/customers/01J..." */
  basePath: string;
  status: ApprovalStatus;
  allowed: { approve: boolean; resubmit: boolean; changeStatus: boolean };
  /** Query key prefix to refresh after a change, e.g. ["customers"]. */
  invalidate: readonly unknown[];
  recordLabel: string;
}

/** Approve / reject / resubmit / activate / deactivate buttons for an approval-workflow record. */
export function ApprovalActions({ basePath, status, allowed, invalidate, recordLabel }: ApprovalActionsProps) {
  const queryClient = useQueryClient();
  const [pending, setPending] = useState<ApprovalAction | null>(null);

  const mutation = useMutation({
    mutationFn: ({ action, reason }: { action: ApprovalAction; reason?: string }) =>
      api.post<ApiItem<unknown>>(`${basePath}/${action}`, reason ? { reason } : undefined),
    onSuccess: (response) => {
      toast.success(response.message ?? "Saved.");
      setPending(null);
      void queryClient.invalidateQueries({ queryKey: invalidate });
    },
    onError: (error) => toast.error(errorMessage(error)),
  });

  const actions = approvalActions(status, allowed);
  if (actions.length === 0) return null;

  return (
    <>
      {actions.map((action) => (
        <Button
          key={action}
          variant={action === "reject" || action === "deactivate" ? "secondary" : "primary"}
          loading={mutation.isPending && mutation.variables?.action === action}
          onClick={() => (reasonRequired[action] ? setPending(action) : mutation.mutate({ action }))}
        >
          {actionLabels[action]}
        </Button>
      ))}
      {pending && (
        <ReasonDialog
          title={`${actionLabels[pending]} ${recordLabel}`}
          description="The reason is stored with the record and in the audit log."
          confirmLabel={actionLabels[pending]}
          loading={mutation.isPending}
          onConfirm={(reason) => mutation.mutate({ action: pending, reason })}
          onClose={() => setPending(null)}
        />
      )}
    </>
  );
}
