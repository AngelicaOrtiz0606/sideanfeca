<?php

namespace App\Services\Designaciones;

use App\Models\Usuario;
use App\Services\Catalogos\BitacoraCatalogo;
use App\Services\Personas\PersonaService;
use App\Services\Puestos\PuestoService;
use App\Support\FuncionSql;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Designaciones: una persona ocupando un puesto (un cargo en su ámbito)
 * desde una fecha, y hasta una fecha cuando deja el puesto.
 *
 * - Designar: busca el puesto con el cargo y su ámbito, o lo crea si no
 *   existe, y registra la designación. Lo que se hizo va como detalles del
 *   movimiento de bitácora que pide quien llama (una sola línea por acción).
 * - Terminar (la persona deja el puesto): desactivar_designacion de la base.
 * - Borrar una designación capturada por error: eliminar_designacion_erronea.
 * - Titular de la institución: al designar en un puesto institucional se
 *   puede marcar como titular (el que sale en el directorio de Instituciones).
 *   Si el titular era otro puesto, ese deja de serlo; si era el mismo puesto
 *   y alguien lo ocupaba, su designación termina el día anterior.
 * - Corregir las fechas (un error de captura): se guardan aquí, con su
 *   línea en la bitácora; puede recortar a quien estuvo justo antes o
 *   después en el mismo puesto.
 * Las dos funciones revisan el privilegio gestionar_designaciones y
 * escriben su propia bitácora.
 */
class DesignacionService
{
    use BitacoraCatalogo;

    public const MOTIVOS_PARA_BORRAR = ['Error de captura', 'Duplicado'];

    public function __construct(private readonly PuestoService $puestos) {}

    /**
     * Registra las designaciones de una persona. Cada una queda como detalle
     * del movimiento $idBitacora ("Designación: Presidenta · Nacional, desde
     * 20/11/2026"), y cada puesto creado como "Puesto creado".
     *
     * @param  array<int, array{cargo: int, zona: ?int, coordinacion: ?int, institucion: ?int, organizacion?: ?int, fecha_inicio: string, fecha_fin?: ?string, titular?: bool}>  $designaciones
     */
    public function designar(int $persona, string $genero, array $designaciones, int $idBitacora, ?Usuario $actor = null): void
    {
        $servicio = app(PersonaService::class);

        foreach ($designaciones as $designacion) {
            $creado = false;
            $puesto = $servicio->puestoDe($designacion['cargo'], $designacion['zona'], $designacion['coordinacion'], $designacion['institucion'], $designacion['organizacion'] ?? null);
            if ($puesto === null) {
                $puesto = (int) DB::table('puesto')->insertGetId([
                    'pues_id_cargo' => $designacion['cargo'],
                    'pues_id_zona_regional' => $designacion['zona'],
                    'pues_id_coordinacion_nacional' => $designacion['coordinacion'],
                    'pues_id_institucion_educativa' => $designacion['institucion'],
                    'pues_titularidad' => false,
                    'pues_activo' => true,
                ], 'pues_id_puesto');
                $creado = true;
            }

            if (($designacion['titular'] ?? false) && $designacion['institucion'] !== null) {
                $this->hacerTitular($actor, $puesto, $persona, $designacion['institucion'], $designacion['fecha_inicio'], $idBitacora);
            }

            // Reemplaza a quien ocupaba el puesto: su designación termina el día anterior
            if (! $creado && ($designacion['reemplazar_ocupante'] ?? false)) {
                $ocupante = $this->ocupanteEn($puesto, $designacion['fecha_inicio']);
                if ($ocupante !== null && $ocupante->persona !== $persona
                    && ($actor === null || ($error = $this->terminar($actor, $ocupante->designacion, $designacion['fecha_inicio'])) !== null)) {
                    throw ValidationException::withMessages(['designaciones' => $error ?? 'No se pudo terminar la designación de quien ocupaba el puesto.']);
                }
            }

            $id = (int) DB::table('designacion')->insertGetId([
                'desi_id_puesto' => $puesto,
                'desi_id_persona' => $persona,
                'desi_fecha_inicio' => $designacion['fecha_inicio'],
                'desi_fecha_fin' => $designacion['fecha_fin'] ?? null,
            ], 'desi_id_designacion');

            $datosPuesto = $this->puestos->buscar($puesto);
            $this->detalle($idBitacora, $id, 'Designación',
                null, $this->puestos->nombre($datosPuesto, $genero).', desde '.Carbon::parse($designacion['fecha_inicio'])->format('d/m/Y')
                    .(($designacion['fecha_fin'] ?? null) ? ' hasta '.Carbon::parse($designacion['fecha_fin'])->format('d/m/Y') : ''));
            if ($creado) {
                $this->detalle($idBitacora, $puesto, 'Puesto creado', null, $this->puestos->nombre($datosPuesto));
            }
        }
    }

