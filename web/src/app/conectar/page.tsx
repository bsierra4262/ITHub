'use client';

import { Suspense, useEffect, useMemo, useState } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { Check, ShieldCheck, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { useAuth } from '@/hooks/useAuth';
import { api, apiErrorMessage } from '@/lib/api';
import type { ApiSuccess } from '@/types/api';

interface Solicitud {
  aplicacion: string;
  destino: string;
  puede_conectar: boolean;
  usuario: string;
  permisos: string[];
  no_puede: string[];
}

/** Parámetros de la solicitud OAuth que se reenvían tal cual a la API (que es quien los valida). */
const PARAMETROS = [
  'response_type',
  'client_id',
  'redirect_uri',
  'code_challenge',
  'code_challenge_method',
  'state',
  'scope',
  'resource',
];

export default function ConectarPage() {
  // useSearchParams exige Suspense en static export
  return (
    <Suspense fallback={null}>
      <Conectar />
    </Suspense>
  );
}

/**
 * Pantalla de autorización del conector de Claude.
 *
 * Claude manda al usuario acá (vía `/oauth/authorize` de la API). Se exige la
 * sesión de ITHub, se muestra qué aplicación pide acceso y qué va a poder
 * hacer, y recién con el "Permitir" la API emite el código y devuelve la URL
 * de vuelta. La redirect URI la valida la API contra su lista cerrada.
 */
function Conectar() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const { user, hydrated, hydrate, isAuthenticated } = useAuth();

  const params = useMemo(() => {
    const p: Record<string, string> = {};
    for (const k of PARAMETROS) {
      const v = searchParams?.get(k);
      if (v !== null && v !== undefined) p[k] = v;
    }
    return p;
  }, [searchParams]);
  const query = useMemo(() => new URLSearchParams(params).toString(), [params]);

  const [solicitud, setSolicitud] = useState<Solicitud | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [enviando, setEnviando] = useState<'permitir' | 'cancelar' | null>(null);

  // Sesión de ITHub: si no hay, pasar por el login y volver a esta misma URL
  useEffect(() => {
    const irALogin = () => router.replace(`/login?next=${encodeURIComponent(`/conectar/?${query}`)}`);
    if (!hydrated) {
      hydrate().then((u) => {
        if (!u) irALogin();
        else if (u.must_change_password) router.replace('/cambiar-password');
      });
    } else if (!isAuthenticated) {
      irALogin();
    } else if (user?.must_change_password) {
      router.replace('/cambiar-password');
    }
  }, [hydrated, isAuthenticated, hydrate, router, query, user?.must_change_password]);

  useEffect(() => {
    if (!hydrated || !isAuthenticated || user?.must_change_password) return;
    let cancelado = false;
    setError(null);
    api
      .get<ApiSuccess<Solicitud>>(`/oauth/solicitud?${query}`)
      .then((res) => !cancelado && setSolicitud(res.data.data))
      .catch((e) => !cancelado && setError(apiErrorMessage(e, 'La solicitud de conexión no es válida')));
    return () => {
      cancelado = true;
    };
  }, [hydrated, isAuthenticated, query, user?.must_change_password]);

  async function decidir(decision: 'permitir' | 'cancelar') {
    setEnviando(decision);
    setError(null);
    try {
      const res = await api.post<ApiSuccess<{ redirect_to: string }>>('/oauth/consentir', {
        solicitud: params,
        decision,
      });
      window.location.assign(res.data.data.redirect_to);
    } catch (e) {
      setError(apiErrorMessage(e, 'No se pudo completar la conexión'));
      setEnviando(null);
    }
  }

  return (
    <main className="flex min-h-screen items-center justify-center bg-neutral-50 p-4">
      <div className="w-full max-w-md rounded-lg border border-neutral-200 bg-white p-6 shadow-sm">
        <div className="flex items-center gap-3">
          <span className="flex h-10 w-10 items-center justify-center rounded-full bg-primary-100 text-primary">
            <ShieldCheck className="h-5 w-5" />
          </span>
          <div>
            <h1 className="text-lg font-semibold">Conectar con ITHub</h1>
            <p className="text-xs text-neutral-500">Autorización de acceso</p>
          </div>
        </div>

        {error ? (
          <div className="mt-5 space-y-4">
            <p className="whitespace-pre-line rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">
              {error}
            </p>
            <p className="text-sm text-neutral-600">
              No se conectó nada. Cerrá esta pestaña y volvé a iniciar la conexión desde Claude.
            </p>
          </div>
        ) : !solicitud ? (
          <p className="mt-5 text-sm text-neutral-500">Verificando la solicitud…</p>
        ) : (
          <div className="mt-5 space-y-4 text-sm">
            <p>
              <span className="font-semibold">{solicitud.aplicacion}</span> quiere conectarse a ITHub con tu usuario,{' '}
              <span className="font-semibold">{solicitud.usuario}</span>.
            </p>
            <p className="text-xs text-neutral-500">
              Después de autorizar vas a volver a <span className="font-medium">{solicitud.destino}</span>.
            </p>

            {solicitud.puede_conectar ? (
              <>
                <div>
                  <p className="font-medium">Va a poder:</p>
                  <ul className="mt-1 space-y-1">
                    {solicitud.permisos.map((p) => (
                      <li key={p} className="flex gap-2">
                        <Check className="mt-0.5 h-4 w-4 shrink-0 text-accent-700" />
                        <span>{p}</span>
                      </li>
                    ))}
                  </ul>
                </div>
                <div>
                  <p className="font-medium">No va a poder:</p>
                  <ul className="mt-1 space-y-1">
                    {solicitud.no_puede.map((p) => (
                      <li key={p} className="flex gap-2">
                        <X className="mt-0.5 h-4 w-4 shrink-0 text-neutral-400" />
                        <span>{p}</span>
                      </li>
                    ))}
                  </ul>
                </div>
                <p className="text-xs text-neutral-500">
                  Podés cortar la conexión cuando quieras desde Configuración, en Conexiones de Claude.
                </p>
                <div className="flex justify-end gap-2 pt-2">
                  <Button
                    type="button"
                    variant="ghost"
                    onClick={() => decidir('cancelar')}
                    loading={enviando === 'cancelar'}
                    disabled={enviando !== null}
                  >
                    Cancelar
                  </Button>
                  <Button
                    type="button"
                    onClick={() => decidir('permitir')}
                    loading={enviando === 'permitir'}
                    disabled={enviando !== null}
                  >
                    Permitir
                  </Button>
                </div>
              </>
            ) : (
              <>
                <p className="rounded-md border border-amber-200 bg-amber-50 p-3 text-amber-800">
                  Tu usuario no está habilitado para conectar aplicaciones externas. Pedile a un administrador que lo
                  haga con el suyo.
                </p>
                <div className="flex justify-end pt-2">
                  <Button
                    type="button"
                    variant="secondary"
                    onClick={() => decidir('cancelar')}
                    loading={enviando === 'cancelar'}
                  >
                    Volver
                  </Button>
                </div>
              </>
            )}
          </div>
        )}
      </div>
    </main>
  );
}
