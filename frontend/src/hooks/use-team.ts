"use client";

import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useActiveMembership } from "@/components/session/session-provider";
import {
  changeMemberRole,
  createInvitation,
  createManagedAccount,
  getTeam,
  listInvitations,
  listTeamEvents,
  reactivateMember,
  removeMember,
  resendInvitation,
  resetMemberPassword,
  revokeInvitation,
  suspendMember,
  type TeamRole,
} from "@/lib/api/team";

export function useTeam(enabled = true) {
  const { tenant } = useActiveMembership();

  return useQuery({
    queryKey: ["team", tenant.id, "members"],
    queryFn: ({ signal }) => getTeam(signal),
    enabled,
  });
}

export function useInvitations(enabled = true) {
  const { tenant } = useActiveMembership();

  return useQuery({
    queryKey: ["team", tenant.id, "invitations"],
    queryFn: ({ signal }) => listInvitations(signal),
    enabled,
  });
}

export function useTeamEvents(page: number, enabled = true) {
  const { tenant } = useActiveMembership();

  return useQuery({
    queryKey: ["team", tenant.id, "events", page],
    queryFn: ({ signal }) => listTeamEvents(page, signal),
    placeholderData: keepPreviousData,
    enabled,
  });
}

export function useTeamMutations() {
  const { tenant } = useActiveMembership();
  const queryClient = useQueryClient();

  // Tout ce qui touche l'équipe (membres, invitations, historique) se rafraîchit ensemble.
  const invalidate = () => queryClient.invalidateQueries({ queryKey: ["team", tenant.id] });

  return {
    changeRole: useMutation({
      mutationFn: ({ id, role }: { id: string; role: TeamRole }) => changeMemberRole(id, role),
      onSuccess: invalidate,
    }),
    suspend: useMutation({ mutationFn: (id: string) => suspendMember(id), onSuccess: invalidate }),
    reactivate: useMutation({ mutationFn: (id: string) => reactivateMember(id), onSuccess: invalidate }),
    remove: useMutation({ mutationFn: (id: string) => removeMember(id), onSuccess: invalidate }),
    resetPassword: useMutation({ mutationFn: (id: string) => resetMemberPassword(id), onSuccess: invalidate }),
    createAccount: useMutation({
      mutationFn: (input: { name: string; role: TeamRole }) => createManagedAccount(input),
      onSuccess: invalidate,
    }),
        invite: useMutation({
      mutationFn: (input: { email: string; role: TeamRole }) => createInvitation(input),
      // Même en cas d'échec de l'envoi de l'email, l'invitation existe déjà : la liste doit la montrer.
      onSettled: invalidate,
    }),
    resendInvitation: useMutation({ mutationFn: (id: string) => resendInvitation(id), onSuccess: invalidate }),
    revokeInvitation: useMutation({ mutationFn: (id: string) => revokeInvitation(id), onSuccess: invalidate }),
  };
}