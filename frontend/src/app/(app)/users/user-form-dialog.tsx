"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { useForm, useWatch } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Checkbox, Field, Input, Select } from "@/components/ui/form-controls";
import { api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, User } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull, PASSWORD_HINT, passwordSchema } from "@/lib/forms";
import { useBranchOptions, useRoleOptions } from "@/lib/hooks/use-options";
import { Permission } from "@/lib/permissions";

const baseSchema = z.object({
  name: z.string().trim().min(2, "Enter the full name.").max(150),
  email: z.email("Enter a valid email address.").max(191),
  phone: z.string().max(30).regex(/^[0-9+\-\s()]*$/, "Use digits, spaces and + - ( ) only."),
  branch_id: z.string(),
  role_ids: z.array(z.string()).min(1, "Choose at least one role."),
  password: z.string(),
  password_confirmation: z.string(),
});

const createSchema = baseSchema
  .extend({ password: passwordSchema })
  .refine((values) => values.password === values.password_confirmation, {
    message: "Passwords do not match.",
    path: ["password_confirmation"],
  });

type Values = z.infer<typeof baseSchema>;

const fields = ["name", "email", "phone", "branch_id", "role_ids", "password", "password_confirmation"] as const;

export function UserFormDialog({ user, onClose }: { user: User | null; onClose: () => void }) {
  const isCreate = user === null;
  const { can } = useAuth();
  const queryClient = useQueryClient();
  const roles = useRoleOptions();
  const branches = useBranchOptions();
  const canAssignRoles = can(Permission.UsersAssignRoles);
  const canListBranches = can(Permission.BranchesView);
  // One key per dialog: a double submit or a retry after a timeout cannot create two users.
  const [idempotencyKey] = useState(newIdempotencyKey);

  const form = useForm<Values>({
    resolver: zodResolver(isCreate ? createSchema : baseSchema),
    defaultValues: {
      name: user?.name ?? "",
      email: user?.email ?? "",
      phone: user?.phone ?? "",
      branch_id: user?.branch?.id ?? "",
      role_ids: user?.roles?.map((role) => role.id) ?? [],
      password: "",
      password_confirmation: "",
    },
  });
  const { errors, isSubmitting } = form.formState;
  const selectedRoles = useWatch({ control: form.control, name: "role_ids" });

  const save = useMutation({
    mutationFn: (values: Values) => {
      const payload: Record<string, unknown> = {
        name: values.name,
        email: values.email,
        phone: emptyToNull(values.phone),
        branch_id: emptyToNull(values.branch_id),
      };
      if (isCreate || canAssignRoles) payload.role_ids = values.role_ids;
      if (isCreate) {
        payload.password = values.password;
        payload.password_confirmation = values.password_confirmation;
        return api.post<ApiItem<User>>("/users", payload, { idempotencyKey });
      }
      return api.put<ApiItem<User>>(`/users/${user.id}`, payload);
    },
  });

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const response = await save.mutateAsync(values);
      toast.success(response.message ?? (isCreate ? "User created." : "User updated."));
      void queryClient.invalidateQueries({ queryKey: ["users"] });
      void queryClient.invalidateQueries({ queryKey: ["dashboard"] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, fields);
    }
  });

  const toggleRole = (roleId: string, checked: boolean) => {
    const next = checked ? [...selectedRoles, roleId] : selectedRoles.filter((id) => id !== roleId);
    form.setValue("role_ids", next, { shouldValidate: form.formState.isSubmitted, shouldDirty: true });
  };

  return (
    <Dialog
      open
      onClose={onClose}
      size="lg"
      title={isCreate ? "New user" : `Edit ${user.name}`}
      description={isCreate ? "The user must change the temporary password at first sign-in." : undefined}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="user-form" loading={isSubmitting}>{isCreate ? "Create user" : "Save changes"}</Button>
        </>
      }
    >
      <form id="user-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Full name" required error={errors.name?.message}>
          {(props) => <Input {...props} autoComplete="off" {...form.register("name")} />}
        </Field>
        <Field label="Email (sign-in)" required error={errors.email?.message}>
          {(props) => <Input {...props} type="email" autoComplete="off" {...form.register("email")} />}
        </Field>
        <Field label="Phone" error={errors.phone?.message}>
          {(props) => <Input {...props} type="tel" {...form.register("phone")} />}
        </Field>
        <Field label="Branch" hint="Leave empty for access to all branches." error={errors.branch_id?.message}>
          {(props) =>
            canListBranches ? (
              <Select {...props} {...form.register("branch_id")}>
                <option value="">All branches</option>
                {user?.branch && !branches.data?.some((branch) => branch.id === user.branch?.id) && (
                  <option value={user.branch.id}>{user.branch.name}</option>
                )}
                {branches.data?.map((branch) => <option key={branch.id} value={branch.id}>{branch.name}</option>)}
              </Select>
            ) : (
              // Without branches.view the current assignment is kept as is.
              <Input {...props} readOnly value={user?.branch?.name ?? "All branches"} />
            )
          }
        </Field>

        <fieldset className="sm:col-span-2" aria-describedby={errors.role_ids ? "roles-error" : undefined}>
          <legend className="mb-2 text-sm font-medium text-ink-soft">
            Roles<span className="ml-0.5 text-danger" aria-hidden>*</span>
          </legend>
          {!isCreate && !canAssignRoles && <p className="mb-2 text-xs text-muted">You cannot change role assignments.</p>}
          <div className="grid gap-2 sm:grid-cols-2">
            {roles.data?.map((role) => (
              <label key={role.id} className="flex items-start gap-2.5 rounded-control border border-border p-3 text-sm has-checked:border-primary has-checked:bg-primary-soft">
                <Checkbox
                  className="mt-0.5"
                  checked={selectedRoles.includes(role.id)}
                  disabled={!isCreate && !canAssignRoles}
                  onChange={(event) => toggleRole(role.id, event.target.checked)}
                />
                <span>
                  <span className="block font-medium text-ink">{role.display_name}</span>
                  {role.description && <span className="block text-xs text-muted">{role.description}</span>}
                </span>
              </label>
            ))}
          </div>
          {errors.role_ids && <p id="roles-error" role="alert" className="mt-1.5 text-xs text-danger">{errors.role_ids.message}</p>}
        </fieldset>

        {isCreate && (
          <>
            <Field label="Temporary password" required hint={PASSWORD_HINT} error={errors.password?.message}>
              {(props) => <Input {...props} type="password" autoComplete="new-password" {...form.register("password")} />}
            </Field>
            <Field label="Confirm temporary password" required error={errors.password_confirmation?.message}>
              {(props) => <Input {...props} type="password" autoComplete="new-password" {...form.register("password_confirmation")} />}
            </Field>
          </>
        )}
      </form>
    </Dialog>
  );
}
