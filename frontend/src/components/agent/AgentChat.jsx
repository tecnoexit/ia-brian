import { useCallback, useEffect, useRef, useState } from 'react'
import { Bot, History, Loader2, MessageSquarePlus, Send, X } from 'lucide-react'
import { chat, getMessages, listConversations } from '../../api/agent'
import { useAuth } from '../../context/AuthContext'
import { formatDate } from '../../lib/format'
import MessageList from './MessageList'

const ALLOWED_ROLES = ['admin', 'vendedor']

/**
 * Asistente de ventas IA (FASE 6): FAB flotante + panel lateral.
 *
 * - Sólo se muestra a admin/vendedor con sesión iniciada.
 * - Sondea /agent/conversations al montar: si el backend responde 503
 *   (AGENT_ENABLED=false), el componente no renderiza nada (el sistema
 *   queda exactamente como sin la funcionalidad).
 * - El LLM nunca confirma: las tarjetas de borrador tienen un botón
 *   explícito del usuario (DraftSummaryCard).
 */
export default function AgentChat() {
  const { user } = useAuth()
  const allowed = ALLOWED_ROLES.includes(user?.role)

  const [available, setAvailable] = useState(null)
  const [open, setOpen] = useState(false)
  const [conversations, setConversations] = useState([])
  const [showHistory, setShowHistory] = useState(false)
  const [conversationId, setConversationId] = useState(null)
  const [messages, setMessages] = useState([])
  const [input, setInput] = useState('')
  const [sending, setSending] = useState(false)
  const [loadingHistory, setLoadingHistory] = useState(false)
  const [error, setError] = useState('')
  const scrollRef = useRef(null)
  const inputRef = useRef(null)

  const refreshConversations = useCallback(async () => {
    try {
      const { data } = await listConversations()
      setConversations(Array.isArray(data) ? data : [])
    } catch {
      // sin sesión / sin permisos / deshabilitado: se ignora
    }
  }, [])

  useEffect(() => {
    if (!allowed) {
      setAvailable(false)
      return
    }
    let active = true
    listConversations()
      .then(({ data }) => {
        if (!active) return
        setAvailable(true)
        setConversations(Array.isArray(data) ? data : [])
      })
      .catch((err) => {
        if (!active) return
        // 503 => agente deshabilitado: no se muestra nada.
        setAvailable(err?.response?.status !== 503)
      })
    return () => {
      active = false
    }
  }, [allowed])

  useEffect(() => {
    if (!open) return
    const el = scrollRef.current
    if (el) el.scrollTop = el.scrollHeight
  }, [messages, sending, open])

  useEffect(() => {
    if (open) inputRef.current?.focus()
  }, [open])

  const startNewConversation = () => {
    setConversationId(null)
    setMessages([])
    setError('')
    setInput('')
    setShowHistory(false)
  }

  const openConversation = async (id) => {
    setShowHistory(false)
    setError('')
    setConversationId(id)
    setLoadingHistory(true)
    try {
      const { data } = await getMessages(id)
      const mapped = []
      for (const m of data.messages || []) {
        if (m.role === 'user') {
          mapped.push({ id: `m${m.id}`, role: 'user', content: m.content })
        } else if (m.role === 'assistant') {
          if (m.content) mapped.push({ id: `m${m.id}`, role: 'assistant', content: m.content })
        } else if (m.role === 'tool') {
          if (m.draft_id) mapped.push({ id: `d${m.id}`, role: 'draft', draft_id: m.draft_id })
          if (m.quote_id) mapped.push({ id: `q${m.id}`, role: 'quote', quote_id: m.quote_id })
        }
      }
      setMessages(mapped)
    } catch (err) {
      setError(err?.response?.data?.message || 'No se pudo cargar la conversación.')
    } finally {
      setLoadingHistory(false)
    }
  }

  const handleSend = async (e) => {
    e?.preventDefault?.()
    const text = input.trim()
    if (!text || sending) return

    setInput('')
    setError('')
    setMessages((prev) => [...prev, { id: `u-${Date.now()}`, role: 'user', content: text }])
    setSending(true)

    try {
      const { data } = await chat({ conversationId, message: text })
      if (data.conversation_id) setConversationId(data.conversation_id)
      setMessages((prev) => {
        const next = [...prev]
        if (data.draft_id) {
          next.push({ id: `d-${data.draft_id}-${Date.now()}`, role: 'draft', draft_id: data.draft_id })
        }
        if (data.quote_id) {
          next.push({ id: `q-${data.quote_id}-${Date.now()}`, role: 'quote', quote_id: data.quote_id })
        }
        next.push({ id: `a-${Date.now()}`, role: 'assistant', content: data.reply || '' })
        return next
      })
      refreshConversations()
    } catch (err) {
      const res = err?.response
      if (res?.data?.conversation_id) setConversationId(res.data.conversation_id)
      if (res?.status === 503) {
        setError(res?.data?.message || 'El asistente IA está deshabilitado.')
        refreshConversations()
      } else {
        setError(
          res?.data?.reply ||
            res?.data?.message ||
            'No se pudo contactar al asistente. Reintentá en unos minutos.',
        )
      }
    } finally {
      setSending(false)
    }
  }

  if (!allowed || !available) return null

  if (!open) {
    return (
      <button
        type="button"
        onClick={() => setOpen(true)}
        title="Asistente de ventas IA"
        className="fixed bottom-6 right-6 z-50 flex items-center gap-2 rounded-full bg-green-600 px-4 py-3 text-sm font-medium text-white shadow-lg transition hover:bg-green-700"
      >
        <Bot size={20} />
        <span className="hidden sm:inline">Asistente</span>
      </button>
    )
  }

  return (
    <>
      <div className="fixed inset-0 z-40 bg-black/30" onClick={() => setOpen(false)} />
      <aside className="fixed inset-y-0 right-0 z-50 flex w-full flex-col overflow-hidden bg-white shadow-2xl sm:w-[440px]">
        <header className="flex shrink-0 items-center justify-between gap-2 border-b border-slate-200 px-4 py-3">
          <div className="flex min-w-0 items-center gap-2">
            <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-green-100 text-green-700">
              <Bot size={18} />
            </span>
            <div className="min-w-0">
              <h2 className="truncate text-sm font-semibold text-slate-800">Asistente de ventas</h2>
              <p className="truncate text-[11px] text-slate-500">
                Arma presupuestos y borradores; la venta la confirmás vos
              </p>
            </div>
          </div>
          <div className="flex shrink-0 items-center gap-1">
            <button
              type="button"
              onClick={() => {
                setShowHistory((v) => !v)
                refreshConversations()
              }}
              title="Historial de conversaciones"
              className={`rounded-lg p-2 hover:bg-slate-100 ${
                showHistory ? 'bg-slate-100 text-green-700' : 'text-slate-500'
              }`}
            >
              <History size={18} />
            </button>
            <button
              type="button"
              onClick={startNewConversation}
              title="Nueva conversación"
              className="rounded-lg p-2 text-slate-500 hover:bg-slate-100"
            >
              <MessageSquarePlus size={18} />
            </button>
            <button
              type="button"
              onClick={() => setOpen(false)}
              title="Cerrar"
              className="rounded-lg p-2 text-slate-500 hover:bg-slate-100"
            >
              <X size={18} />
            </button>
          </div>
        </header>

        {conversationId && (
          <div className="border-b border-slate-100 bg-slate-50 px-4 py-1.5 text-[11px] text-slate-500">
            Conversación #{conversationId}
          </div>
        )}

        {showHistory && (
          <div className="max-h-56 overflow-y-auto border-b border-slate-200 bg-slate-50 p-2">
            {conversations.length === 0 ? (
              <p className="px-2 py-3 text-xs text-slate-500">Todavía no hay conversaciones.</p>
            ) : (
              <ul className="space-y-1">
                {conversations.map((c) => (
                  <li key={c.id}>
                    <button
                      type="button"
                      onClick={() => openConversation(c.id)}
                      className={`flex w-full items-center justify-between gap-2 rounded-lg px-2.5 py-2 text-left text-xs transition hover:bg-white ${
                        Number(c.id) === Number(conversationId)
                          ? 'bg-white font-medium text-green-700 shadow-sm'
                          : 'text-slate-700'
                      }`}
                    >
                      <span className="min-w-0 truncate">{c.title || `Conversación #${c.id}`}</span>
                      <span className="shrink-0 text-[10px] text-slate-400">
                        {formatDate(c.updated_at)}
                      </span>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </div>
        )}

        <div ref={scrollRef} className="min-h-0 flex-1 overflow-y-auto bg-slate-50/60 p-4">
          <MessageList
            messages={messages}
            loading={loadingHistory}
            sending={sending}
            onSuggestion={(text) => setInput(text)}
          />
        </div>

        {error && (
          <div className="border-t border-red-200 bg-red-50 px-4 py-2 text-xs text-red-700">
            {error}
          </div>
        )}

        <form onSubmit={handleSend} className="border-t border-slate-200 bg-white p-3">
          <div className="flex items-end gap-2">
            <textarea
              ref={inputRef}
              value={input}
              onChange={(e) => setInput(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Enter' && !e.shiftKey) {
                  e.preventDefault()
                  handleSend(e)
                }
              }}
              rows={2}
              maxLength={4000}
              disabled={sending}
              placeholder="Pegá un listado de pedido o pedime un presupuesto…"
              className="max-h-32 min-h-[44px] flex-1 resize-none rounded-xl border border-slate-300 px-3 py-2 text-sm text-slate-800 outline-none focus:border-green-500 focus:ring-2 focus:ring-green-100 disabled:bg-slate-50"
            />
            <button
              type="submit"
              disabled={sending || !input.trim()}
              title="Enviar"
              className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-green-600 text-white transition hover:bg-green-700 disabled:opacity-50"
            >
              {sending ? <Loader2 size={18} className="animate-spin" /> : <Send size={18} />}
            </button>
          </div>
          <p className="mt-1.5 text-[11px] text-slate-400">
            Enter envía · Shift+Enter nueva línea. El asistente nunca confirma ventas por sí mismo.
          </p>
        </form>
      </aside>
    </>
  )
}
