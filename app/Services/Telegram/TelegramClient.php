<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Manda fotos y archivos a un chat de Telegram con el bot de Tublood (`config('services.telegram')`).
 *
 * ⚠️ El token va en la URL de la API de Telegram, así que cualquier error que llegue de la capa HTTP
 * puede traerlo en el mensaje. Todo envío pasa por `llamar()`, que lo saca antes de relanzar: lo que
 * termina en el log nunca lleva el token.
 */
class TelegramClient
{
    /** Máximo de imágenes de un álbum (`sendMediaGroup`). */
    public const MAX_ALBUM = 10;

    public function configurado(): bool
    {
        return filled(config('services.telegram.token')) && filled(config('services.telegram.chat_id'));
    }

    /**
     * Una foto. Telegram la reduce a 1280 px de alto: para listas largas, `enviarAlbum()`.
     *
     * @param  ?string  $chat  Chat de destino; sin él, el de la config.
     *
     * @throws RuntimeException si Telegram no la acepta o no se puede conectar.
     */
    public function enviarFoto(string $png, string $caption, ?string $chat = null): void
    {
        $this->llamar('sendPhoto', ['photo' => $png], ['chat_id' => $chat ?? $this->chatConfigurado(), 'caption' => $caption]);
    }

    /**
     * Varias imágenes en un solo mensaje que se desliza (de 2 a 10). El texto va en la primera.
     *
     * @param  list<string>  $pngs
     *
     * @throws RuntimeException si Telegram no lo acepta, no se puede conectar o no son de 2 a 10 imágenes.
     */
    public function enviarAlbum(array $pngs, string $caption, ?string $chat = null): void
    {
        $pngs = array_values($pngs);

        if (count($pngs) < 2 || count($pngs) > self::MAX_ALBUM) {
            throw new RuntimeException('Telegram: un álbum lleva de 2 a '.self::MAX_ALBUM.' imágenes, no '.count($pngs).'.');
        }

        $archivos = [];
        $media = [];
        foreach ($pngs as $i => $png) {
            $archivos["p{$i}"] = $png;
            $media[] = ['type' => 'photo', 'media' => "attach://p{$i}"] + ($i === 0 ? ['caption' => $caption] : []);
        }

        $this->llamar('sendMediaGroup', $archivos, [
            'chat_id' => $chat ?? $this->chatConfigurado(),
            'media' => json_encode($media, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Un archivo tal cual, sin que Telegram lo comprima ni lo reduzca.
     *
     * @throws RuntimeException si Telegram no lo acepta o no se puede conectar.
     */
    public function enviarArchivo(string $contenido, string $nombre, string $caption, ?string $chat = null): void
    {
        $this->llamar('sendDocument', ['document' => [$contenido, $nombre]], [
            'chat_id' => $chat ?? $this->chatConfigurado(),
            'caption' => $caption,
        ]);
    }

    private function chatConfigurado(): string
    {
        return (string) config('services.telegram.chat_id');
    }

    /**
     * @param  array<string, string|array{0: string, 1: string}>  $archivos  campo => bytes, o [bytes, nombre]
     * @param  array<string, mixed>  $datos
     */
    private function llamar(string $metodo, array $archivos, array $datos): void
    {
        $token = (string) config('services.telegram.token');

        try {
            $pedido = Http::timeout(60);
            foreach ($archivos as $campo => $archivo) {
                [$bytes, $nombre] = is_array($archivo) ? $archivo : [$archivo, "{$campo}.png"];
                $pedido->attach($campo, $bytes, $nombre);
            }

            $respuesta = $pedido->post("https://api.telegram.org/bot{$token}/{$metodo}", $datos);
        } catch (Throwable $e) {
            // Sin `previous`: la excepción original lleva el token en su mensaje y en la traza.
            throw new RuntimeException('Telegram: '.$this->sinToken($e->getMessage(), $token));
        }

        if (! $respuesta->successful() || ! ($respuesta->json('ok') === true)) {
            $motivo = $respuesta->json('description') ?? "HTTP {$respuesta->status()}";

            throw new RuntimeException('Telegram rechazó el envío: '.$this->sinToken((string) $motivo, $token));
        }
    }

    private function sinToken(string $texto, string $token): string
    {
        return $token === '' ? $texto : str_replace($token, '***', $texto);
    }
}
