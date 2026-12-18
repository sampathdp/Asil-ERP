import { Suspense, type ReactNode } from "react";
import { AppShell } from "@/components/layout/app-shell";
import { Spinner } from "@/components/ui/states";

/**
 * AppShell reads the pathname. On routes with a dynamic segment (e.g.
 * /customers/[id]) the pathname is unknown at prerender time, so cacheComponents
 * needs a Suspense boundary; its fallback matches the shell's own loading state.
 */
export default function AppLayout({ children }: { children: ReactNode }) {
  return (
    <Suspense
      fallback={
        <div className="flex min-h-screen items-center justify-center">
          <Spinner label="Loading your workspace" />
        </div>
      }
    >
      <AppShell>{children}</AppShell>
    </Suspense>
  );
}
