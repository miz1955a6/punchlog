import { Link, usePage } from '@inertiajs/react';
import {
    Briefcase,
    CalendarDays,
    CheckSquare,
    Clock,
    FilePen,
    Lock,
    TriangleAlert,
    UserCog,
    Users,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { index as assignmentsIndex } from '@/routes/admin/assignments';
import { index as closingsIndex } from '@/routes/admin/closings';
import { index as usersIndex } from '@/routes/admin/users';
import { index as alertsIndex } from '@/routes/alerts';
import { index as approvalsIndex } from '@/routes/approvals';
import { index as attendanceIndex } from '@/routes/attendance';
import { index as correctionsIndex } from '@/routes/corrections';
import { index as membersIndex } from '@/routes/members';
import type { NavItem } from '@/types';

export function AppSidebar() {
    const { auth } = usePage().props;

    const mainNavItems: NavItem[] = [
        {
            title: '打刻',
            href: dashboard(),
            icon: Clock,
        },
        {
            title: '勤怠',
            href: attendanceIndex(),
            icon: CalendarDays,
        },
        {
            title: '修正申請',
            href: correctionsIndex(),
            icon: FilePen,
        },
        // 承認メニューは F-02 の閲覧境界を持つロールのみ (ADR-0009)
        ...(auth.user.role !== 'employee'
            ? [
                  {
                      title: '承認',
                      href: approvalsIndex(),
                      icon: CheckSquare,
                  },
                  {
                      title: 'メンバー',
                      href: membersIndex(),
                      icon: Users,
                  },
                  {
                      title: 'アラート',
                      href: alertsIndex(),
                      icon: TriangleAlert,
                  },
              ]
            : []),
        ...(auth.user.role === 'admin'
            ? [
                  {
                      title: '月次締め',
                      href: closingsIndex(),
                      icon: Lock,
                  },
                  {
                      title: 'アサイン',
                      href: assignmentsIndex(),
                      icon: Briefcase,
                  },
                  {
                      title: 'ユーザー',
                      href: usersIndex(),
                      icon: UserCog,
                  },
              ]
            : []),
    ];

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
