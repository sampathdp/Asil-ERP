import type { Metadata } from "next";
import { ForgotPasswordForm } from "./forgot-password-form";

export const metadata: Metadata = { title: "Forgot password" };

export default function ForgotPasswordPage() {
  return (
    <>
      <h1 className="text-xl font-semibold text-ink">Reset your password</h1>
      <p className="mt-1 mb-6 text-sm text-muted">Enter your email and we will send you a reset link.</p>
      <ForgotPasswordForm />
    </>
  );
}
