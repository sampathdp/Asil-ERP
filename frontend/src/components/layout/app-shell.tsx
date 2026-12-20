"use client";

import { ChevronDown, ChevronRight, LogOut, Menu, UserRound, Wrench, X } from "lucide-react";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useEffect, useState, type ReactNode } from "react";
import { Spinner } from "@/components/ui/states";
import { useAuth } from "@/lib/auth/auth-context";
import { cn, initials } from "@/lib/utils";
import { breadcrumbsFor, navigation } from "./navigation";

/**
 * Authenticated layout: sidebar, top bar, breadcrumbs. Also the client-side
 * session guard: no session -> /login; temporary password -> /change-password.
 */
export function AppShell({ children }: { children: ReactNode }) {
  const { user, isLoading } = useAuth();
  const router = useRouter();
  const pathname = usePathname();
  // The mobile menu belongs to the page it was opened on, so navigating closes it.
  const [menuOpenedOn, setMenuOpenedOn] = useState<string | null>(null);
  const mobileOpen = menuOpenedOn === pathname;
  const setMobileOpen = (open: boolean) => setMenuOpenedOn(open ? pathname : null);

  useEffect(() => {
    if (isLoading) return;
    if (!user) {
      router.replace(`/login?next=${encodeURIComponent(pathname)}`);
    } else if (user.must_change_password) {
      router.replace("/change-password");
    }
  }, [isLoading, user, router, pathname]);

  if (isLoading || !user || user.must_change_password) {
    return (
      <div className="flex min-h-screen items-center justify-center">
        <Spinner label="Loading your workspace" />
      </div>
    );
  }

  return (
    <div className="flex min-h-screen">
      <Sidebar className="hidden lg:flex" />
      {mobileOpen && (
        <div className="fixed inset-0 z-40 lg:hidden">
          <div className="absolute inset-0 bg-ink/40" onClick={() => setMobileOpen(false)} aria-hidden />
          <Sidebar className="relative z-10 flex h-full" onClose={() => setMobileOpen(false)} />
        </div>
      )}
      <div className="flex min-w-0 flex-1 flex-col">
        <TopBar onMenu={() => setMobileOpen(true)} />
        <main className="mx-auto w-full max-w-7xl flex-1 px-4 py-6 sm:px-6 lg:px-8">
          <Breadcrumbs pathname={pathname} />
          {children}
        </main>
      </div>
    </div>
  );
}

function Sidebar({ className, onClose }: { className?: string; onClose?: () => void }) {
  const { canAny } = useAuth();
  const pathname = usePathname();
  const [collapsed, setCollapsed] = useState<Set<string>>(() => new Set());
  const toggle = (title: string) =>
    setCollapsed((current) => {
      const next = new Set(current);
      if (next.has(title)) next.delete(title);
      else next.add(title);
      return next;
    });

  return (
    <aside className={cn("w-64 shrink-0 flex-col bg-sidebar text-sidebar-ink", className)} aria-label="Main navigation">
      <div className="flex h-16 items-center justify-between gap-2 px-5">
        <Link href="/dashboard" className="flex items-center gap-2.5 text-white">
          <span className="flex size-8 items-center justify-center rounded-lg bg-primary">
            <Wrench className="size-4" aria-hidden />
          </span>
          <span className="leading-tight">
            <span className="block text-sm font-semibold">Auto Diag</span>
            <span className="block text-[11px] text-sidebar-ink/70">Solution ERP</span>
          </span>
        </Link>
        {onClose && (
          <button type="button" onClick={onClose} className="rounded p-1 hover:bg-sidebar-hover" aria-label="Close menu">
            <X className="size-5" />
          </button>
        )}
      </div>
      <nav className="flex-1 space-y-6 overflow-y-auto px-3 py-4">
        {navigation.map((section) => {
          const items = section.items.filter((item) => canAny(item.permissions));
          if (items.length === 0) return null;
          const isOpen = !collapsed.has(section.title);
          const listId = `nav-section-${section.title.replace(/\W+/g, "-").toLowerCase()}`;
          return (
            <div key={section.title}>
              <button
                type="button"
                onClick={() => toggle(section.title)}
                aria-expanded={isOpen}
                aria-controls={listId}
                className="flex w-full items-center justify-between rounded px-3 pb-2 text-[11px] font-semibold tracking-wider text-sidebar-ink/50 uppercase hover:text-sidebar-ink"
              >
                {section.title}
                <ChevronDown className={cn("size-3.5 transition-transform", !isOpen && "-rotate-90")} aria-hidden />
              </button>
              <ul id={listId} hidden={!isOpen} className="space-y-0.5">
                {items.map((item) => {
                  const active = pathname === item.href || pathname.startsWith(`${item.href}/`);
                  return (
                    <li key={item.href}>
                      <Link
                        href={item.href}
                        aria-current={active ? "page" : undefined}
                        className={cn(
                          "flex items-center gap-3 rounded-lg px-3 py-2 text-sm transition-colors",
                          active ? "bg-sidebar-active text-white" : "hover:bg-sidebar-hover hover:text-white",
                        )}
                      >
                        <item.icon className="size-4 shrink-0" aria-hidden />
                        {item.label}
                      </Link>
                    </li>
                  );
                })}
              </ul>
            </div>
          );
        })}
      </nav>
    </aside>
  );
}

