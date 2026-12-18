import { describe, expect, it } from "vitest";
import { sourceHref } from "@/app/(app)/inventory/postings/[id]/stock-posting-view";
import { breadcrumbsFor, navigation } from "@/components/layout/navigation";
import {
  adjustmentReasonLabels,
  adjustmentStatusLabels,
  compareQuantities,
  lineProblems,
  movementTypeLabels,
  quantityError,
  todayInColombo,
  transferStatusLabels,
} from "@/lib/inventory";
import { hasAnyPermission, Permission } from "@/lib/permissions";

describe("quantity validation (decimal strings, unit rules)", () => {
  it.each([
    ["5", true, null],
    ["2.5", true, null],
    ["0.0001", true, null],
    ["3.0000", false, null],
    ["1.5", false, "Whole numbers only for this unit."],
    ["0", true, "Must be more than zero."],
    ["0.0000", true, "Must be more than zero."],
    ["-1", true, "A positive number, up to 4 decimals."],
    ["1.23456", true, "A positive number, up to 4 decimals."],
    ["abc", true, "A positive number, up to 4 decimals."],
  ])("%s (decimals allowed: %s)", (value, allowsDecimal, expected) => {
    expect(quantityError(value, allowsDecimal)).toBe(expected);
  });

  it("compares quantities exactly, without floats", () => {
    expect(compareQuantities("2.0000", "2")).toBe(0);
    expect(compareQuantities("0.3", "0.2999")).toBe(1);
    expect(compareQuantities("999999999999999.9999", "1000000000000000")).toBe(-1);
  });
});

describe("inventory labels", () => {
  it("covers every reason and status the API can send", () => {
    expect(Object.keys(adjustmentReasonLabels)).toEqual(["count_variance", "damaged", "expired", "lost_or_stolen", "found", "data_correction", "other"]);
    expect(Object.keys(adjustmentStatusLabels)).toHaveLength(6);
    expect(Object.keys(transferStatusLabels)).toHaveLength(9);
  });

  it("offers only movement types the engine posts today", () => {
    expect(movementTypeLabels).not.toHaveProperty("purchase_receipt");
    expect(movementTypeLabels).not.toHaveProperty("sales_dispatch");
    expect(movementTypeLabels.transfer_loss).toBe("Transfer shortage");
  });

  it("turns line errors into readable problems", () => {
    expect(lineProblems({ "lines.1.quantity": ["Only 3 on hand."], notes: ["Too long."] })).toEqual(["Line 2: Only 3 on hand.", "Too long."]);
  });

  it("uses the Sri Lanka calendar date", () => {
    // 20:00 UTC on 18 December is already 19 December in Colombo (UTC+05:30).
    expect(todayInColombo(new Date("2026-12-18T20:00:00Z"))).toBe("2026-12-19");
  });

  it("links a posting to the document it came from", () => {
    expect(sourceHref({ type: "stock_adjustment", id: "01J0000000000000000000000A" })).toBe("/stock-adjustments/01J0000000000000000000000A");
    expect(sourceHref({ type: "opening_stock_batch", id: "X" })).toBe("/opening-stock/X");
    expect(sourceHref({ type: "stock_transfer_receipt", id: "X" })).toBeNull();
  });
});

describe("inventory navigation", () => {
  const inventory = navigation.find((section) => section.title === "Inventory");

  it("shows each screen only with its permission", () => {
    expect(inventory?.items.map((item) => item.href)).toEqual([
      "/inventory",
      "/inventory/balances",
      "/inventory/ledger",
      "/stock-adjustments",
      "/stock-transfers",
      "/inventory/reports",
    ]);
    const viewer = { is_super_admin: false, permissions: [Permission.InventoryView] };
    const visible = inventory?.items.filter((item) => hasAnyPermission(viewer, item.permissions)).map((item) => item.href);
    expect(visible).toEqual(["/inventory", "/inventory/balances"]);
  });

  it("names inventory pages in breadcrumbs", () => {
    expect(breadcrumbsFor("/inventory/ledger").map((crumb) => crumb.label)).toEqual(["Inventory", "Stock ledger"]);
    expect(breadcrumbsFor("/stock-transfers/01J0000000000000000000000A").map((crumb) => crumb.label)).toEqual(["Warehouse transfers", "Details"]);
  });
});
