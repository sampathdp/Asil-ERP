import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { ImportsReportsView } from "@/components/imports/imports-reports-view";
import { ShipmentsListView } from "@/components/imports/shipments-list-view";
import { AuthProvider } from "@/lib/auth/auth-context";
import { availableCalculationActions, importReports, isRate, nextStatuses } from "@/lib/imports";
import { Permission } from "@/lib/permissions";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: vi.fn(), push: vi.fn(), back: vi.fn() }),
  useSearchParams: () => new URLSearchParams(),
  usePathname: () => "/imports/shipments",
}));

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });

function mockApi(permissions: string[], handler: (url: string) => Response | undefined) {
  vi.spyOn(globalThis, "fetch").mockImplementation(async (input) => {
    const url = String(input);
    if (url.endsWith("/sanctum/csrf-cookie")) {
      document.cookie = "XSRF-TOKEN=t; path=/";
      return new Response(null, { status: 204 });
    }
    if (url.endsWith("/auth/me")) {
      return json(200, {
        success: true,
        data: {
          id: "01JAAAAAAAAAAAAAAAAAAAAAAA", name: "Importer", email: "i@example.test", phone: null, status: "active", must_change_password: false,
          branch: null, roles: [], last_login_at: null, deactivated_at: null, created_at: "2026-01-01T00:00:00Z", updated_at: "2026-01-01T00:00:00Z",
          is_super_admin: false, permissions, organization: { id: "01JBBBBBBBBBBBBBBBBBBBBBBB", name: "Auto Diag", base_currency: "LKR", timezone: "Asia/Colombo" },
        },
      });
    }
    return handler(url) ?? json(404, { success: false, message: "Not found", code: "NOT_FOUND" });
  });
}

function wrap(children: ReactNode) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><AuthProvider>{children}</AuthProvider></QueryClientProvider>);
}

afterEach(() => vi.restoreAllMocks());

describe("import helpers", () => {
  it("only offers the next stages of the shipment lifecycle", () => {
    expect(nextStatuses("approved").map((s) => s.value)).toEqual(["booked", "cancelled"]);
    expect(nextStatuses("in_transit").map((s) => s.value)).toEqual(["arrived"]);
    expect(nextStatuses("draft")).toEqual([]);
    expect(nextStatuses("closed")).toEqual([]);
  });

  it("validates exchange rates as positive decimals with up to 8 places", () => {
    expect(isRate("305.5")).toBe(true);
    expect(isRate("0.00000001")).toBe(true);
    expect(isRate("0")).toBe(false);
    expect(isRate("-1")).toBe(false);
    expect(isRate("1.123456789")).toBe(false);
    expect(isRate("abc")).toBe(false);
  });

  it("offers landed-cost buttons by state and permission", () => {
    const can = (p: string) => [Permission.LandedCostsSubmit, Permission.LandedCostsApprove].includes(p as never);
    expect(availableCalculationActions("draft", can).map((a) => a.action)).toEqual(["submit"]);
    expect(availableCalculationActions("pending_review", can).map((a) => a.action)).toEqual(["approve", "reject"]);
    expect(availableCalculationActions("approved", can)).toEqual([]); // posting needs landed_costs.post
    expect(availableCalculationActions("posted", () => true).map((a) => a.action)).toEqual(["reverse"]);
  });

  it("asks for a reason when sending back or reversing", () => {
    const all = availableCalculationActions("pending_review", () => true).find((a) => a.action === "reject");
    expect(all?.reason).toBe("required");
    expect(availableCalculationActions("posted", () => true)[0]?.reason).toBe("required");
  });

  it("marks financial reports so they can be hidden", () => {
    expect(importReports.filter((r) => r.financial).length).toBeGreaterThan(10);
    expect(importReports.find((r) => r.slug === "shipment-register")?.financial).toBeUndefined();
  });
});

describe("import screens", () => {
  it("lists shipments for a user who may view them", async () => {
    mockApi([Permission.ImportShipmentsView], (url) =>
      url.includes("/imports/shipments")
        ? json(200, { success: true, data: [{ id: "01JCCCCCCCCCCCCCCCCCCCCCCC", number: "IMP-2026-00001", name: "Brake pads", status: "draft", status_label: "Draft", shipment_type_label: "Sea freight", supplier: { id: "s", name: "Tokyo Parts" }, warehouse: { id: "w", name: "Main" }, estimated_arrival_date: "2026-02-01", item_count: 2 }], meta: { pagination: { current_page: 1, per_page: 25, total: 1, last_page: 1, from: 1, to: 1 } } })
        : undefined,
    );
    wrap(<ShipmentsListView />);
    expect(await screen.findByText("IMP-2026-00001")).toBeInTheDocument();
    expect(screen.getByText("Tokyo Parts")).toBeInTheDocument();
    expect(screen.queryByText("New shipment")).not.toBeInTheDocument();
  });

  it("does not show financial reports to a user without the financial permission", async () => {
    mockApi([Permission.ImportReportsView], () => json(200, { success: true, data: [], meta: { report: "shipment-register", financials_visible: false, pagination: { current_page: 1, per_page: 25, total: 0, last_page: 1, from: null, to: null } } }));
    wrap(<ImportsReportsView />);
    expect(await screen.findByRole("option", { name: "Shipment register" })).toBeInTheDocument();
    expect(screen.queryByRole("option", { name: "Landed cost" })).not.toBeInTheDocument();
  });
});
