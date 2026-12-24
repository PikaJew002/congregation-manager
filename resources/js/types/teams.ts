export type TeamRole = 'owner' | 'super_admin' | 'member';

export type CongregationLogo = {
    url: string;
    width: number;
    height: number;
    /** The color the logo sits on, already part of the image. Null for a badge with its own shape. */
    backdrop: string | null;
};

/** Who a public page is from. */
export type PageCongregation = {
    name: string;
    themeColor: string | null;
    logo: CongregationLogo | null;
};

export type Team = {
    id: number;
    name: string;
    slug: string;
    isPersonal: boolean;
    role?: TeamRole;
    roleLabel?: string;
    isCurrent?: boolean;
    timezone?: string;
    logo?: CongregationLogo | null;
};

export type TeamMember = {
    id: number;
    name: string;
    email: string;
    avatar?: string | null;
    role: TeamRole;
    role_label: string;
    modules?: string[];
};

export type CongregationModule = {
    key: string;
    name: string;
    enabled: boolean;
};

export type TeamInvitation = {
    code: string;
    email: string;
    role: TeamRole;
    role_label: string;
    created_at: string;
};

export type TeamInvitationContext = {
    code: string;
    teamName: string;
    email?: string;
};

export type DashboardInvitation = {
    code: string;
    inviterName: string;
    team: {
        name: string;
        slug: string;
    };
};

export type TeamPermissions = {
    canUpdateTeam: boolean;
    canDeleteTeam: boolean;
    canAddMember: boolean;
    canUpdateMember: boolean;
    canRemoveMember: boolean;
    canCreateInvitation: boolean;
    canCancelInvitation: boolean;
};

export type RoleOption = {
    value: TeamRole;
    label: string;
};
