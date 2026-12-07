import { createRouter, createWebHistory } from 'vue-router';
import { crmGet, crmQueryClient } from './composables/useCrmSession.js';

const viewLoaders = {
  dashboard: () => import('./views/DashboardView.vue'),
  customers: () => import('./views/CustomersView.vue'),
  products: () => import('./views/ProductsView.vue'),
  pipeline: () => import('./views/PipelineView.vue'),
  'customer-360': () => import('./views/Customer360View.vue'),
  map: () => import('./views/MapView.vue'),
  profile: () => import('./views/MobileProfileView.vue'),
  'quick-add': () => import('./views/QuickAddView.vue'),
  visits: () => import('./views/VisitsView.vue'),
  quotations: () => import('./views/QuotationsView.vue'),
  plans: () => import('./views/PlansView.vue'),
  followups: () => import('./views/FollowupsView.vue'),
  'erp-requests': () => import('./views/ErpRequestsView.vue'),
  matching: () => import('./views/MatchingView.vue'),
  'erp-customers': () => import('./views/ErpCustomersView.vue'),
  sync: () => import('./views/SyncMonitorView.vue'),
  members: () => import('./views/MembersView.vue'),
  'line-inbox': () => import('./views/LineInboxView.vue'),
  loyalty: () => import('./views/LoyaltyView.vue'),
  rewards: () => import('./views/CrmRewardsView.vue'),
  member: () => import('./views/MemberLoyaltyView.vue'),
  reports: () => import('./views/ReportsView.vue'),
  settings: () => import('./views/SettingsView.vue'),
  'health-check': () => import('./views/SystemHealthView.vue'),
  more: () => import('./views/MoreView.vue'),
};

export const CRM_ROUTES = [
  { path: '/', redirect: '/dashboard' },
  { path: '/dashboard', name: 'dashboard', component: viewLoaders.dashboard, meta: { label: 'วันนี้' } },
  { path: '/customers', name: 'customers', component: viewLoaders.customers, meta: { label: 'ลูกค้า' } },
  { path: '/products', name: 'products', component: viewLoaders.products, meta: { label: 'สินค้าและราคา' } },
  { path: '/pipeline', name: 'pipeline', component: viewLoaders.pipeline, meta: { label: 'โอกาสการขาย' } },
  {
    path: '/customer-360/:id?',
    name: 'customer-360',
    component: viewLoaders['customer-360'],
    meta: { label: 'ข้อมูลลูกค้าแบบละเอียด', navPath: '/customer-360' },
  },
  { path: '/map', name: 'map', component: viewLoaders.map, meta: { label: 'แผนที่ร้าน' } },
  { path: '/profile', name: 'profile', component: viewLoaders.profile, meta: { label: 'โปรไฟล์ & ข้อมูลค้างส่ง' } },
  { path: '/quick-add', name: 'quick-add', component: viewLoaders['quick-add'], meta: { label: 'เพิ่มร้านใหม่' } },
  { path: '/visits', name: 'visits', component: viewLoaders.visits, meta: { label: 'ออกตลาด' } },
  { path: '/quotations', name: 'quotations', component: viewLoaders.quotations, meta: { label: 'ใบเสนอราคา' } },
  { path: '/plans', name: 'plans', component: viewLoaders.plans, meta: { label: 'แผนออกตลาด' } },
  { path: '/followups', name: 'followups', component: viewLoaders.followups, meta: { label: 'งานติดตามผล' } },
  {
    path: '/erp-requests',
    name: 'erp-requests',
    component: viewLoaders['erp-requests'],
    meta: { label: 'คำขอเปิดรหัส ERP', adminOnly: true },
  },
  {
    path: '/matching',
    name: 'matching',
    component: viewLoaders.matching,
    meta: { label: 'จับคู่ลูกค้ากับ ERP', adminOnly: true },
  },
  {
    path: '/erp-customers',
    name: 'erp-customers',
    component: viewLoaders['erp-customers'],
    meta: { label: 'ลูกค้าใน ERP' },
  },
  { path: '/sync', name: 'sync', component: viewLoaders.sync, meta: { label: 'สถานะดึงข้อมูล ERP', adminOnly: true } },
  {
    path: '/members',
    name: 'members',
    component: viewLoaders.members,
    meta: { label: 'ทะเบียนสมาชิก', adminOnly: true },
  },
  { path: '/line-inbox', name: 'line-inbox', component: viewLoaders['line-inbox'], meta: { label: 'แชทลูกค้า LINE OA' } },
  { path: '/member-registration', redirect: '/line-inbox' },
  { path: '/member-portal', redirect: '/line-inbox' },
  { path: '/loyalty', name: 'loyalty', component: viewLoaders.loyalty, meta: { label: 'กติกาแต้ม', adminOnly: true } },
  { path: '/rewards', name: 'rewards', component: viewLoaders.rewards, meta: { label: 'ของรางวัล', adminOnly: true } },
  {
    path: '/member',
    name: 'member',
    component: viewLoaders.member,
    meta: { label: 'สมาชิก & คะแนน', adminOnly: true, hiddenInNav: true },
  },
  { path: '/reports', name: 'reports', component: viewLoaders.reports, meta: { label: 'รายงานยอดขาย' } },
  {
    path: '/presentation/visits',
    name: 'visit-presentation',
    component: () => import('./views/VisitPresentationView.vue'),
    meta: { label: 'นำเสนอออกตลาด', presentation: true, hiddenInNav: true },
  },
  {
    path: '/settings',
    name: 'settings',
    component: viewLoaders.settings,
    meta: { label: 'ตั้งค่า & ผู้ใช้งาน', adminOnly: true },
  },
  {
    path: '/health-check',
    alias: ['/api-status', '/health'],
    name: 'health-check',
    component: viewLoaders['health-check'],
    meta: { label: 'สถานะระบบ & API', adminOnly: true },
  },
  { path: '/more', name: 'more', component: viewLoaders.more, meta: { label: 'เพิ่มเติม', hiddenInNav: true } },
  { path: '/:pathMatch(.*)*', redirect: '/dashboard' },
];

