<?php

namespace App\Enums;

enum TeamEventType: string
{
    case InvitationSent = 'invitation_sent';
    case InvitationResent = 'invitation_resent';
    case InvitationRevoked = 'invitation_revoked';
    case InvitationAccepted = 'invitation_accepted';
    case MemberCreated = 'member_created';
    case MemberRoleChanged = 'member_role_changed';
    case MemberSuspended = 'member_suspended';
    case MemberReactivated = 'member_reactivated';
    case MemberRemoved = 'member_removed';
    case PasswordReset = 'password_reset';
}