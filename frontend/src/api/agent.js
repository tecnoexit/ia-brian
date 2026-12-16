import api from './client'

/**
 * Endpoints del asistente IA (reutiliza axios + token de client.js).
 * Todos los importes/estados vienen resueltos por el backend: el navegador
 * nunca ve tool-calls ni decide precios.
 */

export function chat({ conversationId, message }) {
  return api.post('/agent/chat', {
    conversation_id: conversationId ?? null,
    message,
  })
}

export function listConversations() {
  return api.get('/agent/conversations')
}

export function getMessages(conversationId) {
  return api.get(`/agent/conversations/${conversationId}/messages`)
}

export function getDraft(draftId) {
  return api.get(`/agent/drafts/${draftId}`)
}

export function confirmDraft(draftId) {
  return api.post(`/agent/drafts/${draftId}/confirm`)
}

export default {
  chat,
  listConversations,
  getMessages,
  getDraft,
  confirmDraft,
}