export const router = createRouter({
  history: createWebHistory(),
  routes: CRM_ROUTES,
  scrollBehavior(_to, _from, saved) {
    if (saved) return saved;
    return { top: 0 };
  },
});

const prefetchedViews = new Set();

export function prefetchRouteView(name, { withData = false } = {}) {
  const loader = viewLoaders[name];
  if (loader && !prefetchedViews.has(name)) {
    prefetchedViews.add(name);
    loader().catch(() => {
      prefetchedViews.delete(name);
    });
  }
  if (!withData) return;

  if (name === 'dashboard') {
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'plans'],
      queryFn: ({ signal }) => crmGet('/plans', { signal }),
    });
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'tasks'],
      queryFn: ({ signal }) => crmGet('/tasks', { signal }),
    });
  } else if (name === 'customers') {
    crmQueryClient.prefetchQuery({
      queryKey: [
        'crm',
        'master',
        { page: 1, perPage: 25, q: '', masterFilter: 'all', erpStatus: 'all', leadStage: '' },
      ],
      queryFn: ({ signal }) =>
        crmGet('/customer-master?paginate=1&page=1&per_page=25&sort=code_asc&filter=all', { signal }),
    });
  } else if (name === 'pipeline') {
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'pipeline-leads'],
      queryFn: ({ signal }) => crmGet('/leads', { signal }),
    });
  } else if (name === 'erp-requests') {
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'erp-creation-requests'],
      queryFn: ({ signal }) => crmGet('/customer-master/erp-creation-requests', { signal }),
    });
  } else if (name === 'matching') {
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'match-candidates', 'pending'],
      queryFn: ({ signal }) => crmGet('/customer-master/match-candidates?status=pending', { signal }),
    });
  } else if (name === 'members') {
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'members-registry', ''],
      queryFn: ({ signal }) => crmGet('/members', { signal }),
    });
  } else if (name === 'settings') {
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'settings-overview'],
      queryFn: ({ signal }) => crmGet('/settings/overview', { signal }),
    });
  } else if (name === 'products') {
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'product-catalog', '', '', 1, 50],
      queryFn: ({ signal }) => crmGet('/product-catalog?page=1&per_page=50', { signal }),
    });
  } else if (name === 'quotations') {
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'quotations', ''],
      queryFn: ({ signal }) => crmGet('/quotations', { signal }),
    });
  } else if (name === 'sync') {
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'sync-status'],
      queryFn: ({ signal }) => crmGet('/sync-monitor/status', { signal }),
    });
  } else if (name === 'reports') {
    const now = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    const fromIso = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-01`;
    const toIso = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'sales-dimensions', 'BPLUS'],
      queryFn: ({ signal }) => crmGet('/reports/sales-dimensions?source_system=BPLUS', { signal }),
    });
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'customer-sales-matrix', fromIso, toIso, '', '', 'day', '', 1],
      queryFn: ({ signal }) =>
        crmGet(
          `/reports/customer-sales-matrix?from=${fromIso}&to=${toIso}&source_system=BPLUS&route_code=&salesperson_code=&period=day&q=&page=1&per_page=200`,
          { signal }
        ),
    });
    crmQueryClient.prefetchQuery({
      queryKey: ['crm', 'recon', fromIso, toIso],
      queryFn: ({ signal }) => crmGet(`/reports/reconciliation?from=${fromIso}&to=${toIso}&format=json`, { signal }),
    });
  }
}

const NEXT_LIKELY = {
  dashboard: ['customers', 'products', 'quotations', 'reports', 'visits'],
  customers: ['customer-360', 'visits', 'quotations', 'map'],
  pipeline: ['quotations', 'customers', 'erp-requests', 'matching'],
  'erp-requests': ['matching', 'customer-360', 'erp-customers'],
  matching: ['customer-360', 'erp-requests', 'erp-customers'],
  members: ['loyalty', 'rewards', 'line-inbox'],
  visits: ['quotations', 'followups', 'plans', 'map'],
  reports: ['customers', 'dashboard', 'settings'],
  products: ['quotations', 'customers', 'dashboard'],
};

let idleTimer = null;
export function scheduleIdlePrefetch(currentName) {
  if (typeof window === 'undefined') return;
  if (idleTimer) clearTimeout(idleTimer);
  const nextNames = NEXT_LIKELY[currentName] || ['customers', 'visits'];
  idleTimer = setTimeout(() => {
    nextNames.forEach((n) => prefetchRouteView(n, { withData: false }));
  }, 500);
}
