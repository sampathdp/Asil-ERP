import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import type { ReactNode } from "react";
import { beforeAll, describe, expect, it, vi } from "vitest";
import { SalesDetailView } from "@/components/sales/sales-detail-view";
import { SalesListView } from "@/components/sales/sales-list-view";
import { showCell } from "@/components/sales/sales-reports-view";
import { AuthProvider } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";
import { availableSalesActions, salesKinds, salesStatusTone } from "@/lib/sales";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: vi.fn(), push: vi.fn(), back: vi.fn() }),
  useSearchParams: () => new URLSearchParams(),
  usePathname: () => "/sales/orders",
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
    id: "01JAAAAAAAAAAAAAAAAAAAAAAA", name: "Sales", email: "sales@example.test", phone: null, status: "active",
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
const page = (total: number) => ({ current_page: 1, per_page: 25, total, last_page: 1, from: total ? 1 : null, to: total || null });

const order = (overrides: Record<string, unknown> = {}) => ({
  id: "01JORDERAAAAAAAAAAAAAAAAAA", number: "SO-2026-000001", status: "submitted", status_label: "Pending approval",
  customer: { id: "01JCUSTOMERAAAAAAAAAAAAAA", code: "C-001", name: "Lanka Motors" },
  order_date: "2026-03-01", required_date: null, sales_channel: "wholesale", payment_terms: "credit",
  warehouse: { id: "w1", code: "MAIN", name: "Main warehouse" }, total: money("1500.0000"), subtotal: money("1500.0000"), tax_total: money("0.0000"),
  credit_check: "limit_only", revision_no: 0, created_at: "2026-03-01T00:00:00Z",
  lines: [{
    id: "L1", line_no: 1, product: { id: "p1", part_number: "BRK-100", description: "Brake pad" }, unit_code: "pcs", price_type: "wholesale_credit",
    unit_price: money("100.0000"), line_total: money("1500.0000"), quantity_requested: "15.0000", quantity_approved: "15.0000", quantity_reserved: "0.0000",
    quantity_dispatched: "0.0000", quantity_invoiced: "0.0000", quantity_returned: "0.0000",
  }],
  ...overrides,
});

describe("sales workflow actions", () => {
  const can = (...allowed: string[]) => (permission: string) => allowed.includes(permission);

  it("offers only the steps the state and permissions allow", () => {
    expect(availableSalesActions("orders", "draft", can(Permission.SalesOrdersSubmit)).map((a) => a.action)).toEqual(["submit"]);
    expect(availableSalesActions("orders", "draft", can()).length).toBe(0);
    expect(availableSalesActions("orders", "submitted", can(Permission.SalesOrdersApprove, Permission.SalesOrdersReject)).map((a) => a.action)).toEqual(["approve", "reject"]);
    expect(availableSalesActions("orders", "approved", can(Permission.SalesReservationsReserve)).map((a) => a.action)).toEqual(["reserve"]);
    expect(availableSalesActions("dispatches", "posted", can(Permission.SalesDispatchesReverse)).map((a) => a.action)).toEqual(["reverse"]);
    expect(availableSalesActions("dispatches", "reversed", can(Permission.SalesDispatchesReverse, Permission.SalesDispatchesPost)).length).toBe(0);
    expect(availableSalesActions("invoices", "issued", can(Permission.SalesInvoicesIssue)).length).toBe(0);
    expect(availableSalesActions("quotations", "accepted", can(Permission.SalesQuotationsConvert)).map((a) => a.action)).toEqual(["convert"]);
  });

  it("describes every kind and tones every state", () => {
    expect(Object.keys(salesKinds)).toEqual(["quotations", "orders", "picks", "dispatches", "invoices"]);
    expect(salesStatusTone("reversed")).toBe("danger");
    expect(salesStatusTone("pending_ar_integration")).toBe("warning");
    expect(salesStatusTone("anything_new")).toBe("neutral");
  });

  it("formats report cells without turning decimals into floats", () => {
    expect(showCell("total", "1234567.5000")).toBe("1,234,567.50");
    expect(showCell("quantity_outstanding", "4.0000")).toBe("4");
    expect(showCell("status", "partially_reserved")).toBe("Partially reserved");
    expect(showCell("is_late", true)).toBe("Yes");
    expect(showCell("customer", null)).toBe("—");
  });
});

