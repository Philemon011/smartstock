"use client";

import { History } from "lucide-react";
import { useState } from "react";
import { Alert } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { EmptyState } from "@/components/ui/empty-state";
import { Pagination } from "@/components/ui/pagination";
import { Skeleton } from "@/components/ui/skeleton";
import { useTeamEvents } from "@/hooks/use-team";
import { ApiError } from "@/lib/api/client";
import { formatDateTime } from "@/lib/format";
import { cn } from "@/lib/utils";

export function EventsPanel() {
  const [page, setPage] = useState(1);
  const query = useTeamEvents(page);

  const events = query.data?.data ?? [];

  if (query.isPending) {
    return (
      <div className="space-y-3">
        {Array.from({ length: 5 }).map((_, index) => (
          <Skeleton key={index} className="h-14 w-full rounded-xl" />
        ))}
      </div>
    );
  }

  if (query.isError && !query.data) {
    return (
      <div className="space-y-4">
        <Alert variant="danger" title="Impossible de charger l'historique">
          {query.error instanceof ApiError
            ? query.error.message
            : "Une erreur inattendue est survenue. Réessayez."}
        </Alert>
        <Button variant="secondary" onClick={() => void query.refetch()}>
          Réessayer
        </Button>
      </div>
    );
  }

  if (events.length === 0) {
    return (
      <EmptyState
        icon={History}
        title="Aucun événement"
        description="Les invitations, changements de rôle, suspensions et retraits sont consignés ici, sans pouvoir être modifiés."
      />
    );
  }

  return (
    <div className="space-y-5">
      <ul
        className={cn(
          "divide-y overflow-hidden rounded-xl border bg-card shadow-card transition-opacity duration-200",
          query.isPlaceholderData && "opacity-60",
        )}
      >
        {events.map((event) => (
          <li key={event.id} className="flex items-start gap-3 px-4 py-3.5 sm:px-5">
            <span aria-hidden className="mt-2 size-1.5 shrink-0 rounded-full bg-primary" />
            <div className="min-w-0 flex-1">
              <p className="break-words text-sm text-foreground">{event.description}</p>
              {event.created_at ? (
                <p className="mt-0.5 text-xs text-muted-foreground">{formatDateTime(event.created_at)}</p>
              ) : null}
            </div>
          </li>
        ))}
      </ul>

      {query.data ? (
        <Pagination
          meta={query.data.meta}
          itemLabel={{ singular: "événement", plural: "événements" }}
          onPageChange={setPage}
        />
      ) : null}
    </div>
  );
}