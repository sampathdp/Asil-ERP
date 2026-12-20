"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { api } from "@/lib/api/client";
import { errorMessage } from "@/lib/forms";

/** POST an action under a supplier, then refresh everything cached for suppliers. */
export function useSupplierPost(onDone?: () => void) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ path, body }: { path: string; body?: unknown }) => api.post<{ message?: string }>(path, body),
    onSuccess: (response) => {
      toast.success(response.message ?? "Saved.");
      void queryClient.invalidateQueries({ queryKey: ["suppliers"] });
      onDone?.();
    },
    onError: (error) => toast.error(errorMessage(error)),
  });
}
