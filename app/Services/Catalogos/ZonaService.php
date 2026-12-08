<?php

namespace App\Services\Catalogos;

use App\Models\EntidadFederativa;
use App\Models\Usuario;
use App\Models\ZonaRegional;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Zonas regionales y la zona de cada entidad federativa.
 *
 * El esquema no tiene funciones SQL para las zonas, así que aquí se hacen los
 * cambios y, en la misma transacción, se registra la bitácora con
 * bitacora_registrar y bitacora_detalle_registrar.
 *
 * - Cada entidad siempre pertenece a una zona: se mueve de una zona a otra,
 *   nunca se queda sin zona.
 * - Una zona solo se borra si no tiene entidades, instituciones ni puestos, y
 *   con un motivo (la bitácora lo exige para las eliminaciones).
 */
class ZonaService
{
    use BitacoraCatalogo;

    /**
     * Zonas con cuántas entidades, instituciones y puestos tiene cada una.
     *
     * @return Collection<int, object>
     */
    public function listado(): Collection
    {
        return DB::table('zona_regional as z')
            ->select('z.zore_id_zona_regional', 'z.zore_numero', 'z.zore_nombre')
            ->selectSub(fn ($q) => $q->from('entidad_federativa')->whereColumn('enfe_id_zona_regional', 'z.zore_id_zona_regional')->selectRaw('count(*)'), 'entidades')
            ->selectSub(fn ($q) => $q->from('institucion_educativa')->whereColumn('ined_id_zona_regional', 'z.zore_id_zona_regional')->selectRaw('count(*)'), 'instituciones')
            ->selectSub(fn ($q) => $q->from('puesto')->whereColumn('pues_id_zona_regional', 'z.zore_id_zona_regional')->selectRaw('count(*)'), 'puestos')
            ->orderBy('z.zore_numero')
            ->get()
            ->each(function (object $zona): void {
                $zona->motivo_para_no_borrar = $this->explicar((int) $zona->entidades, (int) $zona->instituciones, (int) $zona->puestos);
            });
    }

    /**
     * Instituciones de la zona con su razón social vigente.
     *
     * @return Collection<int, object>
     */
    public function instituciones(ZonaRegional $zona): Collection
    {
        return DB::table('institucion_educativa as i')
            ->leftJoin('institucion_nombre as n', function ($join) {
                $join->on('n.instn_id_institucion', '=', 'i.ined_id_institucion_educativa')->whereNull('n.instn_fecha_fin');
            })
            ->where('i.ined_id_zona_regional', $zona->zore_id_zona_regional)
            ->orderBy('n.instn_nombre')
            ->get(['i.ined_id_institucion_educativa as id', 'n.instn_nombre as nombre', 'i.ined_participacion as participacion', 'i.ined_activo as activa']);
    }

    /**
     * Números del 1 al 7 que todavía no usa ninguna zona.
     *
     * @return array<int, int>
     */
    public function numerosLibres(): array
    {
        $usados = DB::table('zona_regional')->pluck('zore_numero')->map(fn ($n) => (int) $n)->all();

        return array_values(array_diff(range(1, 7), $usados));
    }

    /**
     * Por qué no se puede borrar la zona, o null si sí se puede.
     */
    public function motivoParaNoBorrar(ZonaRegional $zona): ?string
    {
        $id = $zona->zore_id_zona_regional;

        return $this->explicar(
            DB::table('entidad_federativa')->where('enfe_id_zona_regional', $id)->count(),
            DB::table('institucion_educativa')->where('ined_id_zona_regional', $id)->count(),
            DB::table('puesto')->where('pues_id_zona_regional', $id)->count(),
        );
    }

