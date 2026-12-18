"use client";

import { useRouter } from "next/navigation";
import { useEffect } from "react";
import { ChangePasswordForm } from "@/components/account/change-password-form";
import { Button } from "@/components/ui/button";
import { Spinner } from "@/components/ui/states";
import { useAuth } from "@/lib/auth/auth-context";

/**
 * Accounts created by an administrator start with a temporary password. The
 * API blocks everything except this change (EnsurePasswordIsChanged), so the
 * UI sends the user here first.
 */
export function ForcedPasswordChange() {
  const { user, isLoading, logout } = useAuth();
  const router = useRouter();

  useEffect(() => {
    if (isLoading) return;
    if (!user) router.replace("/login");
    else if (!user.must_change_password) router.replace("/dashboard");
  }, [user, isLoading, router]);

  if (isLoading || !user || !user.must_change_password) return <Spinner />;

  return (
    <>
      <h1 className="text-xl font-semibold text-ink">Set a new password</h1>
      <p className="mt-1 mb-6 text-sm text-muted">
        Welcome, {user.name}. Your account has a temporary password. Choose your own password to continue.
      </p>
      <ChangePasswordForm submitLabel="Save and continue" onDone={() => router.replace("/dashboard")} />
      <Button
        variant="ghost"
        className="mt-3 w-full"
        onClick={async () => {
          await logout();
          router.replace("/login");
        }}
      >
        Sign out
      </Button>
    </>
  );
}