describe("SalesListView", () => {
  it("lists orders with customer, total and status", async () => {
    mockApi([Permission.SalesOrdersView], (url) =>
      url.includes("/sales/orders") ? json(200, { success: true, data: [order()], meta: { pagination: page(1) } }) : undefined,
    );
    wrap(<SalesListView kind="orders" />);
    expect(await screen.findByText("SO-2026-000001")).toBeInTheDocument();
    expect(screen.getByText("Lanka Motors")).toBeInTheDocument();
    expect(screen.getByText("LKR 1,500.00")).toBeInTheDocument();
    expect(screen.queryByText(/New sales order/)).not.toBeInTheDocument();
  });

  it("shows the create button for orders but never for documents made from an order", async () => {
    mockApi([Permission.SalesOrdersView, Permission.SalesOrdersCreate, Permission.SalesDispatchesView, Permission.SalesDispatchesCreate], () => json(200, { success: true, data: [], meta: { pagination: page(0) } }));
    const first = wrap(<SalesListView kind="orders" />);
    expect(await screen.findByText(/New sales order/)).toBeInTheDocument();
    first.unmount();
    wrap(<SalesListView kind="dispatches" />);
    expect(await screen.findByText(/No dispatches found/)).toBeInTheDocument();
    expect(screen.queryByText(/New dispatch/)).not.toBeInTheDocument();
  });

  it("is hidden without the view permission", async () => {
    mockApi([], () => undefined);
    wrap(<SalesListView kind="invoices" />);
    await waitFor(() => expect(screen.queryByText("Sales invoices")).not.toBeInTheDocument());
  });
});

describe("SalesDetailView", () => {
  it("hides prices from a user without the price permission", async () => {
    mockApi([Permission.SalesOrdersView], (url) => {
      if (url.endsWith("/approvals")) return json(200, { success: true, data: [] });
      if (url.includes("/sales/orders/")) return json(200, { success: true, data: order({ total: null, subtotal: null, lines: [{ ...order().lines[0], unit_price: null, line_total: null }] }) });
      return undefined;
    });
    wrap(<SalesDetailView kind="orders" id="01JORDERAAAAAAAAAAAAAAAAAA" />);
    expect(await screen.findByText("BRK-100")).toBeInTheDocument();
    expect(screen.queryByText(/LKR/)).not.toBeInTheDocument();
    expect(screen.getByText(/Outstanding balance is not yet available/)).toBeInTheDocument();
  });

  it("asks for an override reason when submitting over the credit limit", async () => {
    const user = userEvent.setup();
    let submits = 0;
    const calls = mockApi([Permission.SalesOrdersView, Permission.SalesOrdersSubmit, Permission.SalesOrdersOverrideCredit], (url, init) => {
      if (url.endsWith("/submit") && init?.method === "POST") {
        submits += 1;
        return submits === 1
          ? json(422, { success: false, message: "This sale would exceed the customer's credit limit.", code: "CREDIT_LIMIT_EXCEEDED" })
          : json(200, { success: true, message: "Order submitted.", data: order() });
      }
      if (url.endsWith("/approvals")) return json(200, { success: true, data: [] });
      if (url.includes("/sales/orders/")) return json(200, { success: true, data: order({ status: "draft" }) });
      return undefined;
    });
    wrap(<SalesDetailView kind="orders" id="01JORDERAAAAAAAAAAAAAAAAAA" />);

    await user.click(await screen.findByRole("button", { name: "Submit for approval" }));
    const dialog = await screen.findByRole("dialog", { hidden: true });
    await user.type(within(dialog).getByRole("textbox", { hidden: true }), "Approved by the director");
    await user.click(within(dialog).getByRole("button", { name: "Submit for approval", hidden: true }));

    await waitFor(() => expect(calls.filter((c) => c.url.endsWith("/submit")).length).toBe(2));
    expect(calls.filter((c) => c.url.endsWith("/submit"))[1]?.body).toEqual({ credit_override_reason: "Approved by the director" });
  });

  it("links an approved order to its next documents only with the matching permissions", async () => {
    mockApi([Permission.SalesOrdersView, Permission.SalesPickingCreate, Permission.SalesInvoicesCreate], (url) => {
      if (url.endsWith("/approvals")) return json(200, { success: true, data: [] });
      if (url.includes("/sales/orders/")) return json(200, { success: true, data: order({ status: "reserved" }) });
      return undefined;
    });
    wrap(<SalesDetailView kind="orders" id="01JORDERAAAAAAAAAAAAAAAAAA" />);
    expect(await screen.findByText("Create pick list")).toBeInTheDocument();
    expect(screen.queryByText("Create dispatch")).not.toBeInTheDocument();
    expect(screen.queryByText("Create invoice")).not.toBeInTheDocument();
  });
});
