"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Tag } from "lucide-react";
import { useState } from "react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { TablePagination } from "@/components/tables/data-table";
import { Button } from "@/components/ui/button";
import { Dialog } from "@/components/ui/dialog";
import { Field, Input, Select } from "@/components/ui/form-controls";
import { ErrorState, Spinner } from "@/components/ui/states";
import { Card, CardHeader } from "@/components/ui/surface";
import { api, isApiError, newIdempotencyKey } from "@/lib/api/client";
import type { ApiItem, ApiList, PriceType, ProductPrice, ProductPriceSummary } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors } from "@/lib/forms";
import { AMOUNT_PATTERN, formatMoney } from "@/lib/money";
import { Permission } from "@/lib/permissions";
import { priceTypes } from "@/lib/pricing";
import { formatDate, formatDateTime } from "@/lib/utils";

/** Current and scheduled selling prices, with the set-prices dialog. */
export function ProductPricesCard({ productId, productLabel }: { productId: string; productLabel: string }) {
  const { can } = useAuth();
  const [editing, setEditing] = useState(false);
  const summary = useQuery({
    queryKey: ["products", "detail", productId, "prices"],
    queryFn: () => api.get<ApiItem<ProductPriceSummary>>(`/products/${productId}/prices`).then((r) => r.data),
  });

  return (
    <Card>
      <CardHeader
        title="Selling prices"
        description={summary.data ? `Prices in force on ${formatDate(summary.data.business_date)}.` : undefined}
        actions={
          can(Permission.PricesUpdate) &&
          summary.data && (
            <Button variant="secondary" size="sm" icon={<Tag className="size-4" />} onClick={() => setEditing(true)}>Set prices</Button>
          )
        }
      />
      {summary.isPending ? (
        <Spinner label="Loading prices" />
      ) : summary.error ? (
        <ErrorState error={summary.error} onRetry={() => summary.refetch()} />
      ) : (
        <div className="space-y-4 p-5">
          <dl className="grid gap-4 sm:grid-cols-3">
            {priceTypes.map((type) => {
              const current = summary.data.current.find((price) => price.price_type === type.value);
              return (
                <div key={type.value} className="rounded-control border border-border p-3">
                  <dt className="text-xs font-medium text-muted">{type.short}</dt>
                  <dd className="mt-1 text-lg font-semibold tabular-nums">{current ? formatMoney(current.price) : <span className="text-muted">Not set</span>}</dd>
                  {current && <dd className="text-xs text-muted">since {formatDate(current.effective_from)}</dd>}
                </div>
              );
            })}
          </dl>
          {summary.data.scheduled.length > 0 && (
            <div>
              <h3 className="text-sm font-medium text-ink-soft">Scheduled changes</h3>
              <ul className="mt-2 divide-y divide-border rounded-control border border-border text-sm">
                {summary.data.scheduled.map((price) => (
                  <li key={price.id} className="flex flex-wrap justify-between gap-2 px-3 py-2">
                    <span>{price.price_type_label}</span>
                    <span className="tabular-nums">{formatMoney(price.price)} from {formatDate(price.effective_from)}</span>
                  </li>
                ))}
              </ul>
            </div>
          )}
        </div>
      )}
      {editing && summary.data && (
        <SetPricesDialog productId={productId} productLabel={productLabel} summary={summary.data} onClose={() => setEditing(false)} />
      )}
    </Card>
  );
}

const optionalAmount = z.union([z.literal(""), z.string().trim().regex(AMOUNT_PATTERN, "Up to 4 decimals, no thousands separators.")]);

const priceSchema = z
  .object({
    wholesale_credit: optionalAmount,
    wholesale_cash: optionalAmount,
    retail_cash: optionalAmount,
    effective_from: z.string().regex(/^\d{4}-\d{2}-\d{2}$/, "Choose a date."),
    reason: z.string().max(500),
  })
  .refine((values) => values.wholesale_credit !== "" || values.wholesale_cash !== "" || values.retail_cash !== "", {
    message: "Enter at least one price.",
    path: ["wholesale_credit"],
  });
type PriceValues = z.infer<typeof priceSchema>;

