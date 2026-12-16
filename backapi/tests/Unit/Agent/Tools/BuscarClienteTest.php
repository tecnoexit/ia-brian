<?php

namespace Tests\Unit\Agent\Tools;

use App\Models\Client;
use App\Models\User;
use App\Services\Agent\ToolContext;
use App\Services\Agent\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Prueba obligatoria #1 — Búsqueda de clientes (tool buscar_cliente).
 */
class BuscarClienteTest extends TestCase
{
    use RefreshDatabase;

    private ToolRegistry $registry;
    private ToolContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = ToolRegistry::make();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->context = new ToolContext($admin);
    }

    private function client(array $attrs = []): Client
    {
        return Client::create(array_merge([
            'name'   => 'Juan Pérez',
            'phone'  => '11-5555-0001',
            'email'  => 'juan@example.com',
            'active' => true,
            'type'   => 'regular',
        ], $attrs));
    }

    public function test_encuentra_cliente_por_nombre(): void
    {
        $this->client();
        $this->client(['name' => 'María Gómez', 'phone' => '11-5555-0002', 'email' => 'maria@example.com']);

        $result = $this->registry->execute(
            'buscar_cliente',
            json_encode(['consulta' => 'Pérez']),
            $this->context
        );

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['total']);
        $this->assertSame('Juan Pérez', $result['clientes'][0]['name']);
        $this->assertArrayHasKey('id', $result['clientes'][0]);
        $this->assertArrayHasKey('type', $result['clientes'][0]);
    }

    public function test_encuentra_cliente_por_telefono_y_email(): void
    {
        $this->client();

        $porTel = $this->registry->execute('buscar_cliente', json_encode(['consulta' => '5555-0001']), $this->context);
        $this->assertSame(1, $porTel['total']);

        $porEmail = $this->registry->execute('buscar_cliente', json_encode(['consulta' => 'juan@example']), $this->context);
        $this->assertSame(1, $porEmail['total']);
    }

    public function test_no_devuelve_clientes_inactivos(): void
    {
        $this->client(['active' => false]);

        $result = $this->registry->execute('buscar_cliente', json_encode(['consulta' => 'Pérez']), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertSame(0, $result['total']);
    }

    public function test_coincidencias_multiples_senala_ambiguedad(): void
    {
        $this->client();
        $this->client(['name' => 'Juan Rodríguez', 'phone' => '11-5555-0009', 'email' => 'juan2@example.com']);

        $result = $this->registry->execute('buscar_cliente', json_encode(['consulta' => 'Juan']), $this->context);

        $this->assertSame(2, $result['total']);
        $this->assertNotNull($result['nota']);
        $this->assertStringContainsString('aclare', $result['nota']);
    }

    public function test_sin_resultados_devuelve_lista_vacia(): void
    {
        $result = $this->registry->execute('buscar_cliente', json_encode(['consulta' => 'no-existe-xyz']), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertSame(0, $result['total']);
        $this->assertSame([], $result['clientes']);
    }
}
