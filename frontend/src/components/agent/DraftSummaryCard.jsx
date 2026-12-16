import { useCallback, useEffect, useState } from 'react'
import {
  AlertTriangle,
  CheckCircle2,
  ChevronDown,
  ChevronUp,
  FileText,
  Loader2,
  Receipt,
} from 'lucide-react'
import { confirmDraft, getDraft } from '../../api/agent'
import { formatDate, formatMoney } from '../../lib/format'
import { paymentLabel } from '../../lib/roles'

const STATUS_BADGE = {
  pending: { label: 'Pendiente de confirmación', cls: 'bg-amber-100 text-amber-700' },
  confirming: { label: 'Confirmando…', cls: 'bg-sky-100 text-sky-700' },
  confirmed: { label: 'Facturado', cls: 'bg-green-100 text-green-700' },
  expired: { label: 'Vencido', cls: 'bg-slate-200 text-slate-600' },
  cancelled: { label: 'Cancelado', cls: 'bg-red-100 text-red-700' },
}

/**
 * Tarjeta de borrador del agente.
 *
 * El botón "Confirmar venta" es una ACCIÓN HUMANA EXPLÍCITA (con paso de
 * confirmación adicional). El LLM no puede disparar este endpoint.
 * Ante un 409 price_changed la tarjeta se refresca con los precios vigentes
 * y pide revisar y confirmar de nuevo.
 */
