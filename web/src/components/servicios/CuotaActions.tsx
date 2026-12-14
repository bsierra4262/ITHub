'use client';

import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { Receipt, X, MoreHorizontal, SkipForward } from 'lucide-react';
import { toast } from 'sonner';
import { apiErrorMessage } from '@/lib/api';
import { Button } from '@/components/ui/button';
import { Dialog, DialogFooter } from '@/components/ui/dialog';
import {
  FacturarCuotaDatos,
  FacturarCuotaDetalle,
  FacturarCuotaResumen,
  FacturarCuotaVariables,
  useFacturarCuotaForm,
} from '@/components/facturas/FacturarCuotaForm';
import { useServicioMutations } from '@/hooks/useServicios';
import { useAuthStore } from '@/stores/auth';
import type { Servicio, ServicioCuota } from '@/types/servicio';

export interface CuotaActionsProps {
  servicio: Servicio;
  cuota: ServicioCuota;
  onChanged: () => void;
}

type Modal = null | 'facturar' | 'omitir' | 'cancelar';

export function CuotaActions({ servicio, cuota, onChanged }: CuotaActionsProps) {
  const user = useAuthStore((s) => s.user);
  const [modal, setModal] = useState<Modal>(null);
  const [menuOpen, setMenuOpen] = useState(false);

  const puedeAccionar = user?.rol === 'admin' || user?.rol === 'ventas';
  const puedeOmitirCancelar = user?.rol === 'admin';
  const esPendiente = cuota.estado === 'pendiente';
  const servicioActivo = servicio.estado === 'activo';

  if (!puedeAccionar || !esPendiente) return null;

  return (
    <>
      <div className="relative inline-flex">
        <Button
          variant="ghost"
          size="sm"
          onClick={() => setMenuOpen((v) => !v)}
          aria-label="Acciones"
        >
          <MoreHorizontal className="h-4 w-4" />
        </Button>
        {menuOpen && (
          <>
            <div
              className="fixed inset-0 z-10"
              onClick={() => setMenuOpen(false)}
              aria-hidden
            />
            <div className="absolute right-0 top-full z-20 mt-1 w-48 overflow-hidden rounded-lg border border-neutral-200 bg-white shadow-lg">
              <MenuItem
                disabled={!servicioActivo}
                onClick={() => {
                  setMenuOpen(false);
                  setModal('facturar');
                }}
                icon={<Receipt className="h-3.5 w-3.5" />}
                label="Facturar"
                hint={!servicioActivo ? 'El servicio no está activo' : undefined}
              />
              {puedeOmitirCancelar && (
                <>
                  <MenuItem
                    onClick={() => {
                      setMenuOpen(false);
                      setModal('omitir');
                    }}
                    icon={<SkipForward className="h-3.5 w-3.5" />}
                    label="Omitir"
                  />
                  <MenuItem
                    onClick={() => {
                      setMenuOpen(false);
                      setModal('cancelar');
                    }}
                    icon={<X className="h-3.5 w-3.5" />}
                    label="Cancelar"
                    danger
                  />
                </>
              )}
            </div>
          </>
        )}
      </div>

      <FacturarCuotaModal
        open={modal === 'facturar'}
        servicio={servicio}
        cuota={cuota}
        onClose={() => setModal(null)}
        onDone={() => {
          setModal(null);
          onChanged();
        }}
      />
      <ConfirmarEstadoModal
        open={modal === 'omitir'}
        title="Omitir cuota"
        message={`¿Marcar la cuota ${cuota.etiqueta ?? `Nº ${cuota.numero_cuota}`} como omitida?`}
        action="omitir"
        servicio={servicio}
        cuota={cuota}
        onClose={() => setModal(null)}
        onDone={() => {
          setModal(null);
          onChanged();
        }}
      />
      <ConfirmarEstadoModal
        open={modal === 'cancelar'}
        title="Cancelar cuota"
        message={`¿Cancelar la cuota ${cuota.etiqueta ?? `Nº ${cuota.numero_cuota}`}?`}
        action="cancelar"
        servicio={servicio}
        cuota={cuota}
        onClose={() => setModal(null)}
        onDone={() => {
          setModal(null);
          onChanged();
        }}
      />
    </>
  );
}

