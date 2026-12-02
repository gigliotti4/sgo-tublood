<?php

namespace App\Services\Pedidos;

use GdImage;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Dibuja con GD la imagen de "Pedidos pendientes" que se manda por Telegram: encabezado, cuatro
 * contadores y la lista (tipo, número, fecha, cliente, vendedor, zona) con las urgentes en rojo.
 *
 * GD y no un navegador: el servidor no tiene Chromium ni fuentes, y no se instala nada en producción
 * para esto. La fuente es DejaVu Sans, que ya viene en `vendor/` con dompdf.
 *
 * Recibe lo que devuelve `PedidosPendientes::armar()` y devuelve los bytes del PNG.
 */
class FotoPedidosPng
{
    private const ANCHO = 860;

    private const MARGEN = 28;

    private const ALTO_FILA = 46;

    private const SEPARACION = 8;

    /** Columnas de la lista: posición x de cada una. */
    private const X_TIPO = 40;

    private const X_NRO = 160;

    private const X_FECHA = 244;

    private const X_CLIENTE = 316;

    private const X_VENDEDOR = 524;

    private const X_ZONA = 646;

    private const ANCHO_CLIENTE = 196;

    private const ANCHO_VENDEDOR = 114;

    /** Hasta el margen derecho: "ZONA TRANSPORTE ROSARIO" es la más larga. */
    private const ANCHO_ZONA = 186;

    private GdImage $img;

    private string $regular;

    private string $negrita;

    /** @var array<string, int> */
    private array $colores = [];

    /**
     * @param  array{fecha: Carbon, total: int, proformas: int, web: int, urgentes: int, filas: list<array<string, mixed>>, ocultas: int}  $resumen
     */
    public function render(array $resumen): string
    {
        $this->cargarFuentes();

        return $this->dibujar($resumen, $resumen['filas'], 1, 1, $resumen['ocultas']);
    }

    /**
     * La misma lista cortada en imágenes de `$porPagina` renglones, para mandarlas como álbum. Telegram
     * reduce las fotos a 1280 px de alto: una sola imagen con decenas de filas llega ilegible.
     * La primera lleva el encabezado y los contadores; las otras, una barra corta con "2/4".
     *
     * @param  array{fecha: Carbon, total: int, proformas: int, web: int, urgentes: int, filas: list<array<string, mixed>>, ocultas: int}  $resumen
     * @return list<string> PNG, uno por página
     */
    public function paginas(array $resumen, int $porPagina): array
    {
        $this->cargarFuentes();

        // Parejas: 55 filas a 18 por página dejarían la última con un solo renglón; con 4 páginas
        // salen 14, 14, 14 y 13.
        $cantidad = count($resumen['filas']);
        $cuantas = max(1, (int) ceil($cantidad / max(1, $porPagina)));
        $trozos = array_chunk($resumen['filas'], max(1, (int) ceil($cantidad / $cuantas))) ?: [[]];
        $total = count($trozos);

        return array_map(
            fn (array $filas, int $i) => $this->dibujar($resumen, $filas, $i + 1, $total, $i === $total - 1 ? $resumen['ocultas'] : 0),
            $trozos,
            array_keys($trozos),
        );
    }

    /**
     * @param  array<string, mixed>  $resumen
     * @param  list<array<string, mixed>>  $filas
     */
    private function dibujar(array $resumen, array $filas, int $pagina, int $paginas, int $ocultas): string
    {
        $primera = $pagina === 1;
        $arriba = $primera ? 100 + 18 + 82 + 24 : 64 + 24;
        $renglones = max(1, count($filas));
        $pie = $ocultas > 0 ? 40 : 0;
        $alto = $arriba + 22 + $renglones * (self::ALTO_FILA + self::SEPARACION) + $pie + 36;

        $this->img = imagecreatetruecolor(self::ANCHO, $alto);
        imagealphablending($this->img, true);
        $this->paleta();

        imagefilledrectangle($this->img, 0, 0, self::ANCHO, $alto, $this->colores['fondo']);

        if ($primera) {
            $this->encabezado($resumen, $paginas > 1 ? "1/{$paginas}" : null);
            $this->contadores($resumen);
        } else {
            $this->encabezadoCorto($resumen, $pagina, $paginas);
        }

        $y = $arriba;
        $this->titulosColumnas($y);
        $y += 22;

        if ($filas === []) {
            $this->vacio($y);
            $y += self::ALTO_FILA + self::SEPARACION;
        }

        foreach ($filas as $fila) {
            $this->fila($fila, $y);
            $y += self::ALTO_FILA + self::SEPARACION;
        }

        if ($ocultas > 0) {
            $this->texto("y {$ocultas} más — la lista completa está en el ERP", self::MARGEN + 12, $y + 22, 13, 'gris', false);
        }

        $this->texto('Generado '.$resumen['fecha']->format('d/m/Y H:i').' · SGO Tublood', self::MARGEN + 12, $alto - 14, 11, 'gris', false);

        ob_start();
        imagepng($this->img);
        $png = (string) ob_get_clean();
        imagedestroy($this->img);

        return $png;
    }