export default function DraftSummaryCard({ draftId }) {
  const [draft, setDraft] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [showDetails, setShowDetails] = useState(false)
  const [askConfirm, setAskConfirm] = useState(false)
  const [confirming, setConfirming] = useState(false)
  const [success, setSuccess] = useState(null)
  const [info, setInfo] = useState('')
  const [priceChanges, setPriceChanges] = useState([])
  const [stockWarnings, setStockWarnings] = useState([])

  const load = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      const { data } = await getDraft(draftId)
      setDraft(data)
    } catch (err) {
      setError(err?.response?.data?.message || 'No se pudo cargar el borrador.')
    } finally {
      setLoading(false)
    }
  }, [draftId])

  useEffect(() => {
    load()
  }, [load])

  const handleConfirm = async () => {
    setConfirming(true)
    setError('')
    setInfo('')
    setPriceChanges([])
    setStockWarnings([])
    try {
      const { data } = await confirmDraft(draftId)
      setSuccess({
        invoiceId: data.invoice?.id,
        message: data.message || 'Venta confirmada.',
        stockWarnings: data.stock_warnings || [],
      })
      setAskConfirm(false)
      await load()
    } catch (err) {
      const res = err?.response
      if (res?.status === 409 && res.data?.price_changed) {
        // No se facturó: el borrador se actualizó a los precios vigentes.
        setInfo(res.data.message)
        setPriceChanges(res.data.price_changes || [])
        setStockWarnings(res.data.stock_warnings || [])
        if (res.data.draft) setDraft(res.data.draft)
        setShowDetails(true)
        setAskConfirm(false)
      } else {
        setError(res?.data?.message || 'No se pudo confirmar el borrador.')
        setAskConfirm(false)
        await load()
      }
    } finally {
      setConfirming(false)
    }
  }

  if (loading && !draft) {
    return (
      <div className="flex items-center gap-2 rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-500">
        <Loader2 size={16} className="animate-spin" /> Cargando borrador…
      </div>
    )
  }

  if (!draft) {
    return (
      <div className="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">
        {error || 'No se pudo cargar el borrador.'}
      </div>
    )
  }

  const badge = STATUS_BADGE[draft.status] || STATUS_BADGE.pending
  const isPending = draft.status === 'pending'
  const items = draft.items || []
  const invoiceId = success?.invoiceId ?? draft.confirmed_invoice_id
  const warnings = success?.stockWarnings?.length ? success.stockWarnings : stockWarnings

  return (
    <div className="overflow-hidden rounded-xl border border-green-200 bg-white shadow-sm">
      <div className="flex items-center justify-between gap-2 border-b border-slate-100 bg-green-50 px-3.5 py-2.5">
        <div className="flex items-center gap-2 text-sm font-semibold text-slate-800">
          <FileText size={16} className="text-green-700" />
          Borrador de venta #{draft.id}
        </div>
        <span className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${badge.cls}`}>
          {badge.label}
        </span>
      </div>

      <div className="space-y-3 px-3.5 py-3 text-sm">
        <div className="flex items-start justify-between gap-3">
          <div className="min-w-0">
            <p className="truncate font-medium text-slate-800">{draft.client_name}</p>
            <p className="text-xs text-slate-500">
              Cliente {draft.client_type || 'regular'} · {paymentLabel(draft.payment_method)}
            </p>
          </div>
          <div className="text-right">
            <p className="text-xs uppercase tracking-wide text-slate-400">Total</p>
            <p className="text-base font-semibold text-slate-900">{formatMoney(draft.total)}</p>
          </div>
        </div>

        {showDetails && (
          <div className="space-y-2 rounded-lg bg-slate-50 p-3">
            <div className="divide-y divide-slate-200 text-xs">
              {items.map((it) => (
                <div key={it.id ?? `${it.product_id}-${it.product_name}`} className="flex justify-between gap-2 py-1.5">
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
                <span>{formatMoney(draft.subtotal)}</span>
              </div>
              <div className="flex justify-between">
                <span>IVA ({Number(draft.tax_rate || 0)}%)</span>
                <span>{formatMoney(draft.tax_amount)}</span>
              </div>
              <div className="flex justify-between text-sm font-semibold text-slate-800">
                <span>Total</span>
                <span>{formatMoney(draft.total)}</span>
              </div>
            </div>
            {draft.expires_at && (
              <p className="text-[11px] text-slate-400">
                Vence: {formatDate(draft.expires_at)}
              </p>
            )}
          </div>
        )}

        {info && (
          <div className="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-xs text-amber-800">
            <AlertTriangle size={15} className="mt-0.5 shrink-0" />
            <div>
              <p>{info}</p>
              {priceChanges.length > 0 && (
                <ul className="mt-1 list-disc pl-4">
                  {priceChanges.map((c, idx) => (
                    <li key={idx}>
                      {c.product_name}: {formatMoney(c.old_unit_price)} → {formatMoney(c.new_unit_price)}
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>
        )}

        {warnings.length > 0 && (
          <div className="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-xs text-amber-800">
            <AlertTriangle size={15} className="mt-0.5 shrink-0" />
            <div>
              <p className="font-medium">Advertencia de stock</p>
              <ul className="mt-0.5 list-disc pl-4">
                {warnings.map((w, idx) => (
                  <li key={idx}>{w}</li>
                ))}
              </ul>
            </div>
          </div>
        )}

        {success && (
          <div className="flex items-start gap-2 rounded-lg border border-green-200 bg-green-50 p-2.5 text-xs text-green-800">
            <CheckCircle2 size={15} className="mt-0.5 shrink-0" />
            <span>
              {success.message}
              {success.invoiceId ? ` (factura #${success.invoiceId})` : ''}
            </span>
          </div>
        )}

        {!success && draft.status === 'confirmed' && invoiceId && (
          <div className="flex items-center gap-2 rounded-lg border border-green-200 bg-green-50 p-2.5 text-xs text-green-800">
            <Receipt size={15} className="shrink-0" />
            Borrador facturado: factura #{invoiceId}.
          </div>
        )}

        {!isPending && !success && draft.status === 'expired' && (
          <p className="text-xs text-slate-500">
            Este borrador venció. Pedile al asistente que prepare uno nuevo.
          </p>
        )}
        {!isPending && !success && draft.status === 'cancelled' && (
          <p className="text-xs text-slate-500">Este borrador fue cancelado.</p>
        )}

        {error && (
          <div className="rounded-lg border border-red-200 bg-red-50 p-2.5 text-xs text-red-700">
            {error}
          </div>
        )}

        <div className="flex flex-wrap gap-2">
          <button
            type="button"
            onClick={() => setShowDetails((v) => !v)}
            className="flex items-center gap-1.5 rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
          >
            {showDetails ? <ChevronUp size={14} /> : <ChevronDown size={14} />}
            {showDetails ? 'Ocultar borrador' : 'Revisar borrador'}
          </button>
          {isPending && (
            <button
              type="button"
              onClick={() => setAskConfirm(true)}
              disabled={confirming}
              className="flex items-center gap-1.5 rounded-lg bg-green-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-green-700 disabled:opacity-60"
            >
              Confirmar venta
            </button>
          )}
        </div>

        {askConfirm && isPending && (
          <div className="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-3">
            <p className="text-xs text-amber-900">
              ¿Confirmás la venta y se genera la factura? El backend revalida precios y stock antes de facturar.
            </p>
            <div className="flex flex-wrap gap-2">
              <button
                type="button"
                onClick={handleConfirm}
                disabled={confirming}
                className="flex items-center gap-1.5 rounded-lg bg-green-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-green-700 disabled:opacity-60"
              >
                {confirming ? <Loader2 size={14} className="animate-spin" /> : <CheckCircle2 size={14} />}
                {confirming ? 'Confirmando…' : 'Sí, confirmar venta'}
              </button>
              <button
                type="button"
                onClick={() => setAskConfirm(false)}
                disabled={confirming}
                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
              >
                Cancelar
              </button>
            </div>
          </div>
        )}
      </div>
    </div>
  )
}
