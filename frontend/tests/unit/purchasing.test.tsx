import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import type { ReactNode } from "react";
import { beforeAll, describe, expect, it, vi } from "vitest";
import { PurchasingDetailView } from "@/components/purchasing/purchasing-detail-view";
import { PurchasingListView } from "@/components/purchasing/purchasing-list-view";
import { AuthProvider } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";
import { availableActions, fromUnits, isDecimal, lineAmounts, sumAmounts, toUnits } from "@/lib/purchasing";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: vi.fn(), push: vi.fn(), back: vi.fn() }),
  useSearchParams: () => new URLSearchParams(),
  usePathname: () => "/purchasing/invoices",
}));

beforeAll(() => {
  HTMLDialogElement.prototype.showModal ??= function showModal(this: HTMLDialogElement) {
    this.setAttribute("open", "");
  };
  HTMLDialogElement.prototype.close ??= function close(this: HTMLDialogElement) {
    this.removeAttribute("open");
  };
});

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });

function me(permissions: string[]) {
  return {
    id: "01JAAAAAAAAAAAAAAAAAAAAAAA", name: "Buyer", email: "buyer@example.test", phone: null, status: "active",
    must_change_password: false, branch: null, roles: [], last_login_at: null, deactivated_at: null,
    created_at: "2026-01-01T00:00:00Z", updated_at: "2026-01-01T00:00:00Z", is_super_admin: false, permissions,
    organization: { id: "01JBBBBBBBBBBBBBBBBBBBBBBB", name: "Auto Diag", base_currency: "LKR", timezone: "Asia/Colombo" },
  };
}

function mockApi(permissions: string[], handler: (url: string, init?: RequestInit) => Response | undefined) {
  const calls: { url: string; method: string; body: unknown }[] = [];
  vi.spyOn(globalThis, "fetch").mockImplementation(async (input, init) => {
    const url = String(input);
    if (url.endsWith("/sanctum/csrf-cookie")) {
      document.cookie = "XSRF-TOKEN=t; path=/";
      return new Response(null, { status: 204 });
    }
    if (url.endsWith("/auth/me")) return json(200, { success: true, data: me(permissions) });
    calls.push({ url, method: init?.method ?? "GET", body: init?.body ? JSON.parse(String(init.body)) : undefined });
    return handler(url, init) ?? json(404, { success: false, message: "Not found", code: "NOT_FOUND" });
  });
  return calls;
}

function wrap(children: ReactNode) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <AuthProvider>{children}</AuthProvider>
    </QueryClientProvider>,
  );
}

const money = (amount: string) => ({ amount, currency: "LKR" });

const invoice = (overrides: Record<string, unknown> = {}) => ({
  id: "01JINVOICEAAAAAAAAAAAAAAAA", internal_reference: "SPI-2026-000001", invoice_number: "INV-77", status: "pending_approval",
  status_label: "Pending approval", match_status: "matched_with_variance", supplier: { id: "01JSUPPLIERAAAAAAAAAAAAAA", name: "Shenzhen Parts" },
  invoice_date: "2026-03-01", due_date: "2026-03-31", total: money("1000.0000"), amount_settled: money("0.0000"), outstanding: money("1000.0000"),
  is_overdue: false, lines: [], matches: [{ id: "m1", code: "PRICE_VARIANCE", message: "Unit price differs", expected: "10.0000", actual: "12.0000" }],
  ...overrides,
});

describe("decimal helpers", () => {
  it("never loses precision", () => {
    expect(toUnits("0.1") + toUnits("0.2")).toBe(toUnits("0.3"));
    expect(fromUnits(toUnits("123456789012345.1234"))).toBe("123456789012345.1234");
    expect(sumAmounts(["0.1", "0.2", "10"])).toBe("10.3000");
    expect(isDecimal("12.34567")).toBe(false);
    expect(isDecimal("-1")).toBe(false);
  });

  it("calculates a line the way the API does", () => {
    expect(lineAmounts({ quantity: "3", unit_price: "10.00", discount_amount: "5", tax_rate: "10" })).toEqual({ subtotal: "25.0000", tax: "2.5000", total: "27.5000" });
    expect(lineAmounts({ quantity: "", unit_price: "" }).total).toBe("0.0000");
  });
});

