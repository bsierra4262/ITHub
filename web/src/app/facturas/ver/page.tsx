'use client';

import { Suspense } from 'react';
import { useSearchParams } from 'next/navigation';
import Link from 'next/link';
import { ArrowLeft, RefreshCw, CheckCircle2, FileText } from 'lucide-react';
import { AppShell } from '@/components/layout/AppShell';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { EstadoBadge } from '@/components/facturas/EstadoBadge';
import { FacturaActions } from '@/components/facturas/FacturaActions';
import { AdjuntosCard } from '@/components/facturas/AdjuntosCard';
import { useFactura } from '@/hooks/useFacturas';
import { money, date, dateTime, number } from '@/lib/format';

export default function FacturaVerPage() {
  return (
    <Suspense fallback={<AppShell title="Factura"><Card className="p-8 text-center text-neutral-500">Cargando…</Card></AppShell>}>
      <FacturaVerInner />
    </Suspense>
  );
}

function FacturaVerInner() {
  const params = useSearchParams();
  const id = Number(params?.get('id') ?? 0);
  const { data: factura, loading, error, reload } = useFactura(id);

  return (
    <AppShell title="Factura">
      <div className="mb-4 flex items-center gap-2">
        <Link href="/facturas">
          <Button variant="ghost" size="sm">
            <ArrowLeft className="h-4 w-4" />
            Volver a facturas
          </Button>
        </Link>
        {factura && (
          <Button variant="ghost" size="sm" onClick={reload} className="ml-auto">
            <RefreshCw className="h-3.5 w-3.5" />
            Recargar
          </Button>
        )}
      </div>

      {loading && <Card className="p-8 text-center text-neutral-500">Cargando…</Card>}
      {error && (
        <Card className="border-rose-200 bg-rose-50 p-4 text-sm text-rose-700">{error}</Card>
      )}

      {!loading && factura && (
        <>
          <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
            <div>
              <h1 className="flex items-center gap-3 text-2xl font-semibold">
                <FileText className="h-6 w-6 text-neutral-400" />
                <span className="font-mono">{factura.numero_factura}</span>
              </h1>
              <div className="mt-1 flex flex-wrap items-center gap-2 text-sm">
                <Badge variant="outline">{factura.tipo.replace(/_/g, ' ')}</Badge>
                <EstadoBadge estado={factura.estado} />
                {factura.check_cobranza && (
                  <Badge variant="success">
                    <CheckCircle2 className="h-3 w-3" />
                    Cobrada
                  </Badge>
                )}
                {factura.cliente && (
                  <Link
                    href={`/clientes/ver?id=${factura.cliente.id}`}
                    className="text-neutral-500 hover:underline"
                  >
                    {factura.cliente.razon_social}
                  </Link>
                )}
                {factura.servicio_cuota_id && (
                  <Badge variant="primary">Cuota de servicio</Badge>
                )}
              </div>
            </div>
            <FacturaActions factura={factura} onChanged={reload} />
          </div>

          <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
            <Card className="p-5">
              <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-500">
                Datos de la factura
              </h3>
              <Dl>
                <Dt label="Fecha factura">{date(factura.fecha_factura)}</Dt>
                <Dt label="Vencimiento">{date(factura.vencimiento)}</Dt>
                <Dt label="Fecha envío">{date(factura.fecha_envio)}</Dt>
                <Dt label="Plazo de pago">
                  {factura.plazo_pago !== null ? `${factura.plazo_pago} días` : '—'}
                </Dt>
                {factura.mes_cubierto && <Dt label="Mes cubierto">{factura.mes_cubierto}</Dt>}
                <Dt label="CUIT">
                  <span className="font-mono">{factura.cuit}</span>
                </Dt>
              </Dl>
            </Card>

            <Card className="p-5">
              <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-500">
                Importes
              </h3>
              <Dl>
                <Dt label="Moneda">{factura.moneda}</Dt>
                {factura.moneda === 'USD' && factura.tdc && (
                  <Dt label="TDC">{Number(factura.tdc).toFixed(4)}</Dt>
                )}
                <Dt label="Sin IVA">{money(factura.importe_sin_iva, factura.moneda)}</Dt>
                <Dt label="Con IVA">{money(factura.importe_con_iva, factura.moneda)}</Dt>
                <Dt label="Total en pesos">
                  <strong>{money(factura.importe_total_pesos, 'ARS')}</strong>
                </Dt>
                {Number(factura.retenciones) > 0 && (
                  <Dt label="Retenciones">{money(factura.retenciones, 'ARS')}</Dt>
                )}
              </Dl>
            </Card>

            <Card className="p-5">
              <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-500">
                Cobranza
              </h3>
              <Dl>
                <Dt label="Cobrada">
                  {factura.check_cobranza ? (
                    <Badge variant="success">Sí</Badge>
                  ) : (
                    <Badge variant="neutral">No</Badge>
                  )}
                </Dt>
                <Dt label="Total cobrado">{money(factura.total_cobrado, 'ARS')}</Dt>
                <Dt label="Saldo">
                  {money(
                    Number(factura.importe_total_pesos) - Number(factura.total_cobrado),
                    'ARS',
                  )}
                </Dt>
                <Dt label="Fecha de pago">{date(factura.fecha_pago)}</Dt>
                {factura.check_cobranza && factura.check_cobranza_fecha && (
                  <Dt label="Marcada cobrada">{dateTime(factura.check_cobranza_fecha)}</Dt>
                )}
              </Dl>
            </Card>

            <Card className="p-5">
              <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-500">
                Datos bancarios
              </h3>
              <Dl>
                <Dt label="Banco">{factura.banco ?? '—'}</Dt>
                <Dt label="CBU">
                  {factura.cbu ? <span className="font-mono text-xs">{factura.cbu}</span> : '—'}
                </Dt>
                <Dt label="Alias">
                  {factura.alias ? <span className="font-mono text-xs">{factura.alias}</span> : '—'}
                </Dt>
              </Dl>
            </Card>

            <Card className="p-5">
              <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-500">
                Envío de factura (snapshot)
              </h3>
              <Dl>
                <Dt label="Email">{factura.mail_envio_factura ?? '—'}</Dt>
                <Dt label="Contacto">{factura.contacto_envio_factura ?? '—'}</Dt>
                <Dt label="Teléfono">{factura.telefono_contacto_proveedores ?? '—'}</Dt>
              </Dl>
            </Card>

            <Card className="p-5">
              <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-500">
                Gestión de cobranza (snapshot)
              </h3>
              <Dl>
                <Dt label="Email">{factura.mail_gestion_cobranza ?? '—'}</Dt>
                <Dt label="Contacto">{factura.contacto_gestion_cobranza ?? '—'}</Dt>
                <Dt label="Teléfono">{factura.telefono_contacto_cobranza ?? '—'}</Dt>
              </Dl>
            </Card>

            {factura.componentes && factura.componentes.length > 0 && (
              <Card className="p-5 md:col-span-2">
                <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-500">
                  Desglose por componente
                </h3>
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b border-neutral-200 text-left text-xs uppercase tracking-wide text-neutral-500">
                        <th className="py-2 pr-4 font-medium">Componente</th>
                        <th className="py-2 pr-4 text-right font-medium">Cantidad</th>
                        <th className="py-2 pr-4 text-right font-medium">Precio unitario</th>
                        <th className="py-2 text-right font-medium">Importe sin IVA</th>
                      </tr>
                    </thead>
                    <tbody>
                      {factura.componentes.map((c) => (
                        <tr key={c.id} className="border-b border-neutral-100 last:border-0">
                          <td className="py-2 pr-4 text-neutral-900">{c.nombre}</td>
                          <td className="py-2 pr-4 text-right tabular-nums text-neutral-600">
                            {c.cantidad !== null ? number(c.cantidad) : '—'}
                          </td>
                          <td className="py-2 pr-4 text-right tabular-nums text-neutral-600">
                            {c.precio_unitario !== null ? money(c.precio_unitario, factura.moneda) : '—'}
                          </td>
                          <td className="py-2 text-right tabular-nums text-neutral-900">
                            {money(c.importe, factura.moneda)}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                {Math.abs(
                  factura.componentes.reduce((s, c) => s + Number(c.importe), 0) -
                    Number(factura.importe_sin_iva),
                ) > 0.01 && (
                  <p className="mt-2 text-xs text-amber-700">
                    El importe de la factura se editó después de facturar: el desglose muestra lo
                    calculado en ese momento.
                  </p>
                )}
              </Card>
            )}

            {factura.detalle_factura && (
              <Card className="p-5 md:col-span-2">
                <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-500">
                  Detalle
                </h3>
                <p className="whitespace-pre-wrap text-sm text-neutral-700">
                  {factura.detalle_factura}
                </p>
              </Card>
            )}

            {factura.observaciones && (
              <Card className="p-5 md:col-span-2">
                <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-neutral-500">
                  Observaciones
                </h3>
                <p className="whitespace-pre-wrap text-sm text-neutral-700">
                  {factura.observaciones}
                </p>
              </Card>
            )}
          </div>

          <div className="mt-4">
            <AdjuntosCard facturaId={factura.id} />
          </div>
        </>
      )}
    </AppShell>
  );
}

function Dl({ children }: { children: React.ReactNode }) {
  return <dl className="space-y-2 text-sm">{children}</dl>;
}

function Dt({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex justify-between gap-4">
      <dt className="text-neutral-500">{label}</dt>
      <dd className="text-right text-neutral-900">{children}</dd>
    </div>
  );
}