    /**
     * Agrega designaciones a una persona ya registrada: una sola línea en la
     * bitácora ("modificó las designaciones de la persona …") con cada una.
     *
     * @param  array<int, array{cargo: int, zona: ?int, coordinacion: ?int, institucion: ?int, organizacion?: ?int, fecha_inicio: string, fecha_fin?: ?string}>  $designaciones
     */
    public function agregar(Usuario $actor, int $persona, string $genero, array $designaciones): void
    {
        DB::transaction(function () use ($actor, $persona, $genero, $designaciones): void {
            $idBitacora = $this->bitacora($actor, 'Modificacion', 'PERSONA', $persona);
            $this->designar($persona, $genero, $designaciones, $idBitacora, $actor);
        });
    }

    /**
     * La persona deja el puesto: $fecha es el primer día sin el puesto (la
     * base guarda el día anterior como último día). Devuelve el error de la
     * base en palabras, o null si se registró.
     */
    /**
     * El titular de una institución en esa fecha: su puesto titular y, si
     * alguien lo ocupa, quién y desde cuándo. Null si no tiene puesto titular.
     */
    public function titularDe(int $institucion, ?string $fecha = null): ?object
    {
        $fecha ??= now()->toDateString();
        $puesto = DB::table('puesto as p')->join('cargo as c', 'c.carg_id_cargo', '=', 'p.pues_id_cargo')
            ->where('p.pues_id_institucion_educativa', $institucion)->where('p.pues_titularidad', true)
            ->first(['p.pues_id_puesto as id', 'p.pues_id_cargo as cargo_id', 'c.carg_nombre_m as cargo', 'c.carg_nombre_f as cargo_f']);
        if ($puesto === null) {
            return null;
        }

        $ocupante = DB::table('designacion as d')->join('persona as per', 'per.pers_id_persona', '=', 'd.desi_id_persona')
            ->where('d.desi_id_puesto', $puesto->id)
            ->where('d.desi_fecha_inicio', '<=', $fecha)
            ->where(fn ($q) => $q->whereNull('d.desi_fecha_fin')->orWhere('d.desi_fecha_fin', '>=', $fecha))
            ->first(['d.desi_id_designacion as designacion', 'd.desi_id_persona as persona', 'd.desi_fecha_inicio as desde', 'per.pers_genero as genero',
                DB::raw("concat_ws(' ', per.pers_nombre, per.pers_primer_apellido, per.pers_segundo_apellido) as nombre")]);

        return (object) [
            'puesto' => (int) $puesto->id,
            'cargo_id' => (int) $puesto->cargo_id,
            'cargo' => $ocupante?->genero === 'F' && filled($puesto->cargo_f) ? $puesto->cargo_f : $puesto->cargo,
            'designacion' => $ocupante ? (int) $ocupante->designacion : null,
            'persona' => $ocupante ? (int) $ocupante->persona : null,
            'ocupante' => $ocupante?->nombre,
            'desde' => $ocupante?->desde,
        ];
    }

    /**
     * Deja $puesto como titular de la institución desde $desde: si el titular
     * era otro puesto, ese deja de serlo (quien lo ocupa conserva su cargo);
     * si era este mismo y lo ocupaba otra persona, su designación termina el
     * día anterior. Queda como detalle del movimiento $idBitacora.
     */
    private function hacerTitular(?Usuario $actor, int $puesto, int $persona, int $institucion, string $desde, int $idBitacora): void
    {
        $actual = $this->titularDe($institucion, $desde);

        if ($actual !== null && $actual->puesto === $puesto) {
            if ($actual->designacion !== null && $actual->persona !== $persona) {
                if ($actor === null || ($error = $this->terminar($actor, $actual->designacion, $desde)) !== null) {
                    throw ValidationException::withMessages(['designaciones' => 'No se pudo terminar la designación del titular anterior: '.($error ?? 'falta quién lo hace').'.']);
                }
                // desactivar_designacion deja su propia línea en la bitácora (sin nombres en los detalles)
            }

            return;
        }

        if ($actual !== null) {
            DB::table('puesto')->where('pues_id_puesto', $actual->puesto)->update(['pues_titularidad' => false]);
        }
        DB::table('puesto')->where('pues_id_puesto', $puesto)->update(['pues_titularidad' => true]);
        $this->detalle($idBitacora, $puesto, 'Titular de la institución', $actual?->cargo,
            DB::table('puesto as p')->join('cargo as c', 'c.carg_id_cargo', '=', 'p.pues_id_cargo')->where('p.pues_id_puesto', $puesto)->value('c.carg_nombre_m'));
    }

