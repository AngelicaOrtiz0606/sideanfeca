<?php

namespace App\Services\Instituciones;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Descarga de instituciones en CSV: las de la lista con sus filtros (todas,
 * no solo la página que se ve, y también las desactivadas si no se filtran),
 * con los campos que se elijan.
 *
 * Del titular solo salen sus contactos visibles, como en los directorios; una
 * persona oculta no se muestra.
 */
class ExportacionInstituciones
{
    /**
     * Campos que se pueden descargar, por grupo: clave => [encabezado, grupo].
     * Los marcados en PREDETERMINADOS vienen elegidos al abrir la ventana.
     */
    public const CAMPOS = [
        'numero' => ['No. de afiliación', 'Identificación'],
        'razon_social' => ['Razón social', 'Identificación'],
        'tipo' => ['Tipo', 'Identificación'],
        'pertenece' => ['Pertenece a', 'Identificación'],
        'participacion' => ['Participación', 'Identificación'],
        'sector' => ['Sector', 'Identificación'],
        'sitio_web' => ['Sitio web', 'Identificación'],
        'estado' => ['Estado', 'Participación'],
        'participa_desde' => ['Participa desde', 'Participación'],
        'dejo_el' => ['Dejó de participar el', 'Participación'],
        'historial_participacion' => ['Historial de participación', 'Participación'],
        'razones_anteriores' => ['Razones sociales anteriores', 'Participación'],
        'zona' => ['Zona regional', 'Ubicación'],
        'entidad' => ['Entidad', 'Ubicación'],
        'municipio' => ['Municipio o alcaldía', 'Ubicación'],
        'colonia' => ['Colonia', 'Ubicación'],
        'codigo_postal' => ['Código postal', 'Ubicación'],
        'calle' => ['Calle y números', 'Ubicación'],
        'titular' => ['Titular', 'Titular'],
        'cargo_titular' => ['Cargo del titular', 'Titular'],
        'telefonos' => ['Teléfonos del titular', 'Titular'],
        'celulares' => ['Celulares del titular', 'Titular'],
        'correos' => ['Correos del titular', 'Titular'],
        'sedes' => ['Facultades o campus', 'Otros'],
        'personas' => ['Personas con un puesto hoy', 'Otros'],
    ];

    public const PREDETERMINADOS = ['numero', 'razon_social', 'tipo', 'pertenece', 'participacion', 'estado', 'zona', 'entidad', 'titular', 'correos'];

    public function __construct(private readonly InstitucionService $instituciones) {}

    /**
     * Encabezados de los campos elegidos, en el orden de CAMPOS.
     *
     * @param  array<int, string>  $campos
     * @return array<int, string>
     */
    public function encabezados(array $campos): array
    {
        return array_values(array_map(fn (array $c) => $c[0], array_intersect_key(self::CAMPOS, array_flip($campos))));
    }

