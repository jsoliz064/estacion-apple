<?php

namespace App\Models;

use App\Enums\Moneda;
use App\Enums\PagoMomento;
use Illuminate\Database\Eloquent\Model;

/**
 * Un pago de una venta: al venderla o en un cobro posterior. Lo escribe y lo
 * anula SOLO PagoService, que mantiene ventas.pagado.
 *
 * Sin Auditable: un pago es un hecho que no se edita. Su alta y su anulacion
 * quedan en la bitacora de la VENTA (eventos pago / pago-anulado), junto al
 * cambio de `pagado` que provocan.
 */
class VentaPago extends Model
{
    protected $table = 'ventas_pagos';

    protected $fillable = [
        'venta_id',
        'metodo_pago_id',
        'monto',
        'moneda',
        'monto_moneda',
        'tipo_cambio',
        'producto_id',
        'momento',
        'fecha',
        'nota',
        'user_id',
        'clave_idempotencia',
    ];

    protected $casts = [
        'fecha' => 'datetime',
        'momento' => PagoMomento::class,
        'moneda' => Moneda::class,
    ];

    public function venta()
    {
        return $this->belongsTo(Venta::class, 'venta_id');
    }

    public function metodo()
    {
        return $this->belongsTo(MetodoPago::class, 'metodo_pago_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** El equipo recibido en permuta, si este pago es una permuta. */
    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    /**
     * El pago en Bs, al TC de su venta: uno en Bs, lo que se escribio
     * (monto_moneda); uno en USD, la permuta o la seña, su USD en Bs. El del
     * recibo y el del formulario de venta.
     */
    public function montoBs(float $tc): float
    {
        return $this->moneda === Moneda::alterna() && $this->monto_moneda !== null
            ? round((float) $this->monto_moneda, 2)
            : \App\Support\Dinero::aBs($this->monto, $tc);
    }

    public function esPermuta(): bool
    {
        return $this->producto_id !== null;
    }

    public function esSena(): bool
    {
        return $this->momento === PagoMomento::Sena;
    }

    /**
     * Como se lee el pago en el detalle y en la nota: «Efectivo», «QR · USD 100
     * a 6,96», «Permuta · iPhone 11 IMEI ...». Necesita metodo y producto.modelo.
     */
    /**
     * El texto de un pago en el recibo: el metodo (o la permuta con su
     * equipo, o la seña), sin monto ni tipo de cambio. El recibo es todo en Bs
     * y el monto va en su columna; descripcion() sigue con el TC para las
     * pantallas internas.
     */
    public function descripcionRecibo(): string
    {
        if ($this->esPermuta()) {
            return 'Permuta' . ($this->producto ? ' · ' . $this->producto->nombreCorto() : '');
        }

        return ($this->metodo?->nombre ?? 'Pago') . ($this->esSena() ? ' · seña de la reserva' : '');
    }

    public function descripcion(): string
    {
        if ($this->esPermuta()) {
            $p = $this->producto;

            return 'Permuta' . ($p ? ' · ' . trim(($p->modelo?->nombre ?? 'Equipo') . ' ' . $p->almacenamiento) . ' ' . $p->identificador() : '');
        }

        $texto = $this->metodo?->nombre ?? 'Pago';

        if ($this->moneda === Moneda::alterna()) {
            $texto .= ' · ' . \App\Support\Dinero::soloBs($this->monto_moneda) . ' a ' . \App\Support\Dinero::tc($this->tipo_cambio);
        }

        if ($this->esSena()) {
            $texto .= ' · seña de la reserva';
        }

        return $texto;
    }
}