    /**
     * "No se puede borrar porque tiene 5 entidades federativas y 2 instituciones. …"
     */
    private function explicar(int $entidades, int $instituciones, int $puestos): ?string
    {
        $partes = array_filter([
            $this->cantidad($entidades, 'entidad federativa', 'entidades federativas'),
            $this->cantidad($instituciones, 'institución', 'instituciones'),
            $this->cantidad($puestos, 'puesto', 'puestos'),
        ]);

        if ($partes === []) {
            return null;
        }

        $sugerencia = $entidades > 0 ? ' Para borrarla, primero pasa sus entidades a otra zona.' : '';

        return 'No se puede borrar porque tiene '.$this->unir($partes).'.'.$sugerencia;
    }

    /**
     * @param  array<int, int>  $entidades  entidades que pasan a esta zona
     */
    public function registrar(Usuario $actor, int $numero, string $nombre, array $entidades): ZonaRegional
    {
        return DB::transaction(function () use ($actor, $numero, $nombre, $entidades): ZonaRegional {
            $id = (int) DB::table('zona_regional')->insertGetId([
                'zore_numero' => $numero,
                'zore_nombre' => $nombre,
            ], 'zore_id_zona_regional');

            $this->bitacora($actor, 'Registro', 'ZONA_REGIONAL', $id);

            $zona = ZonaRegional::findOrFail($id);
            $this->moverEntidades($actor, $zona, $entidades);

            return $zona;
        });
    }

    /**
     * @param  array<int, int>  $entidades  entidades que pasan a esta zona
     * @return array<int, string> cada entidad movida, con la zona de la que salió
     */
    public function actualizar(Usuario $actor, ZonaRegional $zona, int $numero, string $nombre, array $entidades): array
    {
        return DB::transaction(function () use ($actor, $zona, $numero, $nombre, $entidades): array {
            $actual = DB::table('zona_regional')
                ->where('zore_id_zona_regional', $zona->zore_id_zona_regional)
                ->lockForUpdate()
                ->first();

            $cambios = array_filter([
                'Número' => (int) $actual->zore_numero !== $numero ? [(string) $actual->zore_numero, (string) $numero] : null,
                'Nombre de la zona' => $actual->zore_nombre !== $nombre ? [$actual->zore_nombre, $nombre] : null,
            ]);

            if ($cambios !== []) {
                DB::table('zona_regional')
                    ->where('zore_id_zona_regional', $zona->zore_id_zona_regional)
                    ->update(['zore_numero' => $numero, 'zore_nombre' => $nombre]);

                $idBitacora = $this->bitacora($actor, 'Modificacion', 'ZONA_REGIONAL', $zona->zore_id_zona_regional);

                foreach ($cambios as $campo => [$anterior, $nuevo]) {
                    $this->detalle($idBitacora, $zona->zore_id_zona_regional, $campo, $anterior, $nuevo);
                }
            }

            return $this->moverEntidades($actor, $zona->refresh(), $entidades);
        });
    }

    public function eliminar(Usuario $actor, ZonaRegional $zona, string $motivo): bool
    {
        return DB::transaction(function () use ($actor, $zona, $motivo): bool {
            DB::table('zona_regional')
                ->where('zore_id_zona_regional', $zona->zore_id_zona_regional)
                ->lockForUpdate()
                ->first();

            if ($this->motivoParaNoBorrar($zona) !== null) {
                return false;
            }

            $idBitacora = $this->bitacora($actor, 'Eliminacion', 'ZONA_REGIONAL', $zona->zore_id_zona_regional, $motivo);
            $this->detalle($idBitacora, $zona->zore_id_zona_regional, 'Número', (string) $zona->zore_numero, null);
            $this->detalle($idBitacora, $zona->zore_id_zona_regional, 'Nombre de la zona', $zona->zore_nombre, null);

            DB::table('zona_regional')->where('zore_id_zona_regional', $zona->zore_id_zona_regional)->delete();

            return true;
        });
    }

