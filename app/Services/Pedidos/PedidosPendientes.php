<?php

namespace App\Services\Pedidos;

use App\Services\Telegram\TelegramClient;
use App\Support\Urgencia;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Los pedidos pendientes de Tublood (proformas y pedidos web) que se mandan en la foto diaria.
 *
 * Lee `powerbi_pedidos_vista` del ERP en el momento y no las tablas locales: `proformas` no guarda
 * provincia ni saldo, no tiene los pedidos web y se sincroniza una vez por día (a la hora del envío estaría
 * vieja). La vista viene por renglón; se agrupa en SQL Server por comprobante, como
 * `ProformaSyncService`. Qué estados cuentan como pendiente vive en `config/pedidos.php`.
 *
 * `consultar()` es lo único que toca el ERP; `armar()` es lógica pura, para testearla sin SQL Server.
 */
class PedidosPendientes
{
    private const VISTA = 'powerbi_pedidos_vista';

    /**
     * Un registro por comprobante con saldo pendiente, en los estados y tipos de la config.
     *
     * @return list<array<string, mixed>>
     */
    public function consultar(): array
    {
        $estados = array_values((array) config('pedidos.estados', ['PENDIENTE']));
        $tipos = array_keys((array) config('pedidos.comprobantes', []));

        $marcasEstados = implode(',', array_fill(0, count($estados), '?'));
        $marcasTipos = implode(',', array_fill(0, count($tipos), '?'));
        $vista = self::VISTA;

        // Ventana opcional: solo los pedidos cargados en los últimos N días. Sin ella entran los
        // que quedaron abiertos hace meses (medido el 2/12/2026: 71 de 199 tenían más de 90 días).
        $dias = config('pedidos.dias');
        $ventana = $dias === null ? '' : 'AND MIN(fecha) >= ?';
        $bindings = [...$tipos, ...$estados];
        if ($dias !== null) {
            $bindings[] = Carbon::now()->subDays((int) $dias)->startOfDay()->toDateString();
        }

        // La zona no está en la vista de pedidos: es la zona de entrega del CLIENTE en el ERP
        // (`CLIENTES.CODI_ZONA` → `ZONAS_ENTREGA.ZONA_DESCRIP`). Medido el 2/12/2026: 56 de 57
        // pedidos de la última semana tienen zona; el que no, es de un cliente sin zona cargada.
        $filas = DB::connection('erp')->select(<<<SQL
            SELECT p.cod_comprobante, p.compro_nro, p.fecha, p.razon_social, p.vendedor, p.codi_vende,
                   p.observacion, LTRIM(RTRIM(z.ZONA_DESCRIP)) zona
            FROM (
                SELECT cod_comprobante,
                       LTRIM(RTRIM(compro_nro)) compro_nro,
                       MIN(fecha) fecha,
                       MAX(CLIENTE) cliente,
                       MAX(razon_social) razon_social,
                       MAX(vendedor) vendedor,
                       MAX(codi_vende) codi_vende,
                       MAX(obser_cabe) observacion
                FROM {$vista}
                WHERE cod_comprobante IN ({$marcasTipos})
                  AND LTRIM(RTRIM(estado)) IN ({$marcasEstados})
                  AND NULLIF(LTRIM(RTRIM(compro_nro)), '') IS NOT NULL
                GROUP BY cod_comprobante, LTRIM(RTRIM(compro_nro))
                HAVING MAX(cant_pend) > 0 {$ventana}
            ) p
            LEFT JOIN CLIENTES c ON c.NUM_CLIENTE = p.cliente
            LEFT JOIN ZONAS_ENTREGA z ON LTRIM(RTRIM(z.CODI_ZONA)) = LTRIM(RTRIM(c.CODI_ZONA))
            SQL, $bindings);

        return array_map(fn ($fila) => (array) $fila, $filas);
    }