    /**
     * Un renglón por institución con los campos elegidos (en el orden de CAMPOS).
     *
     * @param  array<string, mixed>  $filtros  los de la lista
     * @param  array<int, string>  $campos
     * @return iterable<int, array<int, ?string>>
     */
    public function renglones(array $filtros, array $campos): iterable
    {
        $campos = array_keys(array_intersect_key(self::CAMPOS, array_flip($campos)));
        $hoy = now()->toDateString();

        $consulta = $this->instituciones->filtrada($filtros)
            ->leftJoin('domicilio as d', 'd.domi_id_domicilio', '=', 'i.ined_id_domicilio')
            ->leftJoin('colonia as col', 'col.colo_id_colonia', '=', 'd.domi_id_colonia')
            ->leftJoin('alcaldia_municipio as m', 'm.almu_id_alcaldia_municipio', '=', 'col.colo_id_alcaldia_municipio')
            ->leftJoin('entidad_federativa as e', 'e.enfe_id_entidad_federativa', '=', 'm.almu_id_entidad_federativa')
            ->addSelect([
                'col.colo_nombre as colonia', 'col.colo_codigo_postal as codigo_postal', 'm.almu_nombre as municipio', 'e.enfe_nombre as entidad',
                'd.domi_calle as calle', 'd.domi_num_ext as num_ext', 'd.domi_num_int as num_int',
            ]);

        // De a 200, para no cargar cientos de instituciones a la vez
        foreach ($this->porLotes($consulta) as $lote) {
            $ids = $lote->pluck('id')->map(fn ($id) => (int) $id)->all();
            $periodos = DB::table('institucion_participacion')->whereIn('inpa_id_institucion', $ids)
                ->orderBy('inpa_fecha_inicio')->get()->groupBy('inpa_id_institucion');
            $nombres = DB::table('institucion_nombre')->whereIn('instn_id_institucion', $ids)->whereNotNull('instn_fecha_fin')
                ->orderBy('instn_fecha_inicio')->get()->groupBy('instn_id_institucion');
            $sedes = DB::table('institucion_educativa')->whereIn('ined_id_institucion_padre', $ids)
                ->groupBy('ined_id_institucion_padre')->selectRaw('ined_id_institucion_padre as id, count(*) as total')->pluck('total', 'id');
            $personas = DB::table('designacion as de')->join('puesto as p', 'p.pues_id_puesto', '=', 'de.desi_id_puesto')
                ->whereIn('p.pues_id_institucion_educativa', $ids)
                ->where('de.desi_fecha_inicio', '<=', $hoy)
                ->where(fn (Builder $q) => $q->whereNull('de.desi_fecha_fin')->orWhere('de.desi_fecha_fin', '>=', $hoy))
                ->groupBy('p.pues_id_institucion_educativa')
                ->selectRaw('p.pues_id_institucion_educativa as id, count(distinct de.desi_id_persona) as total')->pluck('total', 'id');

            foreach ($lote as $i) {
                $id = (int) $i->id;
                $titular = in_array('titular', $campos, true) || in_array('cargo_titular', $campos, true)
                    || array_intersect(['telefonos', 'celulares', 'correos'], $campos) !== [] ? $this->instituciones->titularHoy($id) : null;
                $contactos = $titular ? $this->contactosVisibles($titular->persona) : collect();
                $suyos = $periodos->get($id, collect());
                $vigente = $suyos->firstWhere('inpa_fecha_fin', null);

                $valores = [
                    'numero' => $i->numero,
                    'razon_social' => $i->nombre,
                    'tipo' => $i->tipo,
                    'pertenece' => $i->ruta ?: null,
                    'participacion' => $i->participacion,
                    'sector' => InstitucionService::SECTORES[$i->sector] ?? $i->sector,
                    'sitio_web' => $i->sitio_web,
                    'estado' => $i->activa ? 'Activa' : 'Desactivada',
                    'participa_desde' => $this->fecha($vigente?->inpa_fecha_inicio),
                    'dejo_el' => $i->activa ? null : $this->fecha($suyos->max('inpa_fecha_fin')),
                    'historial_participacion' => $suyos->map(fn (object $p) => $p->inpa_tipo.' '.$this->fecha($p->inpa_fecha_inicio).' – '.($p->inpa_fecha_fin ? $this->fecha($p->inpa_fecha_fin) : 'hoy'))->implode('; '),
                    'razones_anteriores' => $nombres->get($id, collect())->map(fn (object $n) => $n->instn_nombre.' ('.$this->fecha($n->instn_fecha_inicio).' – '.$this->fecha($n->instn_fecha_fin).')')->implode('; '),
                    'zona' => $i->zona_numero ? "Zona {$i->zona_numero} · {$i->zona_nombre}" : null,
                    'entidad' => $i->entidad,
                    'municipio' => $i->municipio,
                    'colonia' => $i->colonia,
                    'codigo_postal' => $i->codigo_postal,
                    'calle' => $i->calle ? trim("{$i->calle} {$i->num_ext}".($i->num_int ? " int. {$i->num_int}" : '')) : null,
                    'titular' => $titular?->nombre,
                    'cargo_titular' => $titular?->cargo,
                    'telefonos' => $contactos->whereNotIn('tipo', ['Correo', 'Celular'])->pluck('texto')->implode('; '),
                    'celulares' => $contactos->where('tipo', 'Celular')->pluck('texto')->implode('; '),
                    'correos' => $contactos->where('tipo', 'Correo')->pluck('texto')->implode('; '),
                    'sedes' => (string) ($sedes[$id] ?? 0),
                    'personas' => (string) ($personas[$id] ?? 0),
                ];

                yield array_map(fn (string $campo) => $valores[$campo] === '' ? null : $valores[$campo], $campos);
            }
        }
    }

    /**
     * @return iterable<int, Collection<int, object>>
     */
    private function porLotes(Builder $consulta): iterable
    {
        $pagina = 1;
        do {
            $lote = (clone $consulta)->forPage($pagina++, 200)->get();
            if ($lote->isNotEmpty()) {
                yield $lote;
            }
        } while ($lote->count() === 200);
    }

    /**
     * @return Collection<int, object{tipo: string, texto: string}>
     */
    private function contactosVisibles(int $persona): Collection
    {
        return DB::table('contacto as c')
            ->join('tipo_contacto as t', 't.tico_id_tipo_contacto', '=', 'c.cont_id_tipo_contacto')
            ->where('c.cont_id_persona', $persona)->where('c.cont_visible', true)
            ->orderBy('c.cont_id_contacto')
            ->get(['t.tico_nombre as tipo', 'c.cont_valor as valor', 'c.cont_lada as lada', 'c.cont_extension as extension'])
            ->map(fn (object $c) => (object) [
                'tipo' => $c->tipo,
                'texto' => trim(($c->lada ? "({$c->lada}) " : '').$c->valor.($c->extension ? " ext. {$c->extension}" : '')),
            ]);
    }

    private function fecha(?string $dia): ?string
    {
        return $dia === null ? null : date('d/m/Y', strtotime($dia));
    }
}
