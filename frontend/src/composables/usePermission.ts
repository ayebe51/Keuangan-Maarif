import { computed } from 'vue';
import { useAuthStore } from '@/stores/authStore';
import type { RoleName } from '@/types/auth';

export function usePermission() {
  const auth = useAuthStore();

  const isSuperAdmin = computed(() => auth.roles.includes('SUPER_ADMIN'));

  const hasRole = (role: RoleName | string): boolean => auth.roles.includes(role);

  const hasPermission = (permission: string): boolean => {
    if (isSuperAdmin.value) return true;
    return auth.permissions.includes(permission);
  };

  const hasAnyPermission = (permissions: string[]): boolean => {
    if (permissions.length === 0) return true;
    if (isSuperAdmin.value) return true;
    return permissions.some((perm) => auth.permissions.includes(perm));
  };

  const hasAllPermissions = (permissions: string[]): boolean => {
    if (isSuperAdmin.value) return true;
    return permissions.every((perm) => auth.permissions.includes(perm));
  };

  /**
   * Strict Maker-Checker UI check (DEC-002):
   * Zero SuperAdmin bypass — self-approval is always blocked when createdBy === currentUserId.
   */
  const canApproveRecord = (
    requiredPermission: string,
    createdById: number | null | undefined
  ): { allowed: boolean; reason: string | null } => {
    if (!hasPermission(requiredPermission)) {
      return {
        allowed: false,
        reason: `Memerlukan izin ${requiredPermission}`,
      };
    }

    if (
      createdById !== null &&
      createdById !== undefined &&
      auth.user?.id !== undefined &&
      Number(createdById) === Number(auth.user.id)
    ) {
      return {
        allowed: false,
        reason: 'Pembuat transaksi tidak boleh menyetujui transaksinya sendiri (Segregation of Duties)',
      };
    }

    return { allowed: true, reason: null };
  };

  return {
    isSuperAdmin,
    hasRole,
    hasPermission,
    hasAnyPermission,
    hasAllPermissions,
    canApproveRecord,
  };
}
