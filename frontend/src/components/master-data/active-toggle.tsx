"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { Power, PowerOff } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/dialog";
import { api } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { errorMessage } from "@/lib/forms";

interface ActiveToggleProps {
  /** e.g. "/products/01J..." — posts to `${basePath}/activate` or `/deactivate`. */
  basePath: string;
  active: boolean;
  /** Query key prefix to refresh, e.g. ["products"]. */
  invalidate: readonly unknown[];
  recordLabel: string;
  /** Extra sentence shown when deactivating. */
  deactivateNote?: string;
}

/** Activate / deactivate button with confirmation, for records without an approval workflow. */
export function ActiveToggle({ basePath, active, invalidate, recordLabel, deactivateNote }: ActiveToggleProps) {
  const queryClient = useQueryClient();
  const [confirming, setConfirming] = useState(false);
  const action = active ? "deactivate" : "activate";

  const mutation = useMutation({
    mutationFn: () => api.post<ApiItem<unknown>>(`${basePath}/${action}`),
    onSuccess: (response) => {
      toast.success(response.message ?? (active ? "Deactivated." : "Activated."));
      setConfirming(false);
      void queryClient.invalidateQueries({ queryKey: invalidate });
    },
    onError: (error) => toast.error(errorMessage(error)),
  });

  return (
    <>
      <Button
        variant="secondary"
        icon={active ? <PowerOff className="size-4" /> : <Power className="size-4" />}
        onClick={() => setConfirming(true)}
      >
        {active ? "Deactivate" : "Activate"}
      </Button>
      <ConfirmDialog
        open={confirming}
        title={`${active ? "Deactivate" : "Activate"} ${recordLabel}?`}
        message={active ? (deactivateNote ?? `The ${recordLabel} will no longer be offered for new work. History is kept.`) : `The ${recordLabel} becomes available again.`}
        confirmLabel={active ? "Deactivate" : "Activate"}
        tone={active ? "danger" : "primary"}
        loading={mutation.isPending}
        onConfirm={() => mutation.mutate()}
        onClose={() => setConfirming(false)}
      />
    </>
  );
}
