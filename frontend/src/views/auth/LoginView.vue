<script setup lang="ts">
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Eye, EyeOff, Landmark, Lock, Mail, ShieldCheck } from 'lucide-vue-next';
import AppButton from '@/components/ui/AppButton.vue';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';
import { useNotificationStore } from '@/stores/notificationStore';
import { extractApiError } from '@/services/api';
import { triggerValidationShake } from '@/plugins/motion';
import { useTheme } from '@/composables/useTheme';
import { NAV_ITEMS } from '@/router/navigation';

const router = useRouter();
const route = useRoute();
const auth = useAuthStore();
const tenant = useTenantStore();
const notifications = useNotificationStore();
const { defaultLandingRoute } = useTheme();

const cardRef = ref<HTMLElement | null>(null);
const emailInputRef = ref<HTMLInputElement | null>(null);
const passwordInputRef = ref<HTMLInputElement | null>(null);

const email = ref('');
const password = ref('');
const showPassword = ref(false);
const emailError = ref('');
const passwordError = ref('');
const formError = ref('');
const emailTouched = ref(false);
const passwordTouched = ref(false);

function validateEmail() {
  const val = email.value.trim();
  if (!val) {
    emailError.value = 'Alamat email wajib diisi.';
  } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val)) {
    emailError.value = 'Format email tidak valid.';
  } else {
    emailError.value = '';
  }
}

function validatePassword() {
  if (!password.value) {
    passwordError.value = 'Kata sandi wajib diisi.';
  } else if (password.value.length < 6) {
    passwordError.value = 'Kata sandi minimal 6 karakter.';
  } else {
    passwordError.value = '';
  }
}

async function handleSubmit() {
  emailTouched.value = true;
  passwordTouched.value = true;
  formError.value = '';
  validateEmail();
  validatePassword();

  if (emailError.value) {
    triggerValidationShake(cardRef.value);
    emailInputRef.value?.focus();
    return;
  }

  if (passwordError.value) {
    triggerValidationShake(cardRef.value);
    passwordInputRef.value?.focus();
    return;
  }

  try {
    const user = await auth.login(email.value.trim(), password.value);
    tenant.setActiveOrganization(user.active_organization ?? user.organization ?? null);
    await Promise.allSettled([tenant.loadOrganizations(), tenant.loadFiscalPeriods()]);
    notifications.push(`Selamat datang, ${user.name}.`, 'good');
    const landingNav = NAV_ITEMS.find((item) => item.to === defaultLandingRoute.value);
    const canVisitLanding =
      !landingNav ||
      landingNav.permissions.length === 0 ||
      user.roles?.includes('SUPER_ADMIN') ||
      landingNav.permissions.some((p) => user.permissions?.includes(p));
    const fallbackLanding = canVisitLanding ? defaultLandingRoute.value : '/dashboard';
    const redirectTarget = typeof route.query.redirect === 'string' ? route.query.redirect : fallbackLanding;
    router.replace(redirectTarget);
  } catch (err) {
    const info = extractApiError(err);
    formError.value = info.fieldErrors?.email?.[0] ?? info.message;
    triggerValidationShake(cardRef.value);
  }
}
</script>

