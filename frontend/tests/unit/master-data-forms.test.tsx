import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import type { ReactNode } from "react";
import { beforeAll, describe, expect, it, vi } from "vitest";
import { CreditTermsDialog } from "@/app/(app)/customers/customer-dialogs";
import { ProductFormDialog } from "@/app/(app)/products/product-form-dialog";
import { ReasonDialog } from "@/components/master-data/reason-dialog";
import type { Customer } from "@/lib/api/types";
import { AuthProvider } from "@/lib/auth/auth-context";

const push = vi.fn();
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: vi.fn(), push }),
  useSearchParams: () => new URLSearchParams(),
  usePathname: () => "/",
}));

beforeAll(() => {
  // jsdom may not implement modal dialogs.
  HTMLDialogElement.prototype.showModal ??= function showModal(this: HTMLDialogElement) {
    this.setAttribute("open", "");
  };
  HTMLDialogElement.prototype.close ??= function close(this: HTMLDialogElement) {
    this.removeAttribute("open");
  };
});

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });
}

function wrap(children: ReactNode, withAuth = false) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}>{withAuth ? <AuthProvider>{children}</AuthProvider> : children}</QueryClientProvider>);
}

/** Fetch mock that answers the CSRF cookie call and records JSON bodies of mutations. */
function mockApi(handler: (url: string, init: RequestInit | undefined) => Response) {
  const calls: { url: string; method: string; body: unknown }[] = [];
  vi.spyOn(globalThis, "fetch").mockImplementation(async (input, init) => {
    const url = String(input);
    if (url.endsWith("/sanctum/csrf-cookie")) {
      document.cookie = "XSRF-TOKEN=t; path=/";
      return new Response(null, { status: 204 });
    }
    calls.push({ url, method: init?.method ?? "GET", body: init?.body ? JSON.parse(String(init.body)) : undefined });
    return handler(url, init);
  });
  return calls;
}

describe("ReasonDialog", () => {
  it("requires at least three characters and passes the trimmed reason", async () => {
    const onConfirm = vi.fn();
    wrap(<ReasonDialog title="Reject customer" confirmLabel="Reject" onConfirm={onConfirm} onClose={vi.fn()} />);

    await userEvent.click(screen.getByRole("button", { name: "Reject" }));
    expect(await screen.findByText("Enter a reason (at least 3 characters).")).toBeInTheDocument();
    expect(onConfirm).not.toHaveBeenCalled();

    await userEvent.type(screen.getByLabelText(/Reason/), "  Missing BR copy  ");
    await userEvent.click(screen.getByRole("button", { name: "Reject" }));
    expect(onConfirm).toHaveBeenCalledWith("Missing BR copy");
  });
});

const customer = {
  id: "01JCCCCCCCCCCCCCCCCCCCCCCC",
  code: "SHP-00001",
  shop_name: "Lanka Auto Parts",
  owner_name: "K. Perera",
  credit_limit: { amount: "100000.0000", currency: "LKR" },
  credit_period_days: 30,
} as Customer;

describe("CreditTermsDialog", () => {
  it("sends the limit as a decimal string with the reason", async () => {
    const calls = mockApi(() => json(200, { success: true, message: "Credit terms updated.", data: customer }));
    const onClose = vi.fn();
    wrap(<CreditTermsDialog customer={customer} onClose={onClose} />);

    expect(screen.getByLabelText(/Credit limit/)).toHaveValue("100000.00");
    await userEvent.clear(screen.getByLabelText(/Credit limit/));
    await userEvent.type(screen.getByLabelText(/Credit limit/), "250000.50");
    await userEvent.type(screen.getByLabelText(/Reason/), "Annual review");
    await userEvent.click(screen.getByRole("button", { name: "Save credit terms" }));

    await waitFor(() => expect(onClose).toHaveBeenCalled());
    const put = calls.find((call) => call.method === "PUT");
    expect(put?.url).toContain("/customers/01JCCCCCCCCCCCCCCCCCCCCCCC/credit-terms");
    expect(put?.body).toEqual({ credit_limit: "250000.50", credit_period_days: 30, reason: "Annual review" });
  });

  it("refuses a change without a reason", async () => {
    const calls = mockApi(() => json(200, { success: true, data: customer }));
    wrap(<CreditTermsDialog customer={customer} onClose={vi.fn()} />);

    await userEvent.click(screen.getByRole("button", { name: "Save credit terms" }));

    expect(await screen.findByText("Enter a reason (at least 3 characters).")).toBeInTheDocument();
    expect(calls.some((call) => call.method === "PUT")).toBe(false);
  });
});

const me = {
  id: "01JAAAAAAAAAAAAAAAAAAAAAAA",
  name: "Catalogue Manager",
  email: "catalogue@example.test",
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
  permissions: ["products.view", "products.create"],
  organization: { id: "01JBBBBBBBBBBBBBBBBBBBBBBB", name: "Auto Diag", base_currency: "LKR", timezone: "Asia/Colombo" },
};

describe("ProductFormDialog", () => {
  it("shows the API duplicate part number message on the field", async () => {
    mockApi((url, init) => {
      if (url.endsWith("/auth/me")) return json(200, { success: true, data: me });
      if (url.includes("/units-of-measure")) {
        return json(200, { success: true, data: [{ id: "01JUUUUUUUUUUUUUUUUUUUUUUU", code: "PCS", name: "Pieces", allows_decimal: false, is_active: true }] });
      }
      if (url.includes("/product-categories")) return json(200, { success: true, data: [], meta: {} });
      if (init?.method === "POST" && url.endsWith("/products")) {
        return json(422, {
          success: false,
          message: "The given data was invalid.",
          code: "VALIDATION_FAILED",
          errors: { part_number: ["Part number ABC-123 already exists (normalised as ABC123)."] },
        });
      }
      return json(404, { success: false, message: "Not found", code: "NOT_FOUND" });
    });
    wrap(<ProductFormDialog product={null} onClose={vi.fn()} />, true);

    await screen.findByRole("option", { name: "Pieces (PCS)" });
    await userEvent.type(screen.getByLabelText(/Part number/), "abc 123");
    await userEvent.type(screen.getByLabelText(/^Description/), "Brake pad set");
    await userEvent.selectOptions(screen.getByLabelText(/Unit of measure/), "01JUUUUUUUUUUUUUUUUUUUUUUU");
    await userEvent.click(screen.getByRole("button", { name: "Create product" }));

    expect(await screen.findByText(/already exists/)).toBeInTheDocument();
    expect(push).not.toHaveBeenCalled();
  });
});
