import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import type { ReactNode } from "react";
import { beforeAll, describe, expect, it, vi } from "vitest";
import { SuppliersListView } from "@/app/(app)/suppliers/list/suppliers-list-view";
import { SupplierForm } from "@/app/(app)/suppliers/supplier-form";
import { SupplierAccountPanel } from "@/app/(app)/suppliers/[id]/supplier-account-panel";
import { SupplierContactsPanel } from "@/app/(app)/suppliers/[id]/supplier-contacts-panel";
import { SupplierDetailView } from "@/app/(app)/suppliers/[id]/supplier-detail-view";
import { SuppliersDashboard } from "@/app/(app)/suppliers/suppliers-dashboard";
import { SupplierActions } from "@/components/suppliers/supplier-actions";
import { supplierActions } from "@/components/suppliers/supplier-status";
import type { Supplier } from "@/lib/api/types";
import { AuthProvider } from "@/lib/auth/auth-context";

const push = vi.fn();
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: vi.fn(), push, back: vi.fn() }),
  useSearchParams: () => new URLSearchParams(),
  usePathname: () => "/suppliers",
}));

beforeAll(() => {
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

function me(permissions: string[]) {
  return {
    id: "01JAAAAAAAAAAAAAAAAAAAAAAA", name: "Buyer", email: "buyer@example.test", phone: null, status: "active",
    must_change_password: false, branch: null, roles: [], last_login_at: null, deactivated_at: null,
    created_at: "2026-01-01T00:00:00Z", updated_at: "2026-01-01T00:00:00Z", is_super_admin: false, permissions,
    organization: { id: "01JBBBBBBBBBBBBBBBBBBBBBBB", name: "Auto Diag", base_currency: "LKR", timezone: "Asia/Colombo" },
  };
}

function wrap(children: ReactNode) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <AuthProvider>{children}</AuthProvider>
    </QueryClientProvider>,
  );
}

type Handler = (url: string, init: RequestInit | undefined) => Response | undefined;

