import { beforeEach, describe, expect, it } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { useAuthStore } from '@/stores/authStore';
import { usePermission } from '@/composables/usePermission';

describe('usePermission & Maker-Checker UI enforcement', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
  });

  it('enforces permission matrix for ACCOUNTING_OPERATOR vs REPORT_VIEWER', () => {
    const auth = useAuthStore();
    auth.user = {
      id: 10,
      name: 'Operator Ma’arif',
      email: 'operator@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'PCNU Cilacap' },
      roles: ['ACCOUNTING_OPERATOR'],
      permissions: ['bank.view', 'bank.import', 'journal.view', 'journal.create', 'report.view'],
    };

    const { hasPermission, canApproveRecord } = usePermission();
    expect(hasPermission('bank.import')).toBe(true);
    expect(hasPermission('report.export')).toBe(false);
    expect(hasPermission('journal.approve')).toBe(false);

    const approvalCheck = canApproveRecord('journal.approve', 99);
    expect(approvalCheck.allowed).toBe(false);
  });

  it('blocks self-approval even for SUPER_ADMIN (DEC-002 zero bypass)', () => {
    const auth = useAuthStore();
    auth.user = {
      id: 1,
      name: 'Super Admin',
      email: 'admin@maarif.or.id',
      organization: { id: 1, code: 'PCNU', name: 'PCNU Cilacap' },
      roles: ['SUPER_ADMIN'],
      permissions: [],
    };

    const { hasPermission, canApproveRecord } = usePermission();
    expect(hasPermission('report.export')).toBe(true);

    const selfCheck = canApproveRecord('journal.approve', 1);
    expect(selfCheck.allowed).toBe(false);
    expect(selfCheck.reason).toContain('Segregation of Duties');

    const peerCheck = canApproveRecord('journal.approve', 2);
    expect(peerCheck.allowed).toBe(true);
  });
});
