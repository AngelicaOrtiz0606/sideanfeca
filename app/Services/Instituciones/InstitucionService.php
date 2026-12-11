<?php

namespace App\Services\Instituciones;

use App\Models\Usuario;
use App\Services\Catalogos\BitacoraCatalogo;
use App\Support\Paginacion;
use App\Support\TextoCatalogo;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Instituciones educativas: matrices, afiliadas y observadoras; facultades
 * y campus bajo una universidad.
 *
 * Reglas que respeta (sección 4 y el esquema):
 * - Las instituciones no se borran: se desactivan y conservan su número.
 * - Al registrar se guardan, en la misma transacción, la institución, su
 *   razón social vigente (INSTITUCION_NOMBRE) y su participación actual con
 *   su historial (INSTITUCION_PARTICIPACION), más la bitácora.
 * - Editar CORRIGE la razón social vigente (sin historial). El cambio de
 *   razón social y el de participación con historial son acciones aparte.
 * - Los triggers de la base revisan matriz/universidad y facultad/campus.
 */
class InstitucionService
{
    use BitacoraCatalogo;

    public const PARTICIPACIONES = ['Matriz', 'Afiliada', 'Observadora'];

    public const TIPOS = ['Universidad', 'Facultad', 'Campus'];

    public const SECTORES = ['Publica' => 'Pública', 'Privada' => 'Privada'];

    public function __construct(private readonly DomicilioService $domicilios) {}

    /**
     * Lista con filtros: texto (nombre o número), tipo (universidad, facultad
     * o campus), a qué universidad o facultad pertenece, participación, zona,
     * estado y año de participación (según el historial).
     *
     * @param  array{texto?: ?string, tipo?: ?string, universidad?: ?int, facultad?: ?int, participacion?: ?string, zona?: ?int, estado?: ?string, anio?: ?int}  $filtros
     */
    public function listado(array $filtros): LengthAwarePaginator
    {
        return $this->filtrada($filtros)
            ->paginate(Paginacion::POR_PAGINA)
            ->withQueryString()
            ->through(function (object $institucion): object {
                $institucion->motivo_para_no_borrar = $this->motivoParaNoBorrar((int) $institucion->id);
                $institucion->periodo_desde = DB::table('institucion_participacion')
                    ->where('inpa_id_institucion', $institucion->id)->whereNull('inpa_fecha_fin')->value('inpa_fecha_inicio');
                $institucion->ultimo_fin = DB::table('institucion_participacion')
                    ->where('inpa_id_institucion', $institucion->id)->max('inpa_fecha_fin');
                $institucion->titular = $this->titularHoy((int) $institucion->id);

                return $institucion;
            });
    }

    /**
     * La consulta de la lista con sus filtros, ordenada por nombre (la usan
     * la lista y la descarga en CSV).
     *
     * @param  array{texto?: ?string, tipo?: ?string, universidad?: ?int, facultad?: ?int, participacion?: ?string, zona?: ?int, estado?: ?string, anio?: ?int}  $filtros
     */
    public function filtrada(array $filtros): Builder
    {
        return $this->consulta()
            ->when($filtros['texto'] ?? null, function (Builder $q, string $texto) {
                $q->where(fn (Builder $w) => $w
                    ->whereRaw('n.instn_nombre ilike ?', ['%'.addcslashes($texto, '%_\\').'%'])
                    ->orWhere('i.ined_num_afiliacion', 'like', addcslashes($texto, '%_\\').'%'));
            })
            ->when($filtros['tipo'] ?? null, fn (Builder $q, string $tipo) => $q->where('t.tiie_nombre', $tipo))
            // De una universidad: ella, sus facultades y campus, y los campus de sus facultades
            ->when($filtros['universidad'] ?? null, fn (Builder $q, int $universidad) => $q->where(fn (Builder $w) => $w
                ->where('i.ined_id_institucion_educativa', $universidad)
                ->orWhere('i.ined_id_institucion_padre', $universidad)
                ->orWhere('ip.ined_id_institucion_padre', $universidad)))
            // De una facultad: ella y sus campus
            ->when($filtros['facultad'] ?? null, fn (Builder $q, int $facultad) => $q->where(fn (Builder $w) => $w
                ->where('i.ined_id_institucion_educativa', $facultad)
                ->orWhere('i.ined_id_institucion_padre', $facultad)))
            ->when($filtros['zona'] ?? null, fn (Builder $q, int $zona) => $q->where('i.ined_id_zona_regional', $zona))
            ->when(($filtros['estado'] ?? null) === 'activas', fn (Builder $q) => $q->where('i.ined_activo', true))
            ->when(($filtros['estado'] ?? null) === 'desactivadas', fn (Builder $q) => $q->where('i.ined_activo', false))
            ->when($filtros['anio'] ?? null, function (Builder $q, int $anio) use ($filtros) {
                // Participó ese año: algún periodo de su historial toca el año
                $q->whereExists(fn (Builder $e) => $e->from('institucion_participacion as p')
                    ->whereColumn('p.inpa_id_institucion', 'i.ined_id_institucion_educativa')
                    ->when($filtros['participacion'] ?? null, fn (Builder $w, string $tipo) => $w->where('p.inpa_tipo', $tipo))
                    ->where('p.inpa_fecha_inicio', '<=', "{$anio}-12-31")
                    ->where(fn (Builder $w) => $w->whereNull('p.inpa_fecha_fin')->orWhere('p.inpa_fecha_fin', '>=', "{$anio}-01-01")));
            }, function (Builder $q) use ($filtros) {
                $q->when($filtros['participacion'] ?? null, fn (Builder $w, string $tipo) => $w->where('i.ined_participacion', $tipo));
            })
            ->orderBy('n.instn_nombre')
            ->orderBy('i.ined_id_institucion_educativa');
    }

