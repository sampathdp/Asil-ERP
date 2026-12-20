"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import { FileText, Plus } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";
import { DocumentField } from "@/components/master-data/document-field";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import { documentTypeOptions } from "@/components/suppliers/supplier-status";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input, Select } from "@/components/ui/form-controls";
import { Badge, Card, CardHeader } from "@/components/ui/surface";
import { EmptyState, ErrorState, Spinner } from "@/components/ui/states";
import { API_URL, api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, ApiList, FileRecord, Supplier, SupplierDocument } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors } from "@/lib/forms";
import { Permission } from "@/lib/permissions";
import { formatDate } from "@/lib/utils";
import { useSupplierPost } from "./use-supplier-mutation";

export function SupplierDocumentsPanel({ supplier }: { supplier: Supplier }) {
  const { can } = useAuth();
  const canManage = can(Permission.SuppliersManageDocuments);
  const [adding, setAdding] = useState(false);
  const [removing, setRemoving] = useState<SupplierDocument | null>(null);
  const documents = useQuery({
    queryKey: ["suppliers", supplier.id, "documents"],
    queryFn: () => api.get<ApiList<SupplierDocument>>(`/suppliers/${supplier.id}/documents`, { query: { per_page: 100 } }),
  });
  const remove = useSupplierPost(() => setRemoving(null));

  return (
    <Card>
      <CardHeader
        title="Documents"
        description="Stored privately; downloads are authorised and logged."
        actions={canManage && <Button size="sm" icon={<Plus className="size-4" />} onClick={() => setAdding(true)}>Attach document</Button>}
      />
      {documents.isPending ? (
        <Spinner label="Loading documents" />
      ) : documents.error ? (
        <ErrorState error={documents.error} onRetry={() => documents.refetch()} />
      ) : documents.data.data.length === 0 ? (
        <EmptyState title="No documents attached" />
      ) : (
        <ul className="divide-y divide-border">
          {documents.data.data.map((document) => (
            <li key={document.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
              <div className="min-w-0">
                <p className="font-medium text-ink">
                  {document.title ?? document.document_type_label}
                  {document.is_removed && <Badge tone="neutral" className="ml-2">Removed</Badge>}
                </p>
                <p className="text-xs text-muted">
                  {document.document_type_label} · {document.file_name}
                  {document.expires_on ? ` · expires ${formatDate(document.expires_on)}` : ""}
                </p>
                {document.removal_reason && <p className="text-xs text-ink-soft">Removed: {document.removal_reason}</p>}
              </div>
              <div className="flex gap-2">
                {!document.is_removed && (
                  <a
                    href={`${API_URL}${document.download_url}`}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="inline-flex items-center gap-1.5 text-sm text-primary hover:underline"
                  >
                    <FileText className="size-4" aria-hidden /> Download
                  </a>
                )}
                {canManage && !document.is_removed && (
                  <Button size="sm" variant="ghost" onClick={() => setRemoving(document)}>Remove</Button>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
      {adding && <AttachDialog supplierId={supplier.id} onClose={() => setAdding(false)} />}
      {removing && (
        <ReasonDialog
          title={`Remove ${removing.title ?? removing.document_type_label}`}
          description="The file is kept for audit; it is no longer shown as a current document."
          confirmLabel="Remove document"
          loading={remove.isPending}
          onConfirm={(reason) => remove.mutate({ path: `/suppliers/${supplier.id}/documents/${removing.id}/remove`, body: { reason } })}
          onClose={() => setRemoving(null)}
        />
      )}
    </Card>
  );
}

function AttachDialog({ supplierId, onClose }: { supplierId: string; onClose: () => void }) {
  const queryClient = useQueryClient();
  const [file, setFile] = useState<FileRecord | null>(null);
  const [type, setType] = useState("business_registration");
  const [title, setTitle] = useState("");
  const [expiresOn, setExpiresOn] = useState("");
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [key] = useState(newIdempotencyKey);

  const submit = async () => {
    if (!file) {
      setErrors({ file_id: "Upload a file first." });
      return;
    }
    setBusy(true);
    try {
      const response = await api.post<ApiItem<SupplierDocument>>(
        `/suppliers/${supplierId}/documents`,
        { file_id: file.id, document_type: type, title: title.trim() || null, expires_on: expiresOn || null },
        { idempotencyKey: key },
      );
      toast.success(response.message ?? "Document attached.");
      void queryClient.invalidateQueries({ queryKey: ["suppliers"] });
      onClose();
    } catch (error) {
      const fieldErrors = (error as { errors?: Record<string, string[]> }).errors ?? {};
      setErrors(Object.fromEntries(Object.entries(fieldErrors).map(([field, messages]) => [field, messages[0] ?? ""])));
      applyApiErrors(error, () => undefined, []);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title="Attach document"
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button onClick={submit} loading={busy}>Attach</Button>
        </>
      }
    >
      <div className="space-y-4">
        <DocumentField label="File" category="supplier_document" value={file} onChange={setFile} error={errors.file_id} />
        <Field label="Document type" required error={errors.document_type}>
          {(props) => (
            <Select {...props} value={type} onChange={(event) => setType(event.target.value)}>
              {documentTypeOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
            </Select>
          )}
        </Field>
        <Field label="Title" error={errors.title}>{(props) => <Input {...props} value={title} onChange={(event) => setTitle(event.target.value)} />}</Field>
        <Field label="Expires on" error={errors.expires_on}>
          {(props) => <Input {...props} type="date" value={expiresOn} onChange={(event) => setExpiresOn(event.target.value)} />}
        </Field>
      </div>
    </Dialog>
  );
}
