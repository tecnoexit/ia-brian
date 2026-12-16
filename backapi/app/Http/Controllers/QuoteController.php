<?php

namespace App\Http\Controllers;

use App\Models\Quote;
use App\Services\QuoteService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class QuoteController extends Controller
{
    public function __construct(private readonly QuoteService $quotes)
    {
    }

    /**
     * Listar presupuestos. Admin ve todos, vendedor solo los suyos.
     */
    public function index(Request $request)
    {
        $query = Quote::with(['items', 'seller']);

        if ($request->user()->role !== 'admin') {
            $query->where('seller_id', $request->user()->id);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('client_name', 'like', "%{$search}%")
                  ->orWhere('id', 'like', "%{$search}%");
            });
        }

        if ($request->filled('seller_id') && $request->user()->role === 'admin') {
            $query->where('seller_id', $request->seller_id);
        }

        if ($request->filled('estado')) {
            $query->where('estado', $request->estado);
        }

        if ($request->filled('client_type')) {
            $query->where('client_type', $request->client_type);
        }

        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $paginated = $query->orderBy('created_at', 'desc')->paginate(20);

        if ($request->user()->role === 'deposito') {
            $paginated->getCollection()->each(fn ($q) => $this->hideQuotePrices($q));
        }

        return response()->json($paginated->toArray());
    }

    /**
     * Crear un presupuesto con sus items.
     */
    public function store(Request $request)
    {
        $request->validate([
            'client_id'             => 'nullable|integer|exists:clients,id',
            'client_name'           => 'required|string|max:255',
            'client_phone'          => 'nullable|string|max:100',
            'client_email'          => 'nullable|string|max:255',
            'payment_method'        => 'nullable|string|in:efectivo,cheque,transferencia,credito',
            'tax_rate'              => 'nullable|numeric|min:0|max:100',
            'estado'                => 'nullable|in:pendiente,aceptado,rechazado,vencido',
            'valid_until'           => 'nullable|date',
            'notes'                 => 'nullable|string',
            'seller_id'             => 'nullable|integer|exists:users,id',
            'items'                 => 'required|array|min:1',
            'items.*.product_id'    => 'nullable|integer|exists:products,id',
            'items.*.product_name'  => 'required|string|max:255',
            'items.*.product_code'  => 'nullable|string|max:255',
            'items.*.quantity'      => 'required|integer|min:1',
            'items.*.unit_price'    => 'nullable|numeric|min:0',
            'items.*.base_unit_price' => 'nullable|numeric|min:0',
            'items.*.price_adjust_percent' => 'nullable|numeric',
            'items.*.notes'         => 'nullable|string',
        ]);

        return DB::transaction(function () use ($request) {
            $quote = $this->quotes->createFromRequest($request);

            if ($request->user()->role === 'deposito') {
                $this->hideQuotePrices($quote);
            }

            return response()->json($quote, 201);
        });
    }

    /**
     * Ver detalle de un presupuesto.
     */
    public function show(Request $request, Quote $quote)
    {
        if ($request->user()->role !== 'admin' && $quote->seller_id !== $request->user()->id) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        $quote->load(['items.product', 'seller', 'client']);
        if ($request->user()->role === 'deposito') {
            $this->hideQuotePrices($quote);
        }
        return response()->json($quote);
    }

    /**
     * Actualizar un presupuesto. Reemplaza por completo los items
     * (permite editarlo cuantas veces sea necesario).
     */
    public function update(Request $request, Quote $quote)
    {
        if ($request->user()->role !== 'admin' && $quote->seller_id !== $request->user()->id) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        $request->validate([
            'client_id'             => 'nullable|integer|exists:clients,id',
            'client_name'           => 'sometimes|required|string|max:255',
            'client_phone'          => 'nullable|string|max:100',
            'client_email'          => 'nullable|string|max:255',
            'payment_method'        => 'nullable|string|in:efectivo,cheque,transferencia,credito',
            'tax_rate'              => 'nullable|numeric|min:0|max:100',
            'estado'                => 'nullable|in:pendiente,aceptado,rechazado,vencido',
            'valid_until'           => 'nullable|date',
            'notes'                 => 'nullable|string',
            'seller_id'             => 'nullable|integer|exists:users,id',
            'items'                 => 'nullable|array|min:1',
            'items.*.product_id'    => 'nullable|integer|exists:products,id',
            'items.*.product_name'  => 'required_with:items|string|max:255',
            'items.*.product_code'  => 'nullable|string|max:255',
            'items.*.quantity'      => 'required_with:items|integer|min:1',
            'items.*.unit_price'    => 'nullable|numeric|min:0',
            'items.*.base_unit_price' => 'nullable|numeric|min:0',
            'items.*.price_adjust_percent' => 'nullable|numeric',
            'items.*.notes'         => 'nullable|string',
        ]);

        return DB::transaction(function () use ($request, $quote) {
            $quote = $this->quotes->updateFromRequest($request, $quote);

            if ($request->user()->role === 'deposito') {
                $this->hideQuotePrices($quote);
            }

            return response()->json($quote);
        });
    }

    /**
     * Eliminar un presupuesto.
     */
    public function destroy(Request $request, Quote $quote)
    {
        if ($request->user()->role !== 'admin' && $quote->seller_id !== $request->user()->id) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        $quote->delete();
        return response()->json(['message' => 'Presupuesto eliminado correctamente']);
    }

    /**
     * Oculta los campos de precio de un presupuesto (para el rol depósito).
     */
    private function hideQuotePrices(Quote $quote): void
    {
        $quote->makeHidden(['subtotal', 'tax_rate', 'tax_amount', 'total']);
        if ($quote->relationLoaded('items') && $quote->items) {
            $quote->items->makeHidden(['unit_price', 'total_price']);
        }
    }
}
