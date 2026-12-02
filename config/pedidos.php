<?php

/*
|--------------------------------------------------------------------------
| Foto diaria de pedidos pendientes (Telegram)
|--------------------------------------------------------------------------
|
| Qué entra en la imagen que `pedidos:foto-diaria` manda cada mañana. Es lo
| que hay en la vista de pedidos del ERP en ese momento: no pasa por las
| tablas locales (la de proformas no guarda provincia ni saldo, y se
| sincroniza una vez por día).
|
*/

return [

    // Estados del ERP que cuentan como "pendiente" (`powerbi_pedidos_vista.estado`).
    // Medido el 2/12/2026: PENDIENTE, ADMINISTRACION (otra etapa), PEND. AUTORIZACION,
    // Gestion WMS y ACTUALIZAN PRECIO. Si Tublood quiere sumar uno, se agrega acá.
    'estados' => ['PENDIENTE'],

    // Tipos de comprobante que entran y cómo se rotulan en la imagen.
    'comprobantes' => [
        'DDD' => 'PROFORMA',
        'DDW' => 'WEB',
    ],

    // Solo los pedidos cargados desde hace N días (ese día incluido); `null` = todos los que sigan
    // pendientes. Lucas pidió 7 el 2/12/2026. ⚠️ Con `null` entran los que quedaron abiertos hace
    // meses: ese día, de 199 pendientes solo 58 eran de la última semana y 71 tenían más de 90 días
    // (31 de los 37 pedidos web son de hace más de 3 meses y nunca se cerraron).
    'dias' => 7,

    // Cómo se rotula una zona en la imagen, si Tublood la llama distinto que el ERP. Clave = el
    // nombre en `ZONAS_ENTREGA.ZONA_DESCRIP` en mayúsculas. Hoy no hay ninguna: el ERP dice
    // "ZONA CENTRO" donde Lucas recordaba "ZONA CABA"; si es la misma, va acá:
    //   'ZONA CENTRO' => 'ZONA CABA',
    'zonas_rotulos' => [],

    // Renglones por imagen del álbum. Telegram reduce las fotos a 1280 px de alto: con ~18 filas
    // cada imagen mide como una pantalla de celular y se lee sin ampliar.
    'filas_por_imagen' => 18,

    // Tope de renglones en total. Un álbum de Telegram admite 10 imágenes, así que 180 con 18 por
    // imagen. Los contadores de arriba siempre cuentan todo; lo que no entra se avisa al pie
    // de la última imagen ("y N más"). El archivo con la imagen completa lleva el mismo tope.
    'filas' => 180,

];
