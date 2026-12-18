import { describe, expect, it } from "vitest";
import { safeNextPath } from "@/app/(auth)/login/login-form";
import { breadcrumbsFor, navigation } from "@/components/layout/navigation";
import { hasAnyPermission, hasPermission, Permission } from "@/lib/permissions";

const cashier = { is_super_admin: false, permissions: [Permission.DashboardView] };
const superAdmin = { is_super_admin: true, permissions: [] };

describe("permissions", () => {
  it("checks a single permission", () => {
    expect(hasPermission(cashier, Permission.DashboardView)).toBe(true);
    expect(hasPermission(cashier, Permission.UsersView)).toBe(false);
    expect(hasPermission(null, Permission.DashboardView)).toBe(false);
  });

  it("lets the super admin see everything", () => {
    expect(hasPermission(superAdmin, Permission.AuditView)).toBe(true);
  });

  it("matches any of several permissions", () => {
    expect(hasAnyPermission(cashier, [Permission.UsersView, Permission.DashboardView])).toBe(true);
    expect(hasAnyPermission(cashier, [Permission.UsersView, Permission.RolesView])).toBe(false);
  });

  it("hides administration links from a cashier", () => {
    const visible = navigation.flatMap((section) => section.items).filter((item) => hasAnyPermission(cashier, item.permissions));
    expect(visible.map((item) => item.href)).toEqual(["/dashboard"]);
  });
});

describe("safeNextPath", () => {
  it.each([
    [null, "/dashboard"],
    ["/users", "/users"],
    ["https://evil.example", "/dashboard"],
    ["//evil.example", "/dashboard"],
    ["/\\evil.example", "/dashboard"],
  ])("maps %s to %s", (input, expected) => {
    expect(safeNextPath(input)).toBe(expected);
  });
});

describe("breadcrumbsFor", () => {
  it("labels known segments", () => {
    expect(breadcrumbsFor("/audit-logs")).toEqual([{ label: "Audit log", href: "/audit-logs" }]);
  });
});
