import type { Me, Membership } from "@/lib/api/auth";
import { readPreferredTenantId } from "@/lib/active-tenant";

export function currentMembership(me: Me): Membership | null {
  const active = me.memberships.filter((membership) => membership.status === "active");
  const preferred = readPreferredTenantId();

  // L'entreprise choisie sur cet appareil, tant que la personne y a encore accès ; sinon la première.
  return active.find((membership) => membership.tenant.id === preferred) ?? active[0] ?? null;
}

/**
 * Vrai quand la personne a plusieurs entreprises actives et qu'aucune n'est encore choisie sur cet appareil
 * (ou que celle qu'elle avait choisie n'est plus accessible).
 */
export function needsTenantChoice(me: Me): boolean {
  const active = me.memberships.filter((membership) => membership.status === "active");
  const preferred = readPreferredTenantId();

  return active.length > 1 && !active.some((membership) => membership.tenant.id === preferred);
}

export function firstName(fullName: string): string {
  return fullName.trim().split(/\s+/)[0] ?? fullName;
}

export function initials(fullName: string): string {
  const parts = fullName.trim().split(/\s+/).filter(Boolean);
  const first = parts[0]?.charAt(0) ?? "";
  const last = parts.length > 1 ? (parts.at(-1)?.charAt(0) ?? "") : "";

  return (first + last).toUpperCase() || "?";
}

export function pluralize(count: number, singular: string, plural: string): string {
  return `${count} ${count > 1 ? plural : singular}`;
}

export function regionName(code: string): string {
  try {
    return new Intl.DisplayNames(["fr"], { type: "region" }).of(code) ?? code;
  } catch {
    return code;
  }
}

export function currencyName(code: string): string {
  try {
    const name = new Intl.DisplayNames(["fr"], { type: "currency" }).of(code);

    return name ? `${name.charAt(0).toUpperCase()}${name.slice(1)} (${code})` : code;
  } catch {
    return code;
  }
}