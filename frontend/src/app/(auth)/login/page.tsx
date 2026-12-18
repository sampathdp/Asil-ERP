import type { Metadata } from "next";
import { Suspense } from "react";
import { LoginForm } from "./login-form";

export const metadata: Metadata = { title: "Sign in" };

export default function LoginPage() {
  return (
    <>
      <h1 className="text-xl font-semibold text-ink">Sign in</h1>
      <p className="mt-1 mb-6 text-sm text-muted">Use the account your administrator created for you.</p>
      <Suspense>
        <LoginForm />
      </Suspense>
    </>
  );
}
