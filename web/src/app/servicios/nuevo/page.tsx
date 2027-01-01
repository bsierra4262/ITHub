'use client';

import { Suspense } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import Link from 'next/link';
import { ArrowLeft } from 'lucide-react';
import { toast } from 'sonner';
import { apiErrorMessage } from '@/lib/api';
import { AppShell } from '@/components/layout/AppShell';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ServicioForm } from '@/components/servicios/ServicioForm';
import { useServicioMutations } from '@/hooks/useServicios';
import { useCrmNegocios } from '@/hooks/useCrmNegocios';
import { money } from '@/lib/format';
import { clearFormDraft } from '@/hooks/useFormDraft';
import { useAuthStore } from '@/stores/auth';
import type { ServicioCreateData } from '@/lib/servicio-schema';
import type { ComponentePayload } from '@/lib/componentes';
import type { PreferenciasServicio } from '@/components/servicios/PreferenciasServicioFields';

export default function NuevoServicioPage() {
  return (
    <Suspense
      fallback={
        <AppShell title="Nuevo servicio">
          <Card className="p-8 text-center text-neutral-500">Cargando…</Card>
        </AppShell>
      }
    >
      <NuevoServicioInner />
    </Suspense>
  );
}

function NuevoServicioInner() {
  const router = useRouter();
  // ?crm=ID: viene de un negocio ganado en el CRM (ver NegociosGanadosCrm)
  const crmId = Number(useSearchParams()?.get('crm') ?? 0) || null;
  const crm = useCrmNegocios(crmId !== null);
  const negocio = crmId !== null ? (crm.data.find((n) => n.id === crmId) ?? null) : null;
  // Un borrador por negocio: no se mezcla con el de un alta a mano
  const DRAFT_KEY = crmId !== null ? `servicio-nuevo-crm-${crmId}` : 'servicio-nuevo';
  const { create } = useServicioMutations();
  const user = useAuthStore((s) => s.user);

  if (user && user.rol !== 'admin' && user.rol !== 'ventas') {
    return (
      <AppShell title="Nuevo servicio">
        <div className="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
          No tenés permisos para crear servicios.
        </div>
      </AppShell>
    );
  }

  async function onSubmit(
    data: ServicioCreateData,
    componentes: ComponentePayload[],
    preferencias: PreferenciasServicio,
  ) {
    try {
      // El schema deja algunos campos como null que el backend no espera explícitamente
      // (por ejemplo cuotas en mantenimiento). Limpiamos el payload según el tipo.
      const payload: Record<string, unknown> = {
        tipo: data.tipo,
        cliente_id: data.cliente_id,
        crm_negocio_id: negocio?.id ?? null,
        nombre: data.nombre,
        descripcion: data.descripcion,
        moneda: data.moneda,
        importe_base: data.importe_base,
        iva_porcentaje: data.iva_porcentaje,
        template_factura: data.template_factura,
        tipo_factura_default: data.tipo_factura_default,
        fecha_inicio: data.fecha_inicio,
        fecha_fin: data.fecha_fin,
        observaciones: data.observaciones,
        // null = sigue la configuración general
        facturacion_automatica: preferencias.facturacion_automatica,
        recordatorios_clientes: preferencias.recordatorios_clientes,
      };
      if (data.tipo === 'mantenimiento') {
        payload.modo_facturacion = data.modo_facturacion;
        payload.dia_facturacion = data.dia_facturacion;
        payload.intervalo_dias = data.intervalo_dias;
        payload.frecuencia_ajuste_meses = data.frecuencia_ajuste_meses;
        payload.aviso_dias_previos = data.aviso_dias_previos;
        // Con desglose, el backend toma como importe base la suma de los fijos
        if (componentes.length > 0) payload.componentes = componentes;
      } else {
        payload.cuotas = data.cuotas;
      }

      const servicio = await create(payload);
      clearFormDraft(DRAFT_KEY);
      toast.success('Servicio creado');
      router.push(`/servicios/ver?id=${servicio.id}`);
    } catch (e) {
      toast.error(apiErrorMessage(e, 'No se pudo crear el servicio'));
    }
  }

  function onCancel() {
    clearFormDraft(DRAFT_KEY);
    router.push('/servicios');
  }

  return (
    <AppShell title="Nuevo servicio">
      <div className="mb-4">
        <Link href="/servicios">
          <Button variant="ghost" size="sm">
            <ArrowLeft className="h-4 w-4" />
            Volver a servicios
          </Button>
        </Link>
      </div>

      {crmId !== null && !negocio ? (
        <Card className="p-8 text-center text-neutral-500">
          {crm.loading
            ? 'Trayendo el negocio del CRM…'
            : (crm.error ?? 'Ese negocio ya está cargado o dejó de estar ganado en el CRM.')}
        </Card>
      ) : (
        <>
          {negocio && (
            <Card className="mb-4 p-4 text-sm">
              <p>
                Del CRM:{' '}
                <a href={negocio.crm_url} target="_blank" rel="noopener noreferrer" className="font-medium text-primary hover:underline">
                  {negocio.nombre}
                </a>{' '}
                de {negocio.empresa?.nombre}, por{' '}
                {negocio.moneda === 'USD' && 'USD '}
                {money(negocio.importe, negocio.moneda)}.
              </p>
              <p className="mt-1 text-neutral-500">
                Ese importe es el total del negocio. Si es un mantenimiento, poné el importe de cada cuota.
              </p>
            </Card>
          )}
          <ServicioForm
            onSubmit={onSubmit}
            onCancel={onCancel}
            draftKey={DRAFT_KEY}
            defaults={
              negocio
                ? {
                    tipo: 'proyecto',
                    cliente_id: negocio.cliente?.id ?? 0,
                    nombre: negocio.nombre,
                    descripcion: negocio.descripcion,
                    moneda: negocio.moneda,
                    // Va desde el arranque: si la agrega el formulario, le da foco y baja la pantalla
                    cuotas: [
                      {
                        porcentaje: 100,
                        fecha_prevista: new Date().toISOString().slice(0, 10),
                        etiqueta: 'Único pago',
                      },
                    ],
                    ...(Number(negocio.importe) > 0 ? { importe_base: Number(negocio.importe) } : {}),
                  }
                : undefined
            }
          />
        </>
      )}
    </AppShell>
  );
}