    private function cargarFuentes(): void
    {
        $dir = base_path('vendor/dompdf/dompdf/lib/fonts');
        $this->regular = "{$dir}/DejaVuSans.ttf";
        $this->negrita = "{$dir}/DejaVuSans-Bold.ttf";

        foreach ([$this->regular, $this->negrita] as $archivo) {
            if (! is_file($archivo)) {
                throw new RuntimeException("Falta la fuente {$archivo} (viene con dompdf).");
            }
        }
    }

    private function paleta(): void
    {
        $hex = [
            'fondo' => 'f1f5f9', 'azul_oscuro' => '0f2a4a', 'blanco' => 'ffffff', 'texto' => '111827',
            'gris' => '6b7280', 'borde' => 'e5e7eb', 'rojo' => 'dc2626', 'rojo_claro' => 'fee2e2',
            'subtitulo' => 'b6c4d6',
            'tipo_fondo' => 'dbeafe', 'tipo_texto' => '1d4ed8',
            'web_fondo' => 'dcfce7', 'web_texto' => '15803d',
            'caba_fondo' => 'cffafe', 'caba_texto' => '0e7490',
            'ba_fondo' => 'ede9fe', 'ba_texto' => '6d28d9',
            'otra_fondo' => 'fef3c7', 'otra_texto' => 'b45309',
            'transp_fondo' => 'fce7f3', 'transp_texto' => 'be185d',
            'sinzona_fondo' => 'e5e7eb', 'sinzona_texto' => '4b5563',
        ];

        foreach ($hex as $nombre => $valor) {
            $this->colores[$nombre] = imagecolorallocate(
                $this->img, hexdec(substr($valor, 0, 2)), hexdec(substr($valor, 2, 2)), hexdec(substr($valor, 4, 2)),
            );
        }
    }

    /** @param  array<string, mixed>  $resumen */
    private function encabezado(array $resumen, ?string $pagina = null): void
    {
        imagefilledrectangle($this->img, 0, 0, self::ANCHO, 100, $this->colores['azul_oscuro']);
        $this->texto('Pedidos pendientes', self::MARGEN, 46, 26, 'blanco', true);
        $this->texto(
            'Proformas y pedidos web · '.$resumen['fecha']->format('d/m/Y').($pagina ? " · {$pagina}" : ''),
            self::MARGEN, 76, 14, 'subtitulo', false,
        );
    }

    /** Barra de las páginas 2 en adelante: el título y "2/4", sin los contadores. */
    private function encabezadoCorto(array $resumen, int $pagina, int $paginas): void
    {
        imagefilledrectangle($this->img, 0, 0, self::ANCHO, 64, $this->colores['azul_oscuro']);
        $this->texto('Pedidos pendientes', self::MARGEN, 40, 20, 'blanco', true);

        $texto = $resumen['fecha']->format('d/m/Y')." · {$pagina}/{$paginas}";
        $this->texto($texto, self::ANCHO - self::MARGEN - $this->anchoTexto($texto, 14, false), 39, 14, 'subtitulo', false);
    }

    /** @param  array<string, mixed>  $resumen */
    private function contadores(array $resumen): void
    {
        $y = 100 + 18;
        $ancho = (int) ((self::ANCHO - 2 * self::MARGEN - 3 * 16) / 4);
        $tarjetas = [
            [$resumen['total'], 'Pendientes', false],
            [$resumen['proformas'], 'Proforma', false],
            [$resumen['web'], 'Web', false],
            [$resumen['urgentes'], 'Urgentes', true],
        ];

        foreach ($tarjetas as $i => [$numero, $rotulo, $urgente]) {
            $x = self::MARGEN + $i * ($ancho + 16);
            $this->rectRedondeado($x, $y, $ancho, 82, 10, $urgente ? 'rojo_claro' : 'blanco');
            $this->texto((string) $numero, $x + 18, $y + 44, 30, $urgente ? 'rojo' : 'texto', true);
            $this->texto($rotulo, $x + 18, $y + 68, 13, $urgente ? 'rojo' : 'gris', false);
        }
    }

    private function titulosColumnas(int $y): void
    {
        $base = $y + 14;
        $this->texto('TIPO', self::X_TIPO, $base, 10, 'gris', true);
        $this->texto('NRO', self::X_NRO, $base, 10, 'gris', true);
        $this->texto('FECHA', self::X_FECHA, $base, 10, 'gris', true);
        $this->texto('CLIENTE', self::X_CLIENTE, $base, 10, 'gris', true);
        $this->texto('VENDEDOR', self::X_VENDEDOR, $base, 10, 'gris', true);
        $this->texto('ZONA', self::X_ZONA, $base, 10, 'gris', true);
    }

    private function vacio(int $y): void
    {
        $this->rectRedondeado(self::MARGEN, $y, self::ANCHO - 2 * self::MARGEN, self::ALTO_FILA, 8, 'blanco');
        $this->texto('No hay pedidos pendientes.', self::X_TIPO, $y + 29, 14, 'gris', false);
    }

