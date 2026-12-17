import type { Me } from "./auth";
import { apiRequest } from "./client";
import type { TeamRole } from "./team";

export type InvitationStatus = "valid" | "expired" | "revoked" | "accepted";

/** Ce que le serveur révèle d'un lien : presque rien, sauf quand il est valide. */
export type InvitationPreview = {
  status: InvitationStatus;
  tenant_name?: string;
  role?: TeamRole;
  role_label?: string;
  email?: string;
  inviter_name?: string | null;
  expires_at?: string;
  account_exists?: boolean;
};

export type InvitationAccepted = { tenant_id: string; me: Me };

export async function getInvitation(token: string, signal?: AbortSignal): Promise<InvitationPreview> {
  const response = await apiRequest<{ data: InvitationPreview }>(
    `/api/v1/invitations/${encodeURIComponent(token)}`,
    { signal },
  );

  return response.data;
}

/** Sans compte : nom et mot de passe. Avec un compte connecté : aucun champ. */
export async function acceptInvitation(
  token: string,
  account: { name: string; password: string } | null,
): Promise<InvitationAccepted> {
  const response = await apiRequest<{ data: InvitationAccepted }>(
    `/api/v1/invitations/${encodeURIComponent(token)}/accept`,
    { method: "POST", body: account ?? undefined },
  );

  return response.data;
}