import { Wrench } from "lucide-react";
import type { ReactNode } from "react";

export default function AuthLayout({ children }: { children: ReactNode }) {
  return (
    <main className="flex min-h-screen items-center justify-center px-4 py-12">
      <div className="w-full max-w-md">
        <div className="mb-8 flex flex-col items-center text-center">
          <span className="mb-3 flex size-11 items-center justify-center rounded-xl bg-sidebar text-white">
            <Wrench className="size-5" aria-hidden />
          </span>
          <p className="text-lg font-semibold text-ink">Auto Diag Solution</p>
          <p className="text-sm text-muted">Spare parts distribution ERP</p>
        </div>
        <div className="rounded-card border border-border bg-surface p-6 shadow-sm sm:p-8">{children}</div>
        <p className="mt-6 text-center text-xs text-muted">Authorised users only. Activity is logged.</p>
      </div>
    </main>
  );
}
