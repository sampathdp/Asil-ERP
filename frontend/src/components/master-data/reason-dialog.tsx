"use client";

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field } from "@/components/ui/form-controls";

interface ReasonDialogProps {
  title: string;
  description?: string;
  confirmLabel: string;
  tone?: "primary" | "danger";
  loading?: boolean;
  onConfirm: (reason: string) => void;
  onClose: () => void;
}

/** Asks for the reason a change is made; the reason is stored and audited by the API. */
export function ReasonDialog({ title, description, confirmLabel, tone = "danger", loading, onConfirm, onClose }: ReasonDialogProps) {
  const [reason, setReason] = useState("");
  const [error, setError] = useState<string | undefined>();

  const submit = () => {
    const trimmed = reason.trim();
    if (trimmed.length < 3) {
      setError("Enter a reason (at least 3 characters).");
      return;
    }
    onConfirm(trimmed);
  };

  return (
    <Dialog
      open
      onClose={onClose}
      title={title}
      description={description}
      footer={
        <>
          <Button variant="secondary" onClick={onClose} disabled={loading}>Cancel</Button>
          <Button variant={tone} onClick={submit} loading={loading}>{confirmLabel}</Button>
        </>
      }
    >
      <Field label="Reason" required error={error}>
        {(props) => (
          <textarea
            {...props}
            rows={3}
            maxLength={500}
            value={reason}
            onChange={(event) => {
              setReason(event.target.value);
              setError(undefined);
            }}
            className="block w-full rounded-control border border-border-strong bg-surface px-3 py-2 text-sm text-ink shadow-xs focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none aria-invalid:border-danger"
          />
        )}
      </Field>
    </Dialog>
  );
}
