{{-- Un monto: USD, y debajo su equivalente en Bs. Un documento (venta, compra)
     pasa SU tipo de cambio congelado; sin :tc es el del dia. sinBs omite la
     segunda linea (tablas densas). bsPrimero pone el Bs arriba y el USD chico
     debajo: donde se mira el precio que se le dice al cliente (el detalle del
     modelo). --}}
@props(['valor' => 0, 'tc' => null, 'sinBs' => false, 'bsPrimero' => false])

<span {{ $attributes->class('inline-flex flex-col leading-tight') }}>
    @if ($bsPrimero && !$sinBs)
        <span class="whitespace-nowrap">{{ \App\Support\Dinero::bs($valor, $tc) }}</span>
        <span class="whitespace-nowrap text-xs font-normal opacity-70">{{ \App\Support\Dinero::usd($valor) }}</span>
    @else
        <span class="whitespace-nowrap">{{ \App\Support\Dinero::usd($valor) }}</span>
        @unless ($sinBs)
            <span class="whitespace-nowrap text-xs font-normal opacity-70">{{ \App\Support\Dinero::bs($valor, $tc) }}</span>
        @endunless
    @endif
</span>