    /**
     * Quien ocupa el puesto en esa fecha: {designacion, persona, nombre ("otra
     * persona" si está oculta), desde}, o null si está vacante.
     */
    public function ocupanteEn(int $puesto, string $fecha): ?object
    {
        $ocupante = DB::table('designacion as d')->join('persona as per', 'per.pers_id_persona', '=', 'd.desi_id_persona')
            ->where('d.desi_id_puesto', $puesto)
            ->where('d.desi_fecha_inicio', '<=', $fecha)
            ->where(fn ($q) => $q->whereNull('d.desi_fecha_fin')->orWhere('d.desi_fecha_fin', '>=', $fecha))
            ->orderByDesc('d.desi_fecha_inicio')
            ->first(['d.desi_id_designacion as designacion', 'd.desi_id_persona as persona', 'd.desi_fecha_inicio as desde', 'per.pers_oculta_admin as oculta',
                DB::raw("concat_ws(' ', per.pers_nombre, per.pers_primer_apellido, per.pers_segundo_apellido) as nombre")]);

        return $ocupante === null ? null : (object) [
            'designacion' => (int) $ocupante->designacion,
            'persona' => (int) $ocupante->persona,
            'nombre' => $ocupante->oculta ? 'otra persona' : $ocupante->nombre,
            'desde' => $ocupante->desde,
        ];
    }

    public function terminar(Usuario $actor, int $designacion, string $fecha): ?string
    {
        return FuncionSql::llamar('desactivar_designacion', [$actor->usua_id_usuario, $designacion, $fecha])[1];
    }

    /**
     * Corrige las fechas de una designación (un error de captura): inicio y,
     * si ya terminó, su último día ($hasta null = sigue en el puesto). Se
     * guardan juntas, así nunca queda un fin antes del inicio a medio camino.
     *
     * Con $ajustarVecinos, quien ocupó el mismo puesto justo antes (terminó
     * el día anterior al inicio guardado) o justo después (empezó el día
     * siguiente al fin guardado) se recorta para no encimarse; nunca se
     * alarga. Si se cruza con alguien más, no se guarda nada.
     *
     * Queda en la bitácora con sus fechas anteriores y nuevas; los recortes
     * de los vecinos, con su propio movimiento. Devuelve el error en palabras
     * o null si se guardó.
     */
    public function corregirFechas(Usuario $actor, int $designacion, string $desde, ?string $hasta, bool $ajustarVecinos = false): ?string
    {
        try {
            DB::transaction(function () use ($actor, $designacion, $desde, $hasta, $ajustarVecinos): void {
                $actual = DB::table('designacion')->where('desi_id_designacion', $designacion)->lockForUpdate()->first();
                if ($actual === null) {
                    throw new \DomainException('La designación no existe.');
                }
                if ($actual->desi_fecha_inicio === $desde && $actual->desi_fecha_fin === $hasta) {
                    return;
                }

                if ($ajustarVecinos) {
                    $this->recortarVecinos($actor, $actual, $desde, $hasta);
                }

                $personas = app(PersonaService::class);
                if (($ocupante = $personas->ocupanteEntre((int) $actual->desi_id_puesto, $desde, $hasta, $designacion)) !== null) {
                    throw new \DomainException("Con esas fechas se cruza con {$ocupante} en el mismo puesto.");
                }

                try {
                    DB::table('designacion')->where('desi_id_designacion', $designacion)->update(['desi_fecha_inicio' => $desde, 'desi_fecha_fin' => $hasta]);
                } catch (QueryException $error) {
                    throw new \DomainException(FuncionSql::mensaje($error));
                }

                $idBitacora = $this->bitacora($actor, 'Modificacion', 'DESIGNACION', $designacion, 'Error de captura');
                if ($actual->desi_fecha_inicio !== $desde) {
                    $this->detalle($idBitacora, $designacion, 'Fecha de inicio', $actual->desi_fecha_inicio, $desde);
                }
                if ($actual->desi_fecha_fin !== $hasta) {
                    $this->detalle($idBitacora, $designacion, 'Último día en el puesto', $actual->desi_fecha_fin, $hasta);
                }
            });
        } catch (\DomainException $rechazo) {
            return $rechazo->getMessage();
        }

        return null;
    }

