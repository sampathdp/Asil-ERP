"use client";

import type { ReactNode } from "react";
import { ForbiddenState } from "@/components/ui/states";
import { useAuth } from "@/lib/auth/auth-context";

/**
 * Hides a page the user cannot use. A UX convenience only - the API refuses
 * the underlying requests regardless.
 */
export function RequirePermission({ anyOf, children }: { anyOf: readonly string[]; children: ReactNode }) {
  const { canAny } = useAuth();
  return canAny(anyOf) ? <>{children}</> : <ForbiddenState />;
}
