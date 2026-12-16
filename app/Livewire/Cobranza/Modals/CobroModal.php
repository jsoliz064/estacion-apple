<?php

namespace App\Livewire\Cobranza\Modals;

use App\Enums\Moneda;
use App\Enums\PagoMomento;
use App\Models\Cliente;
use App\Models\MetodoPago;
use App\Models\Venta;
use App\Models\VentaPago;
use App\Services\PagoService;
use App\Traits\GuardadoIdempotenteTrait;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use App\Support\Dinero;

/**
 * Cobrar a un cliente: lista sus ventas con saldo y se escribe cuanto va a
 * cada una. "Monto recibido" lo reparte de la mas antigua a la mas nueva (o
 * empezando por la venta desde la que se abrio), y cada fila se corrige a mano.
 *
 * En Bs, cada venta se cobra AL TC DE ESA VENTA, sin tipo de cambio para
 * escribir (decision del usuario): la deuda en Bs es la de su recibo
 * (Venta::cobroEnBs), y pagar esos Bs tiene que dejarla en 0. Antes se
 * proponia el TC del dia: con el dolar en 13, pagar los Bs 11,500 de una
 * venta hecha a 12 la dejaba debiendo USD 73.72.
 *
 * Un cobro reparte UNA clave de idempotencia entre los pagos que crea: si la
 * respuesta no llega y se reintenta, el indice vp_clave_idem_venta_metodo_unico lo
 * frena y se avisa "ya se habia registrado" en vez de cobrar dos veces.
 */
class CobroModal extends Component
{
    use GuardadoIdempotenteTrait;

    public bool $openModal = false;

    #[Locked]
    public ?int $clienteId = null;

    /** La venta desde la que se abrio: va primera en el reparto. */
    #[Locked]
    public ?int $ventaId = null;

    /** En la moneda elegida: USD, o bolivianos (cada venta a su TC). */
    public $montoRecibido = '';
    public string $moneda = 'USD';
    public $metodo_pago_id = '';
    public string $nota = '';

    /** venta_id => monto, en la moneda elegida */
    public array $montos = [];

    #[On('openCobroModal')]
    public function openModal($clienteId, $ventaId = null): void
    {
        $this->reset(['montoRecibido', 'moneda', 'metodo_pago_id', 'nota', 'montos', 'ventaId']);
        $this->resetErrorBag();

        $this->clienteId = Cliente::findOrFail($clienteId)->id;
        $this->ventaId = $ventaId ? (int) $ventaId : null;
        $this->metodo_pago_id = (string) (MetodoPago::activos()->value('id') ?? '');

        // Una clave por apertura, nunca en render().
        $this->nuevaClaveIdempotencia();

        if ($this->ventaId && $venta = $this->ventasConSaldo()->firstWhere('id', $this->ventaId)) {
            $this->montoRecibido = $venta->saldoPendiente();
            $this->repartir();
        }

        $this->openModal = true;
    }

    /** Sus ventas con saldo, en el orden del reparto, con lo que pide cobroEnBs(). */
    private function ventasConSaldo()
    {
        return Venta::where('cliente_id', $this->clienteId)->conSaldo()
            ->with(Venta::CARGA_COBRO_BS)
            ->orderByRaw('id = ? DESC', [(int) $this->ventaId])
            ->orderBy('id')
            ->get();
    }

    private function enBs(): bool
    {
        return $this->moneda === Moneda::alterna()->value;
    }

    /** Lo que debe una venta en la moneda elegida: en Bs, el de su recibo. */
    public function saldoEnMoneda(Venta $venta, ?bool $enBs = null): float
    {
        return ($enBs ?? $this->enBs()) ? $venta->cobroEnBs()['saldo_bs'] : $venta->saldoPendiente();
    }

    /**
     * Lo que se le cobra a una venta, en USD. En Bs, Bs / su TC; los Bs justos
     * de su saldo van como su saldo en USD, para que quede en 0 (FilasDePago
     * acepta ese centavo de redondeo).
     */
    private function usdDe(Venta $venta, float $monto, ?bool $enBs = null): float
    {
        if (!($enBs ?? $this->enBs())) {
            return round($monto, 2);
        }

        return abs($monto - $venta->cobroEnBs()['saldo_bs']) < 0.005
            ? $venta->saldoPendiente()
            : round($monto / $venta->tcDeBs(), 2);
    }

    public function updatedMontoRecibido(): void
    {
        $this->repartir();
    }

    /**
     * Otra moneda: lo recibido se pasa a la nueva, venta por venta y a su TC
     * (lo que saldaba una venta la sigue saldando), y se vuelve a repartir.
     */
    public function updatedMoneda(): void
    {
        $antesEnBs = !$this->enBs();
        $total = 0.0;

        foreach ($this->ventasConSaldo() as $venta) {
            $monto = (float) ($this->montos[$venta->id] ?? 0 ?: 0);
            if ($monto <= 0) {
                continue;
            }

            $total += abs($monto - $this->saldoEnMoneda($venta, $antesEnBs)) < 0.005
                ? $this->saldoEnMoneda($venta)
                : ($this->enBs() ? Dinero::aBs($monto, $venta->tcDeBs()) : $this->usdDe($venta, $monto, true));
        }

        $this->montoRecibido = $total > 0 ? round($total, 2) : '';
        $this->repartir();
    }

