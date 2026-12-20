/**
 * API types. Resource shapes come from the generated OpenAPI contract
 * (schema.ts, regenerate with `pnpm gen:api`) - never hand-written copies.
 */
import type { components } from "./schema";

type Schemas = components["schemas"];

export type User = Schemas["UserResource"];
export type CurrentUser = Schemas["CurrentUserResource"];
export type Role = Schemas["RoleResource"];
export type Branch = Schemas["BranchResource"];
export type BranchType = Schemas["BranchType"];
export type Organization = Schemas["OrganizationResource"];
export type AuditLog = Schemas["AuditLogResource"];
export type DocumentSequence = Schemas["DocumentSequenceResource"];
export type FileRecord = Schemas["FileRecordResource"];
export type FileCategory = Schemas["FileCategory"];
export type RecordHistoryEntry = Schemas["RecordHistoryResource"];
export type ApprovalStatus = Schemas["ApprovalStatus"];
export type SalesRepresentative = Schemas["SalesRepresentativeResource"];
export type Customer = Schemas["CustomerResource"];
export type CustomerAssignment = Schemas["CustomerAssignmentResource"];
export type Product = Schemas["ProductResource"];
export type ProductCategory = Schemas["ProductCategoryResource"];
export type UnitOfMeasure = Schemas["UnitOfMeasureResource"];
export type PriceType = Schemas["PriceType"];
export type ProductPrice = Schemas["ProductPriceResource"];
export type ProductPriceSummary = Schemas["ProductPriceSummaryResource"];
export type PriceListEntry = Schemas["PriceListEntryResource"];
export type Warehouse = Schemas["WarehouseResource"];
export type WarehouseLocation = Schemas["WarehouseLocationResource"];
export type LocationType = Schemas["LocationType"];
export type OpeningStockBatch = Schemas["OpeningStockBatchResource"];
export type OpeningStockLine = Schemas["OpeningStockLineResource"];
export type OpeningStockReview = Schemas["OpeningStockReviewResource"];
export type StockBalance = Schemas["StockBalanceResource"];
export type StockMovement = Schemas["StockMovementResource"];
export type StockPosting = Schemas["StockPostingResource"];
export type MovementType = Schemas["MovementType"];
export type PostingType = Schemas["PostingType"];
export type StockAdjustment = Schemas["StockAdjustmentResource"];
export type StockAdjustmentLine = Schemas["StockAdjustmentLineResource"];
export type StockAdjustmentStatus = Schemas["StockAdjustmentStatus"];
export type AdjustmentReason = Schemas["AdjustmentReason"];
export type StockTransfer = Schemas["StockTransferResource"];
export type StockTransferLine = Schemas["StockTransferLineResource"];
export type StockTransferReceipt = Schemas["StockTransferReceiptResource"];
export type StockTransferStatus = Schemas["StockTransferStatus"];
export type InventorySummary = Schemas["InventorySummaryResource"];
export type ProductStockReportRow = Schemas["ProductStockReportResource"];
export type WarehouseStockReportRow = Schemas["WarehouseStockReportResource"];
export type StockAdjustmentReportRow = Schemas["StockAdjustmentReportResource"];
export type StockTransferReportRow = Schemas["StockTransferReportResource"];
export type Supplier = Schemas["SupplierResource"];
export type SupplierStatus = Schemas["SupplierStatus"];
export type SupplierType = Schemas["SupplierType"];
export type SupplierTerms = Schemas["SupplierTermsResource"];
export type SupplierContact = Schemas["SupplierContactResource"];
export type SupplierDocument = Schemas["SupplierDocumentResource"];
export type SupplierDocumentType = Schemas["SupplierDocumentType"];
export type SupplierBankAccount = Schemas["SupplierBankAccountResource"];
export type SupplierAccount = Schemas["SupplierAccountResource"];
export type SupplierLedgerEntry = Schemas["SupplierLedgerEntryResource"];
export type SupplierStatusHistoryEntry = Schemas["SupplierStatusHistoryResource"];
export type PaymentTermsType = Schemas["PaymentTermsType"];
export type PaymentMethod = Schemas["PaymentMethod"];

/** GET /suppliers/{id}/account/balance. `available` is a real boolean (the generated type says string). */
export interface SupplierBalance {
  available: boolean;
  currency_code: string;
  unavailable_reason: string | null;
  balance: MoneyValue | null;
  outstanding_payable: MoneyValue | null;
  credit_limit: MoneyValue | null;
  outstanding_invoices: { available: boolean; items: unknown[]; unavailable_reason: string | null };
}

/** GET /suppliers/summary. Counts only. */
export interface SupplierSummary {
  total: number;
  by_status: Record<SupplierStatus, number>;
  active: number;
  inactive: number;
  pending_approval: number;
  rejected: number;
  by_type: Record<string, number>;
  credit_suppliers: number | null;
  local: number;
  foreign: number;
  by_country: { country_code: string; total: number }[];
}

/** { amount: "1250.0000", currency: "LKR" } - amounts are decimal strings, never numbers. */
export interface MoneyValue {
  amount: string;
  currency: string;
}

/** { success: true, message?, data } */
export interface ApiItem<T> {
  success: true;
  message?: string;
  data: T;
}

export interface Pagination {
  current_page: number;
  per_page: number;
  total: number | null;
  last_page: number | null;
  from: number | null;
  to: number | null;
}

/** { success: true, data: [...], meta?: { pagination } } */
export interface ApiList<T> {
  success: true;
  data: T[];
  meta?: { pagination: Pagination };
}

/** A paginated report: the list envelope plus meta.totals over every matching row. */
export interface ApiReport<T, Totals> {
  success: true;
  data: T[];
  meta?: { pagination: Pagination; totals: Totals };
}

/** { success: false, message, code, errors?, correlation_id } */
export interface ApiErrorBody {
  success: false;
  message: string;
  code: string;
  errors?: Record<string, string[]>;
  correlation_id?: string;
}

export interface ListParams {
  page?: number;
  per_page?: number;
  search?: string;
  sort?: string;
  filter?: Record<string, string | undefined>;
}