function SetPricesDialog({
  productId,
  productLabel,
  summary,
  onClose,
}: {
  productId: string;
  productLabel: string;
  summary: ProductPriceSummary;
  onClose: () => void;
}) {
  const queryClient = useQueryClient();
  const [idempotencyKey] = useState(newIdempotencyKey);
  const form = useForm<PriceValues>({
    resolver: zodResolver(priceSchema),
    defaultValues: { wholesale_credit: "", wholesale_cash: "", retail_cash: "", effective_from: summary.business_date, reason: "" },
  });
  const { errors, isSubmitting } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    const prices: Partial<Record<PriceType, string>> = {};
    for (const type of priceTypes) {
      if (values[type.value] !== "") prices[type.value] = values[type.value];
    }
    try {
      const response = await api.post<ApiItem<ProductPriceSummary>>(
        `/products/${productId}/prices`,
        { prices, effective_from: values.effective_from, reason: values.reason.trim() || null },
        { idempotencyKey },
      );
      toast.success(response.message ?? "Prices saved.");
      void queryClient.invalidateQueries({ queryKey: ["products", "detail", productId] });
      void queryClient.invalidateQueries({ queryKey: ["price-list"] });
      onClose();
    } catch (error) {
      // Per-price messages arrive as prices.<type>; everything else goes through the shared handler.
      const placed = isApiError(error)
        ? priceTypes.filter((type) => {
            const message = error.fieldError(`prices.${type.value}`);
            if (message) form.setError(type.value, { type: "server", message });
            return message !== undefined;
          })
        : [];
      if (placed.length === 0) applyApiErrors(error, form.setError, ["effective_from", "reason"]);
    }
  });

  return (
    <Dialog
      open
      onClose={onClose}
      title={`Set prices — ${productLabel}`}
      description="Leave a price empty to keep it unchanged. Earlier prices are kept as history; dates before today are not allowed."
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Cancel</Button>
          <Button type="submit" form="prices-form" loading={isSubmitting}>Save prices</Button>
        </>
      }
    >
      <form id="prices-form" onSubmit={onSubmit} noValidate className="grid gap-4">
        {priceTypes.map((type) => {
          const current = summary.current.find((price) => price.price_type === type.value);
          return (
            <Field
              key={type.value}
              label={`${type.label} (LKR)`}
              hint={current ? `Now ${formatMoney(current.price)}` : "Not set yet"}
              error={errors[type.value]?.message}
            >
              {(props) => <Input {...props} inputMode="decimal" placeholder="0.00" {...form.register(type.value)} />}
            </Field>
          );
        })}
        <Field label="Effective from" required error={errors.effective_from?.message}>
          {(props) => <Input {...props} type="date" min={summary.business_date} {...form.register("effective_from")} />}
        </Field>
        <Field label="Reason" hint="Optional, e.g. supplier price increase." error={errors.reason?.message}>
          {(props) => <Input {...props} {...form.register("reason")} />}
        </Field>
      </form>
    </Dialog>
  );
}

/** Full price history, newest first. */
export function PriceHistoryCard({ productId }: { productId: string }) {
  const [page, setPage] = useState(1);
  const [type, setType] = useState("");
  const history = useQuery({
    queryKey: ["products", "detail", productId, "price-history", page, type],
    queryFn: () =>
      api.get<ApiList<ProductPrice>>(`/products/${productId}/price-history`, {
        query: { page, per_page: 15, filter: type ? { price_type: type } : undefined },
      }),
    placeholderData: (previous) => previous,
  });

  return (
    <Card>
      <CardHeader
        title="Price history"
        actions={
          <Select aria-label="Filter by price type" className="w-48" value={type} onChange={(event) => { setType(event.target.value); setPage(1); }}>
            <option value="">All price types</option>
            {priceTypes.map((option) => <option key={option.value} value={option.value}>{option.short}</option>)}
          </Select>
        }
      />
      {history.isPending ? (
        <Spinner label="Loading price history" />
      ) : history.error ? (
        <ErrorState error={history.error} onRetry={() => history.refetch()} />
      ) : history.data.data.length === 0 ? (
        <p className="px-5 py-6 text-sm text-muted">No prices recorded yet.</p>
      ) : (
        <>
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-surface-muted text-left text-xs text-muted">
                <tr>
                  <th className="px-5 py-2 font-medium">Effective from</th>
                  <th className="px-3 py-2 font-medium">Type</th>
                  <th className="px-3 py-2 text-right font-medium">Price</th>
                  <th className="px-3 py-2 font-medium">Reason</th>
                  <th className="px-5 py-2 font-medium">Set by</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {history.data.data.map((price) => (
                  <tr key={price.id}>
                    <td className="px-5 py-2 whitespace-nowrap">{formatDate(price.effective_from)}</td>
                    <td className="px-3 py-2">{price.price_type_label}</td>
                    <td className="px-3 py-2 text-right tabular-nums">{formatMoney(price.price)}</td>
                    <td className="px-3 py-2 text-ink-soft">{price.reason ?? "—"}</td>
                    <td className="px-5 py-2 text-xs text-muted">
                      {price.created_by?.name ?? "—"}
                      <br />
                      {formatDateTime(price.created_at)}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <TablePagination pagination={history.data.meta?.pagination} onPageChange={setPage} />
        </>
      )}
    </Card>
  );
}