    /** Reparte el monto recibido (en la moneda elegida) de la primera a la ultima venta del orden. */
    private function repartir(): void
    {
        $resto = max(0, round((float) ($this->montoRecibido ?: 0), 2));
        $this->montos = [];

        foreach ($this->ventasConSaldo() as $venta) {
            $monto = round(min($resto, $this->saldoEnMoneda($venta)), 2);
            $this->montos[$venta->id] = $monto > 0 ? $monto : '';
            $resto = round($resto - $monto, 2);
        }
    }

    /** La suma de las filas, en la moneda elegida. */
    public function totalACobrar(): float
    {
        return round(array_sum(array_map(fn($m) => (float) ($m ?: 0), $this->montos)), 2);
    }

    /** Lo mismo en la otra moneda, venta por venta a su TC. */
    public function totalEquivalente(): float
    {
        $total = 0.0;

        foreach ($this->ventasConSaldo() as $venta) {
            $monto = (float) ($this->montos[$venta->id] ?? 0 ?: 0);
            $total += $this->enBs() ? $this->usdDe($venta, $monto) : Dinero::aBs($monto, $venta->tcDeBs());
        }

        return round($total, 2);
    }

    public function guardar(): void
    {
        abort_unless(Auth::user()?->can('pago.create'), 403);

        $this->validate([
            'metodo_pago_id' => 'required|integer|exists:metodos_pago,id,activo,1,sistema,0',
            'moneda' => 'required|in:BOB,USD',
            'montos.*' => 'nullable|numeric|min:0',
            'nota' => 'nullable|string|max:255',
        ], [
            'metodo_pago_id.required' => 'Elige el método de pago.',
            'metodo_pago_id.exists' => 'Ese método no existe o está desactivado.',
            'montos.*.min' => 'Un monto no puede ser negativo.',
        ]);

        // Solo ventas de ESTE cliente: las claves de $montos llegan del navegador.
        $ventas = Venta::where('cliente_id', $this->clienteId)
            ->whereKey(array_keys(array_filter($this->montos, fn($m) => (float) ($m ?: 0) > 0)))
            ->with(Venta::CARGA_COBRO_BS)
            ->orderBy('id')
            ->get();

        if ($ventas->isEmpty()) {
            $this->addError('montos', 'Escribe cuánto se cobra al menos en una venta.');

            return;
        }

        // En Bs, nunca mas que lo que debe en Bs: PagoService lo frena en USD,
        // pero con un mensaje en dolares para un cobro escrito en bolivianos.
        foreach ($ventas as $venta) {
            $saldo = $this->saldoEnMoneda($venta);
            if ((float) $this->montos[$venta->id] - $saldo > 0.005) {
                $this->addError('montos', "La venta #{$venta->id} debe " . ($this->enBs() ? Dinero::soloBs($saldo) : Dinero::usd($saldo))
                    . ': no se le puede cobrar más.');

                return;
            }
        }

        // El reintento: la primera peticion ya cerro.
        if ($this->yaGuardado(VentaPago::class)) {
            $this->yaRegistrado();

            return;
        }

        try {
            DB::transaction(function () use ($ventas) {
                $servicio = app(PagoService::class);

                foreach ($ventas as $venta) {
                    // Cada parte en USD; en Bs, los bolivianos escritos al TC
                    // de SU venta.
                    $monto = round((float) $this->montos[$venta->id], 2);
                    $usd = $this->usdDe($venta, $monto);
                    $pago = $this->enBs()
                        ? ['moneda' => 'BOB', 'monto_moneda' => $monto, 'tipo_cambio' => $venta->tcDeBs(), 'monto' => $usd]
                        : ['moneda' => 'USD', 'monto' => $usd];

                    $servicio->registrar(
                        $venta,
                        [['metodo_pago_id' => (int) $this->metodo_pago_id, 'nota' => $this->nota] + $pago],
                        PagoMomento::Cobro,
                        Auth::user(),
                        $this->claveIdempotencia,
                    );
                }
            });
        } catch (QueryException $e) {
            if ($this->esClaveDuplicada($e) && $this->yaGuardado(VentaPago::class)) {
                $this->yaRegistrado();

                return;
            }

            throw $e;
        } catch (ValidationException $e) {
            // El saldo cambio mientras el modal estaba abierto (otro cobro):
            // se recalcula el reparto con lo que hay ahora.
            $this->repartir();

            throw $e;
        }

        toastr()->success('Cobro registrado: ' . ($this->enBs()
            ? Dinero::soloBs($this->totalACobrar()) . ' (' . Dinero::usd($this->totalEquivalente()) . ')'
            : Dinero::usd($this->totalACobrar())) . '.');
        $this->despues();
    }

    private function yaRegistrado(): void
    {
        toastr()->info('Este cobro ya se había registrado. No se cobró dos veces.');
        $this->despues();
    }

    private function despues(): void
    {
        $this->dispatch('pagosActualizados');
        $this->closeModal();
    }

    public function closeModal(): void
    {
        $this->openModal = false;
        $this->reset(['clienteId', 'ventaId', 'montoRecibido', 'moneda', 'metodo_pago_id', 'nota', 'montos']);
    }

    public function render()
    {
        $data = ['cliente' => null, 'ventas' => collect(), 'metodos' => collect()];

        if ($this->openModal && $this->clienteId) {
            $data = [
                'cliente' => Cliente::find($this->clienteId),
                'ventas' => $this->ventasConSaldo(),
                'metodos' => MetodoPago::activos()->get(),
            ];
        }

        return view('livewire.cobranza.modals.cobro-modal', $data);
    }
}
