import { describe, expect, it } from "vitest";
import { flattenLocations } from "@/app/(app)/warehouses/[id]/warehouse-locations";
import { breadcrumbsFor, navigation } from "@/components/layout/navigation";
import { approvalActions } from "@/components/master-data/status";
import type { WarehouseLocation } from "@/lib/api/types";
import { NIC_PATTERN } from "@/lib/master-data";
import { AMOUNT_PATTERN, formatAmount, formatMoney, formatQuantity, roundAmount } from "@/lib/money";
import { hasAnyPermission, Permission } from "@/lib/permissions";
import { formatDate } from "@/lib/utils";

describe("money formatting (decimal strings, no floats)", () => {
  it.each([
    ["1250.5000", "1250.50"],
    ["0.005", "0.01"],
    ["0.004", "0.00"],
    ["999999999999999.9950", "1000000000000000.00"],
    ["12", "12.00"],
  ])("rounds %s half-up to %s", (input, expected) => {
    expect(roundAmount(input, 2)).toBe(expected);
  });

  it("keeps precision that a float would lose", () => {
    // 0.1 + 0.2 style problems: large values with cents survive intact.
    expect(formatAmount("123456789012345.6789")).toBe("123,456,789,012,345.68");
  });

  it("formats money values and empty values", () => {
    expect(formatMoney({ amount: "1250000.0000", currency: "LKR" })).toBe("LKR 1,250,000.00");
    expect(formatMoney(null)).toBe("—");
  });

  it("trims stored quantities without touching whole numbers", () => {
    expect(formatQuantity("12.0000")).toBe("12");
    expect(formatQuantity("2.5000")).toBe("2.5");
    expect(formatQuantity("1000")).toBe("1000");
  });

  it("accepts amounts the API accepts and rejects the rest", () => {
    expect(AMOUNT_PATTERN.test("1500")).toBe(true);
    expect(AMOUNT_PATTERN.test("1500.1234")).toBe(true);
    expect(AMOUNT_PATTERN.test("1500.12345")).toBe(false);
    expect(AMOUNT_PATTERN.test("1,500")).toBe(false);
    expect(AMOUNT_PATTERN.test("-1")).toBe(false);
  });
});

describe("identity numbers and dates", () => {
  it.each([
    ["912345678V", true],
    ["912345678X", true],
    ["199112345678", true],
    ["91234567V", false],
    ["91234567890", false],
  ])("NIC %s valid = %s", (nic, valid) => {
    expect(NIC_PATTERN.test(nic)).toBe(valid);
  });

  it("shows calendar dates without a time-zone shift", () => {
    expect(formatDate("2026-12-19")).toContain("19");
    expect(formatDate("2026-12-19")).toContain("2026");
    expect(formatDate(null)).toBe("—");
  });
});

describe("approval workflow actions", () => {
  const all = { approve: true, resubmit: true, changeStatus: true };

  it("offers approve/reject only on pending records and only to approvers", () => {
    expect(approvalActions("pending_approval", all)).toEqual(["approve", "reject"]);
    expect(approvalActions("pending_approval", { ...all, approve: false })).toEqual([]);
  });

  it("offers resubmit on rejected records and status changes on approved ones", () => {
    expect(approvalActions("rejected", all)).toEqual(["resubmit"]);
    expect(approvalActions("active", all)).toEqual(["deactivate"]);
    expect(approvalActions("inactive", all)).toEqual(["activate"]);
    expect(approvalActions("active", { ...all, changeStatus: false })).toEqual([]);
  });
});

describe("master data navigation", () => {
  const visibleFor = (permissions: string[]) =>
    navigation
      .flatMap((section) => section.items)
      .filter((item) => hasAnyPermission({ is_super_admin: false, permissions }, item.permissions))
      .map((item) => item.href);

  it("shows a sales representative only the catalogue they may read", () => {
    const hrefs = visibleFor([Permission.DashboardView, Permission.ProductsView, Permission.PricesView]);
    expect(hrefs).toEqual(expect.arrayContaining(["/products", "/price-list"]));
    expect(hrefs).not.toContain("/customers");
    expect(hrefs).not.toContain("/warehouses");
  });

  it("labels record ids as Details in breadcrumbs", () => {
    expect(breadcrumbsFor("/customers/01JAAAAAAAAAAAAAAAAAAAAAAA").map((crumb) => crumb.label)).toEqual(["Customers", "Details"]);
  });
});

describe("warehouse location tree", () => {
  const location = (id: string, code: string, parent_id: string | null): WarehouseLocation => ({
    id,
    code,
    name: code,
    type: "zone",
    type_label: "Zone",
    parent_id,
    is_active: true,
    is_saleable: true,
  });

  it("orders each parent before its children with depth", () => {
    const flat = flattenLocations([location("b", "B", null), location("a1", "A-1", "a"), location("a", "A", null)]);
    expect(flat.map((node) => [node.location.code, node.depth])).toEqual([
      ["B", 0],
      ["A", 0],
      ["A-1", 1],
    ]);
  });

  it("never hides a location whose parent is missing", () => {
    const flat = flattenLocations([location("x", "X", "gone")]);
    expect(flat).toHaveLength(1);
  });
});
