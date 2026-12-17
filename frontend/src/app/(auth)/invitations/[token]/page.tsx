import type { Metadata } from "next";
import { InvitationAccept } from "@/components/invitations/invitation-accept";

export const metadata: Metadata = {
  title: "Invitation",
  // Le lien contient un secret : il ne doit jamais être indexé ni transmis à d'autres sites.
  robots: { index: false, follow: false },
  referrer: "no-referrer",
};

export default async function InvitationPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params;

  return <InvitationAccept token={token} />;
}