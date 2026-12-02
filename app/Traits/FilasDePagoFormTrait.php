<?php

namespace App\Traits;

use App\Enums\Moneda;
use App\Models\TipoCambio;

/**
 * Las filas de pago de una pantalla (venta: lo cobrado al vender; compra: lo
 * pagado al recibir): metodo, USD (la base) o Bs con su tipo de cambio. La vista es el
 * parcial livewire.partials.filas-pago. Del lado del servidor las valida y
 * junta Services\Concerns\FilasDePago.
 *
 * Mientras nadie toque los montos, el unico pago (en USD) sigue a lo que falta:
 * la operacion de contado en efectivo no pide escribir nada. Cada componente
 * decide a que sigue en seguirTotal().
 */
trait FilasDePagoFormTrait
{
    /** [['metodo_pago_id', 'moneda', 'monto' (USD), 'monto_moneda' (Bs), 'tipo_cambio'], ...] */
    public array $pagos = [];

    public bool $montoTocado = false;

    /** Lo que falta pagar segun la pantalla: la fila nueva lo propone. */
    abstract public function saldoPrevisto(): float;

    protected function filaPago($metodoId = null, float $monto = 0): array
    {
        return [
            'metodo_pago_id' => $metodoId,
            'moneda' => Moneda::base()->value,
            'monto' => $monto,
            'monto_moneda' => '',
            'tipo_cambio' => TipoCambio::actual(),
        ];
    }

    public function agregarPago(): void
    {
        $this->montoTocado = true;
        $this->pagos[] = $this->filaPago(null, $this->montoFilaNueva());
    }

    /** Lo que propone una fila agregada: lo que falta. Un componente puede no proponer nada. */
    protected function montoFilaNueva(): float
    {
        return max(0, $this->saldoPrevisto());
    }

    public function quitarPago(int $index): void
    {
        unset($this->pagos[$index]);
        $this->pagos = array_values($this->pagos);
        $this->montoTocado = true;
    }

    /**
     * El TC de las filas en Bs cuando la pantalla no deja cambiarlo (la venta:
     * pedido de la tienda, el vendedor no elige el tipo de cambio); null si se
     * edita en la fila (la compra). Se aplica al teclear y al guardar, asi que
     * un TC enviado a mano no cuenta.
     */
    protected function tcFijoDePagos(): ?float
    {
        return null;
    }

    /** Pone el TC fijo en las filas en Bs y recalcula su USD. Llamar antes de validar. */
    protected function fijarTipoCambioDePagos(): void
    {
        if (!$fijo = $this->tcFijoDePagos()) {
            return;
        }

        foreach ($this->pagos as $i => $fila) {
            if (($fila['moneda'] ?? '') === Moneda::alterna()->value) {
                $this->pagos[$i]['tipo_cambio'] = $fijo;
                $this->pagos[$i]['monto'] = $this->montoBaseDe($this->pagos[$i]);
            }
        }
    }

    public function updatedPagos($valor, $clave): void
    {
        if (!preg_match('/^(\d+)\.(monto|monto_moneda|moneda|tipo_cambio)$/', (string) $clave, $m)) {
            return;
        }

        $this->montoTocado = true;
        $i = (int) $m[1];
        $fila = $this->pagos[$i] ?? null;

        if (!$fila || ($fila['moneda'] ?? '') !== Moneda::alterna()->value) {
            return;
        }

        // Pasar la fila a Bs propone en Bs lo que decia en USD (lo que el
        // cliente debe, al TC de la fila): 1000 USD a TC 10 = 10000 Bs. Siempre,
        // no solo si estaba vacio: tras ir y volver de USD quedaban los Bs viejos.
        if ($fijo = $this->tcFijoDePagos()) {
            $this->pagos[$i]['tipo_cambio'] = $fijo;
        }

        if ($m[2] === 'moneda') {
            $this->pagos[$i]['tipo_cambio'] = (float) ($this->pagos[$i]['tipo_cambio'] ?: 0) ?: TipoCambio::actual();
            $this->pagos[$i]['monto_moneda'] = $this->bsPropuesto((float) ($fila['monto'] ?: 0), (float) $this->pagos[$i]['tipo_cambio'], $i);
        }

        // `monto` sigue siendo el USD de la fila: es lo que suma y lo que valida
        // el servidor contra Bs / TC.
        $this->pagos[$i]['monto'] = $this->montoBaseDe($this->pagos[$i]);
    }

    /**
     * Los Bs que propone una fila al pasar a Bs: su USD x TC. La venta lo
     * cambia por los Bs exactos que faltan cuando la fila $i los cubre.
     */
    protected function bsPropuesto(float $usd, float $tc, int $i): float
    {
        return round($usd * $tc, 2);
    }

    /** Lo que vale una fila en USD (en Bs, bolivianos / tasa). */
    public function montoBaseDe(array $pago): float
    {
        if (($pago['moneda'] ?? '') === Moneda::alterna()->value) {
            $tc = (float) ($pago['tipo_cambio'] ?: 0);

            return $tc > 0 ? round((float) ($pago['monto_moneda'] ?: 0) / $tc, 2) : 0.0;
        }

        return round((float) ($pago['monto'] ?: 0), 2);
    }

    public function sumaFilas(): float
    {
        return round(array_sum(array_map(fn($p) => $this->montoBaseDe($p), $this->pagos)), 2);
    }

    /** El unico pago en USD, sin tocar, pasa a valer $monto. */
    protected function seguirMonto(float $monto): void
    {
        if (!$this->montoTocado && count($this->pagos) === 1 && ($this->pagos[0]['moneda'] ?? '') === Moneda::base()->value) {
            $this->pagos[0]['monto'] = max(0, round($monto, 2));
        }
    }
}