    /** @param  array<string, mixed>  $f */
    private function fila(array $f, int $y): void
    {
        $ancho = self::ANCHO - 2 * self::MARGEN;
        $base = $y + 29;

        if ($f['urgente']) {
            $this->rectRedondeado(self::MARGEN, $y, $ancho, self::ALTO_FILA, 8, 'rojo');
            $this->rectRedondeado(self::MARGEN + 2, $y + 2, $ancho - 4, self::ALTO_FILA - 4, 7, 'rojo_claro');
            imagefilledrectangle($this->img, self::MARGEN, $y + 4, self::MARGEN + 5, $y + self::ALTO_FILA - 5, $this->colores['rojo']);
        } else {
            $this->rectRedondeado(self::MARGEN, $y, $ancho, self::ALTO_FILA, 8, 'borde');
            $this->rectRedondeado(self::MARGEN + 1, $y + 1, $ancho - 2, self::ALTO_FILA - 2, 7, 'blanco');
        }

        $esWeb = $f['tipo'] === 'WEB';
        $this->pastilla($f['tipo'], self::X_TIPO, $y + 12, $esWeb ? 'web_fondo' : 'tipo_fondo', $esWeb ? 'web_texto' : 'tipo_texto');

        $this->texto($f['nro'], self::X_NRO, $base, 16, $f['urgente'] ? 'rojo' : 'texto', true);
        $this->texto($f['fecha']->format('d/m'), self::X_FECHA, $base, 13, 'gris', false);
        $this->texto($this->recortar($f['cliente'], 13, self::ANCHO_CLIENTE), self::X_CLIENTE, $base, 13, 'texto', false);
        $this->texto($this->recortar($f['vendedor'], 11, self::ANCHO_VENDEDOR), self::X_VENDEDOR, $base, 11, 'gris', false);

        // Un color por zona de entrega (el nombre viene del ERP; "SUR" también cubre "SUR RAMAL LA PLATA").
        [$fondo, $texto] = match (true) {
            str_contains($f['zona'], 'TRANSPORTE') => ['transp_fondo', 'transp_texto'],
            str_contains($f['zona'], 'NORTE') => ['ba_fondo', 'ba_texto'],
            str_contains($f['zona'], 'SUR') => ['otra_fondo', 'otra_texto'],
            str_contains($f['zona'], 'OESTE') => ['web_fondo', 'web_texto'],
            str_contains($f['zona'], 'CENTRO'), str_contains($f['zona'], 'CABA') => ['caba_fondo', 'caba_texto'],
            default => ['sinzona_fondo', 'sinzona_texto'],
        };
        $this->pastilla($this->recortar($f['zona'], 11, self::ANCHO_ZONA - 36, true), self::X_ZONA, $y + 12, $fondo, $texto);
    }

    private function pastilla(string $texto, int $x, int $y, string $fondo, string $color): void
    {
        $ancho = $this->anchoTexto($texto, 11, true) + 28;
        $this->rectRedondeado($x, $y, $ancho, 22, 11, $fondo);
        $this->texto($texto, $x + 14, $y + 16, 11, $color, true);
    }

    private function rectRedondeado(int $x, int $y, int $ancho, int $alto, int $radio, string $color): void
    {
        $c = $this->colores[$color];
        $radio = min($radio, intdiv($alto, 2), intdiv($ancho, 2));
        $x2 = $x + $ancho - 1;
        $y2 = $y + $alto - 1;

        imagefilledrectangle($this->img, $x + $radio, $y, $x2 - $radio, $y2, $c);
        imagefilledrectangle($this->img, $x, $y + $radio, $x2, $y2 - $radio, $c);
        foreach ([[$x + $radio, $y + $radio], [$x2 - $radio, $y + $radio], [$x + $radio, $y2 - $radio], [$x2 - $radio, $y2 - $radio]] as [$cx, $cy]) {
            imagefilledellipse($this->img, $cx, $cy, $radio * 2, $radio * 2, $c);
        }
    }

    /** `$px` es el tamaño en píxeles; GD lo pide en puntos. */
    private function texto(string $texto, int $x, int $baseline, int $px, string $color, bool $negrita): void
    {
        imagettftext($this->img, $px * 0.75, 0, $x, $baseline, $this->colores[$color], $negrita ? $this->negrita : $this->regular, $texto);
    }

    private function anchoTexto(string $texto, int $px, bool $negrita): int
    {
        $caja = imagettfbbox($px * 0.75, 0, $negrita ? $this->negrita : $this->regular, $texto);

        return (int) abs($caja[2] - $caja[0]);
    }

    /** Corta con "…" lo que no entra en `$ancho` píxeles. */
    private function recortar(string $texto, int $px, int $ancho, bool $negrita = false): string
    {
        if ($this->anchoTexto($texto, $px, $negrita) <= $ancho) {
            return $texto;
        }

        while (mb_strlen($texto) > 1 && $this->anchoTexto($texto.'…', $px, $negrita) > $ancho) {
            $texto = mb_substr($texto, 0, -1);
        }

        return rtrim($texto).'…';
    }
}
