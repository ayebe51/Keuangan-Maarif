<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { Building2, Calendar, KeyRound, LogOut, ShieldCheck } from 'lucide-vue-next';
import AppCard from '@/components/ui/AppCard.vue';
import AppButton from '@/components/ui/AppButton.vue';
import StatusPill from '@/components/ui/StatusPill.vue';
import { extractApiError } from '@/services/api';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import { usePermission } from '@/composables/usePermission';
import { formatRoleLabel } from '@/types/admin';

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

const roleLabelsText = computed(() =>
  auth.roles.length > 0 ? auth.roles.map((r) => formatRoleLabel(r)).join(', ') : 'Pengguna'
);

const periodStatusMeta = computed<{ tone: 'good' | 'warn' | 'bad' | 'neutral'; label: string }>(() => {
  const status = tenant.activePeriod?.status;
  if (status === 'open') return { tone: 'good', label: 'OPEN' };
  if (status === 'soft_close') return { tone: 'warn', label: 'SOFT CLOSE' };
  if (status === 'closed') return { tone: 'bad', label: 'CLOSED' };
  if (status === 'locked') return { tone: 'bad', label: 'LOCKED' };
  return { tone: 'neutral', label: 'BELUM AKTIF' };
});

const passwordForm = reactive({
  current_password: '',
  password: '',
  password_confirmation: '',
});
const passwordSubmitting = ref(false);
const passwordError = ref<string | null>(null);

async function handleChangePassword() {
  passwordError.value = null;
  if (!passwordForm.current_password || !passwordForm.password || !passwordForm.password_confirmation) {
    passwordError.value = 'Seluruh kolom kata sandi wajib diisi.';
    return;
  }
  if (passwordForm.password.length < 8) {
    passwordError.value = 'Kata sandi baru minimal 8 karakter.';
    return;
  }
  if (passwordForm.password !== passwordForm.password_confirmation) {
    passwordError.value = 'Konfirmasi kata sandi baru tidak cocok.';
    return;
  }
  if (passwordForm.password === passwordForm.current_password) {
    passwordError.value = 'Kata sandi baru harus berbeda dari kata sandi saat ini.';
    return;
  }

  passwordSubmitting.value = true;
  try {
    const res = await auth.changePassword({
      current_password: passwordForm.current_password,
      password: passwordForm.password,
      password_confirmation: passwordForm.password_confirmation,
    });
    passwordForm.current_password = '';
    passwordForm.password = '';
    passwordForm.password_confirmation = '';
    notifications.push(res.message, 'good');
  } catch (err) {
    const info = extractApiError(err);
    passwordError.value =
      info.fieldErrors?.current_password?.[0] ??
      info.fieldErrors?.password?.[0] ??
      info.message;
  } finally {
    passwordSubmitting.value = false;
  }
}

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
          <span>{{ roleLabelsText }}</span>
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
          Peran Operasional
        </span>
        <div class="maarif-input flex items-center text-[var(--ink)]">
          {{ roleLabelsText }}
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
        <StatusPill :tone="periodStatusMeta.tone">
          <Calendar class="w-3.5 h-3.5" aria-hidden="true" />
          {{ periodStatusMeta.label }}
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

      <form
        novalidate
        class="pt-4 border-t border-[var(--line)] space-y-3"
        @submit.prevent="handleChangePassword"
      >
        <div class="flex items-center gap-2">
          <KeyRound class="w-4 h-4 text-[var(--accent-text)] shrink-0" aria-hidden="true" />
          <div>
            <b class="block text-[length:var(--fs-sm)] font-semibold text-[var(--ink)]">
              Ubah Kata Sandi Akun
            </b>
            <small class="block text-[length:var(--fs-xs)] text-[var(--muted)]">
              Perbarui kata sandi Anda secara mandiri; sesi login di perangkat lain akan otomatis dicabut.
            </small>
          </div>
        </div>

        <div
          v-if="passwordError"
          role="alert"
          class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] px-3.5 py-2.5 text-[length:var(--fs-xs)] font-semibold"
        >
          {{ passwordError }}
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
          <div class="space-y-1.5">
            <label for="prof-current-password" class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]">
              Kata Sandi Saat Ini
            </label>
            <input
              id="prof-current-password"
              v-model="passwordForm.current_password"
              type="password"
              autocomplete="current-password"
              placeholder="Masukkan sandi saat ini"
              class="maarif-input"
            />
          </div>
          <div class="space-y-1.5">
            <label for="prof-new-password" class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]">
              Kata Sandi Baru
            </label>
            <input
              id="prof-new-password"
              v-model="passwordForm.password"
              type="password"
              autocomplete="new-password"
              placeholder="Minimal 8 karakter"
              class="maarif-input"
            />
          </div>
          <div class="space-y-1.5">
            <label for="prof-confirm-password" class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]">
              Konfirmasi Sandi Baru
            </label>
            <input
              id="prof-confirm-password"
              v-model="passwordForm.password_confirmation"
              type="password"
              autocomplete="new-password"
              placeholder="Ulangi kata sandi baru"
              class="maarif-input"
            />
          </div>
        </div>

        <div class="flex justify-end">
          <AppButton type="submit" variant="primary" size="sm" :loading="passwordSubmitting">
            Simpan Kata Sandi Baru
          </AppButton>
        </div>
      </form>

      <div class="pt-4 border-t border-[var(--line)] flex flex-wrap items-center justify-between gap-3">
        <p class="text-[length:var(--fs-xs)] text-[var(--muted)]">
          Penetapan peran dan status akun operasional dikelola oleh Sekretaris / Administrator pada modul Pengguna &amp; Audit.
        </p>
        <AppButton variant="danger" size="md" @click="handleLogout">
          <LogOut class="w-4 h-4" aria-hidden="true" />
          Keluar dari Sesi
        </AppButton>
      </div>
    </div>
  </AppCard>
</template>
