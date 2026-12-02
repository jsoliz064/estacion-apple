{{-- El mismo precio para varios equipos de un modelo (ProductoPrecioMasivoModal).
     Los checks y el precio van con wire:model a secas: marcar 30 filas no hace
     30 peticiones, y lo tecleado no lo pisa una respuesta. Los contadores y el
     equivalente salen de $wire, en el navegador. --}}
<div>
    @if ($openModal)
        <x-dialog-modal wire:model="openModal" maxWidth="2xl">
            <x-slot name="title">Cambiar precios por modelo</x-slot>

            <x-slot name="content">
                @php
                    $select = 'mt-1 block w-full h-10 text-sm border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-200 focus:border-brand-500 focus:ring-brand-500 rounded-md shadow-sm';
                    $ids = $equipos->pluck('id')->map(fn($id) => (string) $id)->all();
                @endphp

                {{-- El alto minimo deja sitio a la lista desplegada de modelos: el
                     modal recorta lo que se sale. --}}
                <div class="min-h-[25rem]">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <x-label for="precioMasivoSucursal" value="Sucursal" />
                            <select id="precioMasivoSucursal" wire:model.live="sucursalId" class="{{ $select }}">
                                <option value="">Todas las sucursales</option>
                                @foreach ($sucursales as $s)
                                    <option value="{{ $s->id }}">{{ $s->nombre }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <x-label for="precioMasivoModelo" value="Modelo" />
                            <x-select-buscador wire:model.live="modeloId" id="precioMasivoModelo" :options="$modelos" placeholder="Elige el modelo" />
                            <x-input-error for="modeloId" class="mt-1" />
                        </div>
                    </div>

                    @if (!$modeloId)
                        <p class="mt-6 text-center text-gray-500 dark:text-gray-400">
                            {{ $modelos->isEmpty() ? 'No hay equipos en Inventario en esta sucursal.' : 'Elige un modelo para ver sus equipos en Inventario.' }}
                        </p>
                    @else
                        <div class="mt-3 grid grid-cols-2 gap-3">
                            <div>
                                <x-label for="precioMasivoCapacidad" value="Capacidad" />
                                <select id="precioMasivoCapacidad" wire:model.live="almacenamiento" class="{{ $select }}">
                                    <option value="">Todas</option>
                                    @foreach ($capacidades as $valor => $texto)
                                        <option value="{{ $valor }}">{{ $texto }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <x-label for="precioMasivoGrado" value="Grado" />
                                <select id="precioMasivoGrado" wire:model.live="grado" class="{{ $select }}">
                                    <option value="">Todos</option>
                                    @foreach ($grados as $g)
                                        <option value="{{ $g }}">{{ $g }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        @if ($equipos->isEmpty())
                            <p class="mt-6 text-center text-gray-500 dark:text-gray-400">No hay equipos en Inventario con estos filtros.</p>
                        @else
                            {{-- La key lleva la lista: con otro filtro, «Seleccionar todos» marca los nuevos. --}}
                            <div class="mt-4" wire:key="precio-masivo-{{ md5(implode(',', $ids)) }}" x-data="{ ids: @js($ids) }">
                                <div class="flex items-center justify-between gap-3 rounded-t-md border border-gray-200 bg-gray-50 px-3 py-2 dark:border-gray-600 dark:bg-gray-700">
                                    <label class="flex cursor-pointer items-center gap-3 font-semibold text-gray-800 dark:text-gray-100">
                                        <input type="checkbox" class="h-5 w-5 rounded border-gray-300 text-brand-600 focus:ring-brand-500 dark:border-gray-500 dark:bg-gray-800"
                                            x-effect="$el.checked = $wire.seleccionados.length === ids.length; $el.indeterminate = $wire.seleccionados.length > 0 && $wire.seleccionados.length < ids.length"
                                            x-on:change="$wire.$set('seleccionados', $el.checked ? [...ids] : [], false)">
                                        Seleccionar todos
                                    </label>
                                    <span class="text-sm text-gray-600 dark:text-gray-300">
                                        <strong x-text="$wire.seleccionados.length">{{ count($seleccionados) }}</strong> de {{ count($ids) }} seleccionados
                                    </span>
                                </div>

                                <div class="max-h-[40vh] overflow-y-auto rounded-b-md border border-t-0 border-gray-200 dark:border-gray-600">
                                    <table class="w-full text-sm">
                                        <thead class="sr-only">
                                            <tr><th>Elegir</th><th>Equipo</th><th>Precio</th></tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                            @foreach ($equipos as $p)
                                                {{-- Tocar la fila marca el check; el click en el propio check ya lo hace solo. --}}
                                                <tr wire:key="precio-equipo-{{ $p->id }}" class="cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700"
                                                    x-on:click="if ($event.target.type !== 'checkbox') $el.querySelector('input').click()">
                                                    <td class="w-10 py-2 pl-3">
                                                        <input type="checkbox" value="{{ $p->id }}" wire:model="seleccionados" aria-label="Elegir {{ $p->identificador() }}"
                                                            class="h-5 w-5 rounded border-gray-300 text-brand-600 focus:ring-brand-500 dark:border-gray-500 dark:bg-gray-800">
                                                    </td>
                                                    <td class="px-3 py-2">
                                                        <p class="break-all font-mono text-gray-900 dark:text-gray-100">{{ $p->identificador() }}</p>
                                                        <p class="text-xs text-gray-600 dark:text-gray-300">{{ collect([$p->almacenamiento, $p->color, $p->estado_grado])->filter()->implode(' · ') }}</p>
                                                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $p->sucursal?->nombre ?? 'Sin sucursal' }}</p>
                                                    </td>
                                                    <td class="whitespace-nowrap py-2 pr-3 text-right text-gray-900 dark:text-gray-100">
                                                        {{ \App\Support\Dinero::usd($p->precio) }}
                                                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ \App\Support\Dinero::bs($p->precio, $tc) }}</span>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <x-input-error for="seleccionados" class="mt-1" />

                            {{-- El nuevo precio, en USD o en Bs al TC del dia. Cambiar de moneda
                                 convierte lo escrito. --}}
                            <div class="mt-4" wire:key="precio-masivo-nuevo" x-data="{
                                tc: @js((float) $tc),
                                get n() { const v = parseFloat($wire.precio); return Number.isFinite(v) ? v : 0; },
                                formato(n) { return n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
                                get equivalente() {
                                    return $wire.moneda === 'BOB' ? 'USD ' + this.formato(this.n / this.tc) : 'Bs ' + this.formato(this.n * this.tc);
                                },
                                cambiar(moneda) {
                                    if ($wire.moneda === moneda) return;
                                    if (this.n > 0) $wire.$set('precio', (moneda === 'BOB' ? this.n * this.tc : this.n / this.tc).toFixed(2), false);
                                    $wire.$set('moneda', moneda, false);
                                },
                            }">
                                <div class="flex items-center justify-between gap-2">
                                    <x-label for="precioMasivoNuevo" value="Nuevo precio para los seleccionados" />
                                    <div class="inline-flex overflow-hidden rounded-md border border-gray-300 text-xs font-semibold dark:border-gray-600">
                                        <button type="button" class="px-3 py-1" x-on:click="cambiar('USD')"
                                            :class="$wire.moneda === 'USD' ? 'bg-brand-600 text-white' : 'text-gray-600 dark:text-gray-300'">USD</button>
                                        <button type="button" class="px-3 py-1" x-on:click="cambiar('BOB')"
                                            :class="$wire.moneda === 'BOB' ? 'bg-brand-600 text-white' : 'text-gray-600 dark:text-gray-300'">Bs</button>
                                    </div>
                                </div>
                                <x-input id="precioMasivoNuevo" type="number" step="0.01" min="0" inputmode="decimal" class="mt-1 block w-full h-10"
                                    wire:model="precio" onfocus="this.select()" placeholder="0.00" />
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    = <span x-text="equivalente"></span> · TC {{ \App\Support\Dinero::tc($tc) }}. Se guarda en USD.
                                </p>
                                <x-input-error for="precio" class="mt-1" />
                                <x-input-error for="moneda" class="mt-1" />
                            </div>
                        @endif
                    @endif
                </div>
            </x-slot>

            <x-slot name="footer">
                <div class="flex flex-wrap justify-end gap-3" x-data>
                    <x-secondary-button wire:click="closeModal" wire:loading.attr="disabled">Cancelar</x-secondary-button>
                    @if ($equipos->isNotEmpty())
                        <x-primary-button wire:click="guardar" wire:loading.attr="disabled" wire:target="guardar"
                            x-bind:disabled="$wire.seleccionados.length === 0" class="disabled:opacity-50 disabled:cursor-not-allowed">
                            <span x-text="$wire.seleccionados.length === 0 ? 'Marca los equipos' : 'Cambiar el precio de ' + $wire.seleccionados.length + ($wire.seleccionados.length === 1 ? ' equipo' : ' equipos')">Cambiar el precio</span>
                        </x-primary-button>
                    @endif
                </div>
            </x-slot>
        </x-dialog-modal>
    @endif
</div>
