import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';
import { NAV_ITEMS } from '@/router/navigation';
import LoginView from '@/views/auth/LoginView.vue';
import DashboardView from '@/views/dashboard/DashboardView.vue';
import TransactionsView from '@/views/transactions/TransactionsView.vue';
import JournalsView from '@/views/journals/JournalsView.vue';
import ReceivablesView from '@/views/receivables/ReceivablesView.vue';
import TuitionView from '@/views/tuition/TuitionView.vue';
import PayrollView from '@/views/payroll/PayrollView.vue';
import PwaAttendanceScannerView from '@/views/payroll/PwaAttendanceScannerView.vue';
import FundsView from '@/views/funds/FundsView.vue';
import ReconciliationsView from '@/views/reconciliations/ReconciliationsView.vue';
import ReportsView from '@/views/reports/ReportsView.vue';
import AdminView from '@/views/admin/AdminView.vue';
import MasterDataView from '@/views/master-data/MasterDataView.vue';
import FiscalPeriodView from '@/views/periods/FiscalPeriodView.vue';
import SettingsView from '@/views/settings/SettingsView.vue';
import ModuleScaffoldView from '@/views/ModuleScaffoldView.vue';
import UnauthorizedView from '@/views/errors/UnauthorizedView.vue';
import NotFoundView from '@/views/errors/NotFoundView.vue';

const viewMap: Record<string, RouteRecordRaw['component']> = {
  dashboard: DashboardView,
  transactions: TransactionsView,
  journals: JournalsView,
  receivables: ReceivablesView,
  tuition: TuitionView,
  payroll: PayrollView,
  'pwa-absensi': PwaAttendanceScannerView,
  funds: FundsView,
  reconciliations: ReconciliationsView,
  reports: ReportsView,
  admin: AdminView,
  'master-data': MasterDataView,
  periods: FiscalPeriodView,
  settings: SettingsView,
};

const moduleRoutes: RouteRecordRaw[] = NAV_ITEMS.map((item) => ({
  path: item.to,
  name: item.id,
  component: viewMap[item.id] ?? ModuleScaffoldView,
  meta: {
    requiresAuth: item.id !== 'pwa-absensi',
    publicPwa: item.id === 'pwa-absensi',
    title: item.label,
    permissions: item.id === 'pwa-absensi' ? [] : item.permissions,
  },
}));

export const routes: RouteRecordRaw[] = [
  {
    path: '/',
    redirect: '/dashboard',
  },
  {
    path: '/login',
    name: 'login',
    component: LoginView,
    meta: { guestOnly: true, title: 'Masuk' },
  },
  ...moduleRoutes,
  {
    path: '/unauthorized',
    name: 'unauthorized',
    component: UnauthorizedView,
    meta: { requiresAuth: true, title: 'Akses Dibatasi' },
  },
  {
    path: '/:pathMatch(.*)*',
    name: 'not-found',
    component: NotFoundView,
    meta: { title: 'Tidak Ditemukan' },
  },
];

export function createAppRouter() {
  const router = createRouter({
    history: createWebHistory(),
    routes,
  });

  router.beforeEach(async (to) => {
    const auth = useAuthStore();
    const tenant = useTenantStore();

    if (auth.token && !auth.hydrated) {
      const me = await auth.fetchMe();
      if (me) {
        await tenant.bootstrapForUser(me);
      }
    }

    if (to.meta.requiresAuth && !auth.isAuthenticated) {
      return {
        path: '/login',
        query: to.fullPath !== '/dashboard' ? { redirect: to.fullPath } : undefined,
      };
    }

    if (to.meta.guestOnly && auth.isAuthenticated) {
      const canViewReports =
        auth.roles.includes('SUPER_ADMIN') || auth.permissions.includes('report.view');
      if (!canViewReports && auth.permissions.includes('payroll.pwa_scan')) {
        return { path: '/pwa-absensi' };
      }
      return { path: '/dashboard' };
    }

    if (to.path === '/dashboard' && auth.isAuthenticated) {
      const canViewReports =
        auth.roles.includes('SUPER_ADMIN') || auth.permissions.includes('report.view');
      if (!canViewReports && auth.permissions.includes('payroll.pwa_scan')) {
        return { path: '/pwa-absensi' };
      }
    }

    const requiredPerms = (to.meta.permissions as string[] | undefined) ?? [];
    if (requiredPerms.length > 0 && auth.isAuthenticated) {
      const isSuperAdmin = auth.roles.includes('SUPER_ADMIN');
      const allowed = isSuperAdmin || requiredPerms.some((p) => auth.permissions.includes(p));
      if (!allowed) {
        return { path: '/unauthorized' };
      }
    }

    return true;
  });

  return router;
}
