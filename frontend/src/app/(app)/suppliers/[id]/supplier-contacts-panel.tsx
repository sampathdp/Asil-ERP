"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Plus } from "lucide-react";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { ActiveBadge } from "@/components/master-data/status";
import { Badge, Card, CardHeader } from "@/components/ui/surface";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input } from "@/components/ui/form-controls";
import { EmptyState, ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, ApiList, Supplier, SupplierContact } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull } from "@/lib/forms";
import { phoneSchema } from "@/lib/master-data";
import { Permission } from "@/lib/permissions";
import { useSupplierPost } from "./use-supplier-mutation";

const schema = z
  .object({
    name: z.string().trim().min(1, "Enter the contact name.").max(150),
    designation: z.string().trim().max(100),
    department: z.string().trim().max(100),
    email: z.union([z.literal(""), z.email("Enter a valid email address.")]),
    mobile: phoneSchema,
    office_phone: phoneSchema,
    whatsapp_number: phoneSchema,
    is_primary: z.boolean(),
  })
  .refine((v) => v.email !== "" || v.mobile.trim() !== "" || v.office_phone.trim() !== "", {
    message: "Enter an email address or a phone number.",
    path: ["email"],
  });
type Values = z.infer<typeof schema>;
const fields = ["name", "designation", "department", "email", "mobile", "office_phone", "whatsapp_number"] as const;

export function SupplierContactsPanel({ supplier }: { supplier: Supplier }) {
  const { can } = useAuth();
  const [editing, setEditing] = useState<SupplierContact | "new" | null>(null);
  const canManage = can(Permission.SuppliersManageContacts);
  const base = `/suppliers/${supplier.id}/contacts`;
  const contacts = useQuery({
    queryKey: ["suppliers", supplier.id, "contacts"],
    queryFn: () => api.get<ApiList<SupplierContact>>(base, { query: { per_page: 100 } }),
  });
  const action = useSupplierPost();

  return (
    <Card>
      <CardHeader
        title="Contacts"
        description="One active primary contact per supplier."
        actions={canManage && <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setEditing("new")}>Add contact</Button>}
      />
      {contacts.isPending ? (
        <Spinner label="Loading contacts" />
      ) : contacts.error ? (
        <ErrorState error={contacts.error} onRetry={() => contacts.refetch()} />
      ) : contacts.data.data.length === 0 ? (
        <EmptyState title="No contacts yet" description="Add at least one contact with an email or phone before submitting for approval." />
      ) : (
        <ul className="divide-y divide-border">
          {contacts.data.data.map((contact) => (
            <li key={contact.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
              <div>
                <p className="font-medium text-ink">
                  {contact.name} {contact.is_primary && <Badge tone="primary" className="ml-1">Primary</Badge>}{" "}
                  <ActiveBadge active={contact.is_active} />
                </p>
                <p className="text-xs text-muted">
                  {[contact.designation, contact.department].filter(Boolean).join(" · ") || "—"}
                </p>
                <p className="text-xs text-ink-soft">{[contact.email, contact.mobile, contact.office_phone].filter(Boolean).join(" · ")}</p>
              </div>
              {canManage && (
                <div className="flex gap-2">
                  {contact.is_active && !contact.is_primary && (
                    <Button size="sm" variant="secondary" loading={action.isPending} onClick={() => action.mutate({ path: `${base}/${contact.id}/primary` })}>Make primary</Button>
                  )}
                  <Button size="sm" variant="secondary" onClick={() => setEditing(contact)}>Edit</Button>
                  <Button
                    size="sm"
                    variant="ghost"
                    loading={action.isPending}
                    onClick={() => action.mutate({ path: `${base}/${contact.id}/${contact.is_active ? "deactivate" : "activate"}` })}
                  >
                    {contact.is_active ? "Deactivate" : "Activate"}
                  </Button>
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
      {editing && <ContactDialog supplierId={supplier.id} contact={editing === "new" ? null : editing} onClose={() => setEditing(null)} />}
    </Card>
  );
}

function ContactDialog({ supplierId, contact, onClose }: { supplierId: string; contact: SupplierContact | null; onClose: () => void }) {
  const queryClient = useQueryClient();
  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: {
      name: contact?.name ?? "",
      designation: contact?.designation ?? "",
      department: contact?.department ?? "",
      email: contact?.email ?? "",
      mobile: contact?.mobile ?? "",
      office_phone: contact?.office_phone ?? "",
      whatsapp_number: contact?.whatsapp_number ?? "",
      is_primary: contact?.is_primary ?? false,
    },
  });
  const { errors, isSubmitting } = form.formState;

  const submit = form.handleSubmit(async (values) => {
    const body = {
      name: values.name,
      designation: emptyToNull(values.designation),
      department: emptyToNull(values.department),
      email: emptyToNull(values.email),
      mobile: emptyToNull(values.mobile),
      office_phone: emptyToNull(values.office_phone),
      whatsapp_number: emptyToNull(values.whatsapp_number),
      is_primary: values.is_primary,
    };
    try {
      const path = `/suppliers/${supplierId}/contacts`;
      const response = contact
        ? await api.put<ApiItem<SupplierContact>>(`${path}/${contact.id}`, body)
        : await api.post<ApiItem<SupplierContact>>(path, body);
      toast.success(response.message ?? "Saved.");
      void queryClient.invalidateQueries({ queryKey: ["suppliers"] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, fields);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title={contact ? "Edit contact" : "Add contact"}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="supplier-contact-form" loading={isSubmitting}>Save</Button>
        </>
      }
    >
      <form id="supplier-contact-form" onSubmit={submit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Name" required error={errors.name?.message}>{(props) => <Input {...props} {...form.register("name")} />}</Field>
        <Field label="Designation" error={errors.designation?.message}>{(props) => <Input {...props} {...form.register("designation")} />}</Field>
        <Field label="Department" error={errors.department?.message}>{(props) => <Input {...props} {...form.register("department")} />}</Field>
        <Field label="Email" error={errors.email?.message}>{(props) => <Input {...props} type="email" {...form.register("email")} />}</Field>
        <Field label="Mobile" error={errors.mobile?.message}>{(props) => <Input {...props} type="tel" {...form.register("mobile")} />}</Field>
        <Field label="Office phone" error={errors.office_phone?.message}>{(props) => <Input {...props} type="tel" {...form.register("office_phone")} />}</Field>
        <Field label="WhatsApp" error={errors.whatsapp_number?.message}>{(props) => <Input {...props} type="tel" {...form.register("whatsapp_number")} />}</Field>
        <label className="flex items-center gap-2 self-end text-sm text-ink-soft">
          <input type="checkbox" className="size-4" {...form.register("is_primary")} /> Primary contact
        </label>
      </form>
    </Dialog>
  );
}