function MenuItem({
  onClick,
  icon,
  label,
  hint,
  danger,
  disabled,
}: {
  onClick: () => void;
  icon: React.ReactNode;
  label: string;
  hint?: string;
  danger?: boolean;
  disabled?: boolean;
}) {
  return (
    <button
      type="button"
      onClick={disabled ? undefined : onClick}
      disabled={disabled}
      className={
        'flex w-full items-center gap-2 px-3 py-2 text-left text-xs disabled:cursor-not-allowed disabled:opacity-50 ' +
        (danger ? 'text-rose-600 hover:bg-rose-50' : 'text-neutral-700 hover:bg-neutral-50')
      }
      title={hint}
    >
      {icon}
      <span>{label}</span>
    </button>
  );
}

interface ConfirmProps {
  open: boolean;
  title: string;
  message: string;
  action: 'omitir' | 'cancelar';
  servicio: Servicio;
  cuota: ServicioCuota;
  onClose: () => void;
  onDone: () => void;
}

function ConfirmarEstadoModal({
  open,
  title,
  message,
  action,
  servicio,
  cuota,
  onClose,
  onDone,
}: ConfirmProps) {
  const { omitirCuota, cancelarCuota } = useServicioMutations();
  const [loading, setLoading] = useState(false);

  async function go() {
    setLoading(true);
    try {
      if (action === 'omitir') {
        await omitirCuota(servicio.id, cuota.id);
      } else {
        await cancelarCuota(servicio.id, cuota.id);
      }
      toast.success('Cuota actualizada');
      onDone();
    } catch (e) {
      toast.error(apiErrorMessage(e, 'No se pudo actualizar la cuota'));
    } finally {
      setLoading(false);
    }
  }

  return (
    <Dialog open={open} onClose={() => !loading && onClose()} title={title} size="sm">
      <p className="text-sm text-neutral-700">{message}</p>
      <DialogFooter>
        <Button variant="ghost" onClick={onClose} disabled={loading}>
          Volver
        </Button>
        <Button
          variant={action === 'cancelar' ? 'danger' : 'primary'}
          onClick={go}
          loading={loading}
        >
          Confirmar
        </Button>
      </DialogFooter>
    </Dialog>
  );
}

export interface FacturarProps {
  open: boolean;
  servicio: Servicio;
  cuota: ServicioCuota;
  onClose: () => void;
  onDone: () => void;
}

/**
 * Diálogo para facturar una cuota. El formulario (estado, validaciones y envío)
 * es el compartido de `FacturarCuotaForm`, el mismo que usa la facturación asistida.
 */
export function FacturarCuotaModal({ open, servicio, cuota, onClose, onDone }: FacturarProps) {
  const router = useRouter();
  const form = useFacturarCuotaForm(servicio, cuota, open);
  const { loading } = form;

  async function go() {
    const creada = await form.submit();
    if (!creada) return;
    toast.success('Factura creada');
    onDone();
    if (creada.id) {
      router.push(`/facturas/ver?id=${creada.id}`);
    }
  }

  return (
    <Dialog open={open} onClose={() => !loading && onClose()} title="Facturar cuota" size="lg">
      <FacturarCuotaResumen form={form} />

      <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
        <FacturarCuotaDatos form={form} autoFocus />
        <FacturarCuotaVariables form={form} className="md:col-span-2" />
        <FacturarCuotaDetalle form={form} />
      </div>

      <DialogFooter>
        <Button variant="ghost" onClick={onClose} disabled={loading}>
          Cancelar
        </Button>
        <Button onClick={go} loading={loading}>
          <Receipt className="h-4 w-4" />
          Crear factura
        </Button>
      </DialogFooter>
    </Dialog>
  );
}
