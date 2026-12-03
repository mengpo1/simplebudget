<?php

namespace App\Enums;

/**
 * The sensitive administrative actions kept in the journal (App\Models\AdminAction) — and the one
 * action of a member that is kept there too: a joint account handed over to another member (AD-024).
 */
enum AdminActionType: string
{
    case UserCreated = 'user_created';
    case PasswordReset = 'password_reset';
    case TwoFactorRemoved = 'two_factor_removed';
    case HouseholdChanged = 'household_changed';
    case HouseholdMemberAdded = 'household_member_added';
    case AdminGranted = 'admin_granted';
    case AdminRevoked = 'admin_revoked';
    case UserDisabled = 'user_disabled';
    case UserEnabled = 'user_enabled';
    case JointAccountReceived = 'joint_account_received';

    public function label(): string
    {
        return match ($this) {
            self::UserCreated => 'Compte utilisateur créé',
            self::PasswordReset => 'Mot de passe réinitialisé, sessions fermées',
            self::TwoFactorRemoved => 'Double authentification retirée',
            self::HouseholdChanged => 'Foyer modifié',
            self::HouseholdMemberAdded => 'Nouveau membre dans le foyer',
            self::AdminGranted => 'Rôle administrateur accordé',
            self::AdminRevoked => 'Rôle administrateur retiré',
            self::UserDisabled => 'Compte désactivé, sessions fermées',
            self::UserEnabled => 'Compte réactivé',
            self::JointAccountReceived => 'Responsabilité d’un compte joint reçue',
        };
    }
}
