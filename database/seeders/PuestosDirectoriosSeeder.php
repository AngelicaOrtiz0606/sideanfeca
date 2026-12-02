<?php

namespace Database\Seeders;

use App\Support\TextoCatalogo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/*
 * Puestos de los directorios de ANFECA (tabla PUESTO) y su lugar en cada
 * directorio (tabla PUESTO_DIRECTORIO), tomados de los directorios que hoy
 * publica el sitio de ANFECA:
 *
 *   Consejo Nacional Directivo: Presidente, Vicepresidente, Secretario
 *     General, Director Ejecutivo, los 7 directores regionales, los
 *     coordinadores nacionales (uno por coordinación), el Secretario Técnico
 *     General de Maratones y el Representante de ANFECA ante ALAFEC.
 *   Consejos Regionales (por zona): Director Regional, Secretario Regional y
 *     un Coordinador Regional por coordinación.
 *   Coordinaciones Nacionales (por coordinación): Coordinador Nacional y los
 *     7 coordinadores regionales de esa coordinación. En Maratones, después
 *     del Coordinador Nacional va el Secretario Técnico General (su secretario).
 *
 * Al final del Consejo Nacional Directivo va el Presidente del Consejo de
 * Acreditación en la Enseñanza de la Contaduría y Administración, A.C.
 * (CACECA): un puesto nacional ligado a la organización CACECA, así que solo
 * lo ocupa alguien de CACECA. Si ya existía sin organización, se liga (con
 * sus designaciones). Si CACECA todavía no está registrada, avisa y no lo
 * crea: corre antes OrganizacionesSeeder.
 *
 * El Secretario Técnico Regional de cada coordinación ya no existe: no se crea.
 * Solo crea puestos (vacantes); las personas se designan desde la pantalla.
 *
 * Es repetible: no duplica puestos que ya existen y, en cada directorio, solo
 * agrega al final los que falten; los que ya están no se mueven. Solo trabaja
 * al instalar: con el sistema en uso (ya hay cuentas) avisa y no toca nada
 * (ver SoloAlInstalar).
 *
 * Requiere zonas y coordinaciones (CatalogosInicialesSeeder). Los cargos que
 * falten los agrega CargosBaseSeeder.
 *
 * Uso: php artisan db:seed --class=PuestosDirectoriosSeeder
 */
class PuestosDirectoriosSeeder extends Seeder
{
    use SoloAlInstalar;

    /** Coordinaciones, en el orden oficial (como en el catálogo). */
    private const COORDINACIONES = [
        'Certificación Académica',
        'Academia ANFECA',
        'Emprendimiento Social',
        'Planes y Programas de Estudio',
        'Investigación',
        'Posgrado',
        'Maratones',
        'Historia',
        'Vinculación Nacional e Internacional',
        'Universidad-Empresa',
        'Formación Profesional y Académica',
        'Responsabilidad Social Universitaria',
        'Igualdad de Género',
        'Desarrollo Académico Estudiantil',
    ];

    /** El cargo del presidente de CACECA (va al final del Consejo Nacional Directivo). */
    public const CARGO_CACECA = 'Presidente del Consejo de Acreditación en la Enseñanza de la Contaduría y Administración, A.C. (CACECA)';

    /** La coordinación del Secretario Técnico General. */
    private const COORDINACION_DEL_SECRETARIO_TECNICO = 'Maratones';

    /** @var array<string, int> nombre en masculino => id del cargo */
    private array $cargos = [];

    /** @var Collection<int, int> número de zona => id de la zona */
    private Collection $zonas;

    /** @var Collection<string, int> nombre => id de la coordinación */
    private Collection $coordinaciones;

    public function run(): void
    {
        if ($this->sistemaEnUso('los puestos y el orden de los directorios')) {
            return;
        }

        $this->call(CargosBaseSeeder::class);

        DB::transaction(function () {
            $this->cargarCatalogos();

            $this->ordenar('Consejo Nacional Directivo', $this->consejoNacional());
            $this->ordenar('Consejos Regionales', $this->consejosRegionales());
            $this->ordenar('Coordinaciones Nacionales', $this->coordinacionesNacionales());
        });
    }

