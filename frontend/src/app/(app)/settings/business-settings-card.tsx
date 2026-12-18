"use client";

import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Checkbox, Field, Input } from "@/components/ui/form-controls";
import { Card, CardHeader } from "@/components/ui/surface";
import { ErrorState, Spinner } from "@/components/ui/states";
import { api, isApiError } from "@/lib/api/client";
import type { ApiItem } from "@/lib/api/types";
import { useAuth } from "@/lib/auth/auth-context";
import { errorMessage } from "@/lib/forms";
import { Permission } from "@/lib/permissions";

/** The inventory engine refuses negative stock (decision B2); the API rejects switching it on. */
const NEGATIVE_STOCK_KEY = "inventory.allow_negative_stock";

interface Setting {
  key: string;
  label: string;
  type: "boolean" | "integer" | "string";
  value: boolean | number | string;
  default: boolean | number | string;
}

type SettingsPayload = ApiItem<{ settings: Setting[] }>;

export function BusinessSettingsCard() {
  const settings = useQuery({
    queryKey: ["organization", "settings"],
    queryFn: () => api.get<SettingsPayload>("/organization/settings").then((response) => response.data.settings),
  });

  if (settings.isPending) return <Card><Spinner /></Card>;
  if (settings.isError) return <Card><ErrorState error={settings.error} onRetry={() => settings.refetch()} /></Card>;

  // Remount the form whenever fresh server values arrive.
  return <BusinessSettingsForm key={settings.dataUpdatedAt} settings={settings.data} />;
}

function BusinessSettingsForm({ settings }: { settings: Setting[] }) {
  const { can } = useAuth();
  const editable = can(Permission.SettingsUpdate);
  const queryClient = useQueryClient();
  const [draft, setDraft] = useState<Record<string, boolean | string>>(() =>
    Object.fromEntries(settings.map((setting) => [setting.key, typeof setting.value === "boolean" ? setting.value : String(setting.value)])),
  );
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);

  const save = async () => {
    setErrors({});
    const values = Object.fromEntries(
      settings.map((setting) => {
        const value = draft[setting.key];
        return [setting.key, setting.type === "integer" ? Number(value) : value];
      }),
    );
    setSaving(true);
    try {
      const response = await api.put<SettingsPayload>("/organization/settings", { settings: values });
      queryClient.setQueryData(["organization", "settings"], response.data.settings);
      toast.success(response.message ?? "Settings updated.");
    } catch (error) {
      if (isApiError(error) && error.status === 422) {
        // Keys look like "settings.sales.quotation_validity_days".
        setErrors(Object.fromEntries(Object.entries(error.errors).map(([key, messages]) => [key.replace(/^settings\./, ""), messages[0] ?? ""])));
      }
      toast.error(errorMessage(error));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Card>
      <CardHeader title="Business rules" description="Organisation-wide defaults used by sales, inventory and finance." />
      <div className="space-y-5 p-5">
        {settings.map((setting) =>
          setting.type === "boolean" ? (
            <label key={setting.key} className="flex flex-wrap items-center gap-3 text-sm text-ink">
              <Checkbox
                checked={draft[setting.key] === true}
                disabled={!editable || setting.key === NEGATIVE_STOCK_KEY}
                onChange={(event) => setDraft((current) => ({ ...current, [setting.key]: event.target.checked }))}
              />
              {setting.label}
              {setting.key === NEGATIVE_STOCK_KEY && (
                <span className="text-xs text-muted">Not supported: stock postings never take a balance below zero.</span>
              )}
              {errors[setting.key] && <span role="alert" className="text-xs text-danger">{errors[setting.key]}</span>}
            </label>
          ) : (
            <Field key={setting.key} label={setting.label} hint={`Default: ${String(setting.default)}`} error={errors[setting.key]} className="max-w-xs">
              {(props) => (
                <Input
                  {...props}
                  type={setting.type === "integer" ? "number" : "text"}
                  min={setting.type === "integer" ? 0 : undefined}
                  readOnly={!editable}
                  value={String(draft[setting.key] ?? "")}
                  onChange={(event) => setDraft((current) => ({ ...current, [setting.key]: event.target.value }))}
                />
              )}
            </Field>
          ),
        )}
        {editable && <Button onClick={save} loading={saving}>Save business rules</Button>}
      </div>
    </Card>
  );
}