function mockApi(permissions: string[], handler: Handler) {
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

const supplier = (overrides: Partial<Supplier> = {}) =>
  ({
    id: "01JSUPPLIERAAAAAAAAAAAAAAA", code: "SUP-00001", name: "Shenzhen Parts Ltd", supplier_type: "foreign",
    supplier_type_label: "Foreign supplier", country_code: "CN", city: "Shenzhen", status: "draft", status_label: "Draft",
    status_reason: null, is_usable_for_purchasing: false, primary_contact: null, approved_by: null, approved_at: null,
    business_registration_number: null, tax_registration_number: null, contact_person: null, email: null, phone: null,
    secondary_phone: null, website: null, address_line1: null, address_line2: null, state_region: null, postal_code: null,
    notes: null, internal_description: null, submitted_at: null, created_at: "2026-01-01T00:00:00Z", updated_at: "2026-01-01T00:00:00Z",
    ...overrides,
  }) as Supplier;

const list = (rows: Supplier[]) => ({
  success: true,
  data: rows,
  meta: { pagination: { current_page: 1, per_page: 25, total: rows.length, last_page: 1, from: 1, to: rows.length } },
});

describe("supplierActions", () => {
  const all = { submit: true, approve: true, reject: true, changeStatus: true };

  it("offers only the transitions the lifecycle allows", () => {
    expect(supplierActions("draft", all)).toEqual(["submit"]);
    expect(supplierActions("pending_approval", all)).toEqual(["approve", "reject"]);
    expect(supplierActions("rejected", all)).toEqual(["resubmit"]);
    expect(supplierActions("approved", all)).toEqual(["activate"]);
    expect(supplierActions("active", all)).toEqual(["deactivate"]);
    expect(supplierActions("inactive", all)).toEqual(["activate"]);
  });

  it("hides actions the user has no permission for", () => {
    const none = { submit: false, approve: false, reject: false, changeStatus: false };
    for (const status of ["draft", "pending_approval", "rejected", "approved", "active", "inactive"] as const) {
      expect(supplierActions(status, none)).toEqual([]);
    }
    expect(supplierActions("pending_approval", { ...none, reject: true })).toEqual(["reject"]);
  });
});

describe("SuppliersListView", () => {
  it("lists suppliers and sends search and filters to the API", async () => {
    const calls = mockApi(["suppliers.view", "suppliers.create"], (url) => (url.includes("/suppliers") ? json(200, list([supplier()])) : undefined));
    wrap(<SuppliersListView />);

    expect(await screen.findByRole("link", { name: "Shenzhen Parts Ltd" })).toHaveAttribute("href", "/suppliers/01JSUPPLIERAAAAAAAAAAAAAAA");
    expect(screen.getByText("SUP-00001")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: /Register supplier/ })).toHaveAttribute("href", "/suppliers/create");

    await userEvent.selectOptions(screen.getByLabelText("Filter by status"), "active");
    await waitFor(() => expect(calls.some((call) => decodeURIComponent(call.url).includes("filter[status]=active"))).toBe(true));

    await userEvent.type(screen.getByPlaceholderText(/Search code, name/), "shen");
    await waitFor(() => expect(calls.some((call) => call.url.includes("search=shen"))).toBe(true));
  });

  it("shows an empty state and hides create and credit filters without permission", async () => {
    mockApi(["suppliers.view"], () => json(200, list([])));
    wrap(<SuppliersListView />);

    expect(await screen.findByText("No suppliers found")).toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /Register supplier/ })).not.toBeInTheDocument();
    expect(screen.queryByLabelText("Filter by payment terms")).not.toBeInTheDocument();
  });

  it("shows the error state when the list fails", async () => {
    mockApi(["suppliers.view"], () => json(500, { success: false, message: "Server exploded", code: "SERVER_ERROR" }));
    wrap(<SuppliersListView />);

    expect(await screen.findByText(/Server exploded/)).toBeInTheDocument();
  });

  it("denies the screen without suppliers.view", async () => {
    mockApi(["products.view"], () => json(200, list([])));
    wrap(<SuppliersListView />);

    await waitFor(() => expect(screen.queryByText("No suppliers found")).not.toBeInTheDocument());
    expect(screen.queryByLabelText("Filter by status")).not.toBeInTheDocument();
  });
});

describe("SuppliersDashboard", () => {
  it("shows counts for a user with report permission", async () => {
    mockApi(["suppliers.view", "suppliers.view_reports"], () =>
      json(200, {
        success: true,
        data: {
          total: 7, by_status: { draft: 1, pending_approval: 2, approved: 0, rejected: 1, active: 3, inactive: 0 }, active: 3, inactive: 0,
          pending_approval: 2, rejected: 1, local: 4, foreign: 3, by_type: { local: 4, foreign: 3 }, credit_suppliers: null,
          by_country: [{ country_code: "LK", total: 4 }],
        },
      }),
    );
    wrap(<SuppliersDashboard />);

    expect(await screen.findByText("Total suppliers")).toBeInTheDocument();
    expect(screen.getByText("4 / 3")).toBeInTheDocument();
    expect(screen.queryByText("Credit suppliers")).not.toBeInTheDocument();
  });

  it("says statistics are unavailable without report permission", async () => {
    const calls = mockApi(["suppliers.view"], () => undefined);
    wrap(<SuppliersDashboard />);

    expect(await screen.findByText("Supplier statistics are not available to you")).toBeInTheDocument();
    expect(calls.some((call) => call.url.includes("/suppliers/summary"))).toBe(false);
  });
});