    /** @return array<int, int> ids de puesto en el orden oficial */
    private function consejoNacional(): array
    {
        $puestos = [
            $this->puesto('Presidente'),
            $this->puesto('Vicepresidente'),
            $this->puesto('Secretario General'),
            $this->puesto('Director Ejecutivo'),
        ];

        foreach ($this->zonas as $zona) {
            $puestos[] = $this->puesto('Director Regional', zona: $zona);
        }

        foreach (self::COORDINACIONES as $coordinacion) {
            $puestos[] = $this->puesto('Coordinador Nacional', coordinacion: $this->coordinaciones[$coordinacion]);
        }

        $puestos[] = $this->secretarioTecnicoGeneral();
        $puestos[] = $this->puesto('Representante de ANFECA ante ALAFEC');

        // Al final, el presidente de CACECA (si CACECA ya está registrada)
        return array_values(array_filter([...$puestos, $this->presidenteCaceca()]));
    }

    /** @return array<int, int> por zona: director, secretario y coordinadores regionales */
    private function consejosRegionales(): array
    {
        $puestos = [];

        foreach ($this->zonas as $zona) {
            $puestos[] = $this->puesto('Director Regional', zona: $zona);
            $puestos[] = $this->puesto('Secretario Regional', zona: $zona);

            foreach (self::COORDINACIONES as $coordinacion) {
                $puestos[] = $this->puesto('Coordinador Regional', zona: $zona, coordinacion: $this->coordinaciones[$coordinacion]);
            }
        }

        return $puestos;
    }

    /** @return array<int, int> por coordinación: el nacional y luego los regionales de cada zona */
    private function coordinacionesNacionales(): array
    {
        $puestos = [];

        foreach (self::COORDINACIONES as $coordinacion) {
            $id = $this->coordinaciones[$coordinacion];
            $puestos[] = $this->puesto('Coordinador Nacional', coordinacion: $id);

            if ($coordinacion === self::COORDINACION_DEL_SECRETARIO_TECNICO) {
                $puestos[] = $this->secretarioTecnicoGeneral();
            }

            foreach ($this->zonas as $zona) {
                $puestos[] = $this->puesto('Coordinador Regional', zona: $zona, coordinacion: $id);
            }
        }

        return $puestos;
    }

    private function secretarioTecnicoGeneral(): int
    {
        return $this->puesto('Secretario Técnico General', coordinacion: $this->coordinaciones[self::COORDINACION_DEL_SECRETARIO_TECNICO]);
    }

    /** El puesto del presidente de CACECA, ligado a la organización CACECA (null si CACECA no está registrada). */
    private function presidenteCaceca(): ?int
    {
        $caceca = DB::table('organizacion')->get(['orga_id_organizacion', 'orga_nombre'])
            ->first(fn (object $o) => TextoCatalogo::clave($o->orga_nombre) === TextoCatalogo::clave('CACECA'))
            ?->orga_id_organizacion;

        if ($caceca === null) {
            $this->command?->warn('No se creó el puesto del presidente de CACECA: falta la organización CACECA. Corre OrganizacionesSeeder y vuelve a correr este.');

            return null;
        }

        $cargo = $this->cargos[self::CARGO_CACECA];
        $ligado = DB::table('puesto')->where('pues_id_cargo', $cargo)->where('pues_id_organizacion', $caceca)->value('pues_id_puesto');
        if ($ligado !== null) {
            return (int) $ligado;
        }

        // Si ya existía sin organización, se liga (con sus designaciones)
        $sinOrganizacion = DB::table('puesto')->where('pues_id_cargo', $cargo)->whereNull('pues_id_organizacion')
            ->whereNull('pues_id_zona_regional')->whereNull('pues_id_coordinacion_nacional')->whereNull('pues_id_institucion_educativa')
            ->value('pues_id_puesto');
        if ($sinOrganizacion !== null) {
            DB::table('puesto')->where('pues_id_puesto', $sinOrganizacion)->update(['pues_id_organizacion' => $caceca]);

            return (int) $sinOrganizacion;
        }

        return $this->puesto(self::CARGO_CACECA, organizacion: (int) $caceca);
    }