describe("availableActions", () => {
  const can = (...allowed: string[]) => (permission: string) => allowed.includes(permission);

  it("offers only the steps the state and permissions allow", () => {
    expect(availableActions("orders", { status: "draft" }, can(Permission.PurchaseOrdersSubmit)).map((a) => a.action)).toEqual(["submit"]);
    expect(availableActions("orders", { status: "draft" }, can()).length).toBe(0);
    expect(availableActions("receipts", { status: "approved" }, can(Permission.GoodsReceiptsPost)).map((a) => a.action)).toEqual(["post"]);
    expect(availableActions("invoices", { status: "posted" }, can(Permission.SupplierInvoicesReverse)).map((a) => a.action)).toEqual(["reverse"]);
  });

  it("treats cheques as a lifecycle of their own", () => {
    const all = can(Permission.SupplierPaymentsPost, Permission.SupplierPaymentsApprove, Permission.SupplierPaymentsCreate, Permission.SupplierPaymentsReverse);
    const cheque = { status: "approved", method: "cheque", cheque_status: "pending" };
    const names = availableActions("payments", cheque, all).map((a) => a.action);
    expect(names).toContain("cheque/deposit");
    expect(names).not.toContain("post");
    expect(availableActions("payments", { status: "approved", method: "cash", cheque_status: null }, all).map((a) => a.action)).toContain("post");
  });
});

describe("PurchasingListView", () => {
  it("lists documents with status and outstanding amounts", async () => {
    mockApi([Permission.SupplierInvoicesView], (url) =>
      url.includes("/purchasing/supplier-invoices")
        ? json(200, { success: true, data: [invoice()], meta: { pagination: { current_page: 1, per_page: 25, total: 1, last_page: 1, from: 1, to: 1 } } })
        : undefined,
    );
    wrap(<PurchasingListView kind="invoices" />);
    expect(await screen.findByText("SPI-2026-000001")).toBeInTheDocument();
    expect(screen.getByText("Shenzhen Parts")).toBeInTheDocument();
    expect(screen.getAllByText("LKR 1,000.00").length).toBeGreaterThan(0);
    expect(screen.queryByText(/New supplier invoice/)).not.toBeInTheDocument();
  });

  it("shows the create button only with the create permission", async () => {
    mockApi([Permission.SupplierInvoicesView, Permission.SupplierInvoicesCreate], () => json(200, { success: true, data: [], meta: { pagination: { current_page: 1, per_page: 25, total: 0, last_page: 1, from: null, to: null } } }));
    wrap(<PurchasingListView kind="invoices" />);
    expect(await screen.findByText(/New supplier invoice/)).toBeInTheDocument();
  });

  it("is hidden without the view permission", async () => {
    mockApi([], () => undefined);
    wrap(<PurchasingListView kind="orders" />);
    await waitFor(() => expect(screen.queryByText("Purchase orders")).not.toBeInTheDocument());
  });
});

describe("PurchasingDetailView", () => {
  it("shows variances and asks for an exception reason when approving with them", async () => {
    const user = userEvent.setup();
    let approvals = 0;
    const calls = mockApi([Permission.SupplierInvoicesView, Permission.SupplierInvoicesApprove], (url, init) => {
      if (url.endsWith("/approve") && init?.method === "POST") {
        approvals += 1;
        return approvals === 1
          ? json(422, { success: false, message: "Give a reason for accepting the variances.", code: "VALIDATION_FAILED", errors: { exception_reason: ["Required"] } })
          : json(200, { success: true, message: "Supplier invoice approved.", data: invoice({ status: "approved" }) });
      }
      if (url.endsWith("/approvals")) return json(200, { success: true, data: [] });
      if (url.includes("/purchasing/supplier-invoices/")) return json(200, { success: true, data: invoice() });
      return undefined;
    });
    wrap(<PurchasingDetailView kind="invoices" id="01JINVOICEAAAAAAAAAAAAAAAA" />);

    expect(await screen.findByText(/Unit price differs/)).toBeInTheDocument();
    await user.click(await screen.findByRole("button", { name: "Approve" }));
    const dialog = await screen.findByRole("dialog", { hidden: true });
    await user.type(within(dialog).getByRole("textbox", { hidden: true }), "Agreed by phone");
    await user.click(within(dialog).getByRole("button", { name: "Approve", hidden: true }));

    await waitFor(() => expect(calls.filter((c) => c.url.endsWith("/approve")).length).toBe(2));
    expect(calls.filter((c) => c.url.endsWith("/approve"))[1]?.body).toEqual({ exception_reason: "Agreed by phone" });
  });
});

