import {
  ArrowLeftRight,
  Undo2,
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
  Truck,
  ShoppingCart,
  Receipt,
  Banknote,
  Calculator,
  Container,
  Landmark,
  FileMinus,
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
    title: "Purchasing",
    items: [
      { label: "Supplier overview", href: "/suppliers", icon: Truck, permissions: [Permission.SuppliersView] },
      { label: "Suppliers", href: "/suppliers/list", icon: Store, permissions: [Permission.SuppliersView] },
      { label: "Purchasing overview", href: "/purchasing", icon: ShoppingCart, permissions: [Permission.PurchaseOrdersView, Permission.GoodsReceiptsView, Permission.SupplierInvoicesView, Permission.SupplierPaymentsView, Permission.SupplierCreditNotesView] },
      { label: "Purchase orders", href: "/purchasing/orders", icon: ClipboardList, permissions: [Permission.PurchaseOrdersView] },
      { label: "Goods received", href: "/purchasing/receipts", icon: PackageCheck, permissions: [Permission.GoodsReceiptsView] },
      { label: "Supplier invoices", href: "/purchasing/invoices", icon: Receipt, permissions: [Permission.SupplierInvoicesView] },
      { label: "Supplier payments", href: "/purchasing/payments", icon: Banknote, permissions: [Permission.SupplierPaymentsView] },
      { label: "Supplier credit notes", href: "/purchasing/credit-notes", icon: FileMinus, permissions: [Permission.SupplierCreditNotesView] },
      { label: "Purchasing reports", href: "/purchasing/reports", icon: BarChart3, permissions: [Permission.PurchasingReportsView] },
    ],
  },
  {
    title: "Sales",
    items: [
      { label: "Sales overview", href: "/sales", icon: ShoppingCart, permissions: [Permission.SalesQuotationsView, Permission.SalesOrdersView, Permission.SalesPickingView, Permission.SalesDispatchesView, Permission.SalesInvoicesView] },
      { label: "Quotations", href: "/sales/quotations", icon: ScrollText, permissions: [Permission.SalesQuotationsView] },
      { label: "Sales orders", href: "/sales/orders", icon: ClipboardList, permissions: [Permission.SalesOrdersView] },
      { label: "Pick lists", href: "/sales/picks", icon: PackageCheck, permissions: [Permission.SalesPickingView] },
      { label: "Dispatches", href: "/sales/dispatches", icon: Truck, permissions: [Permission.SalesDispatchesView] },
      { label: "Sales invoices", href: "/sales/invoices", icon: Receipt, permissions: [Permission.SalesInvoicesView] },
      { label: "Sales reports", href: "/sales/reports", icon: BarChart3, permissions: [Permission.SalesReportsView] },
    ],
  },
  {
    title: "Customer returns",
    items: [
      { label: "Returns overview", href: "/customer-returns", icon: Undo2, permissions: [Permission.CustomerReturnsView, Permission.CustomerCreditNotesView] },
      { label: "Customer returns", href: "/customer-returns/returns", icon: PackageCheck, permissions: [Permission.CustomerReturnsView] },
      { label: "Credit notes", href: "/customer-returns/credit-notes", icon: FileMinus, permissions: [Permission.CustomerCreditNotesView] },
      { label: "Return reasons", href: "/customer-returns/reasons", icon: Tags, permissions: [Permission.CustomerReturnReasonsManage] },
      { label: "Return reports", href: "/customer-returns/reports", icon: BarChart3, permissions: [Permission.CustomerReturnReportsView] },
    ],
  },
  {
    title: "Accounts receivable",
    items: [
      { label: "Receivables overview", href: "/accounts-receivable", icon: Landmark, permissions: [Permission.ReceivablesView] },
      { label: "Customer accounts", href: "/accounts-receivable/customers", icon: Store, permissions: [Permission.ReceivablesView] },
      { label: "Payments", href: "/accounts-receivable/payments", icon: Banknote, permissions: [Permission.CustomerPaymentsView] },
      { label: "Bank transfers", href: "/accounts-receivable/bank-transfers", icon: ArrowLeftRight, permissions: [Permission.BankTransfersView] },
      { label: "Collections", href: "/accounts-receivable/collections", icon: Receipt, permissions: [Permission.CollectionsView] },
      { label: "Cheques", href: "/accounts-receivable/cheques", icon: ScrollText, permissions: [Permission.CustomerChequesView] },
      { label: "Receivable reports", href: "/accounts-receivable/reports", icon: BarChart3, permissions: [Permission.ReceivableReportsView] },
    ],
  },
  {
    title: "Imports",
    items: [
      { label: "Imports overview", href: "/imports", icon: Container, permissions: [Permission.ImportShipmentsView] },
      { label: "Shipments", href: "/imports/shipments", icon: Truck, permissions: [Permission.ImportShipmentsView] },
      { label: "Landed costs", href: "/imports/landed-costs", icon: Calculator, permissions: [Permission.LandedCostsView] },
      { label: "Exchange rates", href: "/imports/exchange-rates", icon: Landmark, permissions: [Permission.ImportRatesView] },
      { label: "Import reports", href: "/imports/reports", icon: BarChart3, permissions: [Permission.ImportReportsView] },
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
  suppliers: "Suppliers",
  purchasing: "Purchasing",
  imports: "Imports",
  shipments: "Shipments",
  "landed-costs": "Landed costs",
  "exchange-rates": "Exchange rates",
  costs: "Charges",
  "landed-cost": "Landed cost",
  review: "Review",
  orders: "Purchase orders",
  receipts: "Goods received",
  invoices: "Supplier invoices",
  payments: "Supplier payments",
  "credit-notes": "Supplier credit notes",
  list: "Supplier list",
  create: "New supplier",
  edit: "Edit",
  account: "Supplier account",
};

const salesTitles: Record<string, string> = {
  sales: "Sales",
  quotations: "Quotations",
  orders: "Sales orders",
  picks: "Pick lists",
  dispatches: "Dispatches",
  invoices: "Sales invoices",
  create: "New",
  reports: "Sales reports",
};

const returnsTitles: Record<string, string> = {
  "customer-returns": "Customer returns",
  returns: "Returns",
  "credit-notes": "Credit notes",
  reasons: "Return reasons",
  reports: "Return reports",
  create: "New",
};

const arTitles: Record<string, string> = {
  "accounts-receivable": "Accounts receivable",
  customers: "Customer accounts",
  payments: "Payments",
  "bank-transfers": "Bank transfers",
  collections: "Collections",
  cheques: "Cheques",
  statements: "Statements",
  receipt: "Receipt",
  reports: "Receivable reports",
  create: "New",
};

export function breadcrumbsFor(pathname: string): { label: string; href: string }[] {
  const segments = pathname.split("/").filter(Boolean);
  return segments.map((segment, index) => ({
    // Record ids (ULIDs) are shown as "Details" rather than a meaningless code.
    label: (segments[0] === "sales" ? salesTitles[segment] : segments[0] === "customer-returns" ? returnsTitles[segment] : segments[0] === "accounts-receivable" ? arTitles[segment] : undefined) ?? titles[segment] ?? (/^[0-9A-HJKMNP-TV-Z]{26}$/i.test(segment) ? "Details" : segment),
    href: "/" + segments.slice(0, index + 1).join("/"),
  }));
}
