import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import type { ReactNode } from "react";
import { beforeAll, describe, expect, it, vi } from "vitest";
import { CreditNoteCreateView } from "@/components/customer-returns/credit-note-create-view";
import { ReturnDetailView } from "@/components/customer-returns/return-detail-view";
import { unassigned } from "@/components/customer-returns/return-stock-dialogs";
import { ReturnsListView } from "@/components/customer-returns/returns-list-view";
import { AuthProvider } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";
import { availableReturnsActions, returnsKinds, returnsStatusTone } from "@/lib/customer-returns";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: vi.fn(), push: vi.fn(), back: vi.fn() }),
  useSearchParams: () => new URLSearchParams("return=01JRETURNAAAAAAAAAAAAAAAAA"),
  usePathname: () => "/customer-returns/returns",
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

const line = (overrides: Record<string, unknown> = {}) => ({
  id: "RL1", line_no: 1, invoice_line_id: "IL1", product: { id: "p1", part_number: "BRK-100", description: "Brake pad" }, unit_code: "pcs",
  reason: { id: "r1", code: "DEFECTIVE", name: "Defective" }, quantity_requested: "4.0000", quantity_received: "4.0000", quantity_rejected: "0.0000",
  quantity_credited: "0.0000", unit_price: money("100.0000"), unit_cost: money("50.0000"), condition_notes: null, inspection_notes: null,
  warranty_claim: false, supplier_return_reference: null, dispositions: [], ...overrides,
});

const ret = (overrides: Record<string, unknown> = {}) => ({
  id: "01JRETURNAAAAAAAAAAAAAAAAA", number: "RET-2026-000001", status: "received", status_label: "Received, awaiting inspection",
  customer: { code: "C-001", name: "Lanka Motors" }, invoice: { id: "INV1", number: "INV-2026-000001" }, warehouse: { id: "W1", code: "MAIN", name: "Main warehouse" },
  return_date: "2026-03-05", notes: null, status_reason: null, received_at: null, inspected_at: null, completed_at: null, line_count: 1,
  created_at: "2026-03-05T00:00:00Z", lines: [line()], ...overrides,
});

const locations = [
  { id: "LOC1", code: "QUAR", name: "Quarantine", type: "bin", type_label: "Bin", parent_id: null, is_active: true, is_saleable: false },
  { id: "LOC2", code: "A-01", name: "Rack A", type: "rack", type_label: "Rack", parent_id: null, is_active: true, is_saleable: true },
];

describe("return workflow actions", () => {
  const can = (...allowed: string[]) => (permission: string) => allowed.includes(permission);

  it("offers only the steps the state and permissions allow", () => {
    expect(availableReturnsActions("returns", "draft", can(Permission.CustomerReturnsSubmit)).map((a) => a.action)).toEqual(["submit"]);
    expect(availableReturnsActions("returns", "draft", can()).length).toBe(0);
    expect(availableReturnsActions("returns", "submitted", can(Permission.CustomerReturnsApprove, Permission.CustomerReturnsReject)).map((a) => a.action)).toEqual(["approve", "reject"]);
    expect(availableReturnsActions("returns", "inspected", can(Permission.CustomerReturnsDispose)).map((a) => a.action)).toEqual(["dispose"]);
    expect(availableReturnsActions("returns", "completed", can(Permission.CustomerReturnsDispose, Permission.CustomerReturnsCancel)).length).toBe(0);
    expect(availableReturnsActions("credit-notes", "draft", can(Permission.CustomerCreditNotesIssue)).map((a) => a.action)).toEqual(["issue"]);
    expect(availableReturnsActions("credit-notes", "issued", can(Permission.CustomerCreditNotesIssue)).length).toBe(0);
  });

  it("describes both kinds and tones every state", () => {
    expect(Object.keys(returnsKinds)).toEqual(["returns", "credit-notes"]);
    expect(returnsStatusTone("completed")).toBe("success");
    expect(returnsStatusTone("pending_ar_integration")).toBe("warning");
    expect(returnsStatusTone("anything_new")).toBe("neutral");
  });

  it("counts what is left to disposition in exact units", () => {
    const rows = (...quantities: string[]) => quantities.map((quantity) => ({ disposition: "restock" as const, quantity, location_id: "" }));
    expect(unassigned("4.0000", { rejected: "1", rows: rows("2") })).toBe(BigInt(10000));
    expect(unassigned("4.0000", { rejected: "1", rows: rows("2", "1") })).toBe(BigInt(0));
    expect(unassigned("4.0000", { rejected: "0", rows: rows("4.5") })).toBe(BigInt(-5000));
  });
});

describe("ReturnsListView", () => {
  it("lists returns with customer, invoice and status", async () => {
    mockApi([Permission.CustomerReturnsView], (url) => (url.includes("/customer-returns") ? json(200, { success: true, data: [ret()], meta: { pagination: page(1) } }) : undefined));
    wrap(<ReturnsListView kind="returns" />);
    expect(await screen.findByText("RET-2026-000001")).toBeInTheDocument();
    expect(screen.getByText("Lanka Motors")).toBeInTheDocument();
    expect(screen.getByText("INV-2026-000001")).toBeInTheDocument();
    expect(screen.queryByText(/New customer return/)).not.toBeInTheDocument();
  });

  it("is hidden without the view permission", async () => {
    mockApi([], () => undefined);
    wrap(<ReturnsListView kind="credit-notes" />);
    await waitFor(() => expect(screen.queryByText("Credit notes")).not.toBeInTheDocument());
  });
});

