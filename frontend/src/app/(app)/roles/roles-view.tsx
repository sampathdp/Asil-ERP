"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Lock, Pencil, Plus, Trash2 } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/dialog";
import { Badge, Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiList, Role } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { Permission } from "@/lib/permissions";
import { RoleEditorDialog } from "./role-editor-dialog";

export function RolesView() {
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const [editing, setEditing] = useState<Role | "new" | null>(null);
  const [deleting, setDeleting] = useState<Role | null>(null);

  const roles = useQuery({
    queryKey: ["roles", "list"],
    queryFn: () => api.get<ApiList<Role>>("/roles").then((response) => response.data),
  });

  const remove = useMutation({
    mutationFn: (role: Role) => api.delete<{ message: string }>(`/roles/${role.id}`),
    onSuccess: (response) => {
      toast.success(response.message);
      setDeleting(null);
      void queryClient.invalidateQueries({ queryKey: ["roles"] });
      void queryClient.invalidateQueries({ queryKey: ["users", "role-options"] });
    },
    onError: (error) => toast.error(errorMessage(error)),
  });

  const columns: Column<Role>[] = [
    {
      key: "name",
      header: "Role",
      cell: (role) => (
        <div>
          <p className="flex items-center gap-1.5 font-medium text-ink">
            {role.display_name}
            {role.is_super_admin && <Lock className="size-3.5 text-muted" aria-label="Locked" />}
          </p>
          {role.description && <p className="text-xs text-muted">{role.description}</p>}
        </div>
      ),
    },
    { key: "type", header: "Type", cell: (role) => <Badge tone={role.is_system ? "primary" : "neutral"}>{role.is_system ? "System" : "Custom"}</Badge> },
    {
      key: "permissions",
      header: "Permissions",
      cell: (role) => (role.is_super_admin ? "All" : (role.permissions?.length ?? 0)),
    },
    { key: "users", header: "Users", cell: (role) => role.users_count ?? 0 },
    {
      key: "actions",
      header: "",
      className: "text-right",
      cell: (role) => (
        <div className="flex justify-end gap-1">
          {can(Permission.RolesUpdate) && !role.is_super_admin && (
            <Button variant="ghost" size="sm" icon={<Pencil className="size-4" />} onClick={() => setEditing(role)} aria-label={`Edit ${role.display_name}`} />
          )}
          {can(Permission.RolesDelete) && !role.is_system && (
            <Button variant="ghost" size="sm" icon={<Trash2 className="size-4" />} onClick={() => setDeleting(role)} aria-label={`Delete ${role.display_name}`} />
          )}
        </div>
      ),
    },
  ];

  return (
    <RequirePermission anyOf={[Permission.RolesView]}>
      <PageHeader
        title="Roles & permissions"
        description="A role is a named set of permissions. Users can hold several roles."
        actions={can(Permission.RolesCreate) && <Button icon={<Plus className="size-4" />} onClick={() => setEditing("new")}>New role</Button>}
      />
      <Card>
        <DataTable
          columns={columns}
          rows={roles.data}
          rowKey={(role) => role.id}
          isLoading={roles.isPending}
          error={roles.error}
          onRetry={() => roles.refetch()}
          emptyTitle="No roles yet"
        />
      </Card>

      {editing && <RoleEditorDialog role={editing === "new" ? null : editing} onClose={() => setEditing(null)} />}

      <ConfirmDialog
        open={deleting !== null}
        title="Delete role?"
        message={`The role "${deleting?.display_name ?? ""}" will be removed. Roles still assigned to users cannot be deleted.`}
        confirmLabel="Delete role"
        loading={remove.isPending}
        onConfirm={() => deleting && remove.mutate(deleting)}
        onClose={() => setDeleting(null)}
      />
    </RequirePermission>
  );
}
