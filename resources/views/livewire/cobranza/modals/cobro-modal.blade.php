<div>
    @if ($openModal && $cliente)
        <x-dialog-modal wire:model="openModal" maxWidth="2xl">
            <x-slot name="title">Cobro a {{ $cliente->nombre }}</x-slot>

            <x-slot name="content">
                <hr>
                @if ($ventas->isEmpty())
                    <p class="m-2 text-sm text-gray-600 dark:text-gray-300">Este cliente no tiene ventas por cobrar.</p>
                @else
                    {{-- En Bs, la de sus recibos: cada venta a su TC (Venta::cobroEnBs). --}}
                    @php $enBs = $moneda === 'BOB'; @endphp
                    <p class="m-2 text-sm text-gray-600 dark:text-gray-300">
                        Deuda total: <strong>{{ \App\Support\Dinero::usd($ventas->sum(fn($v) => $v->saldoPendiente())) }}</strong>
                        · <strong>{{ \App\Support\Dinero::soloBs($ventas->sum(fn($v) => $v->cobroEnBs()['saldo_bs'])) }}</strong>
                    </p>

                    <div class="m-2 grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <x-label value="Monto recibido" />
                            <div class="mt-1 flex gap-2">
                                <select wire:model.live="moneda"
                                    class="block w-24 shrink-0 pl-3 pr-8 border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 focus:border-brand-500 focus:ring-brand-500 rounded-md shadow-sm h-10">
                                    <option value="USD">USD</option>
                                    <option value="BOB">Bs</option>
                                </select>
                                <x-input type="number" min="0" step="0.01" class="w-full" wire:model.live.debounce.400ms="montoRecibido"
                                    onfocus="this.select()" placeholder="Se reparte de la más antigua a la más nueva" />
                            </div>
                            @if ($enBs)
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Cada venta se cobra al tipo de cambio con que se vendió.</p>
                            @endif
                        </div>
                        <div>
                            <x-label value="Método" />
                            <select wire:model="metodo_pago_id"
                                class="mt-1 block w-full border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 focus:border-brand-500 focus:ring-brand-500 rounded-md shadow-sm h-10">
                                <option value="">Método...</option>
                                @foreach ($metodos as $metodo)
                                    <option value="{{ $metodo->id }}">{{ $metodo->nombre }}</option>
                                @endforeach
                            </select>
                            <x-input-error for="metodo_pago_id" class="mt-1" />
                        </div>
                    </div>

                    <div class="m-2 overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead class="bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200">
                                <tr>
                                    <th class="p-2 text-left">Venta</th>
                                    <th class="p-2 text-right">Saldo</th>
                                    <th class="p-2 text-right w-36">Cobra {{ $enBs ? 'Bs' : 'USD' }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($ventas as $venta)
                                    <tr class="border-t border-gray-200 dark:border-gray-700" wire:key="cobro-venta-{{ $venta->id }}">
                                        <td class="p-2">
                                            #{{ $venta->id }}
                                            <span class="block text-xs text-gray-500">{{ $venta->created_at->format('d/m/Y') }} · total {{ \App\Support\Dinero::usd((float) $venta->total) }}</span>
                                            @if ($enBs)
                                                <span class="block text-xs text-gray-500">TC {{ \App\Support\Dinero::tc($venta->tcDeBs()) }}</span>
                                            @endif
                                        </td>
                                        {{-- La moneda elegida arriba, la otra debajo. --}}
                                        <td class="p-2 text-right whitespace-nowrap">
                                            <span class="block font-semibold">{{ $enBs ? \App\Support\Dinero::soloBs($venta->cobroEnBs()['saldo_bs']) : \App\Support\Dinero::usd($venta->saldoPendiente()) }}</span>
                                            <span class="block text-xs text-gray-500">{{ $enBs ? \App\Support\Dinero::usd($venta->saldoPendiente()) : \App\Support\Dinero::soloBs($venta->cobroEnBs()['saldo_bs']) }}</span>
                                        </td>
                                        <td class="p-2">
                                            <x-input type="number" min="0" step="0.01" max="{{ $this->saldoEnMoneda($venta) }}" class="w-full text-right"
                                                wire:model.live.debounce.400ms="montos.{{ $venta->id }}" onfocus="this.select()" />
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        @error('montos.*') <p class="text-sm text-red-600 mt-1">{{ $message }}</p> @enderror
                        <x-input-error for="montos" class="mt-1" />
                        <x-input-error for="pagos" class="mt-1" />
                    </div>

                    <div class="m-2">
                        <x-label value="Nota (opcional)" />
                        <x-input type="text" class="mt-1 w-full" wire:model="nota" maxlength="255" />
                    </div>

                    <p class="m-2 text-right text-lg font-semibold text-gray-800 dark:text-gray-100">
                        A cobrar: {{ $enBs ? \App\Support\Dinero::soloBs($this->totalACobrar()) : \App\Support\Dinero::usd($this->totalACobrar()) }}
                        <span class="block text-sm font-normal text-gray-500 dark:text-gray-400">
                            = {{ $enBs ? \App\Support\Dinero::usd($this->totalEquivalente()) : \App\Support\Dinero::soloBs($this->totalEquivalente()) }}
                        </span>
                    </p>
                @endif
            </x-slot>

            <x-slot name="footer">
                <x-secondary-button wire:click="closeModal()" wire:loading.attr="disabled">Cancelar</x-secondary-button>
                @if ($ventas->isNotEmpty())
                    <x-button class="ml-2" wire:click="guardar()" wire:loading.attr="disabled" wire:target="guardar">Registrar cobro</x-button>
                @endif
            </x-slot>
        </x-dialog-modal>
    @endif
</div>
