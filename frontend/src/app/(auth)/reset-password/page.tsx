import type { Metadata } from "next";
import { Suspense } from "react";
import { ResetPasswordForm } from "./reset-password-form";

export const metadata: Metadata = { title: "Choose a new password" };

export default function ResetPasswordPage() {
  return (
    <>
      <h1 className="text-xl font-semibold text-ink">Choose a new password</h1>
      <p className="mt-1 mb-6 text-sm text-muted">All your other sessions will be signed out.</p>
      <Suspense>
        <ResetPasswordForm />
      </Suspense>
    </>
  );
}
