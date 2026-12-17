<?php

namespace App\Models;

use App\Enums\ProductoEstado;
use App\Enums\ReparacionTipo;
use App\Traits\Auditable;
use App\Traits\MontosEnMonedaTrait;
use App\Rules\CodigoGeneradoLibre;
use App\Traits\NormalizaCodigosTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class Producto extends Model
{
    use Auditable;
    use MontosEnMonedaTrait;
    use NormalizaCodigosTrait;

    protected $table = 'productos';
    // serial_sin_imei es una columna generada: MySQL rechaza escribirla.
    protected $guarded = ['id', 'serial_sin_imei'];

    protected $casts = [
        'dado_de_baja_at' => 'datetime',
    ];

    /**
     * Costo y precio cargados en Bs se pasan a USD al guardar
     * (MontosEnMonedaTrait). Quien cambia el costo llama despues a
     * recalcularCosto() (costo_total).
     */
    public static function columnasEnMoneda(): array
    {
        return ['costo_unidad' => 'costo_moneda_monto', 'precio' => 'precio_moneda_monto'];
    }

    /**
     * Pone el precio de venta (en USD) sin tocar el costo. Solo asigna: quien
     * llama anota y guarda.
     *
     * En un equipo cargado en Bs, escribir `precio` a secas no cambiaba nada:
     * MontosEnMonedaTrait lo recalcula al guardar desde precio_moneda_monto. Se
     * escriben los Bs, al TC del equipo (que es tambien el de su costo y no se
     * mueve), o los Bs exactos que se teclearon si fueron a ese mismo TC.
     */
    public function fijarPrecio(float $usd, ?float $bs = null, ?float $tc = null): void
    {
        $this->precio = round($usd, 2);

        if ($this->cargadoEnBs()) {
            $suTc = (float) $this->tipo_cambio;
            $mismoTc = $bs !== null && round((float) $tc, 4) === round($suTc, 4);
            $this->precio_moneda_monto = $mismoTc ? round($bs, 2) : round($usd * $suTc, 2);
        }
    }

    /**
     * El IMEI es opcional (un iPad Wi-Fi no tiene): vacio se guarda NULL, como
     * el UPC. Un '' chocaba con productos_imei_unico al segundo equipo sin IMEI.
     */
    public function setImeiAttribute($value): void
    {
        $this->attributes['imei'] = self::normalizarCodigo($value);
    }

    /**
     * «iPhone 15 128GB Negro»: modelo, almacenamiento y color, sin huecos. El
     * almacenamiento es opcional (un Apple Watch no tiene), y el
     * trim(modelo . ' ' . almacenamiento . ' ' . color) de cada vista dejaba un
     * doble espacio en medio. Estatico para las consultas que no traen el modelo.
     */
    public static function componerNombre(?string $modelo, ?string $almacenamiento, ?string $color): string
    {
        return implode(' ', array_filter([$modelo ?: 'Equipo', $almacenamiento, $color], fn($p) => $p !== null && $p !== ''));
    }

    public function nombreCorto(): string
    {
        return self::componerNombre($this->modelo?->nombre, $this->almacenamiento, $this->color);
    }

    /** Opcional (un Apple Watch no tiene): vacio se guarda NULL, no ''. */
    public function setAlmacenamientoAttribute($value): void
    {
        $this->attributes['almacenamiento'] = self::normalizarCodigo($value);
    }

    /**
     * Como se nombra el equipo en pantallas, notas y bitacora: su IMEI o, si no
     * tiene, su serial (todo equipo tiene uno de los dos: CHECK
     * productos_imei_o_serial). Antes cada vista escribia «IMEI {{ $p->imei }}»
     * y un iPad quedaba en «IMEI » a secas.
     */
    public function identificador(): string
    {
        return $this->imei ? 'IMEI ' . $this->imei : ($this->upc ? 'Serial ' . $this->upc : 'Equipo #' . $this->id);
    }

    /**
     * El serial que identificador() no muestra: el de un equipo que tiene IMEI y
     * serial. Null si no tiene, o si ya es su identificador (sin IMEI). Lo pintan
     * las listas que se buscan por serial, para que el serial tecleado se vea.
     */
    public function serialAparte(): ?string
    {
        return $this->imei && $this->upc ? 'Serial ' . $this->upc : null;
    }

    /**
     * Las reglas del IMEI y el serial de un equipo, una sola copia para el alta,
     * la edicion, la permuta y el reemplazo de un reclamo. Decision del
     * usuario: el IMEI es opcional, pero sin IMEI el serial es obligatorio y no
     * lo puede tener otro equipo sin IMEI (la garantia de verdad es el UNIQUE
     * de la columna generada serial_sin_imei; esto da el mensaje).
     *
     * @param  string|null  $imei  el IMEI que llega (decide si el serial es obligatorio)
     * @param  string  $prefijo  'producto.' / 'permuta.' segun el componente
     */
    public static function reglasIdentidad(?string $imei, ?int $ignorarId = null, string $prefijo = ''): array
    {
        $sinImei = self::normalizarCodigo($imei) === null;

        return [
            $prefijo . 'imei' => ['nullable', 'string', 'max:20', Rule::unique('productos', 'imei')->ignore($ignorarId)],
            $prefijo . 'upc' => array_values(array_filter([
                $sinImei ? 'required' : 'nullable',
                'string',
                'max:50',
                $sinImei ? Rule::unique('productos', 'upc')->whereNull('imei')->ignore($ignorarId) : null,
                new CodigoGeneradoLibre('Producto', $ignorarId),
            ])),
        ];
    }

    public static function mensajesIdentidad(string $prefijo = ''): array
    {
        return [
            $prefijo . 'imei.unique' => 'Este IMEI ya existe en el sistema.',
            $prefijo . 'upc.required' => 'Carga el IMEI o el serial: un equipo sin IMEI (iPad Wi‑Fi) se identifica por su serial.',
            $prefijo . 'upc.unique' => 'Ya hay un equipo sin IMEI con este serial.',
        ];
    }

    /**
     * Busca por IMEI o por serial (upc), por cualquier parte, ordenando por
     * relevancia.
     *
     * Los clientes suelen escribir solo los ultimos digitos del IMEI, asi que las
     * coincidencias por sufijo van primero.
     *
     * Orden: exacto (IMEI o serial) -> IMEI termina en -> IMEI empieza con ->
     * serial empieza con -> contiene.
     *
     * Antes el serial entraba solo EXACTO, y en Transferir de sucursal y en el
     * cambio masivo no habia forma de encontrar un iPad Wi-Fi (sin IMEI) por una
     * parte de su serial. El UPC de una caja lo comparten varios equipos, asi que
     * puede listar mas de uno: es una lista para elegir, y lo exacto va primero.
     * El Enter de la pistola sigue eligiendo solo con un codigo exacto y unico
     * (EligePorCodigoTrait).
     */
    public function scopeBuscarPorImei(Builder $query, ?string $termino): Builder
    {
        $termino = trim((string) $termino);

        if ($termino === '') {
            return $query;
        }

        // Neutraliza los comodines de LIKE para que un '%' o '_' escrito por el
        // usuario se busque literalmente.
        $patron = addcslashes($termino, '%_\\');

        return $query
            ->where(fn($q) => $q
                ->where('imei', 'like', '%' . $patron . '%')
                ->orWhere('upc', 'like', '%' . $patron . '%'))
            ->orderByRaw(
                'CASE
                    WHEN imei = ? OR upc = ? THEN 0
                    WHEN imei LIKE ? THEN 1
                    WHEN imei LIKE ? THEN 2
                    WHEN upc LIKE ? THEN 3
                    ELSE 4
                END',
                [$termino, $termino, '%' . $patron, $patron . '%', $patron . '%']
            )
            ->orderBy('imei');
    }

    /**
     * Equipos que se pueden vender: en un estado disponible y NO dados de baja.
     * Es el unico sitio de la pregunta "se puede vender?".
     */
    public function scopeDisponibles(Builder $query): Builder
    {
        return $query->whereIn('productos.estado', ProductoEstado::disponibles())
            ->whereNull('productos.dado_de_baja_at');
    }

    /**
     * Lo que publica el catalogo: vendible (disponibles()) Y con la casilla
     * «Mostrar en el catalogo publico» marcada. Es la unica regla del catalogo
     * (listado, chips y detalle). Antes era `casilla OR Inventario`: la casilla
     * no ocultaba nada, y el equipo recibido en permuta salia a precio de
     * costo. La casilla nace marcada en el alta y desmarcada en la permuta.
     */
    public function scopeEnCatalogo(Builder $query): Builder
    {
        return $query->disponibles()->where('productos.disponible_catalogo', true);
    }

    /** Los que no estan dados de baja: lo que muestran los listados por defecto. */
    public function scopeVigentes(Builder $query): Builder
    {
        return $query->whereNull('productos.dado_de_baja_at');
    }

    public function scopeDadosDeBaja(Builder $query): Builder
    {
        return $query->whereNotNull('productos.dado_de_baja_at');
    }

    /** La misma pregunta, sobre una fila ya cargada. */
    public function estaDisponible(): bool
    {
        return in_array($this->estado, ProductoEstado::disponibles(), true)
            && !$this->estaDadoDeBaja();
    }

    public function estaDadoDeBaja(): bool
    {
        return $this->dado_de_baja_at !== null;
    }

    /**
     * Si $user puede editar este equipo: null si puede, o el motivo si no. La
     * unica copia de la regla (Productos, el detalle de la compra y el modal de
     * edicion). Antes Productos solo dejaba Inventario, la compra todo lo no
     * vendido y el modal no miraba nada.
     *
     *  - Dado de baja: no se edita (esta archivado).
     *  - En Inventario o En compra: alcanza producto.edit.
     *  - En otro estado (vendido, a credito, en reparacion, fuera, roto,
     *    reservado, en reclamo): ademas producto.editar-no-disponible (pedido
     *    de la tienda: corregir los datos de un equipo ya vendido).
     */
    public function puedeEditarlo(?User $user): ?string
    {
        if ($this->estaDadoDeBaja()) {
            return 'El equipo está dado de baja: revierte la baja para editarlo.';
        }

        if (!$user?->can('producto.edit')) {
            return 'No tienes permiso para editar equipos.';
        }

        $libres = [ProductoEstado::Inventario->value, ProductoEstado::EnCompra->value];

        if (!in_array($this->estado, $libres, true) && !$user->can('producto.editar-no-disponible')) {
            return 'El equipo está en estado «' . ProductoEstado::labelDe($this->estado)
                . '»: editarlo requiere el permiso «Editar los datos de un equipo que no está en Inventario».';
        }

        return null;
    }

    public function imagenes()
    {
        // Por id: la primera es la de la miniatura de las tablas (MIN(id)).
        return $this->hasMany(ProductoImagen::class)->orderBy('id');
    }

    public function reparaciones()
    {
        return $this->hasMany(ProductoReparacion::class, 'producto_id');
    }

    public function modelo()
    {
        return $this->belongsTo(ProductoModelo::class, 'producto_modelo_id');
    }

    /** La linea de compra que trajo el equipo (no hay compra_id: es esta). */
    public function compraDetalle()
    {
        return $this->hasOne(CompraDetalle::class, 'producto_id');
    }

    public function compra()
    {
        return $this->hasOneThrough(Compra::class, CompraDetalle::class, 'producto_id', 'id', 'id', 'compra_id');
    }

    /**
     * El pago de permuta con el que entro este equipo, si no vino de una
     * compra: es su origen y su costo (docs/03, permuta).
     */
    public function permuta()
    {
        return $this->hasOne(VentaPago::class, 'producto_id');
    }

    /** El reclamo abierto al proveedor, si esta en estado Reclamo. */
    public function reclamoAbierto()
    {
        return $this->hasOne(CompraReclamo::class, 'producto_id')->where('estado', \App\Enums\ReclamoEstado::Abierto->value);
    }

    public function reservas()
    {
        return $this->hasMany(Reserva::class, 'producto_id');
    }

    /** La reserva activa, si esta en estado Reserva. */
    public function reservaActiva()
    {
        return $this->hasOne(Reserva::class, 'producto_id')->where('estado', \App\Enums\ReservaEstado::Activa->value);
    }

    /** La linea de venta, si esta vendido (un telefono, una sola venta). */
    public function ventaDetalle()
    {
        return $this->hasOne(VentaDetalle::class, 'producto_id');
    }

    public function regalos()
    {
        return $this->hasMany(ProductoRegalo::class, 'producto_id');
    }

    public function sucursal()
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function bajaUser()
    {
        return $this->belongsTo(User::class, 'baja_user_id');
    }

    public function ultimaReparacion()
    {
        return ProductoReparacion::where('producto_id', $this->id)->orderBy('id', 'desc')->first();
    }

    public function ultimaReparacionPendiente()
    {
        return ProductoReparacion::where('producto_id', $this->id)->where('estado', 'Pendiente')->orderBy('id', 'desc')->first();
    }

    /**
     * costo_total = costo_unidad + costo_regalos + costo_reparacion, en USD.
     * Las dos ultimas son cacheados que solo escribe este metodo.
     */
    public function recalcularCosto()
    {
        // El trabajo externo lo paga el cliente: no es costo de inventario.
        // La exclusion va aqui y no en quien llama: si solo se omitiera la
        // llamada desde el modal, la siguiente edicion del tecnico desde
        // ReparacionEditModal volveria a sumarlo.
        $costoReparacion = $this->reparaciones()
            ->where('tipo', '!=', ReparacionTipo::Externo->value)
            ->sum('costo_total');

        $costoRegalos = $this->regalos()->sum('subtotal_costo');

        $this->costo_reparacion = round((float) $costoReparacion, 2);
        $this->costo_regalos = round((float) $costoRegalos, 2);
        $this->costo_total = round((float) $this->costo_unidad + $this->costo_regalos + $this->costo_reparacion, 2);
        $this->save();
    }
}
