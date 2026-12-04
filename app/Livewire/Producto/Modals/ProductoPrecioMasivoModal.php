<?php

namespace App\Livewire\Producto\Modals;

use App\Enums\Moneda;
use App\Enums\ProductoAlmacenamiento;
use App\Enums\ProductoGrado;
use App\Enums\ProductoVersion;
use App\Models\Producto;
use App\Models\ProductoModelo;
use App\Models\Sucursal;
use App\Models\TipoCambio;
use App\Support\Dinero;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * El mismo precio de venta para varios equipos de un modelo. Antes, cuando
 * bajaba un modelo, habia que abrir y guardar cada equipo.
 *
 * Solo los vendibles (Producto::disponibles()): a quien reservo uno ya se le
 * dijo un precio. consulta() es la unica copia de las reglas: la usan la
 * tabla, los selects y el guardado. Ademas del modelo y la sucursal, se
 * filtra por tipo (Chip, eSIM, Solo Wi-Fi), capacidad, grado y color.
 */
class ProductoPrecioMasivoModal extends Component
{
    private const PERMISO = 'producto.precio-masivo';

    /** Un equipo sin almacenamiento (un Apple Watch), como valor de filtro. */
    private const VACIO = ProductoModeloDetalleModal::VACIO;

    /**
     * Los filtros del modelo elegido: propiedad => columna de productos. La
     * unica lista: la usan la consulta, los selects y el reinicio al cambiar
     * de sucursal o de modelo.
     */
    private const FILTROS = [
        'version' => 'version',
        'almacenamiento' => 'almacenamiento',
        'grado' => 'estado_grado',
        'color' => 'color',
    ];

    public bool $openModal = false;

    // Los filtros: '' = todos (el modelo es obligatorio para ver la tabla).
    public string $sucursalId = '';
    public ?string $modeloId = '';
    public string $version = '';
    public string $almacenamiento = '';
    public string $grado = '';
    public string $color = '';

    /** Ids (texto, como los manda el checkbox) de los equipos marcados. */
    public array $seleccionados = [];

    public string $moneda = 'USD';
    public $precio = '';

    #[On('openProductoPrecioMasivoModal')]
    public function openModal(): void
    {
        abort_unless(Auth::user()?->can(self::PERMISO), 403);

        $this->reset();
        $this->resetErrorBag();
        $this->openModal = true;
    }

    public function closeModal(): void
    {
        $this->reset();
        $this->resetErrorBag();
    }

    public function updated($propiedad): void
    {
        if (!in_array($propiedad, ['sucursalId', 'modeloId', ...array_keys(self::FILTROS)], true)) {
            return;
        }

        // Otra lista, otra seleccion: nunca se cambia el precio de un equipo
        // que no se esta viendo.
        $this->seleccionados = [];
        $this->resetErrorBag();

        // En la sucursal elegida puede no haber de ese modelo: el select ya no
        // lo ofrece, y la tabla quedaria vacia con un modelo que no se ve.
        if ($propiedad === 'sucursalId' && $this->modeloId && !$this->consulta(soloBase: true)->exists()) {
            $this->modeloId = '';
        }

        if (in_array($propiedad, ['sucursalId', 'modeloId'], true)) {
            $this->reset(array_keys(self::FILTROS));
        }
    }

    /** Los equipos de la lista. Con $soloBase, sin los FILTROS (los valores de sus selects). */
    private function consulta(bool $soloBase = false): Builder
    {
        $q = Producto::query()->disponibles()
            ->where('productos.producto_modelo_id', (int) $this->modeloId)
            ->when($this->sucursalId !== '', fn($q) => $q->where('productos.sucursal_id', (int) $this->sucursalId));

        if (!$soloBase) {
            foreach (self::FILTROS as $propiedad => $columna) {
                $valor = $this->{$propiedad};
                $q->when($valor !== '', fn($q) => $valor === self::VACIO
                    ? $q->whereNull("productos.$columna")
                    : $q->where("productos.$columna", $valor));
            }
        }

        return $q;
    }

    /** Los modelos con equipos vendibles en la sucursal elegida: [id => nombre]. */
    private function modelos(): Collection
    {
        return ProductoModelo::query()
            ->whereIn('id', Producto::query()->disponibles()
                ->when($this->sucursalId !== '', fn($q) => $q->where('productos.sucursal_id', (int) $this->sucursalId))
                ->select('productos.producto_modelo_id'))
            ->orderBy('nombre')
            ->pluck('nombre', 'id');
    }

    /** La posicion de un valor en su enum; lo que no este (o vacio), al final. */
    private static function orden(?string $valor, array $valores): int
    {
        $i = array_search($valor, $valores, true);

        return $i === false ? count($valores) : $i;
    }

