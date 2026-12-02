<?php

namespace Tests\Feature;

use App\Services\Pedidos\FotoPedidosPng;
use App\Services\Pedidos\PedidosPendientes;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * La foto diaria de pedidos pendientes por Telegram.
 *
 * `PedidosPendientes::consultar()` es lo único que toca el ERP y se reemplaza por filas de ejemplo;
 * el resto (armado, imagen, envío) corre de verdad, con `Http::fake()` en lugar de Telegram.
 */
class FotoPedidosTest extends TestCase
{
    private const TOKEN = '123456:ABC-token-secreto';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-03 08:00:00');
        config([
            'services.telegram.token' => self::TOKEN,
            'services.telegram.chat_id' => '-1001',
            'pedidos.filas' => 180,
            'pedidos.dias' => null,
        ]);
    }

    private function fila(string $nro, array $attrs = []): array
    {
        return $attrs + [
            'cod_comprobante' => 'DDD', 'compro_nro' => $nro, 'fecha' => '2026-12-02 00:00:00.000',
            'razon_social' => "Cliente {$nro}", 'vendedor' => 'Carolina Mendez (TUBLOOD S.A)', 'codi_vende' => 'CM',
            'zona' => 'ZONA NORTE', 'observacion' => null,
        ];
    }

    private function conPedidos(array $filas): void
    {
        $this->partialMock(PedidosPendientes::class, fn ($m) => $m->shouldReceive('consultar')->andReturn($filas));
    }

    public function test_arma_los_contadores_el_tipo_y_deja_las_urgentes_primero(): void
    {
        $resumen = app(PedidosPendientes::class)->armar([
            $this->fila('50847'),
            $this->fila('50852', ['observacion' => 'URGENTE para hoy']),
            $this->fila('881', ['cod_comprobante' => 'DDW', 'fecha' => '2026-12-03 00:00:00.000']),
        ], now());

        $this->assertSame(3, $resumen['total']);
        $this->assertSame(2, $resumen['proformas']);
        $this->assertSame(1, $resumen['web']);
        $this->assertSame(1, $resumen['urgentes']);

        // La urgente primero; después la más reciente (el web de hoy), después la otra proforma.
        $this->assertSame(['50852', '881', '50847'], array_column($resumen['filas'], 'nro'));
        $this->assertSame(['PROFORMA', 'WEB', 'PROFORMA'], array_column($resumen['filas'], 'tipo'));
    }

    public function test_ordena_urgentes_primero_y_despues_por_zona_alfabetica(): void
    {
        $resumen = app(PedidosPendientes::class)->armar([
            $this->fila('1', ['zona' => 'ZONA TRANSPORTE']),
            $this->fila('2', ['zona' => null]),
            $this->fila('3', ['zona' => 'ZONA CENTRO']),
            $this->fila('4', ['zona' => 'ZONA SUR RAMAL LA PLATA']),
            $this->fila('5', ['zona' => 'ZONA SUR']),
            $this->fila('6', ['zona' => 'RETIRA']),
            $this->fila('7', ['zona' => 'ZONA TRANSPORTE', 'observacion' => 'URGENTE']),
            $this->fila('8', ['zona' => 'ZONA NORTE', 'observacion' => 'urgente']),
        ], now());

        $this->assertSame(
            ['8', '7',                       // urgentes, también por zona (NORTE antes que TRANSPORTE)
                '6', '3', '5', '4', '1', '2'], // RETIRA, CENTRO, SUR, SUR RAMAL…, TRANSPORTE, y SIN ZONA al final
            array_column($resumen['filas'], 'nro'),
        );
    }

    public function test_el_tope_de_renglones_no_cambia_los_contadores(): void
    {
        config(['pedidos.filas' => 2]);

        $resumen = app(PedidosPendientes::class)->armar([
            $this->fila('1'), $this->fila('2'), $this->fila('3'), $this->fila('4', ['observacion' => 'urgente']),
        ], now());

        $this->assertSame(4, $resumen['total']);
        $this->assertCount(2, $resumen['filas']);
        $this->assertSame(2, $resumen['ocultas']);
        $this->assertSame('4', $resumen['filas'][0]['nro'], 'la urgente entra aunque tenga el número más alto');
    }

    public function test_el_vendedor_sale_abreviado_y_la_zona_es_la_de_entrega_del_erp(): void
    {
        $p = app(PedidosPendientes::class);

        $this->assertSame('CM · Carolina M.', $p->vendedorCorto('Carolina Mendez (TUBLOOD S.A)', 'CM'));
        $this->assertSame('07 · TUBLOOD', $p->vendedorCorto('TUBLOOD S.A', '07'), 'la sociedad no es una inicial');
        $this->assertSame('7 · Tublood', $p->vendedorCorto('Tublood', '7'));
        $this->assertSame('Sin vendedor', $p->vendedorCorto(null, null));

        $this->assertSame('ZONA NORTE', $p->zona('ZONA NORTE'));
        $this->assertSame('ZONA SUR RAMAL LA PLATA', $p->zona(' zona sur ramal la plata '));
        $this->assertSame('SIN ZONA', $p->zona(null));
        $this->assertSame('SIN ZONA', $p->zona('  '));

        // Si Tublood la llama distinto que el ERP, se rotula por config sin tocar el ERP.
        config(['pedidos.zonas_rotulos' => ['ZONA CENTRO' => 'Zona CABA']]);
        $this->assertSame('ZONA CABA', $p->zona('ZONA CENTRO'));
        $this->assertSame('ZONA SUR', $p->zona('ZONA SUR'));
    }

    public function test_la_imagen_es_un_png(): void
    {
        $resumen = app(PedidosPendientes::class)->armar([$this->fila('50847'), $this->fila('50852', ['observacion' => 'urgente'])], now());

        $png = app(FotoPedidosPng::class)->render($resumen);

        $this->assertStringStartsWith("\x89PNG", $png);
        [$ancho, $alto] = getimagesizefromstring($png);
        $this->assertSame(860, $ancho);
        $this->assertGreaterThan(300, $alto);
    }

    public function test_por_defecto_manda_una_sola_imagen_con_todo_al_chat_configurado(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->conPedidos([$this->fila('50852', ['observacion' => 'URGENTE']), $this->fila('50847')]);

        $this->artisan('pedidos:foto-diaria')->assertExitCode(0);

        // Un solo envío, y como archivo: como foto, Telegram la reduciría a 1280 px de alto.
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $this->assertStringContainsString('/bot'.self::TOKEN.'/sendDocument', $request->url());

            $campos = collect($request->data())->pluck('contents', 'name');

            return $campos['chat_id'] === '-1001'
                && $campos['caption'] === 'Pendientes: 2 · Urgentes: 1 · 03/12/2026'
                && str_starts_with((string) $campos['document'], "\x89PNG");
        });
    }

    public function test_por_defecto_todas_las_filas_van_en_la_misma_imagen(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->conPedidos($this->muchas(55));

        $this->artisan('pedidos:foto-diaria')->assertExitCode(0);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $png = collect($request->data())->pluck('contents', 'name')['document'];

            // 55 renglones de 54 px más el encabezado: una sola imagen, sin cortar en páginas.
            $this->assertGreaterThan(55 * 54, getimagesizefromstring($png)[1]);

            return true;
        });
    }

    public function test_con_chat_manda_a_ese_chat_y_no_al_de_la_config(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->conPedidos([$this->fila('1')]);

        $this->artisan('pedidos:foto-diaria', ['--chat' => '-999'])->assertExitCode(0);

        Http::assertSent(fn (Request $r) => collect($r->data())->pluck('contents', 'name')['chat_id'] === '-999');
    }

    public function test_sin_pendientes_manda_la_foto_igual(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->conPedidos([]);

        $this->artisan('pedidos:foto-diaria')->assertExitCode(0);

        Http::assertSent(fn (Request $r) => collect($r->data())->pluck('contents', 'name')['caption'] === 'Pendientes: 0 · Urgentes: 0 · 03/12/2026');
    }

    public function test_sin_token_o_sin_chat_avisa_y_no_manda_nada(): void
    {
        Http::fake();
        $this->conPedidos([$this->fila('1')]);

        config(['services.telegram.token' => null]);
        $this->artisan('pedidos:foto-diaria')->assertExitCode(0);

        config(['services.telegram.token' => self::TOKEN, 'services.telegram.chat_id' => null]);
        $this->artisan('pedidos:foto-diaria')->assertExitCode(0);

        Http::assertNothingSent();
    }

    /** @return list<array<string, mixed>> */
    private function muchas(int $cantidad): array
    {
        return array_map(fn (int $i) => $this->fila((string) (53000 + $i)), range(1, $cantidad));
    }

    public function test_con_muchas_filas_manda_un_album_con_una_imagen_por_pagina(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->conPedidos($this->muchas(40));

        $this->artisan('pedidos:foto-diaria', ['--formato' => 'album'])->assertExitCode(0);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $this->assertStringEndsWith('/sendMediaGroup', $request->url());

            $campos = collect($request->data())->pluck('contents', 'name');
            $media = json_decode($campos['media'], true);

            // 40 renglones a 18 por imagen: 18 + 18 + 4.
            $this->assertCount(3, $media);
            $this->assertSame('Pendientes: 40 · Urgentes: 0 · 03/12/2026', $media[0]['caption']);
            $this->assertArrayNotHasKey('caption', $media[1], 'el texto va solo en la primera');
            $this->assertSame(['attach://p0', 'attach://p1', 'attach://p2'], array_column($media, 'media'));
            foreach (['p0', 'p1', 'p2'] as $campo) {
                $this->assertStringStartsWith("\x89PNG", (string) $campos[$campo]);
            }

            return true;
        });
    }

    public function test_cada_pagina_cabe_sin_que_telegram_la_achique(): void
    {
        $resumen = app(PedidosPendientes::class)->armar($this->muchas(40), now());

        $paginas = app(FotoPedidosPng::class)->paginas($resumen, 18);

        $this->assertCount(3, $paginas);
        foreach ($paginas as $png) {
            [$ancho, $alto] = getimagesizefromstring($png);
            $this->assertSame(860, $ancho);
            $this->assertLessThan(1280, $alto, 'Telegram reduce las fotos a 1280 px de alto');
        }
        // La primera lleva los contadores, así que es la más alta; las otras, una barra corta.
        $this->assertGreaterThan(getimagesizefromstring($paginas[1])[1], getimagesizefromstring($paginas[0])[1]);
    }

    public function test_el_tope_de_filas_nunca_pasa_de_lo_que_cabe_en_un_album(): void
    {
        config(['pedidos.filas' => 500, 'pedidos.filas_por_imagen' => 5]);

        $resumen = app(PedidosPendientes::class)->armar($this->muchas(80), now());

        $this->assertCount(50, $resumen['filas'], '10 imágenes de 5');
        $this->assertSame(30, $resumen['ocultas']);
        $this->assertSame(80, $resumen['total']);
        $this->assertCount(10, app(FotoPedidosPng::class)->paginas($resumen, 5));
    }

    public function test_formato_archivo_manda_la_imagen_completa_como_documento(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->conPedidos($this->muchas(40));

        $this->artisan('pedidos:foto-diaria', ['--formato' => 'archivo'])->assertExitCode(0);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $this->assertStringEndsWith('/sendDocument', $request->url());

            $campos = collect($request->data())->keyBy('name');
            $this->assertStringStartsWith("\x89PNG", (string) $campos['document']['contents']);
            $this->assertSame('pedidos-pendientes-2026-12-03.png', $campos['document']['filename']);

            // La imagen completa: las 40 filas en una sola, mucho más alta que 1280 px.
            $this->assertGreaterThan(1280, getimagesizefromstring($campos['document']['contents'])[1]);

            return true;
        });
    }

    public function test_formato_ambos_manda_el_album_y_el_archivo(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->conPedidos($this->muchas(40));

        $this->artisan('pedidos:foto-diaria', ['--formato' => 'ambos'])->assertExitCode(0);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendMediaGroup'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendDocument'));
    }

    public function test_un_formato_desconocido_falla_sin_mandar_nada(): void
    {
        Http::fake();
        $this->conPedidos([$this->fila('1')]);

        $this->artisan('pedidos:foto-diaria', ['--formato' => 'gif'])->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_ver_guarda_la_imagen_y_no_manda_nada(): void
    {
        Http::fake();
        $this->conPedidos([$this->fila('1')]);
        $ruta = storage_path('app/pedidos-foto.png');
        @unlink($ruta);

        $this->artisan('pedidos:foto-diaria', ['--ver' => true])->assertExitCode(0);

        Http::assertNothingSent();
        $this->assertFileExists($ruta);
        $this->assertStringStartsWith("\x89PNG", (string) file_get_contents($ruta));
        $this->assertFileExists(storage_path('app/pedidos-foto-p1.png'));
        @unlink($ruta);
        @unlink(storage_path('app/pedidos-foto-p1.png'));
    }

    public function test_si_telegram_rechaza_la_foto_falla_y_el_log_no_lleva_el_token(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: chat not found'], 400)]);
        $this->conPedidos([$this->fila('1')]);
        Log::spy();

        $this->artisan('pedidos:foto-diaria')->assertExitCode(1);

        Log::shouldHaveReceived('error')->withArgs(
            fn (string $mensaje) => str_contains($mensaje, 'chat not found') && ! str_contains($mensaje, self::TOKEN),
        )->once();
    }

    public function test_un_error_de_conexion_no_filtra_el_token(): void
    {
        Http::fake(['api.telegram.org/*' => fn () => throw new ConnectionException('cURL error 28 for https://api.telegram.org/bot'.self::TOKEN.'/sendPhoto')]);
        $this->conPedidos([$this->fila('1')]);
        Log::spy();

        $this->artisan('pedidos:foto-diaria')->assertExitCode(1);

        Log::shouldHaveReceived('error')->withArgs(
            fn (string $mensaje) => str_contains($mensaje, 'cURL error 28') && ! str_contains($mensaje, self::TOKEN),
        )->once();
    }
}
