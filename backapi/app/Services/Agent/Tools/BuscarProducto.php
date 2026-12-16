<?php

namespace App\Services\Agent\Tools;

use App\Models\Product;
use App\Models\User;
use App\Services\Agent\ToolContext;

/**
 * tool: buscar_producto
 *
 * Búsqueda de productos pensada para lenguaje natural de un pedido
 * informal (FASE 9):
 *  - Ignora palabras vacías/unidades ("de", "bolsas", "unidades", "kg"…)
 *    y tolera plurales simples ("discos" → "disco", "caños" → "caño").
 *  - Primero prueba TODAS las palabras significativas (AND); si no hay
 *    resultados, cae a OR y ordena por cantidad de coincidencias.
 *  - Respeta la visibilidad por rol y oculta precios a depósito, igual
 *    que ProductController::index.
 */
class BuscarProducto implements Tool
{
    /**
     * Sólo palabras vacías gramaticales. Se conservan los sustantivos de
     * empaque/unidad ("bolsa", "disco", "kg") porque aportan precisión:
     * "10 bolsas de cemento" debe preferir "Bolsa de cemento" antes que
     * cualquier otro cemento. Los plurales se toleran con variantes.
     */
    private const STOPWORDS = [
        'de', 'del', 'la', 'el', 'los', 'las', 'un', 'una', 'unos', 'unas',
        'y', 'o', 'en', 'para', 'con', 'por', 'al', 'a', 'e', 'u', 'x',
    ];

    private const SELECT_FIELDS = [
        'id', 'name', 'code', 'description', 'precio_lista', 'price', 'impuesto',
        'profit_margin', 'currency_id', 'stock',
        'distribuidor_discount_enabled', 'distribuidor_discount_percent',
        'visibility',
    ];

    public function name(): string
    {
        return 'buscar_producto';
    }

    public function description(): string
    {
        return 'Busca UN producto por nombre, código o descripción (acepta texto informal: '
            . 'plurales, unidades y palabras del pedido). Devuelve máximo 10 resultados con id, '
            . 'nombre, código, stock y precios vigentes. Para un listado con varios ítems usá '
            . 'buscar_productos en una sola llamada.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'consulta' => [
                    'type'        => 'string',
                    'description' => 'Texto a buscar (nombre, código, descripción o frase informal del pedido).',
                ],
            ],
            'required'   => ['consulta'],
        ];
    }

    public function rules(): array
    {
        return [
            'consulta' => 'required|string|min:1|max:200',
        ];
    }

    public function execute(array $args, ToolContext $context): array
    {
        $results = $this->find($args['consulta'], $context->user, 10);

        return [
            'ok'        => true,
            'total'     => count($results),
            'productos' => $results,
            'nota'      => count($results) > 1
                ? 'Hay varias coincidencias: pedile al usuario que aclare cuál antes de continuar.'
                : null,
        ];
    }

    /**
     * Búsqueda reutilizable (también la usa buscar_productos en lote).
     *
     * @return array<int, array{id:int,name:string,code:?string,stock:int}>
     */
    public function find(string $consulta, User $user, int $limit = 10): array
    {
        $tokens = $this->meaningfulTokens($consulta);

        $query = Product::query()->select(self::SELECT_FIELDS);
        $this->applyVisibility($query, $user);
        $this->applyAndMatch($query, $tokens);

        $products = $query->orderBy('name')->limit($limit)->get();

        // Fallback amplio: alguna palabra coincide (ej. descripción parcial).
        // Se ordena por cantidad de tokens significativos encontrados.
        if ($products->isEmpty() && count($tokens) > 1) {
            $fallback = Product::query()->select(self::SELECT_FIELDS);
            $this->applyVisibility($fallback, $user);
            $fallback->where(function ($q) use ($tokens) {
                foreach ($tokens as $token) {
                    foreach ($this->variants($token) as $variant) {
                        $like = "%{$variant}%";
                        $q->orWhere('name', 'like', $like)
                            ->orWhere('code', 'like', $like)
                            ->orWhere('description', 'like', $like);
                    }
                }
            });

            $candidates = $fallback->limit(40)->get();
            $scored = $candidates->map(function (Product $p) use ($tokens) {
                $haystack = mb_strtolower(($p->name ?? '') . ' ' . ($p->code ?? '') . ' ' . ($p->description ?? ''));
                $score = 0;
                foreach ($tokens as $token) {
                    foreach ($this->variants($token) as $variant) {
                        if (str_contains($haystack, $variant)) {
                            $score++;
                            break;
                        }
                    }
                }

                return ['score' => $score, 'product' => $p];
            });

            $products = $scored
                ->sortByDesc(fn ($row) => sprintf('%04d', $row['score']) . $row['product']->name)
                ->take($limit)
                ->pluck('product')
                ->values();
        }

        return $this->mapRows($products, $user);
    }

    /** @return array<int, string> */
    private function rawTokens(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique($parts));
    }

    /** @return array<int, string> */
    private function meaningfulTokens(string $text): array
    {
        $raw = $this->rawTokens($text);
        $filtered = array_values(array_filter($raw, function (string $token): bool {
            if (in_array($token, self::STOPWORDS, true)) {
                return false;
            }
            if (mb_strlen($token) <= 1 && ! ctype_digit($token)) {
                return false;
            }

            return true;
        }));

        // Si todo era palabra vacía/unidad, no dejamos la búsqueda sin tokens.
        return $filtered !== [] ? $filtered : $raw;
    }

    /**
     * Variantes simples para tolerar plurales en texto informal.
     *
     * @return array<int, string>
     */
    private function variants(string $token): array
    {
        $variants = [$token];
        $len = mb_strlen($token);

        if ($len > 3 && str_ends_with($token, 'es')) {
            $variants[] = mb_substr($token, 0, -2);
        }
        if ($len > 2 && str_ends_with($token, 's')) {
            $variants[] = mb_substr($token, 0, -1);
        }

        return array_values(array_unique($variants));
    }

    private function applyVisibility($query, User $user): void
    {
        $role = $user->role;
        if ($role === 'cliente') {
            $query->where('visibility', '!=', 'distribuidor_only');
        } elseif ($role === 'distribuidor') {
            $query->where('visibility', '!=', 'regular_only');
        }
    }

    private function applyAndMatch($query, array $tokens): void
    {
        $query->where(function ($q) use ($tokens) {
            foreach ($tokens as $token) {
                $variants = $this->variants($token);
                $q->where(function ($sub) use ($variants) {
                    foreach ($variants as $variant) {
                        $like = "%{$variant}%";
                        $sub->orWhere('name', 'like', $like)
                            ->orWhere('code', 'like', $like)
                            ->orWhere('description', 'like', $like);
                    }
                });
            }
        });
    }

    private function mapRows($products, User $user): array
    {
        $hidePrice = in_array($user->role, ['deposito'], true);

        return $products->map(function (Product $p) use ($hidePrice) {
            $row = [
                'id'    => (int) $p->id,
                'name'  => (string) $p->name,
                'code'  => $p->code,
                'stock' => (int) $p->stock,
            ];

            if (! $hidePrice) {
                $row['precio_lista'] = (float) $p->precio_lista;
                $row['impuesto']      = (float) $p->impuesto;
                $row['price']         = (float) $p->price;
            }

            return $row;
        })->values()->all();
    }
}
