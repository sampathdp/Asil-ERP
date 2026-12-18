"use client";

import { useState } from "react";
import { RequirePermission } from "@/components/layout/require-permission";
import { PageHeader } from "@/components/ui/surface";
import { useAuth } from "@/lib/auth/auth-context";
import { Permission } from "@/lib/permissions";
import { cn } from "@/lib/utils";
import { BusinessSettingsCard } from "./business-settings-card";
import { CompanyProfileCard } from "./company-profile-card";
import { DocumentNumberingCard } from "./document-numbering-card";

type Tab = "profile" | "business" | "numbering";

export function SettingsView() {
  const { can } = useAuth();
  const tabs: { id: Tab; label: string; visible: boolean }[] = [
    { id: "profile", label: "Company profile", visible: can(Permission.OrganizationView) },
    { id: "business", label: "Business rules", visible: can(Permission.SettingsView) },
    { id: "numbering", label: "Document numbering", visible: can(Permission.SettingsView) },
  ];
  const visibleTabs = tabs.filter((tab) => tab.visible);
  const [active, setActive] = useState<Tab | null>(null);
  const current = active ?? visibleTabs[0]?.id;

  return (
    <RequirePermission anyOf={[Permission.OrganizationView, Permission.SettingsView]}>
      <PageHeader title="Company settings" description="Company details and organisation-wide rules." />
      <div role="tablist" aria-label="Settings sections" className="mb-5 flex gap-1 border-b border-border">
        {visibleTabs.map((tab) => (
          <button
            key={tab.id}
            role="tab"
            type="button"
            aria-selected={current === tab.id}
            onClick={() => setActive(tab.id)}
            className={cn(
              "-mb-px border-b-2 px-4 py-2.5 text-sm font-medium transition-colors",
              current === tab.id ? "border-primary text-primary" : "border-transparent text-muted hover:text-ink",
            )}
          >
            {tab.label}
          </button>
        ))}
      </div>
      <div role="tabpanel">
        {current === "profile" && <CompanyProfileCard />}
        {current === "business" && <BusinessSettingsCard />}
        {current === "numbering" && <DocumentNumberingCard />}
      </div>
    </RequirePermission>
  );
}