describe("SupplierForm", () => {
  it("requires name and a two-letter country before saving", async () => {
    const calls = mockApi(["suppliers.create"], () => undefined);
    wrap(<SupplierForm supplier={null} />);

    await userEvent.clear(screen.getByLabelText(/Country code/));
    await userEvent.click(screen.getByRole("button", { name: "Save draft" }));

    expect(await screen.findByText("Enter the supplier name.")).toBeInTheDocument();
    expect(screen.getByText("Two-letter country code, e.g. LK.")).toBeInTheDocument();
    expect(calls.some((call) => call.method === "POST")).toBe(false);
  });

  it("creates a draft with decimal-string credit limit and opens the new supplier", async () => {
    const calls = mockApi(["suppliers.create"], (_url, init) =>
      init?.method === "POST" ? json(201, { success: true, message: "Supplier registered.", data: supplier() }) : undefined,
    );
    wrap(<SupplierForm supplier={null} />);

    await userEvent.type(screen.getByLabelText(/Supplier name/), "Shenzhen Parts Ltd");
    await userEvent.selectOptions(screen.getByLabelText(/Supplier type/), "foreign");
    await userEvent.clear(screen.getByLabelText(/Country code/));
    await userEvent.type(screen.getByLabelText(/Country code/), "cn");
    await userEvent.click(screen.getByLabelText("Add commercial terms now"));
    await userEvent.clear(screen.getByLabelText(/Currency/));
    await userEvent.type(screen.getByLabelText(/Currency/), "usd");
    await userEvent.type(screen.getByLabelText(/Credit period/), "30");
    await userEvent.type(screen.getByLabelText(/Credit limit/), "5000.50");
    await userEvent.click(screen.getByRole("button", { name: "Save draft" }));

    await waitFor(() => expect(push).toHaveBeenCalledWith("/suppliers/01JSUPPLIERAAAAAAAAAAAAAAA"));
    const post = calls.find((call) => call.method === "POST");
    expect(post?.url).toContain("/suppliers");
    expect(post?.body).toMatchObject({
      name: "Shenzhen Parts Ltd",
      supplier_type: "foreign",
      country_code: "CN",
      email: null,
      terms: { payment_terms_type: "credit", currency_code: "USD", credit_period_days: 30, credit_limit: "5000.50" },
      bank_account: null,
    });
  });

  it("shows API validation errors on the field", async () => {
    mockApi(["suppliers.create"], (_url, init) =>
      init?.method === "POST"
        ? json(422, { success: false, message: "Invalid", code: "VALIDATION_ERROR", errors: { business_registration_number: ["A supplier with this registration number already exists for this country."] } })
        : undefined,
    );
    wrap(<SupplierForm supplier={null} />);

    await userEvent.type(screen.getByLabelText(/Supplier name/), "Dup Ltd");
    await userEvent.type(screen.getByLabelText(/Business registration no/), "PV123");
    await userEvent.click(screen.getByRole("button", { name: "Save draft" }));

    expect(await screen.findByText(/already exists for this country/)).toBeInTheDocument();
  });

  it("hides the bank account block without the bank permission", async () => {
    mockApi(["suppliers.create"], () => undefined);
    wrap(<SupplierForm supplier={null} />);
    await screen.findByLabelText(/Supplier name/);
    expect(screen.queryByLabelText("Add a bank account now")).not.toBeInTheDocument();
  });
});

