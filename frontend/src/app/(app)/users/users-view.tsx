"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Pencil, Plus, UserCheck, UserX } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { RequirePermission } from "@/components/layout/require-permission";
import { DataTable, SearchInput, TablePagination, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { ConfirmDialog } from "@/components/ui/dialog";
import { Select } from "@/components/ui/form-controls";
import { Badge, Card, PageHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiItem, ApiList, User } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { toQuery, useListState } from "@/lib/hooks/use-list-state";
import { useRoleOptions } from "@/lib/hooks/use-options";
import { Permission } from "@/lib/permissions";
import { formatDateTime } from "@/lib/utils";
import { UserFormDialog } from "./user-form-dialog";

export function UsersView() {
  const { user: me, can } = useAuth();
  const queryClient = useQueryClient();
  const list = useListState({ sort: "name" });
  const [editing, setEditing] = useState<User | "new" | null>(null);
  const [statusTarget, setStatusTarget] = useState<User | null>(null);
  const roleOptions = useRoleOptions();

  const users = useQuery({
    queryKey: ["users", "list", list.params],
    queryFn: () => api.get<ApiList<User>>("/users", { query: toQuery(list.params) }),
    placeholderData: (previous) => previous,
  });

  const statusChange = useMutation({
    mutationFn: (target: User) =>
      api.post<ApiItem<User>>(`/users/${target.id}/${target.status === "active" ? "deactivate" : "activate"}`),
    onSuccess: (response) => {
      toast.success(response.message ?? "User updated.");
      setStatusTarget(null);
      void queryClient.invalidateQueries({ queryKey: ["users"] });
      void queryClient.invalidateQueries({ queryKey: ["dashboard"] });
    },
    onError: (error) => toast.error(errorMessage(error)),
  });

  const columns: Column<User>[] = [
    {
      key: "name",
      header: "Name",
      sortKey: "name",
      cell: (user) => (
        <div>
          <p className="font-medium text-ink">{user.name}</p>
          <p className="text-xs text-muted">{user.email}</p>
        </div>
      ),
    },
    {
      key: "roles",
      header: "Roles",
      cell: (user) => (
        <div className="flex flex-wrap gap-1">
          {user.roles?.map((role) => <Badge key={role.id} tone="primary">{role.display_name}</Badge>)}
        </div>
      ),
    },
    { key: "branch", header: "Branch", cell: (user) => user.branch?.name ?? <span className="text-muted">All branches</span> },
    {
      key: "status",
      header: "Status",
      cell: (user) => (
        <div className="flex flex-wrap gap-1">
          <Badge tone={user.status === "active" ? "success" : "neutral"}>{user.status === "active" ? "Active" : "Inactive"}</Badge>
          {user.must_change_password && <Badge tone="warning">Temporary password</Badge>}
        </div>
      ),
    },
    { key: "last_login_at", header: "Last sign-in", sortKey: "last_login_at", cell: (user) => formatDateTime(user.last_login_at) },
    {
      key: "actions",
      header: "",
      className: "text-right",
      cell: (user) => (
        <div className="flex justify-end gap-1">
          {can(Permission.UsersUpdate) && (
            <Button variant="ghost" size="sm" icon={<Pencil className="size-4" />} onClick={() => setEditing(user)} aria-label={`Edit ${user.name}`} />
          )}
          {can(Permission.UsersDeactivate) && user.id !== me?.id && (
            <Button
              variant="ghost"
              size="sm"
              icon={user.status === "active" ? <UserX className="size-4" /> : <UserCheck className="size-4" />}
              onClick={() => setStatusTarget(user)}
              aria-label={`${user.status === "active" ? "Deactivate" : "Activate"} ${user.name}`}
            />
          )}
        </div>
      ),
    },
  ];

  return (
    <RequirePermission anyOf={[Permission.UsersView]}>
      <PageHeader
        title="Users"
        description="People who can sign in, their roles and branch."
        actions={
          can(Permission.UsersCreate) && (
            <Button icon={<Plus className="size-4" />} onClick={() => setEditing("new")}>New user</Button>
          )
        }
      />
      <Card>
        <div className="flex flex-wrap items-center gap-3 border-b border-border p-4">
          <SearchInput value={list.search} onChange={list.setSearch} placeholder="Search name, email or phone" />
          <Select
            aria-label="Filter by status"
            className="w-40"
            value={list.filter.status ?? ""}
            onChange={(event) => list.setFilter("status", event.target.value)}
          >
            <option value="">All statuses</option>
            <option value="active">Active</option>
            <option value="inactive">Inactive</option>
          </Select>
          <Select
            aria-label="Filter by role"
            className="w-48"
            value={list.filter.role ?? ""}
            onChange={(event) => list.setFilter("role", event.target.value)}
          >
            <option value="">All roles</option>
            {roleOptions.data?.map((role) => <option key={role.id} value={role.name}>{role.display_name}</option>)}
          </Select>
        </div>
        <DataTable
          columns={columns}
          rows={users.data?.data}
          rowKey={(user) => user.id}
          isLoading={users.isPending}
          error={users.error}
          onRetry={() => users.refetch()}
          sort={list.sort}
          onSortChange={list.setSort}
          emptyTitle="No users found"
          emptyDescription={list.search ? "Try a different search." : undefined}
        />
        <TablePagination pagination={users.data?.meta?.pagination} onPageChange={list.setPage} />
      </Card>

      {editing && <UserFormDialog user={editing === "new" ? null : editing} onClose={() => setEditing(null)} />}

      <ConfirmDialog
        open={statusTarget !== null}
        title={statusTarget?.status === "active" ? "Deactivate user?" : "Activate user?"}
        message={
          statusTarget?.status === "active"
            ? `${statusTarget.name} will be signed out everywhere and will not be able to sign in.`
            : `${statusTarget?.name ?? "This user"} will be able to sign in again.`
        }
        confirmLabel={statusTarget?.status === "active" ? "Deactivate" : "Activate"}
        tone={statusTarget?.status === "active" ? "danger" : "primary"}
        loading={statusChange.isPending}
        onConfirm={() => statusTarget && statusChange.mutate(statusTarget)}
        onClose={() => setStatusTarget(null)}
      />
    </RequirePermission>
  );
}
