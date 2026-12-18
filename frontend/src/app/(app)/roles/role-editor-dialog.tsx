"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useForm, useWatch } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Checkbox, Field, Input } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, Role } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { humanize } from "@/lib/utils";

interface PermissionGroup {
  module: string;
  permissions: { name: string; label: string; description: string | null }[];
}

const schema = z.object({
  display_name: z
    .string()
    .trim()
    .min(2, "Enter a role name.")
    .max(100)
    .regex(/^[\p{L}\p{N}\s\-/&]+$/u, "Use letters, numbers, spaces and - / & only."),
  description: z.string().max(255),
  permissions: z.array(z.string()),
});
type Values = z.infer<typeof schema>;

export function RoleEditorDialog({ role, onClose }: { role: Role | null; onClose: () => void }) {
  const isCreate = role === null;
  const { user, can } = useAuth();
  const queryClient = useQueryClient();

  const groups = useQuery({
    queryKey: ["permissions"],
    queryFn: () => api.get<ApiItem<{ groups: PermissionGroup[] }>>("/permissions").then((response) => response.data.groups),
    staleTime: 10 * 60_000,
  });

  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      display_name: role?.display_name ?? "",
      description: role?.description ?? "",
      permissions: role?.permissions ?? [],
    },
  });
  const { errors, isSubmitting } = form.formState;
  const selected = useWatch({ control: form.control, name: "permissions" });

  // The API refuses to grant permissions the editor does not hold; mirror that here.
  const grantable = (permission: string) => user?.is_super_admin || can(permission) || selected.includes(permission);

  const setSelected = (names: string[]) => form.setValue("permissions", names, { shouldDirty: true });
  const toggle = (name: string, checked: boolean) =>
    setSelected(checked ? [...selected, name] : selected.filter((item) => item !== name));
  const toggleGroup = (group: PermissionGroup, checked: boolean) => {
    const names = group.permissions.map((permission) => permission.name).filter((name) => checked ? grantable(name) : true);
    setSelected(checked ? Array.from(new Set([...selected, ...names])) : selected.filter((name) => !names.includes(name)));
  };

  const onSubmit = form.handleSubmit(async (values) => {
    const payload = { ...values, description: emptyToNull(values.description) };
    try {
      const response = isCreate
        ? await api.post<ApiItem<Role>>("/roles", payload)
        : await api.put<ApiItem<Role>>(`/roles/${role.id}`, payload);
      toast.success(response.message ?? "Role saved.");
      void queryClient.invalidateQueries({ queryKey: ["roles"] });
      void queryClient.invalidateQueries({ queryKey: ["users", "role-options"] });
      void queryClient.invalidateQueries({ queryKey: ["auth", "me"] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, ["display_name", "description", "permissions"]);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      size="xl"
      title={isCreate ? "New role" : `Edit ${role.display_name}`}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="role-form" loading={isSubmitting}>{isCreate ? "Create role" : "Save changes"}</Button>
        </>
      }
    >
      <form id="role-form" onSubmit={onSubmit} noValidate className="space-y-5">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Role name" required error={errors.display_name?.message}>
            {(props) => <Input {...props} {...form.register("display_name")} />}
          </Field>
          <Field label="Description" error={errors.description?.message}>
            {(props) => <Input {...props} {...form.register("description")} />}
          </Field>
        </div>

        <div>
          <div className="mb-2 flex items-center justify-between">
            <h3 className="text-sm font-medium text-ink-soft">Permissions</h3>
            <span className="text-xs text-muted">{selected.length} selected</span>
          </div>
          {errors.permissions && <p role="alert" className="mb-2 text-xs text-danger">{errors.permissions.message}</p>}
          {groups.isPending && <Spinner label="Loading permissions" />}
          {groups.isError && <ErrorState error={groups.error} onRetry={() => groups.refetch()} />}
          <div className="grid gap-3 md:grid-cols-2">
            {groups.data?.map((group) => {
              const names = group.permissions.map((permission) => permission.name);
              const allChecked = names.every((name) => selected.includes(name));
              return (
                <fieldset key={group.module} className="rounded-control border border-border">
                  <legend className="sr-only">{humanize(group.module)}</legend>
                  <label className="flex items-center gap-2.5 border-b border-border bg-surface-muted px-3 py-2 text-sm font-semibold text-ink">
                    <Checkbox checked={allChecked} onChange={(event) => toggleGroup(group, event.target.checked)} />
                    {humanize(group.module)}
                  </label>
                  <div className="space-y-1 p-2">
                    {group.permissions.map((permission) => (
                      <label
                        key={permission.name}
                        className="flex items-start gap-2.5 rounded px-1.5 py-1.5 text-sm hover:bg-surface-muted has-disabled:opacity-50"
                      >
                        <Checkbox
                          className="mt-0.5"
                          checked={selected.includes(permission.name)}
                          disabled={!grantable(permission.name)}
                          onChange={(event) => toggle(permission.name, event.target.checked)}
                        />
                        <span>
                          <span className="block text-ink">{permission.label}</span>
                          {permission.description && <span className="block text-xs text-muted">{permission.description}</span>}
                        </span>
                      </label>
                    ))}
                  </div>
                </fieldset>
              );
            })}
          </div>
        </div>
      </form>
    </Dialog>
  );
}
