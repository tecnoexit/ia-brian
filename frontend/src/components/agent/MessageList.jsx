import { Fragment } from 'react'
import { Loader2 } from 'lucide-react'
import DraftSummaryCard from './DraftSummaryCard'
import QuoteSummaryCard from './QuoteSummaryCard'

// Formato mínimo (sin dependencias): **negrita** y `código`. El texto se
// parte en nodos React (nunca dangerouslySetInnerHTML) → sin XSS.
function renderRich(text) {
  const parts = String(text ?? '').split(/(\*\*[^*\n]+\*\*|`[^`\n]+`)/g)
  return parts.map((part, i) => {
    if (part.startsWith('**') && part.endsWith('**') && part.length > 4) {
      return <strong key={i}>{part.slice(2, -2)}</strong>
    }
    if (part.startsWith('`') && part.endsWith('`') && part.length > 2) {
      return (
        <code key={i} className="rounded bg-slate-200 px-1 py-0.5 text-[12px]">
          {part.slice(1, -1)}
        </code>
      )
    }
    return <Fragment key={i}>{part}</Fragment>
  })
}

const SUGGESTIONS = [
  'Pedido para Juan Pérez:\n- 10 bolsas de cemento\n- 5 discos de corte',
  'Armá un presupuesto con este listado que te paso',
  'Buscá un cliente por teléfono o nombre',
]

export default function MessageList({ messages, loading, sending, onSuggestion }) {
  if (loading) {
    return (
      <div className="flex h-full items-center justify-center text-slate-400">
        <Loader2 className="animate-spin" />
      </div>
    )
  }

  if (!messages.length && !sending) {
    return (
      <div className="flex h-full flex-col items-center justify-center gap-4 px-4 text-center">
        <div>
          <p className="text-sm font-medium text-slate-700">¿Qué pedido querés presupuestar?</p>
          <p className="mt-1 text-xs text-slate-500">
            Pegame un listado informal de pedido (cantidad y producto, tal como te lo pasaron) y te
            ayudo a armar el presupuesto: busco los productos, te pregunto los que sean ambiguos y
            confirmamos el cliente antes de crearlo. También preparo borradores de venta que vos confirmás.
          </p>
        </div>
        <div className="flex w-full flex-col gap-2">
          {SUGGESTIONS.map((text) => (
            <button
              key={text}
              type="button"
              onClick={() => onSuggestion?.(text)}
              className="whitespace-pre-line rounded-xl border border-slate-200 bg-white px-3 py-2 text-left text-xs text-slate-600 transition hover:border-green-300 hover:bg-green-50"
            >
              {text}
            </button>
          ))}
        </div>
      </div>
    )
  }

  return (
    <div className="flex flex-col gap-3">
      {messages.map((m) => {
        if (m.role === 'draft') {
          return <DraftSummaryCard key={m.id} draftId={m.draft_id} />
        }
        if (m.role === 'quote') {
          return <QuoteSummaryCard key={m.id} quoteId={m.quote_id} />
        }

        const isUser = m.role === 'user'
        return (
          <div key={m.id} className={`flex ${isUser ? 'justify-end' : 'justify-start'}`}>
            <div
              className={`max-w-[88%] whitespace-pre-wrap break-words rounded-2xl px-3.5 py-2.5 text-sm leading-relaxed ${
                isUser
                  ? 'rounded-br-sm bg-green-600 text-white'
                  : 'rounded-bl-sm bg-slate-100 text-slate-800'
              }`}
            >
              {isUser ? m.content : renderRich(m.content)}
            </div>
          </div>
        )
      })}

      {sending && (
        <div className="flex justify-start">
          <div className="flex items-center gap-2 rounded-2xl rounded-bl-sm bg-slate-100 px-3.5 py-2.5 text-sm text-slate-500">
            <Loader2 size={16} className="animate-spin" />
            Pensando… puede tardar unos segundos.
          </div>
        </div>
      )}
    </div>
  )
}
