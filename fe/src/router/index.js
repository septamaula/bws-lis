import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '@/stores/auth';

const LoginView = () => import('@/views/LoginView.vue');
const DashboardView = () => import('@/views/DashboardView.vue');
const EmployeePortalView = () => import('@/views/employee/EmployeePortalView.vue');

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/login',
      name: 'login',
      component: LoginView,
      meta: { guest: true },
    },
    {
      path: '/employee',
      name: 'employee',
      component: EmployeePortalView,
      meta: { requiresEmployee: true },
    },
    {
      path: '/',
      redirect: '/dashboard',
    },
    {
      path: '/dashboard',
      name: 'dashboard',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'dashboard' },
    },
    {
      path: '/tna-monitoring',
      name: 'tna-monitoring',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'tna-monitoring' },
    },
    {
      path: '/tna',
      name: 'tna',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'tna', view: 'list' },
    },
    {
      path: '/tna/create',
      name: 'tna-create',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'tna', view: 'create' },
    },
    {
      path: '/tna/main-categories',
      name: 'tna-main-categories',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'tna', view: 'main_categories' },
    },
    {
      path: '/tna/categories',
      name: 'tna-categories',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'tna', view: 'categories' },
    },
    {
      path: '/tna/years',
      name: 'tna-years',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'tna', view: 'years' },
    },
    {
      path: '/tna/budget-transfer',
      name: 'tna-budget-transfer',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'tna', view: 'budget_transfer' },
    },
    {
      path: '/tna/:id',
      name: 'tna-detail',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'tna', view: 'detail' },
    },
    {
      path: '/tna/:id/edit',
      name: 'tna-edit',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'tna', view: 'edit' },
    },
    {
      path: '/tna-history/:id?',
      redirect: '/tna-monitoring',
    },
    {
      path: '/program/competencies',
      redirect: '/competency/master',
    },
    {
      path: '/program',
      name: 'program',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'program', view: 'list' },
    },
    {
      path: '/program/create',
      name: 'program-create',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'program', view: 'create' },
    },
    {
      path: '/program/facilitator',
      name: 'program-facilitator',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'program', view: 'facilitator' },
    },
    {
      path: '/program/bi-categories',
      name: 'program-bi-categories',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'program', view: 'bi_categories' },
    },
    {
      path: '/program/:id',
      name: 'program-detail',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'program', view: 'detail' },
    },
    {
      path: '/program/:id/edit',
      name: 'program-edit',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'program', view: 'edit' },
    },
    {
      path: '/competency/:view?',
      name: 'competency',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'competency' },
    },
    {
      path: '/class',
      name: 'class',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'class', view: 'list' },
    },
    {
      path: '/class/create',
      redirect: '/class',
    },
    {
      path: '/class/locations',
      name: 'class-locations',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'class', view: 'locations' },
    },
    {
      path: '/class/materials',
      name: 'class-materials',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'class', view: 'materials' },
    },
    {
      path: '/class/:id',
      name: 'class-detail',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'class', view: 'detail' },
    },
    {
      path: '/class/:id/edit',
      name: 'class-edit',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'class', view: 'edit' },
    },
    {
      path: '/participants',
      name: 'participants',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'participants' },
    },
    {
      path: '/eval',
      name: 'eval',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'eval' },
    },
    {
      path: '/eval-master',
      name: 'eval-master',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'eval-master' },
    },
    {
      path: '/task/monitoring',
      name: 'task-monitoring',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'task', view: 'monitoring' },
    },
    {
      path: '/task',
      name: 'task',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'task', view: 'list' },
    },
    {
      path: '/task/create',
      name: 'task-create',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'task', view: 'create' },
    },
    {
      path: '/memo',
      name: 'memo',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'memo' },
    },
    {
      path: '/transaction/monitoring',
      name: 'transaction-monitoring',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'transaction', view: 'monitoring' },
    },
    {
      path: '/transaction',
      name: 'transaction',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'transaction', view: 'list' },
    },
    {
      path: '/transaction/create',
      name: 'transaction-create',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'transaction', view: 'create' },
    },
    {
      path: '/transaction/payment-details',
      name: 'transaction-payment-details',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'transaction', view: 'payment_details' },
    },
    {
      path: '/transaction/payment-forms',
      name: 'transaction-payment-forms',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'transaction', view: 'payment_forms' },
    },
    {
      path: '/transaction/payment-forms/:id',
      name: 'transaction-payment-form-detail',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'transaction', view: 'payment_form_detail' },
    },
    {
      path: '/transaction/:id',
      name: 'transaction-detail',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'transaction', view: 'detail' },
    },
    {
      path: '/transaction/:id/edit',
      name: 'transaction-edit',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'transaction', view: 'edit' },
    },
    {
      path: '/certification',
      name: 'certification',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'certification' },
    },
    {
      path: '/reporting',
      name: 'reporting',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'reporting' },
    },
    {
      path: '/rbac/:subTab?',
      name: 'rbac',
      component: DashboardView,
      meta: { requiresAuth: true, tab: 'rbac' },
    },
    {
      path: '/:pathMatch(.*)*',
      redirect: '/dashboard',
    },
  ],
});

router.beforeEach(async (to) => {
  const auth = useAuthStore();
  if (auth.token && !auth.user) {
    await auth.checkSession();
  }
  const canAdmin = auth.isAuthenticated && auth.canAccessSuperapp;
  const canEmployee = auth.isAuthenticated && auth.canAccessEmployee;

  // Admin area: employee-only accounts are bounced to the employee portal.
  if (to.meta.requiresAuth) {
    if (!auth.isAuthenticated) return { name: 'login' };
    if (!canAdmin) return canEmployee ? { name: 'employee' } : { name: 'login' };
  }
  // Employee area: admin-only accounts are bounced back to the admin panel.
  if (to.meta.requiresEmployee) {
    if (!auth.isAuthenticated) return { name: 'login' };
    if (!canEmployee) return canAdmin ? { name: 'dashboard' } : { name: 'login' };
  }
  if (to.meta.guest && auth.isAuthenticated) {
    if (canAdmin) return { name: 'dashboard' };
    if (canEmployee) return { name: 'employee' };
  }
  return true;
});

export default router;

