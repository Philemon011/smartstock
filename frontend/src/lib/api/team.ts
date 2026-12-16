import { apiRequest } from "./client";
import type { PaginationMeta } from "./pagination";

export type TeamRole = "owner" | "admin" | "stock_manager" | "seller" | "viewer";

export type TeamMemberAbilities = {
  change_role: boolean;
  suspend: boolean;
  reactivate: boolean;
  remove: boolean;
  /** Seulement pour un compte créé par l'entreprise (sans vraie adresse email). */
  reset_password: boolean;
};

export type TeamMember = {
  id: string;
  user: { id: string; name: string; email: string; last_login_at: string | null };
  role: TeamRole;
  role_label: string;
  status: "active" | "suspended";
  status_label: string;
  is_self: boolean;
  joined_at: string | null;
  account_type: "standard" | "managed";
  must_change_password: boolean;
  can: TeamMemberAbilities;
};

export type AssignableRole = { value: TeamRole; label: string };

export type TeamList = {
  data: TeamMember[];
  meta: { assignable_roles: AssignableRole[]; can: { invite: boolean } };
};

/** Identifiants provisoires : renvoyés une seule fois, jamais conservés par le serveur. */
export type Credentials = { login: string; password: string };

export type MemberWithCredentials = { member: TeamMember; credentials: Credentials };

export type TeamInvitation = {
  id: string;
  email: string;
  role: TeamRole;
  role_label: string;
  invited_by: string | null;
  created_at: string | null;
  expires_at: string;
  last_sent_at: string;
  send_count: number;
  status: "pending" | "expired";
  can: { resend: boolean; revoke: boolean };
};

export type TeamEvent = {
  id: string;
  type: string;
  description: string;
  actor: string | null;
  created_at: string | null;
};

export type TeamEventList = { data: TeamEvent[]; meta: PaginationMeta };

const BASE = "/api/v1/team";

export function getTeam(signal?: AbortSignal): Promise<TeamList> {
  return apiRequest<TeamList>(BASE, { signal });
}

export function listTeamEvents(page: number, signal?: AbortSignal): Promise<TeamEventList> {
  return apiRequest<TeamEventList>(page > 1 ? `${BASE}/events?page=${page}` : `${BASE}/events`, { signal });
}

export async function changeMemberRole(id: string, role: TeamRole): Promise<TeamMember> {
  return (await apiRequest<{ data: TeamMember }>(`${BASE}/members/${id}`, { method: "PATCH", body: { role } })).data;
}

export async function suspendMember(id: string): Promise<TeamMember> {
  return (await apiRequest<{ data: TeamMember }>(`${BASE}/members/${id}/suspend`, { method: "POST" })).data;
}

export async function reactivateMember(id: string): Promise<TeamMember> {
  return (await apiRequest<{ data: TeamMember }>(`${BASE}/members/${id}/reactivate`, { method: "POST" })).data;
}

export function removeMember(id: string): Promise<null> {
  return apiRequest<null>(`${BASE}/members/${id}`, { method: "DELETE" });
}

type WithCredentials = { data: TeamMember; credentials: Credentials };

export async function resetMemberPassword(id: string): Promise<MemberWithCredentials> {
  const response = await apiRequest<WithCredentials>(`${BASE}/members/${id}/reset-password`, { method: "POST" });

  return { member: response.data, credentials: response.credentials };
}

export async function createManagedAccount(input: { name: string; role: TeamRole }): Promise<MemberWithCredentials> {
  const response = await apiRequest<WithCredentials>(`${BASE}/members`, { method: "POST", body: input });

  return { member: response.data, credentials: response.credentials };
}

export async function listInvitations(signal?: AbortSignal): Promise<TeamInvitation[]> {
  return (await apiRequest<{ data: TeamInvitation[] }>(`${BASE}/invitations`, { signal })).data;
}

export async function createInvitation(input: { email: string; role: TeamRole }): Promise<TeamInvitation> {
  return (await apiRequest<{ data: TeamInvitation }>(`${BASE}/invitations`, { method: "POST", body: input })).data;
}

export async function resendInvitation(id: string): Promise<TeamInvitation> {
  return (await apiRequest<{ data: TeamInvitation }>(`${BASE}/invitations/${id}/resend`, { method: "POST" })).data;
}

export function revokeInvitation(id: string): Promise<null> {
  return apiRequest<null>(`${BASE}/invitations/${id}`, { method: "DELETE" });
}