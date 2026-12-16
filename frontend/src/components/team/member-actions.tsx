"use client";

import { KeyRound, MoreHorizontal, Power, ShieldCheck, Trash2, UserCog } from "lucide-react";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import type { TeamMember } from "@/lib/api/team";

export type MemberHandlers = {
  onChangeRole: (member: TeamMember) => void;
  onResetPassword: (member: TeamMember) => void;
  onSuspend: (member: TeamMember) => void;
  onReactivate: (member: TeamMember) => void;
  onRemove: (member: TeamMember) => void;
};

type MemberActionsProps = {
  member: TeamMember;
  busy: boolean;
  handlers: MemberHandlers;
};

export function MemberActions({ member, busy, handlers }: MemberActionsProps) {
  const { can } = member;

  if (!can.change_role && !can.reset_password && !can.suspend && !can.reactivate && !can.remove) {
    return null;
  }

  const hasMain = can.change_role || can.reset_password || can.suspend || can.reactivate;

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button
          variant="ghost"
          size="sm"
          className="size-9 px-0"
          aria-label={`Actions pour ${member.user.name}`}
          aria-busy={busy || undefined}
        >
          <MoreHorizontal strokeWidth={1.5} />
        </Button>
      </DropdownMenuTrigger>

      <DropdownMenuContent className={busy ? "pointer-events-none opacity-60" : undefined}>
        {can.change_role ? (
          <DropdownMenuItem icon={UserCog} onSelect={() => handlers.onChangeRole(member)}>
            Changer le rôle
          </DropdownMenuItem>
        ) : null}

        {can.reset_password ? (
          <DropdownMenuItem icon={KeyRound} onSelect={() => handlers.onResetPassword(member)}>
            Réinitialiser le mot de passe
          </DropdownMenuItem>
        ) : null}

        {can.suspend ? (
          <DropdownMenuItem icon={Power} onSelect={() => handlers.onSuspend(member)}>
            Suspendre l&apos;accès
          </DropdownMenuItem>
        ) : null}

        {can.reactivate ? (
          <DropdownMenuItem icon={ShieldCheck} onSelect={() => handlers.onReactivate(member)}>
            Réactiver l&apos;accès
          </DropdownMenuItem>
        ) : null}

        {hasMain && can.remove ? <DropdownMenuSeparator /> : null}

        {can.remove ? (
          <DropdownMenuItem icon={Trash2} destructive onSelect={() => handlers.onRemove(member)}>
            Retirer de l&apos;équipe
          </DropdownMenuItem>
        ) : null}
      </DropdownMenuContent>
    </DropdownMenu>
  );
}