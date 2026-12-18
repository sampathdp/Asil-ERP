/**
 * Permission names used by the UI. These only decide what to SHOW; the Laravel
 * API enforces every permission on every request.
 */
export const Permission = {
  DashboardView: "dashboard.view",
  UsersView: "users.view",
  UsersCreate: "users.create",
  UsersUpdate: "users.update",
  UsersDeactivate: "users.deactivate",
  UsersAssignRoles: "users.assign_roles",
  RolesView: "roles.view",
  RolesCreate: "roles.create",
  RolesUpdate: "roles.update",
  RolesDelete: "roles.delete",
  OrganizationView: "organization.view",
  OrganizationUpdate: "organization.update",
  BranchesView: "branches.view",
  BranchesCreate: "branches.create",
  BranchesUpdate: "branches.update",
  SettingsView: "settings.view",
  SettingsUpdate: "settings.update",
  AuditView: "audit.view",
  FilesUpload: "files.upload",
  FilesView: "files.view",
  FilesViewSensitive: "files.view_sensitive",
  SalesRepsView: "sales_reps.view",
  SalesRepsCreate: "sales_reps.create",
  SalesRepsUpdate: "sales_reps.update",
  SalesRepsApprove: "sales_reps.approve",
  SalesRepsChangeStatus: "sales_reps.change_status",
  CustomersView: "customers.view",
  CustomersCreate: "customers.create",
  CustomersUpdate: "customers.update",
  CustomersUpdateApproved: "customers.update_approved",
  CustomersApprove: "customers.approve",
  CustomersChangeStatus: "customers.change_status",
  CustomersReassign: "customers.reassign",
  CustomersManageCredit: "customers.manage_credit",
  ProductsView: "products.view",
  ProductsCreate: "products.create",
  ProductsUpdate: "products.update",
  ProductsChangeStatus: "products.change_status",
  ProductsManageCatalog: "products.manage_catalog",
  PricesView: "prices.view",
  PricesUpdate: "prices.update",
  WarehousesView: "warehouses.view",
  WarehousesCreate: "warehouses.create",
  WarehousesUpdate: "warehouses.update",
  WarehousesChangeStatus: "warehouses.change_status",
  WarehousesManageLocations: "warehouses.manage_locations",
  OpeningStockPrepare: "opening_stock.prepare",
  OpeningStockReview: "opening_stock.review",
  OpeningStockPost: "opening_stock.post",
  InventoryView: "inventory.view",
  InventoryViewLedger: "inventory.view_ledger",
  InventoryViewCosts: "inventory.view_costs",
  InventoryViewReports: "inventory.view_reports",
  InventoryReverse: "inventory.reverse",
  StockAdjustmentsView: "stock_adjustments.view",
  StockAdjustmentsCreate: "stock_adjustments.create",
  StockAdjustmentsApprove: "stock_adjustments.approve",
  StockTransfersView: "stock_transfers.view",
  StockTransfersCreate: "stock_transfers.create",
  StockTransfersApprove: "stock_transfers.approve",
  StockTransfersDispatch: "stock_transfers.dispatch",
  StockTransfersReceive: "stock_transfers.receive",
} as const;

export type PermissionName = (typeof Permission)[keyof typeof Permission];

export interface PermissionHolder {
  is_super_admin: boolean;
  permissions: string[];
}

export function hasPermission(user: PermissionHolder | null | undefined, permission: string): boolean {
  if (!user) return false;
  return user.is_super_admin || user.permissions.includes(permission);
}

export function hasAnyPermission(user: PermissionHolder | null | undefined, permissions: readonly string[]): boolean {
  return permissions.length === 0 || permissions.some((permission) => hasPermission(user, permission));
}