    /**
     * Pasa a la zona las entidades indicadas que hoy están en otra.
     * Cada entidad movida queda en la bitácora con su zona anterior y la nueva.
     *
     * @param  array<int, int>  $entidades
     * @return array<int, string> "Sonora (antes en la Zona 2 · Norte)"
     */
    private function moverEntidades(Usuario $actor, ZonaRegional $zona, array $entidades): array
    {
        $movidas = [];

        $porMover = EntidadFederativa::query()
            ->with('zona')
            ->whereIn('enfe_id_entidad_federativa', $entidades)
            ->where('enfe_id_zona_regional', '!=', $zona->zore_id_zona_regional)
            ->lockForUpdate()
            ->get();

        foreach ($porMover as $entidad) {
            $anterior = $entidad->zona?->etiqueta();

            DB::table('entidad_federativa')
                ->where('enfe_id_entidad_federativa', $entidad->enfe_id_entidad_federativa)
                ->update(['enfe_id_zona_regional' => $zona->zore_id_zona_regional]);

            $idBitacora = $this->bitacora($actor, 'Modificacion', 'ENTIDAD_FEDERATIVA', $entidad->enfe_id_entidad_federativa);
            $this->detalle($idBitacora, $entidad->enfe_id_entidad_federativa, 'Zona regional', $anterior, $zona->etiqueta());

            // Sus instituciones pasan con ella a la nueva zona; su número de afiliación no cambia
            $instituciones = $this->institucionesDe($entidad->enfe_id_entidad_federativa, $zona->zore_id_zona_regional);
            foreach ($instituciones as $institucion) {
                DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $institucion->id)
                    ->update(['ined_id_zona_regional' => $zona->zore_id_zona_regional]);
                $idInstitucion = $this->bitacora($actor, 'Modificacion', 'INSTITUCION_EDUCATIVA', $institucion->id);
                $this->detalle($idInstitucion, $institucion->id, 'Zona regional', $institucion->zona, $zona->etiqueta());
            }
            if ($instituciones->isNotEmpty()) {
                $this->detalle($idBitacora, $entidad->enfe_id_entidad_federativa, 'Instituciones que cambiaron de zona', null, (string) $instituciones->count());
            }

            $movidas[] = "{$entidad->nombre_en_zona} (antes en la {$anterior}".($instituciones->isEmpty() ? '' : ', con '.$this->cantidad($instituciones->count(), 'institución', 'instituciones')).')';
        }

        return $movidas;
    }

    /**
     * Instituciones con domicilio en la entidad que todavía no están en la zona.
     *
     * @return Collection<int, object{id: int, zona: ?string}>
     */
    private function institucionesDe(int $entidad, int $zona): Collection
    {
        return DB::table('institucion_educativa as i')
            ->join('domicilio as d', 'd.domi_id_domicilio', '=', 'i.ined_id_domicilio')
            ->join('colonia as c', 'c.colo_id_colonia', '=', 'd.domi_id_colonia')
            ->join('alcaldia_municipio as m', 'm.almu_id_alcaldia_municipio', '=', 'c.colo_id_alcaldia_municipio')
            ->leftJoin('zona_regional as z', 'z.zore_id_zona_regional', '=', 'i.ined_id_zona_regional')
            ->where('m.almu_id_entidad_federativa', $entidad)
            ->where(fn ($q) => $q->whereNull('i.ined_id_zona_regional')->orWhere('i.ined_id_zona_regional', '!=', $zona))
            ->lock('for update of i')
            ->get(['i.ined_id_institucion_educativa as id', DB::raw("case when z.zore_id_zona_regional is null then null else concat('Zona ', z.zore_numero, ' · ', z.zore_nombre) end as zona")])
            ->map(fn (object $i) => (object) ['id' => (int) $i->id, 'zona' => $i->zona]);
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
     * @param  array<int, string>  $partes
     */
    private function unir(array $partes): string
    {
        $ultima = array_pop($partes);

        return $partes === [] ? $ultima : implode(', ', $partes).' y '.$ultima;
    }
}