describe("SupplierActions", () => {
  const allowed = { submit: true, approve: true, reject: true, changeStatus: true };

  it("approves a pending supplier without asking for a reason", async () => {
    const calls = mockApi([], (_url, init) => (init?.method === "POST" ? json(200, { success: true, message: "Supplier approved.", data: supplier() }) : undefined));
    wrap(<SupplierActions supplier={supplier({ status: "pending_approval" })} allowed={allowed} />);

    await userEvent.click(await screen.findByRole("button", { name: "Approve" }));
    await waitFor(() => expect(calls.some((call) => call.url.endsWith("/suppliers/01JSUPPLIERAAAAAAAAAAAAAAA/approve"))).toBe(true));
  });

  it("will not reject without a reason, then sends it", async () => {
    const calls = mockApi([], (_url, init) => (init?.method === "POST" ? json(200, { success: true, message: "Supplier rejected.", data: supplier() }) : undefined));
    wrap(<SupplierActions supplier={supplier({ status: "pending_approval" })} allowed={allowed} />);

    await userEvent.click(await screen.findByRole("button", { name: "Reject" }));
    const dialog = await screen.findByRole("dialog", { hidden: true });
    await userEvent.click(within(dialog).getByRole("button", { name: "Reject" }));
    expect(await screen.findByText("Enter a reason (at least 3 characters).")).toBeInTheDocument();
    expect(calls.some((call) => call.method === "POST")).toBe(false);

    await userEvent.type(within(dialog).getByLabelText(/Reason/), "Missing registration");
    await userEvent.click(within(dialog).getByRole("button", { name: "Reject" }));
    await waitFor(() => expect(calls.find((call) => call.url.endsWith("/reject"))?.body).toEqual({ reason: "Missing registration" }));
  });

  it("renders nothing when the user may do nothing", async () => {
    mockApi([], () => undefined);
    wrap(<SupplierActions supplier={supplier({ status: "active" })} allowed={{ ...allowed, changeStatus: false }} />);
    await waitFor(() => expect(screen.queryByRole("button")).not.toBeInTheDocument());
  });
});

describe("SupplierDetailView", () => {
  const detail = (url: string) => (url.endsWith("/suppliers/01JSUPPLIERAAAAAAAAAAAAAAA") ? json(200, { success: true, data: supplier({ status: "active" }) }) : undefined);

  it("shows only the tabs the user may see", async () => {
    mockApi(["suppliers.view", "suppliers.view_contacts"], detail);
    wrap(<SupplierDetailView id="01JSUPPLIERAAAAAAAAAAAAAAA" />);

    expect(await screen.findByRole("tab", { name: "Overview" })).toBeInTheDocument();
    expect(screen.getByRole("tab", { name: "Contacts" })).toBeInTheDocument();
    expect(screen.getByRole("tab", { name: "Audit history" })).toBeInTheDocument();
    for (const hidden of ["Documents", "Commercial terms", "Supplier account", "Transaction history"]) {
      expect(screen.queryByRole("tab", { name: hidden })).not.toBeInTheDocument();
    }
    expect(screen.queryByText("Bank accounts")).not.toBeInTheDocument();
  });

  it("shows all tabs and the edit link to a fully permitted user", async () => {
    mockApi(
      ["suppliers.view", "suppliers.view_contacts", "suppliers.view_documents", "suppliers.view_terms", "suppliers.view_accounts", "suppliers.view_transactions", "suppliers.update_approved"],
      detail,
    );
    wrap(<SupplierDetailView id="01JSUPPLIERAAAAAAAAAAAAAAA" />);

    expect(await screen.findAllByRole("tab")).toHaveLength(7);
    expect(screen.getByRole("link", { name: /Edit/ })).toHaveAttribute("href", "/suppliers/01JSUPPLIERAAAAAAAAAAAAAAA/edit");
    expect(screen.queryByText("Supplier details")).toBeInTheDocument();
  });

  it("shows an error when the supplier cannot be loaded", async () => {
    mockApi(["suppliers.view"], () => json(404, { success: false, message: "Supplier not found.", code: "NOT_FOUND" }));
    wrap(<SupplierDetailView id="01JSUPPLIERAAAAAAAAAAAAAAA" />);
    expect(await screen.findByText(/Supplier not found/)).toBeInTheDocument();
  });
});

