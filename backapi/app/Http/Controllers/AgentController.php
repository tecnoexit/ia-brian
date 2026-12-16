<?php

namespace App\Http\Controllers;

use App\Exceptions\DraftNotConfirmableException;
use App\Models\AgentConversation;
use App\Models\AgentDraft;
use App\Services\Agent\AgentOrchestrator;
use App\Services\Agent\LlmException;
use App\Services\InvoiceService;
use Illuminate\Http\Request;

/**
 * Endpoints del asistente IA (FASE 3: chat + conversaciones).
 *
 * Seguridad:
 *  - AGENT_ENABLED=false → 503 (sin superficie expuesta).
 *  - auth:sanctum + roles de AGENT_ROLES (admin,vendedor) + throttle.
 *  - Cada usuario sólo ve sus propias conversaciones (ownership estricto).
 *  - El LLM nunca confirma ventas: eso es POST /agent/drafts/{id}/confirm (FASE 5).
 */
class AgentController extends Controller
{
    /**
     * POST /api/agent/chat
     * Envía un mensaje al agente y devuelve su respuesta final.
     */
    public function chat(Request $request, AgentOrchestrator $orchestrator)
    {
        if ($denied = $this->denyIfUnavailable($request)) {
            return $denied;
        }

        $data = $request->validate([
            'conversation_id' => 'sometimes|nullable|integer|exists:agent_conversations,id',
            'message'         => 'required|string|min:1|max:4000',
        ]);

        // Ownership (AgentConversationPolicy): debe pertenecer al usuario autenticado.
        $conversation = null;
        if (! empty($data['conversation_id'])) {
            $conversation = AgentConversation::find($data['conversation_id']);

            if (! $conversation || ! $request->user()->can('view', $conversation)) {
                return response()->json(['message' => 'Conversación no encontrada'], 404);
            }
        }

        if (! $conversation) {
            $conversation = AgentConversation::create([
                'user_id' => $request->user()->id,
                'title'   => null,
            ]);
        }

        try {
            $result = $orchestrator->handle($request->user(), $conversation, $data['message']);
        } catch (LlmException $e) {
            // Error del servidor LLM: mensaje amigable ya saneado en LlmException.
            return response()->json([
                'conversation_id' => (int) $conversation->id,
                'reply'           => $e->getMessage(),
                'error'           => true,
            ], 502);
        }

        return response()->json($result);
    }

    /**
     * GET /api/agent/conversations
     * Lista las conversaciones del usuario autenticado (más recientes primero).
     */
    public function conversations(Request $request)
    {
        if ($denied = $this->denyIfUnavailable($request)) {
            return $denied;
        }

        $conversations = AgentConversation::query()
            ->where('user_id', $request->user()->id)
            ->withCount(['messages as messages_count'])
            ->orderByDesc('updated_at')
            ->limit(50)
            ->get(['id', 'title', 'created_at', 'updated_at']);

        return response()->json($conversations);
    }

    /**
     * GET /api/agent/conversations/{conversation}/messages
     * Historial de una conversación propia (para reabrir el chat).
     */
    public function messages(Request $request, int $conversationId)
    {
        if ($denied = $this->denyIfUnavailable($request)) {
            return $denied;
        }

        $conversation = AgentConversation::find($conversationId);

        if (! $conversation || ! $request->user()->can('view', $conversation)) {
            return response()->json(['message' => 'Conversación no encontrada'], 404);
        }

        $messages = $conversation->messages()
            ->get()
            ->map(fn ($m) => [
                'id'         => $m->id,
                'role'       => $m->role,
                'content'    => $m->content,
                'tool_name'  => $m->tool_name,
                'draft_id'   => $m->draft_id,
                'quote_id'   => $m->quote_id,
                'created_at' => $m->created_at,
            ]);

        return response()->json([
            'conversation_id' => (int) $conversation->id,
            'title'           => $conversation->title,
            'messages'        => $messages,
        ]);
    }

    /**
     * GET /api/agent/drafts/{draftId}
     * Detalle de un borrador propio (para la tarjeta de revisión/confirmación).
     */
    public function draft(Request $request, int $draftId)
    {
        if ($denied = $this->denyIfUnavailable($request)) {
            return $denied;
        }

        $draft = AgentDraft::with('items')->find($draftId);

        if (! $draft || ! $request->user()->can('view', $draft)) {
            return response()->json(['message' => 'Borrador no encontrado'], 404);
        }

        $draft->expireIfDue();

        return response()->json($draft->load('items'));
    }

    /**
     * POST /api/agent/drafts/{draftId}/confirm
     * FASE 5 — Confirmación de un borrador: ÚNICA vía por la que el
     * asistente puede derivar en una factura, y la ejecuta SIEMPRE el
     * usuario autenticado (nunca el LLM).
     *
     * Nota: no depende de AGENT_ENABLED (sólo rol + ownership + throttle):
     * un borrador ya preparado debe poder facturarse aunque el modelo
     * esté apagado o el agente deshabilitado.
     */
    public function confirmDraft(Request $request, InvoiceService $invoices, int $draftId)
    {
        if ($denied = $this->denyIfUnavailable($request, requireEnabled: false)) {
            return $denied;
        }

        // Ownership estricto (AgentDraftPolicy): borrador ajeno → 404.
        $draft = AgentDraft::find($draftId);

        if (! $draft || ! $request->user()->can('confirm', $draft)) {
            return response()->json(['message' => 'Borrador no encontrado'], 404);
        }

        try {
            $result = $invoices->confirmDraft($draft, $request->user());
        } catch (DraftNotConfirmableException $e) {
            // 409: ya facturado / vencido / en curso / cancelado.
            return response()->json(['message' => $e->getMessage()], 409);
        }

        // 409 price_changed: no se facturó; el borrador quedó actualizado
        // con los precios vigentes para que el usuario revise y confirme.
        if (! empty($result['price_changed'])) {
            return response()->json([
                'message'        => 'Los precios cambiaron desde que se preparó el borrador. '
                    . 'Se actualizó el resumen: revisalo y confirmá nuevamente.',
                'price_changed'  => true,
                'price_changes'  => $result['price_changes'],
                'stock_warnings' => $result['stock_warnings'],
                'draft'          => $result['draft'],
            ], 409);
        }

        return response()->json([
            'message'        => 'Venta confirmada: factura nº ' . $result['invoice']->id . ' creada.',
            'invoice'        => $result['invoice']->load(['items', 'seller']),
            'stock_warnings' => $result['stock_warnings'],
            'price_changes'  => [],
        ], 201);
    }

    /**
     * Disponibilidad + rol. Devuelve la respuesta HTTP de rechazo o null
     * si puede continuar.
     */
    private function denyIfUnavailable(Request $request, bool $requireEnabled = true): ?\Illuminate\Http\JsonResponse
    {
        if ($requireEnabled && ! config('agent.enabled')) {
            return response()->json([
                'message' => 'El asistente IA está deshabilitado. Active AGENT_ENABLED para usarlo.',
            ], 503);
        }

        $allowedRoles = config('agent.roles', []);
        if (! in_array($request->user()?->role, $allowedRoles, true)) {
            return response()->json([
                'message' => 'No tenés permiso para usar el asistente IA.',
            ], 403);
        }

        return null;
    }
}
