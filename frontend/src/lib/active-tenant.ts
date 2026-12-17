const KEY = "active-tenant";

/** L'entreprise que la personne a choisie sur cet appareil (pour celles qui en ont plusieurs). */
export function readPreferredTenantId(): string | null {
  if (typeof window === "undefined") return null;

  try {
    return window.localStorage.getItem(KEY);
  } catch {
    return null;
  }
}

export function setPreferredTenantId(id: string | null): void {
  if (typeof window === "undefined") return;

  try {
    if (id === null) {
      window.localStorage.removeItem(KEY);
    } else {
      window.localStorage.setItem(KEY, id);
    }
  } catch {
    // La préférence n'est simplement pas mémorisée.
  }
}