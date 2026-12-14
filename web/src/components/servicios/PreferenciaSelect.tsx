'use client';

/**
 * Selector de tres estados para una preferencia que se puede heredar:
 * heredar del nivel anterior, forzar sí o forzar no.
 */
export interface PreferenciaSelectProps {
  value: boolean | null;
  onChange: (next: boolean | null) => void;
  /** Texto de la opción "sí" y "no" (ej. "Automática" / "Manual") */
  labelSi: string;
  labelNo: string;
  /** Qué valor se hereda si queda en null, para mostrarlo en la opción */
  heredado?: boolean | null;
  /** De dónde hereda: "configuración general", "servicio" */
  heredaDe?: string;
  disabled?: boolean;
  className?: string;
  ariaLabel?: string;
}

export function PreferenciaSelect({
  value,
  onChange,
  labelSi,
  labelNo,
  heredado,
  heredaDe = 'configuración general',
  disabled,
  className,
  ariaLabel,
}: PreferenciaSelectProps) {
  const textoHeredado =
    heredado === undefined || heredado === null
      ? `Según ${heredaDe}`
      : `Según ${heredaDe} (${heredado ? labelSi.toLowerCase() : labelNo.toLowerCase()})`;

  return (
    <select
      className={className ?? 'input-base'}
      aria-label={ariaLabel}
      disabled={disabled}
      value={value === null ? '' : value ? '1' : '0'}
      onChange={(e) => onChange(e.target.value === '' ? null : e.target.value === '1')}
    >
      <option value="">{textoHeredado}</option>
      <option value="1">{labelSi}</option>
      <option value="0">{labelNo}</option>
    </select>
  );
}
