<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { Building2, Calendar, LogOut, ShieldCheck } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import { usePermission } from '@/composables/usePermission';

const router = useRouter();
const auth = useAuthStore();
const tenant = useTenantStore();
const notifications = useNotificationStore();
const { isSuperAdmin } = usePermission();

const userInitials = computed(() => {
  const name = auth.user?.name ?? 'LM';
  return name
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('');
});

const activeOrgName = computed(
  () => tenant.activeOrganization?.name ?? auth.user?.organization?.name ?? 'LP Ma\'arif NU PCNU Cilacap'
);

async function handleOrganizationChange(event: Event) {
  const orgId = Number((event.target as HTMLSelectElement).value);
  if (!orgId) return;
  try {
    await tenant.switchOrganization(orgId);
    notifications.push('Konteks organisasi aktif berhasil diperbarui.', 'good');
  } catch {
    notifications.push('Gagal mengganti organisasi aktif.', 'bad');
  }
}

async function handleLogout() {
  await auth.logout();
  tenant.reset();
  router.push('/login');
}
</script>

<template>
  <AppCard class="setcard">
    <div class="profhead">
      <span
        class="w-16 h-16 rounded-full grid place-items-center bg-[var(--accent)] text-[var(--accent-ink)] text-[length:var(--fs-2xl)] font-bold shadow-[var(--glow)] shrink-0"
        aria-hidden="true"
      >
        {{ userInitials }}
      </span>
      <div class="min-w-0">
        <b class="text-[length:var(--fs-2xl)] font-bold text-[var(--ink)] block truncate">
          {{ auth.user?.name ?? 'Pengguna' }}
        </b>
        <small class="text-[length:var(--fs-sm)] text-[var(--muted)] flex flex-wrap items-center gap-2 mt-1">
          <span>{{ auth.roles.join(', ') || 'USER' }}</span>
          <span aria-hidden="true">·</span>
          <span>{{ activeOrgName }}</span>
          <StatusPill :tone="auth.isAuthenticated ? 'good' : 'neutral'">
            {{ auth.isAuthenticated ? 'Sesi Aktif' : 'Nonaktif' }}
          </StatusPill>
        </small>
      </div>
    </div>

    <div class="formgrid">
      <div class="space-y-1.5">
        <span class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]">
          Nama Lengkap
        </span>
        <div class="maarif-input flex items-center text-[var(--ink)]">
          {{ auth.user?.name ?? '—' }}
        </div>
      </div>

      <div class="space-y-1.5">
        <span class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]">
          Peran RBAC
        </span>
        <div class="maarif-input flex items-center text-[var(--ink)]">
          {{ auth.roles.join(', ') || '—' }}
        </div>
      </div>

      <div class="space-y-1.5">
        <span class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]">
          Alamat Email
        </span>
        <div class="maarif-input flex items-center text-[var(--ink)]">
          {{ auth.user?.email ?? '—' }}
        </div>
      </div>

      <div class="space-y-1.5">
        <label
          v-if="isSuperAdmin && tenant.organizations.length > 1"
          for="prof-org-switch"
          class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]"
        >
          Organisasi Aktif
        </label>
        <span v-else class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]">
          Organisasi Aktif
        </span>
        <select
          v-if="isSuperAdmin && tenant.organizations.length > 1"
          id="prof-org-switch"
          class="maarif-input"
          :value="tenant.activeOrganizationId ?? ''"
          @change="handleOrganizationChange"
        >
          <option v-for="org in tenant.organizations" :key="org.id" :value="org.id">
            {{ org.name }}
          </option>
        </select>
        <div v-else class="maarif-input flex items-center gap-2 text-[var(--ink)]">
          <Building2 class="w-4 h-4 text-[var(--muted)] shrink-0" aria-hidden="true" />
          <span class="truncate">{{ activeOrgName }}</span>
        </div>
      </div>
    </div>

    <div class="mt-5 pt-4 border-t border-[var(--line)] space-y-4">
      <div class="row-set">
        <span class="row-set__text">
          <b>Ringkasan Hak Akses RBAC</b>
          <small>
            Anda memiliki {{ auth.permissions.length }} izin modul aktif dari server.
          </small>
        </span>
        <StatusPill tone="info">
          <ShieldCheck class="w-3.5 h-3.5" aria-hidden="true" />
          {{ auth.permissions.length }} Izin
        </StatusPill>
      </div>

      <div class="row-set">
        <span class="row-set__text">
          <b>Periode Fiskal Berjalan</b>
          <small>
            {{ tenant.activePeriod?.name ?? 'Belum ada periode aktif terpilih' }}
          </small>
        </span>
        <StatusPill :tone="tenant.activePeriod?.status === 'OPEN' ? 'good' : 'warn'">
          <Calendar class="w-3.5 h-3.5" aria-hidden="true" />
          {{ tenant.activePeriod?.status ?? 'OPEN' }}
        </StatusPill>
      </div>

      <div v-if="auth.permissions.length > 0" class="flex flex-wrap gap-1.5 pt-1">
        <span
          v-for="perm in auth.permissions"
          :key="perm"
          class="px-2.5 py-1 rounded-[8px] bg-[var(--card-2)] ring-1 ring-inset ring-[var(--line)] text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]"
        >
          {{ perm }}
        </span>
      </div>

      <div class="pt-2 flex flex-wrap items-center justify-between gap-3">
        <p class="text-[length:var(--fs-xs)] text-[var(--muted)]">
          Pengelolaan kredensial akun dan penetapan peran RBAC dilakukan oleh Super Admin pada modul Pengguna &amp; Audit.
        </p>
        <AppButton variant="danger" size="md" @click="handleLogout">
          <LogOut class="w-4 h-4" aria-hidden="true" />
          Keluar dari Sesi
        </AppButton>
      </div>
    </div>
  </AppCard>
</template>