<template>
  <div
    class="min-h-dvh bg-[var(--side)] text-[var(--side-ink)] flex items-center justify-center p-4 sm:p-6 relative overflow-hidden"
  >
    <div
      class="w-full max-w-[960px] flex flex-col md:flex-row items-stretch justify-center gap-6 relative z-10"
    >
      <!-- Left Showcase Panel (Embrix .signin__art, visible >=768px) -->
      <aside
        aria-hidden="true"
        class="side-scope hidden md:flex flex-col justify-between gap-6 w-[min(420px,42vw)] rounded-[26px] bg-[var(--side-2)] p-[30px] shadow-[inset_0_0_0_1px_var(--side-line),var(--shadow-lg)]"
      >
        <div class="flex items-center gap-3">
          <span
            class="w-10 h-10 rounded-[11px] grid place-items-center bg-[var(--accent)] text-[var(--accent-ink)] shadow-[var(--glow)] shrink-0"
          >
            <Landmark class="w-5 h-5" />
          </span>
          <div>
            <div class="text-[length:var(--fs-lg)] font-bold text-[var(--side-ink)]">LP Ma'arif NU</div>
            <div class="text-[length:var(--fs-xs)] font-semibold text-[var(--accent-on-side)]">
              PCNU Kabupaten Cilacap
            </div>
          </div>
        </div>

        <div class="maarif-hero-card p-5 space-y-3">
          <div class="hero-grid-overlay" />
          <div class="relative z-[1] flex items-center justify-between gap-2">
            <span class="text-[length:var(--fs-xs)] font-bold uppercase tracking-wider opacity-80">
              Ilustrasi Kontrol Kas
            </span>
            <span class="hero-chip">Tied GL 11xx</span>
          </div>
          <div class="relative z-[1] text-[length:var(--fs-2xl)] font-bold tracking-tight">
            Single Core GL &amp; Subledger
          </div>
          <p class="relative z-[1] text-[length:var(--fs-xs)] opacity-85 leading-relaxed">
            Rekonsiliasi mutasi bank, pelacakan dana terikat (21xx), dan piutang madrasah (1210) dalam satu alur audit.
          </p>
        </div>

        <div class="space-y-1.5">
          <p class="text-[length:var(--fs-xl)] font-semibold tracking-tight text-[var(--side-ink)] leading-snug">
            Setiap kas madrasah dalam satu pusat kendali.
          </p>
          <p class="text-[length:var(--fs-xs)] text-[var(--side-muted)]">
            Maker-Checker &amp; isolasi tenant organisasi terlindungi secara menyeluruh.
          </p>
        </div>
      </aside>

      <!-- Right Auth Form Card (Embrix .signin__card) -->
      <div
        ref="cardRef"
        class="w-full max-w-[440px] rounded-[26px] bg-[var(--card)] text-[var(--ink)] p-6 sm:p-[30px] shadow-[var(--shadow-lg)] ring-1 ring-inset ring-[var(--line-2)] flex flex-col justify-center"
      >
        <div class="flex items-center gap-3 mb-5 md:hidden">
          <div
            class="w-11 h-11 rounded-[12px] grid place-items-center bg-[var(--accent)] text-[var(--accent-ink)] shadow-[var(--glow)] shrink-0"
          >
            <Landmark class="w-5 h-5" aria-hidden="true" />
          </div>
          <div>
            <div class="text-[length:var(--fs-lg)] font-bold text-[var(--ink)]">LP Ma'arif NU</div>
            <div class="text-[length:var(--fs-xs)] font-semibold text-[var(--accent-text)]">
              PCNU Kabupaten Cilacap
            </div>
          </div>
        </div>

        <div class="mb-6">
          <h1 class="text-[length:var(--fs-3xl)] font-semibold tracking-tight text-[var(--ink)]">
            Sistem Keuangan LP Ma'arif NU
          </h1>
          <p class="text-[length:var(--fs-md)] text-[var(--muted)] mt-1">
            Masuk untuk melanjutkan sesi kerja akuntansi organisasi
          </p>
        </div>

        <form novalidate class="space-y-4" @submit.prevent="handleSubmit">
          <div
            v-if="formError"
            role="alert"
            aria-live="assertive"
            class="rounded-xl bg-[var(--bad-soft)] text-[var(--bad)] px-3.5 py-2.5 text-[length:var(--fs-xs)] font-semibold"
          >
            {{ formError }}
          </div>

          <div class="space-y-1.5">
            <label for="login-email" class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]">
              Alamat Email <span aria-hidden="true" class="text-[var(--bad)]">*</span>
            </label>
            <div class="relative flex items-center">
              <Mail
                class="w-4 h-4 text-[var(--muted)] absolute left-3.5 pointer-events-none"
                aria-hidden="true"
              />
              <input
                ref="emailInputRef"
                id="login-email"
                v-model="email"
                name="email"
                type="email"
                required
                autocomplete="username"
                autocorrect="off"
                autocapitalize="none"
                spellcheck="false"
                enterkeyhint="next"
                placeholder="nama@maarifcilacap.or.id"
                :aria-invalid="emailError ? 'true' : undefined"
                :aria-describedby="emailError ? 'login-email-err' : undefined"
                class="maarif-input !pl-10"
                @blur="
                  emailTouched = true;
                  validateEmail();
                "
                @input="
                  if (emailError) validateEmail();
                  formError = '';
                "
              />
            </div>
            <p v-if="emailTouched && emailError" id="login-email-err" class="text-[length:var(--fs-xs)] font-medium text-[var(--bad)]">
              {{ emailError }}
            </p>
          </div>

          <div class="space-y-1.5">
            <label for="login-password" class="block text-[length:var(--fs-xs)] font-semibold text-[var(--ink-2)]">
              Kata Sandi <span aria-hidden="true" class="text-[var(--bad)]">*</span>
            </label>
            <div class="relative flex items-center">
              <Lock
                class="w-4 h-4 text-[var(--muted)] absolute left-3.5 pointer-events-none"
                aria-hidden="true"
              />
              <input
                ref="passwordInputRef"
                id="login-password"
                v-model="password"
                name="password"
                :type="showPassword ? 'text' : 'password'"
                required
                minlength="6"
                autocomplete="current-password"
                enterkeyhint="done"
                placeholder="Masukkan kata sandi"
                :aria-invalid="passwordError ? 'true' : undefined"
                :aria-describedby="passwordError ? 'login-pass-err' : undefined"
                class="maarif-input !pl-10 !pr-11"
                @blur="
                  passwordTouched = true;
                  validatePassword();
                "
                @input="
                  if (passwordError) validatePassword();
                  formError = '';
                "
              />
              <button
                type="button"
                :aria-pressed="showPassword"
                :aria-label="showPassword ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'"
                class="absolute right-2 w-8 h-8 rounded-lg grid place-items-center text-[var(--muted)] hover:text-[var(--ink)] hover:bg-[var(--well)] cursor-pointer transition-colors"
                @click="showPassword = !showPassword"
              >
                <EyeOff v-if="showPassword" class="w-4 h-4" aria-hidden="true" />
                <Eye v-else class="w-4 h-4" aria-hidden="true" />
              </button>
            </div>
            <p
              v-if="passwordTouched && passwordError"
              id="login-pass-err"
              class="text-[length:var(--fs-xs)] font-medium text-[var(--bad)]"
            >
              {{ passwordError }}
            </p>
          </div>

          <div class="pt-1">
            <AppButton
              type="submit"
              variant="primary"
              size="lg"
              magnetic
              :loading="auth.loading"
              class="w-full"
            >
              Masuk ke Sistem
            </AppButton>
          </div>
        </form>

        <div class="mt-5 pt-4 border-t border-[var(--line)] flex items-center gap-2 text-[length:var(--fs-xs)] text-[var(--muted)]">
          <ShieldCheck class="w-4 h-4 text-[var(--accent-text)] shrink-0" aria-hidden="true" />
          <span>Autentikasi terenkripsi Sanctum &amp; isolasi organisasi aktif.</span>
        </div>
      </div>
    </div>
  </div>
</template>
