"use client";

import { FileText, Upload, X } from "lucide-react";
import { useId, useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { API_URL, api, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, FileCategory, FileRecord } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { Permission } from "@/lib/permissions";

/** Link to download a stored file through the API (authorised and logged there). */
export function DocumentLink({ file }: { file: FileRecord | null | undefined }) {
  if (!file) return <span className="text-muted">Not uploaded</span>;
  return (
    <a
      href={`${API_URL}${file.download_url}`}
      target="_blank"
      rel="noopener noreferrer"
      className="inline-flex items-center gap-1.5 text-primary hover:underline"
    >
      <FileText className="size-4" aria-hidden />
      {file.original_name}
    </a>
  );
}

interface DocumentFieldProps {
  label: string;
  category: FileCategory;
  value: FileRecord | null;
  onChange: (file: FileRecord | null) => void;
  error?: string;
}

/**
 * Uploads a document to private storage (POST /files) and hands the stored
 * record to the form, which then links it by id. PDF, JPG, PNG or WEBP.
 */
export function DocumentField({ label, category, value, onChange, error }: DocumentFieldProps) {
  const { can } = useAuth();
  const id = useId();
  const [uploading, setUploading] = useState(false);

  const upload = async (file: File) => {
    const body = new FormData();
    body.append("category", category);
    body.append("file", file);
    setUploading(true);
    try {
      const response = await api.post<ApiItem<FileRecord>>("/files", body, { idempotencyKey: newIdempotencyKey() });
      onChange(response.data);
    } catch (uploadError) {
      toast.error(errorMessage(uploadError));
    } finally {
      setUploading(false);
    }
  };

  return (
    <div className="space-y-1.5">
      <label htmlFor={id} className="block text-sm font-medium text-ink-soft">{label}</label>
      <div className="flex flex-wrap items-center gap-2 rounded-control border border-dashed border-border-strong px-3 py-2">
        {value ? (
          <>
            <span className="min-w-0 flex-1 truncate text-sm text-ink">{value.original_name}</span>
            <Button variant="ghost" size="sm" icon={<X className="size-4" />} onClick={() => onChange(null)} aria-label={`Remove ${label}`} />
          </>
        ) : (
          <span className="flex-1 text-sm text-muted">No file attached</span>
        )}
        {can(Permission.FilesUpload) && (
          <label className="inline-flex cursor-pointer items-center gap-1.5 text-sm font-medium text-primary">
            <Upload className="size-4" aria-hidden />
            {uploading ? "Uploading…" : value ? "Replace" : "Upload"}
            <input
              id={id}
              type="file"
              accept="application/pdf,image/jpeg,image/png,image/webp"
              className="sr-only"
              disabled={uploading}
              aria-invalid={Boolean(error)}
              onChange={(event) => {
                const file = event.target.files?.[0];
                event.target.value = "";
                if (file) void upload(file);
              }}
            />
          </label>
        )}
      </div>
      {error && <p className="text-xs text-danger" role="alert">{error}</p>}
    </div>
  );
}
