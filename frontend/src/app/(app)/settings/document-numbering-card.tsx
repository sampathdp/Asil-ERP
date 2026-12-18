"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Pencil } from "lucide-react";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { toast } from "sonner";
import { z } from "zod";
import { DataTable, type Column } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input, Select } from "@/components/ui/form-controls";
import { Card, CardHeader } from "@/components/ui/surface";
import { api } from "@/lib/api/client";
import type { ApiItem, ApiList, DocumentSequence } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors } from "@/lib/forms";
import { Permission } from "@/lib/permissions";

const resetLabels: Record<DocumentSequence["reset_period"], string> = {
  never: "Never",
  yearly: "Every year",
  monthly: "Every month",
};

export function DocumentNumberingCard() {
  const { can } = useAuth();
  const [editing, setEditing] = useState<DocumentSequence | null>(null);
  const sequences = useQuery({
    queryKey: ["document-sequences"],
    queryFn: () => api.get<ApiList<DocumentSequence>>("/document-sequences").then((response) => response.data),
  });

  const columns: Column<DocumentSequence>[] = [
    { key: "name", header: "Document", cell: (sequence) => <span className="font-medium text-ink">{sequence.name}</span> },
    { key: "format", header: "Format", cell: (sequence) => <code className="text-xs">{sequence.format}</code> },
    { key: "reset", header: "Restarts", cell: (sequence) => resetLabels[sequence.reset_period] },
    { key: "next", header: "Next number", cell: (sequence) => <code className="text-xs text-ink">{sequence.next_number_preview}</code> },
    {
      key: "actions",
      header: "",
      className: "text-right",
      cell: (sequence) =>
        can(Permission.SettingsUpdate) && (
          <Button variant="ghost" size="sm" icon={<Pencil className="size-4" />} onClick={() => setEditing(sequence)} aria-label={`Edit ${sequence.name}`} />
        ),
    },
  ];

  return (
    <Card>
      <CardHeader
        title="Document numbering"
        description="Numbers are issued by the server inside the saving transaction, so they never repeat. Tokens: {PREFIX} {YYYY} {YY} {MM} {SEQ}."
      />
      <DataTable
        columns={columns}
        rows={sequences.data}
        rowKey={(sequence) => sequence.id}
        isLoading={sequences.isPending}
        error={sequences.error}
        onRetry={() => sequences.refetch()}
      />
      {editing && <SequenceDialog sequence={editing} onClose={() => setEditing(null)} />}
    </Card>
  );
}

const schema = z.object({
  prefix: z.string().max(20).regex(/^[A-Z0-9\-/]*$/, "Capital letters, digits, - and / only."),
  format: z
    .string()
    .max(100)
    .regex(/\{SEQ\}/, "The format must contain {SEQ}.")
    .regex(/^[A-Za-z0-9\-/_{}]+$/, "Use letters, digits, - / _ and tokens only."),
  padding: z.number({ error: "Enter a number." }).int().min(1).max(12),
  reset_period: z.enum(["never", "yearly", "monthly"]),
});
type Values = z.infer<typeof schema>;

function SequenceDialog({ sequence, onClose }: { sequence: DocumentSequence; onClose: () => void }) {
  const queryClient = useQueryClient();
  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: { prefix: sequence.prefix, format: sequence.format, padding: sequence.padding, reset_period: sequence.reset_period },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const response = await api.put<ApiItem<DocumentSequence>>(`/document-sequences/${sequence.id}`, values);
      toast.success(response.message ?? "Numbering updated.");
      void queryClient.invalidateQueries({ queryKey: ["document-sequences"] });
      onClose();
    } catch (error) {
      applyApiErrors(error, form.setError, ["prefix", "format", "padding", "reset_period"]);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title={`Numbering: ${sequence.name}`}
      description="Changes apply to the next number issued. Existing documents keep their numbers."
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="sequence-form" loading={isSubmitting}>Save</Button>
        </>
      }
    >
      <form id="sequence-form" onSubmit={onSubmit} noValidate className="grid gap-4 sm:grid-cols-2">
        <Field label="Prefix" error={errors.prefix?.message}>
          {(props) => <Input {...props} className="uppercase" {...form.register("prefix")} />}
        </Field>
        <Field label="Digits" error={errors.padding?.message}>
          {(props) => <Input {...props} type="number" min={1} max={12} {...form.register("padding", { valueAsNumber: true })} />}
        </Field>
        <Field label="Format" className="sm:col-span-2" hint="Example: {PREFIX}-{YYYY}-{SEQ}" error={errors.format?.message}>
          {(props) => <Input {...props} className="font-mono" {...form.register("format")} />}
        </Field>
        <Field label="Restart numbering" error={errors.reset_period?.message}>
          {(props) => (
            <Select {...props} {...form.register("reset_period")}>
              {Object.entries(resetLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </Select>
          )}
        </Field>
      </form>
    </Dialog>
  );
}