    /** Busca el puesto (cargo + ámbito) y, si no existe, lo crea. */
    private function puesto(string $cargo, ?int $zona = null, ?int $coordinacion = null, ?int $organizacion = null): int
    {
        $ambito = [
            'pues_id_cargo' => $this->cargos[$cargo],
            'pues_id_zona_regional' => $zona,
            'pues_id_coordinacion_nacional' => $coordinacion,
            'pues_id_institucion_educativa' => null,
            'pues_id_organizacion' => $organizacion,
        ];

        $consulta = DB::table('puesto');
        foreach ($ambito as $columna => $valor) {
            $valor === null ? $consulta->whereNull($columna) : $consulta->where($columna, $valor);
        }

        return (int) ($consulta->value('pues_id_puesto') ?? DB::table('puesto')->insertGetId($ambito, 'pues_id_puesto'));
    }

    /**
     * Agrega al final del directorio los puestos que falten, en este orden.
     * Los que ya están no se mueven (su orden se cambia en «Ordenar puestos»).
     *
     * @param  array<int, int>  $oficiales
     */
    private function ordenar(string $directorio, array $oficiales): void
    {
        $tipo = DB::table('tipo_directorio')->where('tidi_nombre', $directorio)->value('tidi_id_tipo_directorio')
            ?? throw new RuntimeException("Falta el tipo de directorio «{$directorio}». Corre primero las migraciones.");

        $yaEstan = DB::table('puesto_directorio')->where('pudi_id_tipo_directorio', $tipo)->pluck('pudi_id_puesto')->map(fn ($p) => (int) $p)->all();
        $orden = (int) DB::table('puesto_directorio')->where('pudi_id_tipo_directorio', $tipo)->max('pudi_orden');

        foreach (array_values(array_unique($oficiales)) as $puesto) {
            if (! in_array($puesto, $yaEstan, true)) {
                DB::table('puesto_directorio')->insert(['pudi_id_puesto' => $puesto, 'pudi_id_tipo_directorio' => $tipo, 'pudi_orden' => ++$orden]);
            }
        }
    }

    private function cargarCatalogos(): void
    {
        $nombres = ['Presidente', 'Vicepresidente', 'Secretario General', 'Director Ejecutivo', 'Director Regional',
            'Secretario Regional', 'Coordinador Nacional', 'Coordinador Regional', 'Secretario Técnico General',
            'Representante de ANFECA ante ALAFEC', self::CARGO_CACECA];

        foreach ($nombres as $nombre) {
            $this->cargos[$nombre] = (int) (DB::table('cargo')->where('carg_nombre_m', $nombre)->value('carg_id_cargo')
                ?? throw new RuntimeException("Falta el cargo «{$nombre}» en el catálogo de cargos."));
        }

        $this->zonas = DB::table('zona_regional')->orderBy('zore_numero')->pluck('zore_id_zona_regional', 'zore_numero')
            ->map(fn ($id) => (int) $id);
        if ($this->zonas->count() !== 7) {
            throw new RuntimeException('Faltan las zonas regionales. Corre primero: php artisan db:seed --class=CatalogosInicialesSeeder');
        }

        $this->coordinaciones = DB::table('coordinacion_nacional')->whereIn('cona_nombre', self::COORDINACIONES)
            ->pluck('cona_id_coordinacion_nacional', 'cona_nombre')->map(fn ($id) => (int) $id);
        $faltan = array_diff(self::COORDINACIONES, $this->coordinaciones->keys()->all());
        if ($faltan !== []) {
            throw new RuntimeException('Faltan coordinaciones: '.implode(', ', $faltan).'. Corre primero: php artisan db:seed --class=CatalogosInicialesSeeder');
        }
    }
}
