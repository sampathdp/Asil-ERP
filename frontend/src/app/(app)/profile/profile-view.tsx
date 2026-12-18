"use client";

import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Monitor } from "lucide-react";
import { useForm } from "react-hook-form";
import { toast } from "sonner";
import { z } from "zod";
import { ChangePasswordForm } from "@/components/account/change-password-form";
import { Button } from "@/components/ui/button";
import { Field, Input } from "@/components/ui/form-controls";
import { Badge, Card, CardHeader, PageHeader } from "@/components/ui/surface";
import { ErrorState, Spinner } from "@/components/ui/states";
import { api } from "@/lib/api/client";
import type { ApiItem, CurrentUser } from "@/lib/api/types";
import { meQueryKey, useAuth } from "@/lib/auth/auth-context";
import { applyApiErrors, emptyToNull, errorMessage } from "@/lib/forms";
import { formatDateTime } from "@/lib/utils";

const schema = z.object({
  name: z.string().trim().min(2, "Enter your name.").max(150),
  phone: z.string().max(30).regex(/^[0-9+\-\s()]*$/, "Use digits, spaces and + - ( ) only."),
});
type Values = z.infer<typeof schema>;

interface SessionInfo {
  id: string;
  ip_address: string | null;
  user_agent: string | null;
  last_active_at: string;
  is_current: boolean;
}

export function ProfileView() {
  const { user } = useAuth();
  if (!user) return null;

  return (
    <>
      <PageHeader title="My profile" description={user.email} />
      <div className="grid gap-6 lg:grid-cols-2">
        <ProfileCard user={user} />
        <Card>
          <CardHeader title="Password" description="Changing your password signs out your other sessions." />
          <div className="p-5"><ChangePasswordForm /></div>
        </Card>
        <SessionsCard />
      </div>
    </>
  );
}

function ProfileCard({ user }: { user: CurrentUser }) {
  const queryClient = useQueryClient();
  const form = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { name: user.name, phone: user.phone ?? "" } });
  const { errors, isSubmitting, isDirty } = form.formState;

  const onSubmit = form.handleSubmit(async (values) => {
    try {
      const response = await api.put<ApiItem<CurrentUser>>("/profile", { name: values.name, phone: emptyToNull(values.phone) });
      queryClient.setQueryData(meQueryKey, response.data);
      form.reset({ name: response.data.name, phone: response.data.phone ?? "" });
      toast.success(response.message ?? "Profile updated.");
    } catch (error) {
      applyApiErrors(error, form.setError, ["name", "phone"]);
    }
  });

  return (
    <Card>
      <CardHeader title="Personal details" description="Ask an administrator to change your email or roles." />
      <form onSubmit={onSubmit} noValidate className="space-y-4 p-5">
        <Field label="Full name" required error={errors.name?.message}>
          {(props) => <Input {...props} {...form.register("name")} />}
        </Field>
        <Field label="Phone" error={errors.phone?.message}>
          {(props) => <Input {...props} type="tel" {...form.register("phone")} />}
        </Field>
        <div className="flex flex-wrap gap-1">
          {user.roles?.map((role) => <Badge key={role.id} tone="primary">{role.display_name}</Badge>)}
          <Badge>{user.branch?.name ?? "All branches"}</Badge>
        </div>
        <Button type="submit" loading={isSubmitting} disabled={!isDirty}>Save details</Button>
      </form>
    </Card>
  );
}

function SessionsCard() {
  const queryClient = useQueryClient();
  const sessions = useQuery({
    queryKey: ["profile", "sessions"],
    queryFn: () => api.get<ApiItem<{ sessions: SessionInfo[] }>>("/profile/sessions").then((response) => response.data.sessions),
  });

  const revoke = useMutation({
    mutationFn: (id: string | null) => (id ? api.delete<{ message: string }>(`/profile/sessions/${id}`) : api.delete<{ message: string }>("/profile/sessions")),
    onSuccess: (response) => {
      toast.success(response.message);
      void queryClient.invalidateQueries({ queryKey: ["profile", "sessions"] });
    },
    onError: (error) => toast.error(errorMessage(error)),
  });

  const others = sessions.data?.filter((session) => !session.is_current).length ?? 0;

  return (
    <Card className="lg:col-span-2">
      <CardHeader
        title="Signed-in devices"
        description="Sign out any device you do not recognise."
        actions={others > 0 && (
          <Button variant="secondary" size="sm" loading={revoke.isPending && revoke.variables === null} onClick={() => revoke.mutate(null)}>
            Sign out all other devices
          </Button>
        )}
      />
      {sessions.isPending && <Spinner />}
      {sessions.isError && <ErrorState error={sessions.error} onRetry={() => sessions.refetch()} />}
      <ul className="divide-y divide-border">
        {sessions.data?.map((session) => (
          <li key={session.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
            <div className="flex min-w-0 items-center gap-3">
              <Monitor className="size-5 shrink-0 text-muted" aria-hidden />
              <div className="min-w-0">
                <p className="truncate text-ink" title={session.user_agent ?? undefined}>{session.user_agent ?? "Unknown device"}</p>
                <p className="text-xs text-muted">{session.ip_address ?? "Unknown IP"} · last active {formatDateTime(session.last_active_at)}</p>
              </div>
            </div>
            {session.is_current ? (
              <Badge tone="success">This device</Badge>
            ) : (
              <Button variant="ghost" size="sm" loading={revoke.isPending && revoke.variables === session.id} onClick={() => revoke.mutate(session.id)}>
                Sign out
              </Button>
            )}
          </li>
        ))}
      </ul>
    </Card>
  );
}
