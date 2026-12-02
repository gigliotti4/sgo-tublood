<?php

namespace App\Console\Commands;

use App\Services\Pedidos\FotoPedidosPng;
use App\Services\Pedidos\PedidosPendientes;
use App\Services\Telegram\TelegramClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * La foto diaria de pedidos pendientes (proformas y pedidos web) por Telegram.
 *
 * Es una foto y no un tablero: lee la vista de pedidos del ERP en el momento, dibuja las imágenes y las
 * manda al grupo. Qué cuenta como pendiente vive en `config/pedidos.php`; el token y el chat, en
 * `config('services.telegram')`.
 *
 * Formatos (`--formato`):
 *  - `archivo` (el de siempre, confirmado por el cliente el 2/12/2026: "todo en una foto sola"): la
 *    imagen completa, una sola y larga, mandada como archivo. ⚠️ Como *foto* Telegram la reduciría a
 *    1280 px de alto y llegaría ilegible; como archivo llega sin comprimir y se abre y se amplía.
 *  - `album`: la lista cortada en imágenes de ~18 filas, en un solo mensaje que se desliza. Si entra
 *    en una sola, sale como foto suelta.
 *  - `ambos`: los dos, para compararlos.
 *
 * Manda siempre, aunque haya 0 pendientes: una foto diaria que a veces no llega se confunde con una
 * falla del aviso. Sin token o sin chat avisa y sale sin error, como el resto de lo que depende de
 * una configuración del servidor.
 */
class FotoPedidosCommand extends Command
{
    protected $signature = 'pedidos:foto-diaria
        {--ver : Guardar las imágenes en storage/app/ (pedidos-foto*.png) sin mandar nada}
        {--chat= : Mandarla a este chat de Telegram en lugar del de la config (para probar)}
        {--formato=archivo : archivo (una sola imagen), album o ambos}';

    protected $description = 'Manda por Telegram la foto de los pedidos pendientes (agendado todos los días a las 15:00 y a las 19:00)';

    public function handle(PedidosPendientes $pedidos, FotoPedidosPng $foto, TelegramClient $telegram): int
    {
        $formato = (string) $this->option('formato');

        if (! in_array($formato, ['album', 'archivo', 'ambos'], true)) {
            $this->error("Formato desconocido: {$formato}. Usar archivo, album o ambos.");

            return Command::FAILURE;
        }

        $resumen = $pedidos->armar($pedidos->consultar());

        $this->info("{$resumen['total']} pendientes ({$resumen['proformas']} proforma, {$resumen['web']} web) · {$resumen['urgentes']} urgentes");

        $paginas = $foto->paginas($resumen, (int) config('pedidos.filas_por_imagen', 18));
        $completa = $foto->render($resumen);

        if ($this->option('ver')) {
            file_put_contents(storage_path('app/pedidos-foto.png'), $completa);
            foreach ($paginas as $i => $png) {
                file_put_contents(storage_path('app/pedidos-foto-p'.($i + 1).'.png'), $png);
            }
            $this->info('Imágenes guardadas en '.storage_path('app').' (pedidos-foto.png y '.count($paginas).' páginas). No se mandó nada.');

            return Command::SUCCESS;
        }

        if (! $telegram->configurado()) {
            Log::warning('pedidos:foto-diaria: falta TELEGRAM_BOT_TOKEN o TELEGRAM_CHAT_ID, no se manda nada');
            $this->warn('Falta TELEGRAM_BOT_TOKEN o TELEGRAM_CHAT_ID en el .env: no se manda nada.');

            return Command::SUCCESS;
        }

        $chat = $this->option('chat') ?: null;
        $caption = "Pendientes: {$resumen['total']} · Urgentes: {$resumen['urgentes']} · {$resumen['fecha']->format('d/m/Y')}";

        try {
            if ($formato !== 'archivo') {
                count($paginas) === 1
                    ? $telegram->enviarFoto($paginas[0], $caption, $chat)
                    : $telegram->enviarAlbum($paginas, $caption, $chat);
            }

            if ($formato !== 'album') {
                $telegram->enviarArchivo(
                    $completa,
                    'pedidos-pendientes-'.$resumen['fecha']->format('Y-m-d').'.png',
                    $formato === 'ambos' ? 'La misma lista en una sola imagen, sin comprimir' : $caption,
                    $chat,
                );
            }
        } catch (RuntimeException $e) {
            Log::error('pedidos:foto-diaria: '.$e->getMessage());
            $this->error($e->getMessage());

            return Command::FAILURE;
        }

        $this->info('Mandado a Telegram ('.$formato.').');

        return Command::SUCCESS;
    }
}