    /**
     * Registros del ERP => lo que dibuja la imagen: contadores, renglones (urgentes primero) y cuántos
     * quedaron afuera por el tope de renglones.
     *
     * @param  list<array<string, mixed>>  $filas
     * @return array{fecha: Carbon, total: int, proformas: int, web: int, urgentes: int, filas: list<array<string, mixed>>, ocultas: int}
     */
    public function armar(array $filas, ?Carbon $ahora = null): array
    {
        $ahora ??= Carbon::now();
        $rotulos = (array) config('pedidos.comprobantes', []);

        $pedidos = array_map(fn (array $fila) => [
            'tipo' => $rotulos[trim((string) ($fila['cod_comprobante'] ?? ''))] ?? 'OTRO',
            'nro' => trim((string) ($fila['compro_nro'] ?? '')),
            'fecha' => Carbon::parse((string) $fila['fecha']),
            'cliente' => trim((string) ($fila['razon_social'] ?? '')) ?: 'Sin razón social',
            'vendedor' => $this->vendedorCorto($fila['vendedor'] ?? null, $fila['codi_vende'] ?? null),
            'zona' => $this->zona($fila['zona'] ?? null),
            'urgente' => Urgencia::detectar($fila['observacion'] ?? null),
        ], $filas);

        // Pedido de Lucas (2/12/2026): arriba de todo las urgentes y, debajo, por zona en orden
        // alfabético (el mismo del desplegable de zonas del ERP). Cada bloque va ordenado por zona;
        // SIN ZONA al final. Dentro de una zona, los más recientes primero y, a igual fecha, por
        // número (natural: "9" antes que "10"): solo por número mezclaría los pedidos web (881…)
        // con las proformas (50803…).
        usort($pedidos, fn (array $a, array $b) => ($b['urgente'] <=> $a['urgente'])
            ?: (($a['zona'] === 'SIN ZONA') <=> ($b['zona'] === 'SIN ZONA'))
            ?: strcmp($a['zona'], $b['zona'])
            ?: ($b['fecha']->timestamp <=> $a['fecha']->timestamp)
            ?: strnatcmp($a['nro'], $b['nro']));

        // Nunca más de lo que cabe en un álbum de Telegram (10 imágenes de `filas_por_imagen`).
        $tope = min(
            max(1, (int) config('pedidos.filas', 180)),
            TelegramClient::MAX_ALBUM * max(1, (int) config('pedidos.filas_por_imagen', 18)),
        );

        return [
            'fecha' => $ahora,
            'total' => count($pedidos),
            'proformas' => count(array_filter($pedidos, fn ($p) => $p['tipo'] === 'PROFORMA')),
            'web' => count(array_filter($pedidos, fn ($p) => $p['tipo'] === 'WEB')),
            'urgentes' => count(array_filter($pedidos, fn ($p) => $p['urgente'])),
            'filas' => array_slice($pedidos, 0, $tope),
            'ocultas' => max(0, count($pedidos) - $tope),
        ];
    }

    /**
     * "Carolina Mendez (TUBLOOD S.A)" + "CM" => "CM · Carolina M.". Un vendedor de una sola palabra
     * ("Tublood") va entero, y sin código sale solo el nombre.
     */
    public function vendedorCorto(mixed $vendedor, mixed $codigo): string
    {
        $nombre = trim(preg_replace('/\(.*?\)/u', '', (string) $vendedor) ?? '');
        $partes = preg_split('/\s+/u', $nombre, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // "TUBLOOD S.A" es la empresa, no una persona con inicial "S.".
        while (count($partes) > 1 && preg_match('/^(S\.?A\.?|S\.?R\.?L\.?|S\.?A\.?S\.?)$/iu', end($partes))) {
            array_pop($partes);
        }

        $corto = match (true) {
            $partes === [] => '',
            count($partes) === 1 => $partes[0],
            default => $partes[0].' '.mb_strtoupper(mb_substr($partes[1], 0, 1)).'.',
        };

        $codigo = trim((string) $codigo);

        return match (true) {
            $codigo !== '' && $corto !== '' => "{$codigo} · {$corto}",
            $corto !== '' => $corto,
            $codigo !== '' => $codigo,
            default => 'Sin vendedor',
        };
    }

    /**
     * La zona de entrega del cliente tal como la nombra el ERP ("ZONA NORTE"), en mayúsculas.
     * `config('pedidos.zonas_rotulos')` permite mostrarla con otro nombre sin tocar el ERP.
     */
    public function zona(mixed $descripcion): string
    {
        $zona = mb_strtoupper(trim((string) $descripcion));

        if ($zona === '') {
            return 'SIN ZONA';
        }

        return mb_strtoupper((string) (config('pedidos.zonas_rotulos')[$zona] ?? $zona));
    }
}
