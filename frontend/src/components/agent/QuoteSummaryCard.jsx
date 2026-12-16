import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { ChevronDown, ChevronUp, ExternalLink, FileText, Loader2 } from 'lucide-react'
import api from '../../api/client'
import { useAuth } from '../../context/AuthContext'
import { formatDate, formatMoney } from '../../lib/format'
import { paymentLabel } from '../../lib/roles'

const STATUS_BADGE = {
  pendiente: { label: 'Pendiente', cls: 'bg-amber-100 text-amber-700' },
  aceptado: { label: 'Aceptado', cls: 'bg-green-100 text-green-700' },
  rechazado: { label: 'Rechazado', cls: 'bg-red-100 text-red-700' },
  vencido: { label: 'Vencido', cls: 'bg-slate-200 text-slate-600' },
}

/**
 * Tarjeta de presupuesto creado por el asistente (FASE 9).
 * Usa el endpoint existente GET /api/quotes/{id} (dueño o admin) y enlaza
 * al formulario de Presupuestos para revisarlo/editarle o generar la factura.
 * Un presupuesto NO es una factura: no afecta stock ni cuenta corriente.
 */
export default function QuoteSummaryCard({ quoteId }) {
  const { user } = useAuth()
  const [quote, setQuote] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [showDetails, setShowDetails] = useState(false)

  const load = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      const { data } = await api.get(`/quotes/${quoteId}`)
      setQuote(data)
    } catch (err) {
      setError(err?.response?.data?.message || 'No se pudo cargar el presupuesto.')
    } finally {
      setLoading(false)
    }
  }, [quoteId])

  useEffect(() => {
    load()
  }, [load])

  if (loading && !quote) {
    return (
      <div className="flex items-center gap-2 rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-500">
        <Loader2 size={16} className="animate-spin" /> Cargando presupuesto…
      </div>
    )
  }

  if (!quote) {
    return (
      <div className="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">
        {error || 'No se pudo cargar el presupuesto.'}
      </div>
    )
  }

  const badge = STATUS_BADGE[quote.estado] || STATUS_BADGE.pendiente
  const items = quote.items || []
  const editPath =
    user?.role === 'admin'
      ? `/admin/presupuestos/${quote.id}/editar`
      : `/vendedor/presupuestos/${quote.id}/editar`

  return (
    <div className="overflow-hidden rounded-xl border border-sky-200 bg-white shadow-sm">
      <div className="flex items-center justify-between gap-2 border-b border-slate-100 bg-sky-50 px-3.5 py-2.5">
        <div className="flex items-center gap-2 text-sm font-semibold text-slate-800">
          <FileText size={16} className="text-sky-700" />
          Presupuesto #{quote.id}
        </div>
        <span className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${badge.cls}`}>
          {badge.label}
        </span>
      </div>

      <div className="space-y-3 px-3.5 py-3 text-sm">
        <div className="flex items-start justify-between gap-3">
          <div className="min-w-0">
            <p className="truncate font-medium text-slate-800">{quote.client_name}</p>
            <p className="text-xs text-slate-500">
              Cliente {quote.client_type || 'regular'} · {paymentLabel(quote.payment_method)}
            </p>
            {quote.seller?.name && (
              <p className="truncate text-xs text-slate-500">Vendedor: {quote.seller.name}</p>
            )}
          </div>
          <div className="text-right">
            <p className="text-xs uppercase tracking-wide text-slate-400">Total</p>
            <p className="text-base font-semibold text-slate-900">{formatMoney(quote.total)}</p>
          </div>
        </div>

        {showDetails && (
          <div className="space-y-2 rounded-lg bg-slate-50 p-3">
            <div className="divide-y divide-slate-200 text-xs">
              {items.map((it) => (
                <div
                  key={it.id ?? `${it.product_id}-${it.product_name}`}
                  className="flex justify-between gap-2 py-1.5"
                >
                  <div className="min-w-0">
                    <p className="truncate font-medium text-slate-700">{it.product_name}</p>
                    <p className="text-slate-500">
                      {it.quantity} × {formatMoney(it.unit_price)}
                      {it.product_code ? ` · ${it.product_code}` : ''}
                    </p>
                  </div>
                  <p className="shrink-0 font-medium text-slate-700">{formatMoney(it.total_price)}</p>
                </div>
              ))}
            </div>
            <div className="space-y-1 border-t border-slate-200 pt-2 text-xs text-slate-600">
              <div className="flex justify-between">
                <span>Subtotal</span>
                <span>{formatMoney(quote.subtotal)}</span>
              </div>
              <div className="flex justify-between">
                <span>IVA ({Number(quote.tax_rate || 0)}%)</span>
                <span>{formatMoney(quote.tax_amount)}</span>
              </div>
              <div className="flex justify-between text-sm font-semibold text-slate-800">
                <span>Total</span>
                <span>{formatMoney(quote.total)}</span>
              </div>
            </div>
            {quote.valid_until && (
              <p className="text-[11px] text-slate-400">
                Válido hasta: {formatDate(quote.valid_until)}
              </p>
            )}
            {quote.notes && (
              <p className="whitespace-pre-wrap text-[11px] text-slate-500">
                Observaciones: {quote.notes}
              </p>
            )}
          </div>
        )}

        {error && (
          <div className="rounded-lg border border-red-200 bg-red-50 p-2.5 text-xs text-red-700">
            {error}
          </div>
        )}

        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() => setShowDetails((v) => !v)}
            className="flex items-center gap-1.5 rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
          >
            {showDetails ? <ChevronUp size={14} /> : <ChevronDown size={14} />}
            {showDetails ? 'Ocultar detalle' : 'Ver ítems'}
          </button>
          <Link
            to={editPath}
            className="flex items-center gap-1.5 rounded-lg bg-sky-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-sky-700"
          >
            <ExternalLink size={14} />
            Abrir presupuesto
          </Link>
        </div>

        <p className="text-[11px] text-slate-400">
          No es una factura: podés revisarlo, editarlo o generarlo como factura desde Presupuestos.
        </p>
      </div>
    </div>
  )
}
