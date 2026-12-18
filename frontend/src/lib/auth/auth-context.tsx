"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { createContext, useCallback, useContext, useMemo, type ReactNode } from "react";
import { api, isApiError } from "@/lib/api/client";
import type { ApiItem, CurrentUser } from "@/lib/api/types";
import { hasAnyPermission, hasPermission } from "@/lib/permissions";

export const meQueryKey = ["auth", "me"] as const;

interface LoginInput {
  email: string;
  password: string;
}

interface AuthContextValue {
  user: CurrentUser | null;
  /** True until the first "who am I" request settles. */
  isLoading: boolean;
  can: (permission: string) => boolean;
  canAny: (permissions: readonly string[]) => boolean;
  login: (input: LoginInput) => Promise<CurrentUser>;
  logout: () => Promise<void>;
  refresh: () => Promise<void>;
}

const AuthContext = createContext<AuthContextValue | null>(null);

async function fetchMe(): Promise<CurrentUser | null> {
  try {
    const response = await api.get<ApiItem<CurrentUser>>("/auth/me");
    return response.data;
  } catch (error) {
    if (isApiError(error) && (error.status === 401 || error.status === 403)) return null;
    throw error;
  }
}

/**
 * Authentication state = the server session. The SPA never stores tokens; it
 * asks the API who the current user is. Permissions in this context drive
 * what the UI shows; the API independently authorises every request.
 */
export function AuthProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient();

  const me = useQuery({
    queryKey: meQueryKey,
    queryFn: fetchMe,
    staleTime: 5 * 60_000,
    retry: false,
  });

  const loginMutation = useMutation({
    mutationFn: (input: LoginInput) => api.post<ApiItem<CurrentUser>>("/auth/login", input),
    onSuccess: (response) => {
      queryClient.setQueryData(meQueryKey, response.data);
    },
  });

  const logoutMutation = useMutation({
    mutationFn: () => api.post("/auth/logout"),
    onSettled: () => {
      // Drop every cached response so nothing from this session survives.
      queryClient.clear();
      queryClient.setQueryData(meQueryKey, null);
    },
  });

  const user = me.data ?? null;
  const { mutateAsync: loginAsync } = loginMutation;
  const { mutateAsync: logoutAsync } = logoutMutation;

  const login = useCallback(async (input: LoginInput) => (await loginAsync(input)).data, [loginAsync]);
  const logout = useCallback(async () => {
    try {
      await logoutAsync();
    } catch {
      // Session may already be gone; local state is cleared in onSettled.
    }
  }, [logoutAsync]);
  const refresh = useCallback(async () => {
    await queryClient.invalidateQueries({ queryKey: meQueryKey });
  }, [queryClient]);

  const value = useMemo<AuthContextValue>(
    () => ({
      user,
      isLoading: me.isPending,
      can: (permission) => hasPermission(user, permission),
      canAny: (permissions) => hasAnyPermission(user, permissions),
      login,
      logout,
      refresh,
    }),
    [user, me.isPending, login, logout, refresh],
  );

  return <AuthContext value={value}>{children}</AuthContext>;
}

export function useAuth(): AuthContextValue {
  const context = useContext(AuthContext);
  if (!context) throw new Error("useAuth must be used within AuthProvider");
  return context;
}