    public function guardar(): void
    {
        abort_unless(Auth::user()?->can(self::PERMISO), 403);

        $this->validate([
            'modeloId' => 'required',
            'seleccionados' => 'required|array|min:1',
            'moneda' => ['required', Rule::in(Moneda::values())],
            'precio' => 'required|numeric|gt:0|max:9999999|decimal:0,2',
        ], [
            'modeloId.required' => 'Elige el modelo.',
            'seleccionados.required' => 'Marca al menos un equipo.',
            'precio.required' => 'Escribe el nuevo precio.',
            'precio.numeric' => 'El precio tiene que ser un número.',
            'precio.gt' => 'El precio tiene que ser mayor a cero.',
            'precio.max' => 'El precio es demasiado alto.',
            'precio.decimal' => 'El precio lleva como mucho dos decimales.',
        ]);

        $tc = TipoCambio::actual();
        $bs = $this->moneda === Moneda::alterna()->value ? round((float) $this->precio, 2) : null;
        $usd = $bs !== null ? round($bs / $tc, 2) : round((float) $this->precio, 2);

        if ($usd <= 0) {
            throw ValidationException::withMessages(['precio' => 'El precio tiene que ser mayor a cero.']);
        }

        [$cambiados, $iguales] = DB::transaction(fn() => $this->cambiarPrecios($usd, $bs, $tc));

        toastr()->success(($cambiados === 1 ? 'Precio cambiado en 1 equipo' : "Precio cambiado en $cambiados equipos")
            . ' (' . Dinero::usd($usd) . ')' . ($iguales ? ". $iguales ya tenía" . ($iguales === 1 ? '' : 'n') . ' ese precio' : '') . '.');

        $this->dispatch('refreshProductoTable');
        $this->closeModal();
    }

    /** @return array{0: int, 1: int} cuantos cambiaron y cuantos ya tenian ese precio */
    private function cambiarPrecios(float $usd, ?float $bs, float $tc): array
    {
        $ids = array_values(array_unique(array_map('intval', $this->seleccionados)));

        // Por id, el orden de bloqueo de la casa. Los que ya no cumplen la
        // consulta (se vendio o se movio uno con el modal abierto) revientan el
        // lote entero, nombrados: el usuario eligio ese conjunto.
        $equipos = $this->consulta()->whereIn('productos.id', $ids)->orderBy('productos.id')->lockForUpdate()->get();

        if ($equipos->count() !== count($ids)) {
            $fuera = Producto::whereKey(array_diff($ids, $equipos->modelKeys()))->get()->map->identificador()->implode(', ');
            // Sin ellos en la seleccion: la tabla ya no los muestra y no habria
            // como desmarcarlos para reintentar.
            $this->seleccionados = array_map('strval', $equipos->modelKeys());

            throw ValidationException::withMessages([
                'seleccionados' => 'Ya no están disponibles en esta lista: ' . ($fuera ?: 'equipos que no existen')
                    . '. No se cambió ningún precio. Revisa la selección y vuelve a intentarlo.',
            ]);
        }

        $cambiados = 0;

        foreach ($equipos as $equipo) {
            $antes = round((float) $equipo->precio, 2);

            if ($antes === $usd) {
                continue;
            }

            $equipo->anotar('editado', 'Precio: ' . Dinero::usd($antes) . ' → ' . Dinero::usd($usd) . ' (cambio de precio por modelo)');
            $equipo->fijarPrecio($usd, $bs, $tc);
            $equipo->save();
            $cambiados++;
        }

        return [$cambiados, $equipos->count() - $cambiados];
    }

    public function render()
    {
        $equipos = collect();
        $opciones = array_fill_keys(array_keys(self::FILTROS), collect());

        if ($this->openModal && $this->modeloId) {
            $almacenamientos = array_column(ProductoAlmacenamiento::cases(), 'value');

            $equipos = $this->consulta()->with('sucursal:id,nombre')->get()
                ->sortBy(fn($p) => [
                    self::orden($p->almacenamiento, $almacenamientos),
                    self::orden($p->estado_grado, ProductoGrado::values()),
                    $p->sucursal?->nombre ?? '',
                    $p->id,
                ])->values();

            // Las opciones de cada select: los valores que tienen los equipos
            // del modelo (en la sucursal), [valor => texto], NULL = VACIO.
            $base = $this->consulta(soloBase: true)->toBase()->distinct()
                ->get(array_map(fn($c) => "productos.$c", array_values(self::FILTROS)));
            $orden = [
                'version' => ProductoVersion::values(),
                'almacenamiento' => $almacenamientos,
                'grado' => ProductoGrado::values(),
            ];
            $vacio = ['version' => 'Sin tipo', 'almacenamiento' => 'Sin almacenamiento', 'grado' => 'Sin grado', 'color' => 'Sin color'];

            foreach (self::FILTROS as $propiedad => $columna) {
                $opciones[$propiedad] = $base->pluck($columna)
                    ->map(fn($v) => $v === '' ? null : $v)
                    ->unique()
                    ->sortBy(fn($v) => isset($orden[$propiedad]) ? self::orden($v, $orden[$propiedad]) : ($v === null ? "\u{FFFF}" : mb_strtolower($v)))
                    ->mapWithKeys(fn($v) => [$v ?? self::VACIO => $v === null ? $vacio[$propiedad]
                        : ($propiedad === 'version' ? ProductoVersion::labelDe($v) : $v)]);
            }
        }

        return view('livewire.producto.modals.producto-precio-masivo-modal', [
            'sucursales' => $this->openModal ? Sucursal::orderBy('nombre')->get(['id', 'nombre']) : collect(),
            'modelos' => $this->openModal ? $this->modelos() : collect(),
            'equipos' => $equipos,
            'opciones' => $opciones,
            'tc' => $this->openModal ? TipoCambio::actual() : 0.0,
        ]);
    }
}