    /**
     * Quien ocupó el puesto justo antes o justo después de $actual, si con las
     * fechas nuevas se encimaría: se recorta (con desactivar_designacion o
     * corrigiendo su inicio). Si se quedaría sin días, no se guarda nada.
     */
    private function recortarVecinos(Usuario $actor, object $actual, string $desde, ?string $hasta): void
    {
        $anterior = DB::table('designacion')
            ->where('desi_id_puesto', $actual->desi_id_puesto)
            ->where('desi_id_designacion', '!=', $actual->desi_id_designacion)
            ->where('desi_fecha_fin', Carbon::parse($actual->desi_fecha_inicio)->subDay()->toDateString())
            ->lockForUpdate()->first();
        if ($anterior !== null && $anterior->desi_fecha_fin >= $desde) {
            if ($anterior->desi_fecha_inicio >= $desde) {
                throw new \DomainException('Quien ocupaba el puesto antes se quedaría sin días: corrige primero su designación.');
            }
            // La base recibe el primer día sin el puesto
            if (($error = $this->terminar($actor, (int) $anterior->desi_id_designacion, $desde)) !== null) {
                throw new \DomainException($error);
            }
        }

        if ($actual->desi_fecha_fin === null) {
            return;
        }
        $siguiente = DB::table('designacion')
            ->where('desi_id_puesto', $actual->desi_id_puesto)
            ->where('desi_id_designacion', '!=', $actual->desi_id_designacion)
            ->where('desi_fecha_inicio', Carbon::parse($actual->desi_fecha_fin)->addDay()->toDateString())
            ->lockForUpdate()->first();
        if ($siguiente !== null && ($hasta === null || $siguiente->desi_fecha_inicio <= $hasta)) {
            $inicio = $hasta === null ? null : Carbon::parse($hasta)->addDay()->toDateString();
            if ($inicio === null || ($siguiente->desi_fecha_fin !== null && $siguiente->desi_fecha_fin < $inicio) || $inicio > now()->toDateString()) {
                throw new \DomainException('Quien ocupó el puesto después se quedaría sin días: corrige primero su designación.');
            }
            if (($error = $this->corregirFechas($actor, (int) $siguiente->desi_id_designacion, $inicio, $siguiente->desi_fecha_fin)) !== null) {
                throw new \DomainException($error);
            }
        }
    }

    /**
     * Borra una designación capturada por error (nunca ocurrió). Devuelve el
     * error de la base en palabras, o null si se borró.
     */
    public function borrar(Usuario $actor, int $designacion, string $motivo): ?string
    {
        return FuncionSql::llamar('eliminar_designacion_erronea', [$actor->usua_id_usuario, $designacion, $motivo])[1];
    }

    /**
     * Toda persona debe tener una designación o una cuenta (validar_persona_con_razon).
     * Si es su única designación y no tiene cuenta, no se puede borrar: se dice por qué.
     */
    public function motivoParaNoBorrar(int $persona): ?string
    {
        $designaciones = DB::table('designacion')->where('desi_id_persona', $persona)->count();
        $tieneCuenta = DB::table('usuario')->where('usua_id_persona', $persona)->exists();

        return $designaciones <= 1 && ! $tieneCuenta
            ? 'Es su única designación y no tiene cuenta: no puede quedarse sin ninguna. Si se capturó por error, borra a la persona.'
            : null;
    }

    /**
     * La designación de esa persona (si es suya), con su puesto.
     */
    public function deLaPersona(int $persona, int $designacion): ?object
    {
        return DB::table('designacion')
            ->where('desi_id_designacion', $designacion)
            ->where('desi_id_persona', $persona)
            ->first(['desi_id_designacion as id', 'desi_id_puesto as puesto', 'desi_fecha_inicio as desde', 'desi_fecha_fin as hasta']);
    }
}
