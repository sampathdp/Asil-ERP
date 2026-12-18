import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { LoginForm } from "@/app/(auth)/login/login-form";
import { AuthProvider } from "@/lib/auth/auth-context";

const replace = vi.fn();
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace, push: vi.fn() }),
  useSearchParams: () => new URLSearchParams("next=/users"),
}));

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });
}

const currentUser = {
  id: "01JAAAAAAAAAAAAAAAAAAAAAAA",
  name: "Admin User",
  email: "admin@example.test",
  phone: null,
  status: "active",
  must_change_password: false,
  branch: null,
  roles: [],
  last_login_at: null,
  deactivated_at: null,
  created_at: "2026-01-01T00:00:00Z",
  updated_at: "2026-01-01T00:00:00Z",
  is_super_admin: false,
  permissions: ["dashboard.view"],
  organization: { id: "01JBBBBBBBBBBBBBBBBBBBBBBB", name: "Auto Diag", base_currency: "LKR", timezone: "Asia/Colombo" },
};

function renderForm() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <AuthProvider>
        <LoginForm />
      </AuthProvider>
    </QueryClientProvider>,
  );
}

describe("LoginForm", () => {
  beforeEach(() => replace.mockReset());

  it("validates before calling the API", async () => {
    const fetchMock = vi.spyOn(globalThis, "fetch").mockResolvedValue(json(401, { success: false, message: "Unauthenticated.", code: "UNAUTHENTICATED" }));
    renderForm();

    await userEvent.click(screen.getByRole("button", { name: "Sign in" }));

    expect(await screen.findByText("Enter a valid email address.")).toBeInTheDocument();
    expect(screen.getByText("Enter your password.")).toBeInTheDocument();
    expect(fetchMock.mock.calls.some(([url]) => String(url).endsWith("/auth/login"))).toBe(false);
  });

  it("shows the API message on failed sign-in and clears the password", async () => {
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      const url = String(input);
      if (url.endsWith("/auth/me")) return json(401, { success: false, message: "Unauthenticated.", code: "UNAUTHENTICATED" });
      if (url.endsWith("/sanctum/csrf-cookie")) return new Response(null, { status: 204 });
      return json(422, {
        success: false,
        message: "The given data was invalid.",
        code: "VALIDATION_FAILED",
        errors: { email: ["These credentials do not match our records."] },
      });
    });
    renderForm();

    await userEvent.type(screen.getByLabelText("Email"), "admin@example.test");
    await userEvent.type(screen.getByLabelText("Password"), "wrong-password");
    await userEvent.click(screen.getByRole("button", { name: "Sign in" }));

    expect(await screen.findByRole("alert")).toHaveTextContent("These credentials do not match our records.");
    expect(screen.getByLabelText("Password")).toHaveValue("");
    expect(replace).not.toHaveBeenCalled();
  });

  it("redirects to the requested page after signing in", async () => {
    vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
      const url = String(input);
      if (url.endsWith("/auth/me")) return json(401, { success: false, message: "Unauthenticated.", code: "UNAUTHENTICATED" });
      if (url.endsWith("/sanctum/csrf-cookie")) return new Response(null, { status: 204 });
      return json(200, { success: true, message: "Signed in.", data: currentUser });
    });
    renderForm();

    await userEvent.type(screen.getByLabelText("Email"), "admin@example.test");
    await userEvent.type(screen.getByLabelText("Password"), "Correct-Password-1");
    await userEvent.click(screen.getByRole("button", { name: "Sign in" }));

    await waitFor(() => expect(replace).toHaveBeenCalledWith("/users"));
  });
});