function TopBar({ onMenu }: { onMenu: () => void }) {
  const { user, logout } = useAuth();
  const router = useRouter();
  const [open, setOpen] = useState(false);

  if (!user) return null;

  const signOut = async () => {
    await logout();
    router.replace("/login");
  };

  return (
    <header className="sticky top-0 z-30 flex h-16 items-center justify-between gap-4 border-b border-border bg-surface/90 px-4 backdrop-blur sm:px-6 lg:px-8">
      <div className="flex items-center gap-3">
        <button type="button" onClick={onMenu} className="rounded-md p-2 text-muted hover:bg-surface-muted lg:hidden" aria-label="Open menu">
          <Menu className="size-5" />
        </button>
        <div className="hidden text-sm sm:block">
          <p className="font-medium text-ink">{user.organization.name}</p>
          <p className="text-xs text-muted">{user.branch ? user.branch.name : "All branches"}</p>
        </div>
      </div>

      <div className="relative">
        <button
          type="button"
          onClick={() => setOpen((value) => !value)}
          className="flex items-center gap-3 rounded-lg px-2 py-1.5 hover:bg-surface-muted"
          aria-haspopup="menu"
          aria-expanded={open}
        >
          <span className="flex size-8 items-center justify-center rounded-full bg-primary-soft text-xs font-semibold text-primary">
            {initials(user.name)}
          </span>
          <span className="hidden text-left text-sm sm:block">
            <span className="block font-medium text-ink">{user.name}</span>
            <span className="block text-xs text-muted">{user.roles?.map((role) => role.display_name).join(", ")}</span>
          </span>
        </button>
        {open && (
          <>
            <div className="fixed inset-0 z-10" onClick={() => setOpen(false)} aria-hidden />
            <div role="menu" className="absolute right-0 z-20 mt-2 w-52 rounded-card border border-border bg-surface py-1 shadow-lg">
              <Link role="menuitem" href="/profile" onClick={() => setOpen(false)} className="flex items-center gap-2 px-3 py-2 text-sm hover:bg-surface-muted">
                <UserRound className="size-4 text-muted" /> My profile
              </Link>
              <button role="menuitem" type="button" onClick={signOut} className="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-danger hover:bg-danger-soft">
                <LogOut className="size-4" /> Sign out
              </button>
            </div>
          </>
        )}
      </div>
    </header>
  );
}

function Breadcrumbs({ pathname }: { pathname: string }) {
  const crumbs = breadcrumbsFor(pathname);
  if (crumbs.length <= 1) return null;

  return (
    <nav aria-label="Breadcrumb" className="mb-4">
      <ol className="flex items-center gap-1.5 text-sm text-muted">
        {crumbs.map((crumb, index) => (
          <li key={crumb.href} className="flex items-center gap-1.5">
            {index > 0 && <ChevronRight className="size-3.5" aria-hidden />}
            {index === crumbs.length - 1 ? (
              <span className="text-ink" aria-current="page">{crumb.label}</span>
            ) : (
              <Link href={crumb.href} className="hover:text-ink">{crumb.label}</Link>
            )}
          </li>
        ))}
      </ol>
    </nav>
  );
}
