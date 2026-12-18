import { AlertTriangle, Inbox, Loader2, ShieldOff } from "lucide-react";
import type { ReactNode } from "react";
import { isApiError } from "@/lib/api/client";
import { cn } from "@/lib/utils";
import { Button } from "./button";

export function Spinner({ label = "Loading", className }: { label?: string; className?: string }) {
  return (
    <div role="status" className={cn("flex items-center justify-center gap-2 py-10 text-sm text-muted", className)}>
      <Loader2 className="size-5 animate-spin" aria-hidden />
      <span>{label}…</span>
    </div>
  );
}

export function Skeleton({ className }: { className?: string }) {
  return <div className={cn("animate-pulse rounded-md bg-border/70", className)} aria-hidden />;
}

export function EmptyState({ title, description, action }: { title: string; description?: string; action?: ReactNode }) {
  return (
    <div className="flex flex-col items-center justify-center px-6 py-14 text-center">
      <div className="mb-3 rounded-full bg-surface-muted p-3 text-muted">
        <Inbox className="size-6" aria-hidden />
      </div>
      <p className="font-medium text-ink">{title}</p>
      {description && <p className="mt-1 max-w-sm text-sm text-muted">{description}</p>}
      {action && <div className="mt-4">{action}</div>}
    </div>
  );
}

export function ErrorState({ error, onRetry }: { error: unknown; onRetry?: () => void }) {
  const message = isApiError(error) ? error.message : "Something went wrong.";
  const reference = isApiError(error) ? error.correlationId : null;

  return (
    <div role="alert" className="flex flex-col items-center justify-center px-6 py-14 text-center">
      <div className="mb-3 rounded-full bg-danger-soft p-3 text-danger">
        <AlertTriangle className="size-6" aria-hidden />
      </div>
      <p className="font-medium text-ink">{message}</p>
      {reference && <p className="mt-1 font-mono text-xs text-muted">Reference: {reference}</p>}
      {onRetry && (
        <Button variant="secondary" size="sm" className="mt-4" onClick={onRetry}>
          Try again
        </Button>
      )}
    </div>
  );
}

export function ForbiddenState() {
  return (
    <div className="flex flex-col items-center justify-center px-6 py-20 text-center">
      <div className="mb-3 rounded-full bg-warning-soft p-3 text-warning">
        <ShieldOff className="size-6" aria-hidden />
      </div>
      <p className="font-medium text-ink">You do not have access to this page.</p>
      <p className="mt-1 text-sm text-muted">Ask an administrator if you need this permission.</p>
    </div>
  );
}