    /**
     * Universidades para el filtro de la lista: las que agrupan facultades o
     * campus (las matrices, y cualquiera que ya tenga sedes).
     *
     * @return Collection<int, object>
     */
    public function universidadesParaFiltro(): Collection
    {
        return $this->consulta()
            ->where('t.tiie_nombre', 'Universidad')
            ->where(fn (Builder $q) => $q->where('i.ined_participacion', 'Matriz')
                ->orWhereExists(fn (Builder $e) => $e->from('institucion_educativa as h')
                    ->whereColumn('h.ined_id_institucion_padre', 'i.ined_id_institucion_educativa')))
            ->orderBy('n.instn_nombre')
            ->get();
    }

    /**
     * Facultades para el filtro de la lista; si se eligió una universidad,
     * solo las suyas. Cada una trae su universidad (universidad_id).
     *
     * @return Collection<int, object>
     */
    public function facultadesParaFiltro(?int $universidad = null): Collection
    {
        return $this->consulta()
            ->where('t.tiie_nombre', 'Facultad')
            ->when($universidad, fn (Builder $q, int $id) => $q->where('i.ined_id_institucion_padre', $id))
            ->orderBy('n.instn_nombre')
            ->orderBy('np.instn_nombre')
            ->get();
    }

    /**
     * Años con algún periodo de participación, para el filtro (del más reciente al más antiguo).
     *
     * @return array<int, int>
     */
    public function anios(): array
    {
        $primero = DB::table('institucion_participacion')->min('inpa_fecha_inicio');
        $actual = (int) now()->format('Y');

        return $primero === null ? [$actual] : range($actual, (int) substr((string) $primero, 0, 4));
    }

