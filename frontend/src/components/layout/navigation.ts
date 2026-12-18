import {
  ArrowLeftRight,
  BarChart3,
  Boxes,
  Building2,
  ClipboardList,
  PackageCheck,
  ScrollText,
  SlidersHorizontal,
  FolderTree,
  History,
  LayoutDashboard,
  type LucideIcon,
  Package,
  Settings2,
  ShieldCheck,
  Store,
  Tags,
  UserRoundCheck,
  Users,
  Warehouse,
} from "lucide-react";
import { Permission } from "@/lib/permissions";

export interface NavItem {
  label: string;
  href: string;
  icon: LucideIcon;
  /** Shown when the user has ANY of these permissions. */
  permissions: readonly string[];
}

export interface NavSection {
  title: string;
  items: NavItem[];
}

/**
 * Sidebar structure. Business modules (inventory, sales, finance...) add their
 * own section here as they are built.
 */
export const navigation: NavSection[] = [
  {
    title: "Overview",
    items: [{ label: "Dashboard", href: "/dashboard", icon: LayoutDashboard, permissions: [Permission.DashboardView] }],
  },
  {
    title: "Sales network",
    items: [
      { label: "Customers", href: "/customers", icon: Store, permissions: [Permission.CustomersView] },
      { label: "Sales representatives", href: "/sales-representatives", icon: UserRoundCheck, permissions: [Permission.SalesRepsView] },
    ],
  },
  {
    title: "Catalogue",
    items: [
      { label: "Products", href: "/products", icon: Package, permissions: [Permission.ProductsView] },
      { label: "Price list", href: "/price-list", icon: Tags, permissions: [Permission.PricesView] },
      { label: "Categories & units", href: "/product-catalog", icon: FolderTree, permissions: [Permission.ProductsView] },
    ],
  },
  {
    title: "Warehouses",
    items: [
      { label: "Warehouses", href: "/warehouses", icon: Warehouse, permissions: [Permission.WarehousesView] },
      { label: "Opening stock", href: "/opening-stock", icon: ClipboardList, permissions: [Permission.WarehousesView] },
    ],
  },
  {
    title: "Inventory",
    items: [
      { label: "Inventory overview", href: "/inventory", icon: Boxes, permissions: [Permission.InventoryView] },
      { label: "Stock on hand", href: "/inventory/balances", icon: PackageCheck, permissions: [Permission.InventoryView] },
      { label: "Stock ledger", href: "/inventory/ledger", icon: ScrollText, permissions: [Permission.InventoryViewLedger] },
      { label: "Stock adjustments", href: "/stock-adjustments", icon: SlidersHorizontal, permissions: [Permission.StockAdjustmentsView] },
      { label: "Warehouse transfers", href: "/stock-transfers", icon: ArrowLeftRight, permissions: [Permission.StockTransfersView] },
      { label: "Inventory reports", href: "/inventory/reports", icon: BarChart3, permissions: [Permission.InventoryViewReports] },
    ],
  },
  {
    title: "Administration",
    items: [
      { label: "Users", href: "/users", icon: Users, permissions: [Permission.UsersView] },
      { label: "Roles & permissions", href: "/roles", icon: ShieldCheck, permissions: [Permission.RolesView] },
      { label: "Branches", href: "/branches", icon: Building2, permissions: [Permission.BranchesView] },
      {
        label: "Company settings",
        href: "/settings",
        icon: Settings2,
        permissions: [Permission.OrganizationView, Permission.SettingsView],
      },
      { label: "Audit log", href: "/audit-logs", icon: History, permissions: [Permission.AuditView] },
    ],
  },
];

const titles: Record<string, string> = {
  dashboard: "Dashboard",
  users: "Users",
  roles: "Roles & permissions",
  branches: "Branches",
  settings: "Company settings",
  "audit-logs": "Audit log",
  profile: "My profile",
  customers: "Customers",
  "sales-representatives": "Sales representatives",
  products: "Products",
  "price-list": "Price list",
  "product-catalog": "Categories & units",
  warehouses: "Warehouses",
  "opening-stock": "Opening stock",
  inventory: "Inventory",
  balances: "Stock on hand",
  ledger: "Stock ledger",
  postings: "Postings",
  reports: "Reports",
  "stock-adjustments": "Stock adjustments",
  "stock-transfers": "Warehouse transfers",
};

export function breadcrumbsFor(pathname: string): { label: string; href: string }[] {
  const segments = pathname.split("/").filter(Boolean);
  return segments.map((segment, index) => ({
    // Record ids (ULIDs) are shown as "Details" rather than a meaningless code.
    label: titles[segment] ?? (/^[0-9A-HJKMNP-TV-Z]{26}$/i.test(segment) ? "Details" : segment),
    href: "/" + segments.slice(0, index + 1).join("/"),
  }));
}