describe("ReturnDetailView", () => {
  const detail = (permissions: string[], doc: unknown, extra?: (url: string) => Response | undefined) =>
    mockApi(permissions, (url) => {
      if (url.endsWith("/approvals")) return json(200, { success: true, data: [] });
      if (url.includes("/warehouses/")) return json(200, { success: true, data: locations });
      return extra?.(url) ?? (url.includes("/customer-returns/") ? json(200, { success: true, data: doc }) : undefined);
    });

  it("shows costs only when the API sends them", async () => {
    detail([Permission.CustomerReturnsView], ret({ lines: [line({ unit_cost: null })] }));
    wrap(<ReturnDetailView kind="returns" id="01JRETURNAAAAAAAAAAAAAAAAA" />);
    expect(await screen.findByText("BRK-100")).toBeInTheDocument();
    expect(screen.queryByText(/LKR/)).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Inspect goods" })).not.toBeInTheDocument();
  });

  it("will not save an inspection until every accepted unit has a disposition and a holding location", async () => {
    const user = userEvent.setup();
    const calls = detail([Permission.CustomerReturnsView, Permission.CustomerReturnsInspect], ret());
    wrap(<ReturnDetailView kind="returns" id="01JRETURNAAAAAAAAAAAAAAAAA" />);

    await user.click(await screen.findByRole("button", { name: "Inspect goods" }));
    const dialog = await screen.findByRole("dialog", { hidden: true });
    const save = within(dialog).getByRole("button", { name: "Save inspection", hidden: true });
    expect(save).toBeEnabled(); // default: all 4 restocked

    const quantity = within(dialog).getAllByRole("textbox", { hidden: true }).find((el) => (el as HTMLInputElement).value === "4.0000") as HTMLInputElement;
    await user.clear(quantity);
    await user.type(quantity, "2");
    expect(save).toBeDisabled();
    expect(within(dialog).getByText(/2.0000 still to assign|2 still to assign/)).toBeInTheDocument();

    await user.click(within(dialog).getByRole("button", { name: "Add disposition", hidden: true }));
    const selects = within(dialog).getAllByRole("combobox", { hidden: true });
    await user.selectOptions(selects[2]!, "damaged");
    await user.type(within(dialog).getAllByLabelText("Quantity", { selector: "input" }).at(-1)!, "2");
    expect(save).toBeDisabled(); // damaged needs a non-saleable location
    await waitFor(() => expect(within(dialog).getAllByRole("option", { hidden: true }).some((o) => o.textContent?.includes("QUAR"))).toBe(true));
    expect(within(dialog).queryByRole("option", { name: /A-01/, hidden: true })).not.toBeInTheDocument();
    await user.selectOptions(within(dialog).getAllByRole("combobox", { hidden: true })[3]!, "LOC1");
    expect(save).toBeEnabled();

    await user.click(save);
    await waitFor(() => expect(calls.some((c) => c.url.endsWith("/inspect"))).toBe(true));
    const body = calls.find((c) => c.url.endsWith("/inspect"))?.body as { lines: { dispositions: { disposition: string; location_id: string | null }[] }[] };
    expect(body.lines[0]?.dispositions).toEqual([
      { disposition: "restock", quantity: "2", location_id: null },
      { disposition: "damaged", quantity: "2", location_id: "LOC1" },
    ]);
  });

  it("offers a credit note only for a completed return and only with the permission", async () => {
    detail([Permission.CustomerReturnsView, Permission.CustomerCreditNotesCreate], ret({ status: "completed" }));
    wrap(<ReturnDetailView kind="returns" id="01JRETURNAAAAAAAAAAAAAAAAA" />);
    expect(await screen.findByText("Create credit note")).toBeInTheDocument();
  });
});

describe("CreditNoteCreateView", () => {
  it("caps the quantity at what was accepted and not yet credited", async () => {
    const user = userEvent.setup();
    mockApi([Permission.CustomerCreditNotesCreate], (url) =>
      url.includes("/customer-returns/01JRETURNAAAAAAAAAAAAAAAAA") ? json(200, { success: true, data: ret({ status: "completed", lines: [line({ quantity_rejected: "1.0000", quantity_credited: "1.0000" })] }) }) : undefined,
    );
    wrap(<CreditNoteCreateView />);
    expect(await screen.findByText(/Can credit 2/)).toBeInTheDocument();
    const save = screen.getByRole("button", { name: "Save draft credit note" });
    const input = screen.getAllByRole("textbox").find((el) => (el as HTMLInputElement).inputMode === "decimal") as HTMLInputElement;
    await user.type(input, "3");
    expect(save).toBeDisabled();
    await user.clear(input);
    await user.type(input, "2");
    expect(save).toBeEnabled();
  });
});