    /**
     * A qué puede pertenecer una facultad o un campus: las universidades
     * matrices y las facultades (un campus puede ser de una universidad o de
     * una facultad). $incluir agrega la que ya tiene el registro que se edita,
     * aunque no cumpla (por ejemplo, una universidad que no es matriz y se
     * registró antes de esta regla). Cada una trae su tipo para que el
     * formulario muestre solo las que aplican.
     *
     * @return Collection<int, object>
     */
    public function padresPosibles(?int $incluir = null): Collection
    {
        return $this->consulta()
            ->leftJoin('domicilio as d', 'd.domi_id_domicilio', '=', 'i.ined_id_domicilio')
            ->leftJoin('colonia as c', 'c.colo_id_colonia', '=', 'd.domi_id_colonia')
            ->leftJoin('alcaldia_municipio as m', 'm.almu_id_alcaldia_municipio', '=', 'c.colo_id_alcaldia_municipio')
            ->leftJoin('entidad_federativa as e', 'e.enfe_id_entidad_federativa', '=', 'm.almu_id_entidad_federativa')
            ->addSelect('e.enfe_nombre as entidad')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $w->where('t.tiie_nombre', 'Universidad')->where('i.ined_participacion', 'Matriz'))
                ->orWhere('t.tiie_nombre', 'Facultad')
                ->when($incluir, fn (Builder $w, int $id) => $w->orWhere('i.ined_id_institucion_educativa', $id)))
            ->orderBy('n.instn_nombre')
            ->get();
    }

    /**
     * Por qué no puede pertenecer a $padre una institución de tipo $tipo, o
     * null si sí puede. Una facultad pertenece a una universidad matriz; un
     * campus, a una universidad matriz o a una facultad. $actual es la que ya
     * tenía (al editar se respeta aunque no cumpla).
     */
    public function motivoParaNoPertenecer(string $tipo, int $padre, ?int $actual = null): ?string
    {
        $elegida = $this->consulta()->where('i.ined_id_institucion_educativa', $padre)->first();
        if ($elegida === null) {
            return 'Elige una institución de la lista.';
        }
        if ($padre === $actual) {
            return null;
        }

        $universidadMatriz = $elegida->tipo === 'Universidad' && $elegida->participacion === 'Matriz';
        if ($tipo === 'Facultad' && ! $universidadMatriz) {
            return 'Una facultad pertenece a una universidad matriz. Si todavía no existe, regístrala primero como universidad matriz.';
        }
        if ($tipo === 'Campus' && ! $universidadMatriz && $elegida->tipo !== 'Facultad') {
            return 'Un campus pertenece a una universidad matriz o a una facultad. Si todavía no existe, regístrala primero.';
        }

        return null;
    }

    /**
     * Otra universidad con el mismo nombre vigente (sin importar mayúsculas,
     * acentos ni espacios). Devuelve su nombre, o null. Facultades y campus
     * sí pueden llamarse igual, aunque sean de la misma universidad (por
     * ejemplo, una Facultad de Contaduría en cada región).
     */
    public function universidadRepetida(string $nombre, ?int $excepto = null): ?string
    {
        $clave = TextoCatalogo::clave($nombre);

        return DB::table('institucion_nombre as n')
            ->join('institucion_educativa as i', 'i.ined_id_institucion_educativa', '=', 'n.instn_id_institucion')
            ->join('tipo_institucion_educativa as t', 't.tiie_id_tipo_institucion', '=', 'i.ined_id_tipo_institucion')
            ->whereNull('n.instn_fecha_fin')
            ->where('t.tiie_nombre', 'Universidad')
            ->when($excepto, fn (Builder $q, int $id) => $q->where('i.ined_id_institucion_educativa', '!=', $id))
            ->pluck('n.instn_nombre')
            ->first(fn (string $otro) => TextoCatalogo::clave($otro) === $clave);
    }

    /**
     * Cuántas facultades y campus dependen directamente de ella.
     */
    public function cuantasSedes(int $id): int
    {
        return DB::table('institucion_educativa')->where('ined_id_institucion_padre', $id)->count();
    }

    /**
     * Números de afiliación ya usados: [id, número, nombre], para
     * avisar mientras se escribe si uno ya existe.
     *
     * @return array<int, array{0: int, 1: string, 2: string}>
     */
    public function numerosUsados(): array
    {
        return $this->consulta()
            ->whereNotNull('i.ined_num_afiliacion')
            ->get()
            ->map(fn (object $i) => [(int) $i->id, $i->numero, $i->nombre])
            ->all();
    }

    public function buscar(int $id): ?object
    {
        $institucion = $this->consulta()->where('i.ined_id_institucion_educativa', $id)->first();

        if ($institucion !== null) {
            $institucion->domicilio = $this->domicilios->datos($institucion->domicilio_id);
        }

        return $institucion;
    }

    /**
     * @param  array<string, mixed>  $datos  validados por InstitucionRequest
     */
    public function registrar(Usuario $actor, array $datos): int
    {
        return DB::transaction(function () use ($actor, $datos): int {
            // Afiliada con número automático: se asigna aquí, con candado, el siguiente consecutivo
            if ($datos['participacion'] === 'Afiliada' && $datos['numero'] === null) {
                $datos['numero'] = $this->asignarNumero($datos['desde'], (int) $datos['zona']);
            }

            $domicilio = $datos['domicilio'] !== null ? $this->domicilios->guardar(null, $datos['domicilio']) : null;

            $id = (int) DB::table('institucion_educativa')->insertGetId([
                'ined_id_tipo_institucion' => $this->idTipo($datos['tipo']),
                'ined_id_institucion_padre' => $datos['universidad'],
                'ined_participacion' => $datos['participacion'],
                'ined_num_afiliacion' => $datos['numero'],
                'ined_sector' => $datos['sector'],
                'ined_sitio_web' => $datos['sitio_web'],
                'ined_id_domicilio' => $domicilio,
                'ined_id_zona_regional' => $datos['zona'],
                'ined_activo' => true,
            ], 'ined_id_institucion_educativa');

            DB::table('institucion_nombre')->insert([
                'instn_id_institucion' => $id,
                'instn_nombre' => $datos['razon_social'],
                'instn_fecha_inicio' => $datos['desde'],
            ]);

            DB::table('institucion_participacion')->insert([
                'inpa_id_institucion' => $id,
                'inpa_tipo' => $datos['participacion'],
                'inpa_fecha_inicio' => $datos['desde'],
            ]);

            $this->bitacora($actor, 'Registro', 'INSTITUCION_EDUCATIVA', $id);

            return $id;
        });
    }

    /**
     * Guarda los cambios de Editar. La razón social y la participación se
     * corrigen aquí sin historial (un error de captura): la participación
     * corrige su periodo vigente. Un cambio real de participación (de
     * observadora a afiliada) tiene su propia acción, con historial.
     * Al corregir a afiliada sin número, se le asigna el siguiente.
     *
     * @param  array<string, mixed>  $datos  validados por InstitucionRequest
     */
    public function actualizar(Usuario $actor, int $id, array $datos): void
    {
        DB::transaction(function () use ($actor, $id, $datos): void {
            $actual = DB::table('institucion_educativa as i')
                ->join('tipo_institucion_educativa as t', 't.tiie_id_tipo_institucion', '=', 'i.ined_id_tipo_institucion')
                ->where('i.ined_id_institucion_educativa', $id)
                ->lockForUpdate()
                ->first(['i.*', 't.tiie_nombre']);
            $nombre = DB::table('institucion_nombre')->where('instn_id_institucion', $id)->whereNull('instn_fecha_fin')->lockForUpdate()->first();
            $domicilioAntes = $this->domicilios->texto($actual->ined_id_domicilio);

            // Domicilio: se crea, se actualiza o (solo una matriz) se quita
            $domicilio = $actual->ined_id_domicilio;
            if ($datos['domicilio'] !== null) {
                $domicilio = $this->domicilios->guardar($domicilio, $datos['domicilio']);
            }

            // Participación: la corregida (o la misma) y su número
            $participacion = $datos['participacion'] ?? $actual->ined_participacion;
            $periodo = DB::table('institucion_participacion')->where('inpa_id_institucion', $id)
                ->orderByRaw('inpa_fecha_fin is null desc')->orderByDesc('inpa_fecha_inicio')->lockForUpdate()->first();
            $numero = match (true) {
                $participacion !== 'Afiliada' => null,
                $datos['numero'] !== null => $datos['numero'],
                $actual->ined_num_afiliacion !== null => $actual->ined_num_afiliacion,
                default => $this->asignarNumero($periodo->inpa_fecha_inicio ?? now()->toDateString(), (int) $datos['zona']),
            };
            if ($participacion !== $actual->ined_participacion && $periodo !== null) {
                DB::table('institucion_participacion')->where('inpa_id_participacion', $periodo->inpa_id_participacion)->update(['inpa_tipo' => $participacion]);
            }

            DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $id)->update([
                'ined_id_tipo_institucion' => $this->idTipo($datos['tipo']),
                'ined_id_institucion_padre' => $datos['universidad'],
                'ined_participacion' => $participacion,
                'ined_num_afiliacion' => $numero,
                'ined_sector' => $datos['sector'],
                'ined_sitio_web' => $datos['sitio_web'],
                'ined_id_domicilio' => $datos['domicilio'] !== null ? $domicilio : null,
                'ined_id_zona_regional' => $datos['zona'],
            ]);

            if ($datos['domicilio'] === null && $actual->ined_id_domicilio !== null) {
                $this->domicilios->borrar($actual->ined_id_domicilio);
            }

            if ($nombre !== null && $nombre->instn_nombre !== $datos['razon_social']) {
                DB::table('institucion_nombre')->where('instn_id_institucion_nombre', $nombre->instn_id_institucion_nombre)
                    ->update(['instn_nombre' => $datos['razon_social']]);
            }

            $cambios = array_filter([
                'Razón social (corrección)' => [$nombre?->instn_nombre, $datos['razon_social']],
                'Tipo' => [$actual->tiie_nombre, $datos['tipo']],
                'Universidad' => [$this->nombreDe($actual->ined_id_institucion_padre), $this->nombreDe($datos['universidad'])],
                'Participación (corrección)' => [$actual->ined_participacion, $participacion],
                'Número de afiliación' => [$actual->ined_num_afiliacion, $numero],
                'Sector' => [self::SECTORES[$actual->ined_sector] ?? $actual->ined_sector, self::SECTORES[$datos['sector']]],
                'Sitio web' => [$actual->ined_sitio_web, $datos['sitio_web']],
                'Zona regional' => [$this->zonaDe($actual->ined_id_zona_regional), $this->zonaDe($datos['zona'])],
                'Domicilio' => [$domicilioAntes, $this->domicilios->texto($datos['domicilio'] !== null ? $domicilio : null)],
            ], fn (array $par) => $par[0] !== $par[1]);

            if ($cambios === []) {
                return;
            }

            $idBitacora = $this->bitacora($actor, 'Modificacion', 'INSTITUCION_EDUCATIVA', $id);
            foreach ($cambios as $campo => [$anterior, $nuevo]) {
                $this->detalle($idBitacora, $id, $campo, $anterior, $nuevo);
            }
        });
    }

    /**
     * Desactivar: deja de participar en esa fecha (se cierra su periodo de
     * participación) y conserva su número. Activar: vuelve a participar desde
     * esa fecha (se abre un periodo nuevo con la misma participación; si vuelve
     * el mismo día o el siguiente, se reabre el periodo que se había cerrado).
     * Así el historial y el filtro por año quedan exactos.
     */
    public function cambiarEstado(Usuario $actor, int $id, bool $activa, string $fecha): void
    {
        DB::transaction(function () use ($actor, $id, $activa, $fecha): void {
            $actual = DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $id)->lockForUpdate()->first();

            if ((bool) $actual->ined_activo === $activa) {
                return;
            }

            DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $id)->update(['ined_activo' => $activa]);

            if ($activa) {
                $ultimo = DB::table('institucion_participacion')->where('inpa_id_institucion', $id)
                    ->whereNotNull('inpa_fecha_fin')->orderByDesc('inpa_fecha_fin')->first();

                if ($ultimo !== null && $fecha <= date('Y-m-d', strtotime($ultimo->inpa_fecha_fin.' +1 day'))) {
                    // Vuelve el mismo día o al día siguiente (por ejemplo, se desactivó por error):
                    // se reabre el mismo periodo, como si no hubiera dejado de participar
                    DB::table('institucion_participacion')->where('inpa_id_participacion', $ultimo->inpa_id_participacion)->update(['inpa_fecha_fin' => null]);
                } else {
                    DB::table('institucion_participacion')->insert([
                        'inpa_id_institucion' => $id,
                        'inpa_tipo' => $actual->ined_participacion,
                        'inpa_fecha_inicio' => $fecha,
                    ]);
                }
            } else {
                DB::table('institucion_participacion')
                    ->where('inpa_id_institucion', $id)->whereNull('inpa_fecha_fin')
                    ->update(['inpa_fecha_fin' => $fecha]);
            }

            $idBitacora = $this->bitacora($actor, $activa ? 'Activacion' : 'Desactivacion', 'INSTITUCION_EDUCATIVA', $id);
            $this->detalle($idBitacora, $id, $activa ? 'Vuelve a participar desde' : 'Deja de participar el', null, $fecha);
        });
    }

    /**
     * Periodos de participación, del más reciente al más antiguo.
     *
     * @return Collection<int, object>
     */
    public function historialParticipacion(int $id): Collection
    {
        return DB::table('institucion_participacion')->where('inpa_id_institucion', $id)
            ->orderByDesc('inpa_fecha_inicio')->orderByDesc('inpa_id_participacion')
            ->get(['inpa_tipo as tipo', 'inpa_fecha_inicio as desde', 'inpa_fecha_fin as hasta']);
    }

    /**
     * Razones sociales que ha tenido, de la vigente a la más antigua.
     *
     * @return Collection<int, object>
     */
    public function historialNombres(int $id): Collection
    {
        return DB::table('institucion_nombre')->where('instn_id_institucion', $id)
            ->orderByDesc('instn_fecha_inicio')
            ->get(['instn_id_institucion_nombre as id', 'instn_nombre as nombre', 'instn_fecha_inicio as desde', 'instn_fecha_fin as hasta']);
    }

    /**
     * Quien es hoy el titular: la persona que ocupa el puesto marcado como
     * titular. Una persona oculta no se muestra (queda como sin titular).
     *
     * @return object{persona: int, nombre: string, cargo: string}|null
     */
    public function titularHoy(int $id): ?object
    {
        $hoy = now()->toDateString();
        $titular = DB::table('puesto as p')
            ->join('cargo as c', 'c.carg_id_cargo', '=', 'p.pues_id_cargo')
            ->join('designacion as d', 'd.desi_id_puesto', '=', 'p.pues_id_puesto')
            ->join('persona as per', 'per.pers_id_persona', '=', 'd.desi_id_persona')
            ->where('p.pues_id_institucion_educativa', $id)
            ->where('p.pues_titularidad', true)
            ->where('per.pers_oculta_admin', false)
            ->where('d.desi_fecha_inicio', '<=', $hoy)
            ->where(fn (Builder $q) => $q->whereNull('d.desi_fecha_fin')->orWhere('d.desi_fecha_fin', '>=', $hoy))
            ->orderByDesc('d.desi_fecha_inicio')
            ->first([
                'per.pers_id_persona as persona', 'per.pers_genero as genero', 'c.carg_nombre_m as cargo', 'c.carg_nombre_f as cargo_f',
                DB::raw("concat_ws(' ', per.pers_nombre, per.pers_primer_apellido, per.pers_segundo_apellido) as nombre"),
            ]);

        return $titular === null ? null : (object) [
            'persona' => (int) $titular->persona,
            'nombre' => $titular->nombre,
            'cargo' => $titular->genero === 'F' && filled($titular->cargo_f) ? $titular->cargo_f : $titular->cargo,
        ];
    }

    /**
     * Quienes ocupan u ocuparon un puesto de la institución: primero los de
     * hoy (el titular antes que nadie) y después los anteriores, del más
     * reciente al más antiguo. Una persona oculta se lista sin su nombre.
     *
     * @return Collection<int, object> {persona, nombre, oculta, cargo, titular, desde, hasta, vigente, por_iniciar}
     */
    public function personas(int $id): Collection
    {
        $hoy = now()->toDateString();

        return DB::table('designacion as d')
            ->join('puesto as p', 'p.pues_id_puesto', '=', 'd.desi_id_puesto')
            ->join('cargo as c', 'c.carg_id_cargo', '=', 'p.pues_id_cargo')
            ->join('persona as per', 'per.pers_id_persona', '=', 'd.desi_id_persona')
            ->where('p.pues_id_institucion_educativa', $id)
            ->get([
                'per.pers_id_persona as persona', 'per.pers_oculta_admin as oculta', 'per.pers_genero as genero',
                DB::raw("concat_ws(' ', per.pers_nombre, per.pers_primer_apellido, per.pers_segundo_apellido) as nombre"),
                'c.carg_nombre_m as cargo', 'c.carg_nombre_f as cargo_f', 'p.pues_titularidad as titular',
                'd.desi_fecha_inicio as desde', 'd.desi_fecha_fin as hasta', 'd.desi_id_designacion as id',
            ])
            ->map(function (object $d) use ($hoy): object {
                $d->cargo = $d->genero === 'F' && filled($d->cargo_f) ? $d->cargo_f : $d->cargo;
                $d->por_iniciar = $d->desde > $hoy;
                $d->vigente = ! $d->por_iniciar && ($d->hasta === null || $d->hasta >= $hoy);
                // Solo se dice "titular" de quien lo es hoy
                $d->titular = $d->vigente && (bool) $d->titular;

                return $d;
            })
            ->sort(fn (object $a, object $b) => [! $a->vigente && ! $a->por_iniciar, ! $a->titular, $b->desde, $b->id]
                <=> [! $b->vigente && ! $b->por_iniciar, ! $b->titular, $a->desde, $a->id])
            ->values();
    }

    /**
     * Facultades y campus de una universidad, o campus de una facultad.
     *
     * @return Collection<int, object>
     */
    public function sedes(int $id): Collection
    {
        return $this->consulta()->where('i.ined_id_institucion_padre', $id)
            ->orderByDesc('i.ined_activo')->orderBy('n.instn_nombre')->get();
    }

    /**
     * Fecha desde la que se puede registrar un cambio de razón social o de
     * participación: no antes de que empezara la vigente.
     *
     * @return array{razon_social: ?string, participacion: ?string}
     */
    public function iniciosVigentes(int $id): array
    {
        return [
            'razon_social' => DB::table('institucion_nombre')->where('instn_id_institucion', $id)->whereNull('instn_fecha_fin')->value('instn_fecha_inicio'),
            'participacion' => DB::table('institucion_participacion')->where('inpa_id_institucion', $id)->whereNull('inpa_fecha_fin')->value('inpa_fecha_inicio'),
        ];
    }

    /**
     * Participaciones a las que puede cambiar con historial: solo una
     * observadora puede pasar a afiliada. Una afiliada nunca vuelve a ser
     * observadora y una matriz no cambia.
     *
     * @return array<int, string>
     */
    public function participacionesPosibles(object $institucion): array
    {
        return $institucion->participacion === 'Observadora' ? ['Afiliada'] : [];
    }

    /**
     * Por qué no puede pasar a afiliada ahora, o null si sí puede.
     */
    public function motivoParaNoCambiarParticipacion(object $institucion): ?string
    {
        return match (true) {
            $this->participacionesPosibles($institucion) === [] => 'Solo una observadora puede pasar a afiliada.',
            ! $institucion->activa => 'Está desactivada. Actívala primero; después podrás hacerla afiliada.',
            default => null,
        };
    }

    /**
     * Qué impide cambiar el tipo (universidad, facultad o campus), o null.
     */
    public function motivoParaNoCambiarTipo(object $institucion): ?string
    {
        $sedes = $this->cuantasSedes((int) $institucion->id) > 0;

        return match (true) {
            $institucion->tipo === 'Universidad' && $sedes => 'Tiene facultades o campus, así que sigue siendo universidad.',
            $institucion->tipo === 'Facultad' && $sedes => 'Tiene campus, así que sigue siendo facultad.',
            default => null,
        };
    }

    /**
     * Cambio de razón social con historial: la vigente se cierra el día
     * anterior a la nueva fecha (sin traslape) y la nueva queda vigente.
     * Si la fecha es el mismo día en que empezó la vigente, solo se corrige.
     */
    public function cambiarRazonSocial(Usuario $actor, int $id, string $nombre, string $desde): void
    {
        DB::transaction(function () use ($actor, $id, $nombre, $desde): void {
            DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $id)->lockForUpdate()->first();
            $vigente = DB::table('institucion_nombre')->where('instn_id_institucion', $id)->whereNull('instn_fecha_fin')->lockForUpdate()->first();

            if ($vigente !== null && $vigente->instn_fecha_inicio === $desde) {
                DB::table('institucion_nombre')->where('instn_id_institucion_nombre', $vigente->instn_id_institucion_nombre)->update(['instn_nombre' => $nombre]);
            } else {
                if ($vigente !== null) {
                    DB::table('institucion_nombre')->where('instn_id_institucion_nombre', $vigente->instn_id_institucion_nombre)
                        ->update(['instn_fecha_fin' => $this->diaAnterior($desde)]);
                }

                DB::table('institucion_nombre')->insert([
                    'instn_id_institucion' => $id,
                    'instn_nombre' => $nombre,
                    'instn_fecha_inicio' => $desde,
                ]);
            }

            $idBitacora = $this->bitacora($actor, 'Modificacion', 'INSTITUCION_EDUCATIVA', $id);
            $this->detalle($idBitacora, $id, 'Razón social', $vigente?->instn_nombre, $nombre);
            $this->detalle($idBitacora, $id, 'Razón social vigente desde', $vigente?->instn_fecha_inicio, $desde);
        });
    }

    /**
     * Una razón social del historial con la anterior y la siguiente (por su
     * inicio). actual es null si ese periodo no es de la institución.
     *
     * @return array{anterior: ?object, actual: ?object, siguiente: ?object}
     */
    public function periodoDeRazonSocial(int $id, int $periodo): array
    {
        $periodos = DB::table('institucion_nombre')->where('instn_id_institucion', $id)
            ->orderBy('instn_fecha_inicio')
            ->get(['instn_id_institucion_nombre as id', 'instn_nombre as nombre', 'instn_fecha_inicio as desde', 'instn_fecha_fin as hasta'])
            ->values();
        $posicion = $periodos->search(fn (object $p) => (int) $p->id === $periodo);

        return $posicion === false
            ? ['anterior' => null, 'actual' => null, 'siguiente' => null]
            : ['anterior' => $periodos->get($posicion - 1), 'actual' => $periodos->get($posicion), 'siguiente' => $periodos->get($posicion + 1)];
    }

    /**
     * Corrige una razón social del historial (un error de captura): cómo está
     * escrita y sus fechas. Las vecinas se mueven para que no queden huecos
     * ni se encimen: la anterior termina el día antes del nuevo inicio, y la
     * siguiente empieza el día después del nuevo fin. Primero se recorta lo
     * que se encimaría y al final se alarga lo que quedaría con hueco.
     * Un solo movimiento en la bitácora, con motivo «Error de captura».
     * La validación (que ninguna se quede sin días) ya la hizo el request.
     */
    public function corregirRazonSocial(Usuario $actor, int $id, int $periodo, string $nombre, string $desde, ?string $hasta): void
    {
        DB::transaction(function () use ($actor, $id, $periodo, $nombre, $desde, $hasta): void {
            DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $id)->lockForUpdate()->first();
            ['anterior' => $anterior, 'actual' => $actual, 'siguiente' => $siguiente] = $this->periodoDeRazonSocial($id, $periodo);

            $finAnterior = $anterior ? $this->diaAnterior($desde) : null;
            $inicioSiguiente = $siguiente && $hasta !== null ? date('Y-m-d', strtotime($hasta.' +1 day')) : null;
            $mover = fn (object $p, array $cambios) => DB::table('institucion_nombre')->where('instn_id_institucion_nombre', $p->id)->update($cambios);

            // Lo que se recorta va primero, para que nunca se encimen dos periodos
            if ($anterior && $finAnterior < $anterior->hasta) {
                $mover($anterior, ['instn_fecha_fin' => $finAnterior]);
            }
            if ($siguiente && $inicioSiguiente > $siguiente->desde) {
                $mover($siguiente, ['instn_fecha_inicio' => $inicioSiguiente]);
            }
            $mover($actual, ['instn_nombre' => $nombre, 'instn_fecha_inicio' => $desde, 'instn_fecha_fin' => $hasta]);
            if ($anterior && $finAnterior > $anterior->hasta) {
                $mover($anterior, ['instn_fecha_fin' => $finAnterior]);
            }
            if ($siguiente && $inicioSiguiente !== null && $inicioSiguiente < $siguiente->desde) {
                $mover($siguiente, ['instn_fecha_inicio' => $inicioSiguiente]);
            }

            $idBitacora = $this->bitacora($actor, 'Modificacion', 'INSTITUCION_EDUCATIVA', $id, 'Error de captura');
            if ($nombre !== $actual->nombre) {
                $this->detalle($idBitacora, $id, 'Razón social corregida', $actual->nombre, $nombre);
            }
            $periodoTexto = fn (string $n, string $d, ?string $h) => $n.': '.date('d/m/Y', strtotime($d)).' – '.($h ? date('d/m/Y', strtotime($h)) : 'hoy');
            if ($desde !== $actual->desde || $hasta !== $actual->hasta) {
                $this->detalle($idBitacora, $id, 'Periodo de la razón social', $periodoTexto($actual->nombre, $actual->desde, $actual->hasta), $periodoTexto($nombre, $desde, $hasta));
            }
            if ($anterior && $finAnterior !== $anterior->hasta) {
                $this->detalle($idBitacora, $id, 'Periodo de la razón social anterior', $periodoTexto($anterior->nombre, $anterior->desde, $anterior->hasta), $periodoTexto($anterior->nombre, $anterior->desde, $finAnterior));
            }
            if ($siguiente && $inicioSiguiente !== null && $inicioSiguiente !== $siguiente->desde) {
                $this->detalle($idBitacora, $id, 'Periodo de la razón social siguiente', $periodoTexto($siguiente->nombre, $siguiente->desde, $siguiente->hasta), $periodoTexto($siguiente->nombre, $inicioSiguiente, $siguiente->hasta));
            }
        });
    }

    /**
     * Cambio de participación con historial (de observadora a afiliada): en
     * la misma transacción se actualiza la participación actual con su número
     * y se cierra el periodo anterior el día previo a la nueva fecha,
     * abriendo uno nuevo. Si la fecha es el mismo día en que empezó el
     * periodo actual, solo se corrige ese periodo.
     */
    public function cambiarParticipacion(Usuario $actor, int $id, string $participacion, ?string $numero, string $desde): void
    {
        DB::transaction(function () use ($actor, $id, $participacion, $numero, $desde): void {
            $actual = DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $id)->lockForUpdate()->first();
            $periodo = DB::table('institucion_participacion')->where('inpa_id_institucion', $id)->whereNull('inpa_fecha_fin')->lockForUpdate()->first();
            $numero = $participacion === 'Afiliada' ? ($numero ?? $this->asignarNumero($desde, (int) $actual->ined_id_zona_regional)) : null;

            DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $id)->update([
                'ined_participacion' => $participacion,
                'ined_num_afiliacion' => $numero,
            ]);

            if ($periodo !== null && $periodo->inpa_fecha_inicio === $desde) {
                DB::table('institucion_participacion')->where('inpa_id_participacion', $periodo->inpa_id_participacion)->update(['inpa_tipo' => $participacion]);
            } else {
                if ($periodo !== null) {
                    DB::table('institucion_participacion')->where('inpa_id_participacion', $periodo->inpa_id_participacion)
                        ->update(['inpa_fecha_fin' => $this->diaAnterior($desde)]);
                }

                DB::table('institucion_participacion')->insert([
                    'inpa_id_institucion' => $id,
                    'inpa_tipo' => $participacion,
                    'inpa_fecha_inicio' => $desde,
                ]);
            }

            $idBitacora = $this->bitacora($actor, 'Modificacion', 'INSTITUCION_EDUCATIVA', $id);
            $this->detalle($idBitacora, $id, 'Participación', $actual->ined_participacion, $participacion);
            $this->detalle($idBitacora, $id, 'Participa como tal desde', $periodo?->inpa_fecha_inicio, $desde);
            if ($actual->ined_num_afiliacion !== $numero) {
                $this->detalle($idBitacora, $id, 'Número de afiliación', $actual->ined_num_afiliacion, $numero);
            }
        });
    }

    /**
     * Inicio del número de afiliación: año (2 dígitos) y zona (2 dígitos).
     * Por ejemplo, 2026 y zona 7 → "2607". Null si la zona no existe o pasa de 99.
     */
    public function prefijoDeNumero(string $fecha, int $zona): ?string
    {
        $numeroZona = DB::table('zona_regional')->where('zore_id_zona_regional', $zona)->value('zore_numero');

        return $numeroZona === null || (int) $numeroZona > 99 ? null
            : substr($fecha, 2, 2).str_pad((string) $numeroZona, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Siguiente número de afiliación para ese año y zona: el consecutivo más
     * alto que ya existe, más uno (cada año y zona empieza en 001). Los huecos
     * no se rellenan. Null si no hay prefijo o ya se llegó a 999.
     */
    public function siguienteNumero(string $fecha, int $zona): ?string
    {
        $prefijo = $this->prefijoDeNumero($fecha, $zona);
        if ($prefijo === null) {
            return null;
        }

        $mayor = (int) DB::table('institucion_educativa')
            ->where('ined_num_afiliacion', 'like', $prefijo.'%')
            ->max(DB::raw('cast(substr(ined_num_afiliacion, 5, 3) as integer)'));

        return $mayor >= 999 ? null : $prefijo.str_pad((string) ($mayor + 1), 3, '0', STR_PAD_LEFT);
    }

    /**
     * Asigna el número dentro de la transacción. El candado por año y zona
     * hace que dos registros al mismo tiempo esperen su turno: nunca reciben
     * el mismo consecutivo.
     */
    private function asignarNumero(string $fecha, int $zona): string
    {
        $prefijo = $this->prefijoDeNumero($fecha, $zona);
        if ($prefijo !== null) {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['numero-afiliacion-'.$prefijo]);
        }

        return $this->siguienteNumero($fecha, $zona) ?? throw ValidationException::withMessages([
            'numero' => 'Ya no hay consecutivos para ese año y zona. Escribe el número.',
        ]);
    }

    private function diaAnterior(string $fecha): string
    {
        return date('Y-m-d', strtotime($fecha.' -1 day'));
    }

    /**
     * Fechas válidas para activar o desactivar: desactivar no antes del inicio
     * del periodo actual; activar no antes del último fin (el mismo día o el
     * siguiente reabre ese periodo).
     *
     * @return array{desde: ?string, ultimo_fin: ?string}
     */
    public function limitesDeFecha(int $id): array
    {
        return [
            'desde' => DB::table('institucion_participacion')->where('inpa_id_institucion', $id)->whereNull('inpa_fecha_fin')->value('inpa_fecha_inicio'),
            'ultimo_fin' => DB::table('institucion_participacion')->where('inpa_id_institucion', $id)->max('inpa_fecha_fin'),
        ];
    }

    /**
     * Por qué no se puede borrar, o null si sí se puede (sin personas, sedes ni puestos).
     */
    public function motivoParaNoBorrar(int $id): ?string
    {
        $partes = array_filter([
            $this->cantidad(DB::table('persona')->where('pers_id_institucion_educativa', $id)->count(), 'persona', 'personas'),
            $this->cantidad(DB::table('institucion_educativa')->where('ined_id_institucion_padre', $id)->count(), 'sede (facultad o campus)', 'sedes (facultades o campus)'),
            $this->cantidad(DB::table('puesto')->where('pues_id_institucion_educativa', $id)->count(), 'puesto', 'puestos'),
        ]);

        if ($partes === []) {
            return null;
        }

        $ultima = array_pop($partes);
        $lista = $partes === [] ? $ultima : implode(', ', $partes).' y '.$ultima;

        return "No se puede borrar porque tiene {$lista}. Si ya no participa, desactívala: conserva su historial.";
    }

    /**
     * Borra una institución capturada por error (sin personas, sedes ni
     * puestos), con su historial de nombres y de participación y su domicilio.
     * Queda en la bitácora con su motivo.
     */
    public function eliminar(Usuario $actor, int $id, string $motivo): bool
    {
        return DB::transaction(function () use ($actor, $id, $motivo): bool {
            $actual = DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $id)->lockForUpdate()->first();

            if ($actual === null || $this->motivoParaNoBorrar($id) !== null) {
                return false;
            }

            $idBitacora = $this->bitacora($actor, 'Eliminacion', 'INSTITUCION_EDUCATIVA', $id, $motivo);
            $this->detalle($idBitacora, $id, 'Razón social', $this->nombreDe($id), null);
            $this->detalle($idBitacora, $id, 'Participación', $actual->ined_participacion, null);
            if ($actual->ined_num_afiliacion !== null) {
                $this->detalle($idBitacora, $id, 'Número de afiliación', $actual->ined_num_afiliacion, null);
            }

            DB::table('institucion_nombre')->where('instn_id_institucion', $id)->delete();
            DB::table('institucion_participacion')->where('inpa_id_institucion', $id)->delete();
            DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $id)->delete();

            if ($actual->ined_id_domicilio !== null) {
                $this->domicilios->borrar($actual->ined_id_domicilio);
            }

            return true;
        });
    }

    private function cantidad(int $total, string $singular, string $plural): ?string
    {
        return match (true) {
            $total === 0 => null,
            $total === 1 => "1 {$singular}",
            default => "{$total} {$plural}",
        };
    }

    /**
     * Consulta base: institución con su razón social vigente, su tipo, a qué
     * pertenece (universidad_id y universidad: su padre, que puede ser una
     * universidad o, para un campus, una facultad; abuela: la universidad de
     * esa facultad), su ruta ("Universidad › Facultad"), su zona y su
     * localidad (municipio o alcaldía de su domicilio).
     */
    private function consulta(): Builder
    {
        return DB::table('institucion_educativa as i')
            ->join('tipo_institucion_educativa as t', 't.tiie_id_tipo_institucion', '=', 'i.ined_id_tipo_institucion')
            ->leftJoin('institucion_nombre as n', fn ($j) => $j->on('n.instn_id_institucion', '=', 'i.ined_id_institucion_educativa')->whereNull('n.instn_fecha_fin'))
            ->leftJoin('institucion_nombre as np', fn ($j) => $j->on('np.instn_id_institucion', '=', 'i.ined_id_institucion_padre')->whereNull('np.instn_fecha_fin'))
            ->leftJoin('institucion_educativa as ip', 'ip.ined_id_institucion_educativa', '=', 'i.ined_id_institucion_padre')
            ->leftJoin('tipo_institucion_educativa as tp', 'tp.tiie_id_tipo_institucion', '=', 'ip.ined_id_tipo_institucion')
            ->leftJoin('institucion_nombre as na', fn ($j) => $j->on('na.instn_id_institucion', '=', 'ip.ined_id_institucion_padre')->whereNull('na.instn_fecha_fin'))
            ->leftJoin('zona_regional as z', 'z.zore_id_zona_regional', '=', 'i.ined_id_zona_regional')
            // Dónde está (municipio o alcaldía de su domicilio): identifica a cada campus
            ->leftJoin('domicilio as dl', 'dl.domi_id_domicilio', '=', 'i.ined_id_domicilio')
            ->leftJoin('colonia as cl', 'cl.colo_id_colonia', '=', 'dl.domi_id_colonia')
            ->leftJoin('alcaldia_municipio as ml', 'ml.almu_id_alcaldia_municipio', '=', 'cl.colo_id_alcaldia_municipio')
            ->select([
                'i.ined_id_institucion_educativa as id',
                'n.instn_nombre as nombre',
                't.tiie_nombre as tipo',
                'i.ined_id_institucion_padre as universidad_id',
                'np.instn_nombre as universidad',
                'tp.tiie_nombre as padre_tipo',
                'ip.ined_id_institucion_padre as abuela_id',
                'na.instn_nombre as abuela',
                DB::raw("concat_ws(' › ', na.instn_nombre, np.instn_nombre) as ruta"),
                'i.ined_participacion as participacion',
                'i.ined_num_afiliacion as numero',
                'i.ined_sector as sector',
                'i.ined_sitio_web as sitio_web',
                'i.ined_id_domicilio as domicilio_id',
                'i.ined_id_zona_regional as zona_id',
                'z.zore_numero as zona_numero',
                'z.zore_nombre as zona_nombre',
                'i.ined_activo as activa',
                'ml.almu_nombre as localidad',
                // Como se muestra el tipo: un campus dice dónde está ("Campus: Xalapa")
                DB::raw("case when t.tiie_nombre = 'Campus' and ml.almu_nombre is not null then 'Campus: ' || ml.almu_nombre else t.tiie_nombre end as tipo_visible"),
            ]);
    }

    private function idTipo(string $tipo): int
    {
        return (int) DB::table('tipo_institucion_educativa')->where('tiie_nombre', $tipo)->value('tiie_id_tipo_institucion');
    }

    private function nombreDe(?int $institucion): ?string
    {
        return $institucion === null ? null
            : DB::table('institucion_nombre')->where('instn_id_institucion', $institucion)->whereNull('instn_fecha_fin')->value('instn_nombre');
    }

    private function zonaDe(?int $zona): ?string
    {
        if ($zona === null) {
            return null;
        }

        $z = DB::table('zona_regional')->where('zore_id_zona_regional', $zona)->first();

        return $z ? "Zona {$z->zore_numero} · {$z->zore_nombre}" : null;
    }
}
