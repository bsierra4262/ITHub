'use client';

import Link from 'next/link';
import { cn } from '@/lib/utils';
import { useAuthStore } from '@/stores/auth';
import type { Rol } from '@/types/api';

export type FacturasTab = 'emitidas' | 'proximas' | 'cobranza';

const TABS: Array<{ id: FacturasTab; label: string; href: string; roles?: Rol[] }> = [
  { id: 'emitidas', label: 'Facturas emitidas', href: '/facturas' },
  { id: 'proximas', label: 'Próximas a facturar', href: '/facturas/proximas' },
  { id: 'cobranza', label: 'Cobranza', href: '/facturas/cobranza', roles: ['admin', 'cobranzas'] },
];

/** Pestañas de la sección Facturas: lo ya emitido, lo que está por facturarse y la gestión de cobranza. */
export function FacturasTabs({ activa, contador }: { activa: FacturasTab; contador?: number }) {
  const rol = useAuthStore((s) => s.user?.rol);
  const tabs = TABS.filter((t) => !t.roles || (rol !== undefined && t.roles.includes(rol)));

  return (
    <div className="mb-4 flex gap-1 overflow-x-auto border-b border-neutral-200">
      {tabs.map((t) => (
        <Link
          key={t.id}
          href={t.href}
          className={cn(
            'flex shrink-0 items-center gap-2 border-b-2 px-4 py-2 text-sm font-medium transition-colors',
            activa === t.id
              ? 'border-primary text-primary'
              : 'border-transparent text-neutral-500 hover:text-foreground',
          )}
        >
          {t.label}
          {t.id === 'proximas' && contador !== undefined && contador > 0 && (
            <span className="rounded-full bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-700">
              {contador}
            </span>
          )}
        </Link>
      ))}
    </div>
  );
}