describe("SupplierContactsPanel", () => {
  const contacts = {
    success: true,
    data: [
      { id: "C1", name: "Li Wei", designation: "Sales", department: null, email: "li@example.test", mobile: null, office_phone: null, whatsapp_number: null, notes: null, is_primary: true, is_active: true },
      { id: "C2", name: "Chen", designation: null, department: null, email: null, mobile: "0771234567", office_phone: null, whatsapp_number: null, notes: null, is_primary: false, is_active: true },
    ],
    meta: { pagination: { current_page: 1, per_page: 100, total: 2, last_page: 1, from: 1, to: 2 } },
  };

  it("changes the primary contact through the API", async () => {
    const calls = mockApi(["suppliers.manage_contacts"], (url, init) => {
      if (init?.method === "POST") return json(200, { success: true, message: "Primary contact changed.", data: contacts.data[1] });
      return url.includes("/contacts") ? json(200, contacts) : undefined;
    });
    wrap(<SupplierContactsPanel supplier={supplier()} />);

    expect(await screen.findByText("Li Wei")).toBeInTheDocument();
    expect(screen.getAllByText("Primary")).toHaveLength(1);
    await userEvent.click(screen.getByRole("button", { name: "Make primary" }));
    await waitFor(() => expect(calls.some((call) => call.url.endsWith("/contacts/C2/primary"))).toBe(true));
  });

  it("hides management buttons without manage_contacts", async () => {
    mockApi([], (url) => (url.includes("/contacts") ? json(200, contacts) : undefined));
    wrap(<SupplierContactsPanel supplier={supplier()} />);

    expect(await screen.findByText("Li Wei")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Add contact" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Make primary" })).not.toBeInTheDocument();
  });

  it("requires an email or phone when adding a contact", async () => {
    const calls = mockApi(["suppliers.manage_contacts"], (url) => (url.includes("/contacts") ? json(200, { ...contacts, data: [] }) : undefined));
    wrap(<SupplierContactsPanel supplier={supplier()} />);

    await userEvent.click(await screen.findByRole("button", { name: "Add contact" }));
    await userEvent.type(await screen.findByLabelText(/^Name/), "No Details");
    await userEvent.click(screen.getByRole("button", { name: "Save" }));

    expect(await screen.findByText("Enter an email address or a phone number.")).toBeInTheDocument();
    expect(calls.some((call) => call.method === "POST")).toBe(false);
  });
});

describe("SupplierAccountPanel", () => {
  const account = { id: "A1", account_reference: "SUP-00001", currency_code: "USD", status: "open", status_label: "Open", internal_notes: null };

  it("says the balance is not available instead of showing zero", async () => {
    mockApi(["suppliers.view_accounts", "suppliers.view_balances"], (url) => {
      if (url.endsWith("/account")) return json(200, { success: true, data: account });
      if (url.endsWith("/account/balance")) {
        return json(200, {
          success: true,
          data: { available: false, currency_code: "USD", unavailable_reason: "Purchasing is not enabled yet.", balance: null, outstanding_payable: null, credit_limit: null, outstanding_invoices: { available: false, items: [], unavailable_reason: null } },
        });
      }
      return undefined;
    });
    wrap(<SupplierAccountPanel supplier={supplier({ status: "active" })} />);

    expect(await screen.findByText("Balance not available yet")).toBeInTheDocument();
    expect(screen.getByText("Purchasing is not enabled yet.")).toBeInTheDocument();
    expect(screen.queryByText(/USD 0/)).not.toBeInTheDocument();
  });

  it("does not request the balance without view_balances", async () => {
    const calls = mockApi(["suppliers.view_accounts"], (url) => (url.endsWith("/account") ? json(200, { success: true, data: account }) : undefined));
    wrap(<SupplierAccountPanel supplier={supplier({ status: "active" })} />);

    expect(await screen.findByText("SUP-00001")).toBeInTheDocument();
    expect(calls.some((call) => call.url.includes("/account/balance"))).toBe(false);
  });

  it("explains when no account exists yet", async () => {
    mockApi(["suppliers.view_accounts"], () => undefined);
    wrap(<SupplierAccountPanel supplier={supplier()} />);
    expect(await screen.findByText("No supplier account yet")).toBeInTheDocument();
  });
});
