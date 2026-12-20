import { describe, expect, it } from "vitest";
import { arMoney, availablePaymentActions, chequeStatusTone, paymentStatusTone, reportNames } from "@/lib/accounts-receivable";
import { Permission, type PermissionName } from "@/lib/permissions";

const only = (...granted: PermissionName[]) => (p: PermissionName) => granted.includes(p);

describe("accounts receivable helpers", () => {
  it("formats money from decimal strings without rounding", () => {
    expect(arMoney("1250.5000", "LKR")).toContain("1,250.50");
    expect(arMoney(null)).toBe("—");
  });

  it("never shows an unverified transfer or uncleared cheque as settled", () => {
    expect(paymentStatusTone("submitted")).toBe("warning");
    expect(paymentStatusTone("pending_clearance")).toBe("warning");
    expect(paymentStatusTone("verified")).toBe("success");
    expect(chequeStatusTone("deposited")).toBe("warning");
    expect(chequeStatusTone("dishonoured")).toBe("danger");
  });

  it("offers submit only on drafts to users who may submit", () => {
    expect(availablePaymentActions({ status: "draft", method: "cash" }, only(Permission.CustomerPaymentsSubmit)).map((a) => a.action)).toEqual(["submit"]);
    expect(availablePaymentActions({ status: "draft", method: "cash" }, only())).toEqual([]);
    expect(availablePaymentActions({ status: "verified", method: "cash" }, only(Permission.CustomerPaymentsSubmit))).toEqual([]);
  });

  it("separates bank-transfer verification from cash verification", () => {
    expect(availablePaymentActions({ status: "submitted", method: "bank_transfer" }, only(Permission.CustomerPaymentsVerifyCash)).map((a) => a.action)).not.toContain("verify");
    expect(availablePaymentActions({ status: "submitted", method: "bank_transfer" }, only(Permission.BankTransfersVerify)).map((a) => a.action)).toContain("verify");
    expect(availablePaymentActions({ status: "submitted", method: "cash" }, only(Permission.CustomerPaymentsVerifyCash)).map((a) => a.action)).toContain("verify");
  });

  it("asks for a reason when rejecting or reversing", () => {
    const reject = availablePaymentActions({ status: "submitted", method: "cash" }, only(Permission.CustomerPaymentsReject)).find((a) => a.action === "reject");
    expect(reject?.reason).toBe(true);
    const reverse = availablePaymentActions({ status: "verified", method: "cash" }, only(Permission.CustomerPaymentsReverse)).find((a) => a.action === "reverse");
    expect(reverse?.reason).toBe(true);
  });

  it("lists every report once", () => {
    const names = reportNames.map((r) => r.name);
    expect(new Set(names).size).toBe(names.length);
    expect(names.length).toBeGreaterThanOrEqual(24);
  });
});
