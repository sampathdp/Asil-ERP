"use client";

import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { toast } from "sonner";
import { useReturnReasons } from "@/components/customer-returns/return-create-view";
import { RequirePermission } from "@/components/layout/require-permission";
import { ActiveBadge } from "@/components/master-data/status";
import { LField } from "@/components/purchasing/purchasing-bits";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ReturnReason } from "@/lib/customer-returns-types";
import { errorMessage } from "@/lib/forms";
import { Permission } from "@/lib/permissions";

/** Reasons offered on a return line. Deactivate rather than delete: past returns keep their reason. */
export function ReturnReasonsView() {
  const reasons = useReturnReasons();
  const queryClient = useQueryClient();
  const [code, setCode] = useState("");
  const [name, setName] = useState("");
  const save = useMutation({
    mutationFn: (v: { id?: string; code: string; name: string; is_active?: boolean }) => (v.id ? api.put(`/customer-returns/reasons/${v.id}`, v) : api.post("/customer-returns/reasons", v)),
    onSuccess: () => {
      toast.success("Saved.");
      setCode("");
      setName("");
      void queryClient.invalidateQueries({ queryKey: ["customer-returns", "reasons"] });
    },
    onError: (e) => toast.error(errorMessage(e)),
  });
  const toggle = (r: ReturnReason) => save.mutate({ id: r.id, code: r.code, name: r.name, is_active: !r.is_active });

  return (
    <RequirePermission anyOf={[Permission.CustomerReturnReasonsManage]}>
      <PageHeader title="Return reasons" description="Why customers send goods back. Used in return reports." />
      <div className="space-y-6">
        <Card>
          <CardHeader title="Add a reason" />
          <div className="grid items-end gap-4 p-5 sm:grid-cols-12">
            <LField label="Code" hint="Capitals, digits and underscores." className="sm:col-span-3"><Input className="font-mono uppercase" value={code} maxLength={30} onChange={(e) => setCode(e.target.value.toUpperCase())} /></LField>
            <LField label="Name" className="sm:col-span-6"><Input value={name} maxLength={100} onChange={(e) => setName(e.target.value)} /></LField>
            <div className="sm:col-span-3"><Button disabled={!/^[A-Z0-9_]{2,30}$/.test(code) || name.trim() === ""} loading={save.isPending} onClick={() => save.mutate({ code, name: name.trim() })}>Add reason</Button></div>
          </div>
        </Card>
        <Card>
          {reasons.isPending ? (
            <Spinner label="Loading reasons" />
          ) : reasons.error ? (
            <ErrorState error={reasons.error} onRetry={() => reasons.refetch()} />
          ) : (
            <ul className="divide-y divide-border text-sm">
              {reasons.data.map((r) => (
                <li key={r.id} className="flex items-center justify-between gap-3 px-5 py-3">
                  <span><span className="font-mono text-xs">{r.code}</span> <span className="ml-2 font-medium">{r.name}</span></span>
                  <span className="flex items-center gap-3"><ActiveBadge active={r.is_active} /><Button size="sm" variant="secondary" onClick={() => toggle(r)}>{r.is_active ? "Deactivate" : "Activate"}</Button></span>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>
    </RequirePermission>
  );
}
