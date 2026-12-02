<?php

namespace Tests\Feature\Catalogos;

use App\Models\Rol;
use Database\Seeders\CargosBaseSeeder;
use Database\Seeders\CatalogosInicialesSeeder;
use Database\Seeders\PuestosDirectoriosSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreaCuentas;
use Tests\TestCase;

/**
 * Los seeders se pueden volver a correr sin deshacer lo que se corrigió desde
 * las pantallas: nunca modifican lo que ya existe, y los de catálogos que se
 * administran por su nombre no hacen nada con el sistema en uso.
 */
class SeedersSegurosTest extends TestCase
{
    use CreaCuentas;
    use DatabaseTransactions;

    public function test_volver_a_correr_los_catalogos_respeta_lo_corregido(): void
    {
        $this->seed(CatalogosInicialesSeeder::class);

        // Correcciones hechas desde las pantallas
        DB::table('zona_regional')->where('zore_numero', 1)->update(['zore_nombre' => 'Noroeste ANFECA']);
        $zona2 = (int) DB::table('zona_regional')->where('zore_numero', 2)->value('zore_id_zona_regional');
        DB::table('entidad_federativa')->where('enfe_clave', '26')->update(['enfe_id_zona_regional' => $zona2]);
        DB::table('coordinacion_nacional')->where('cona_nombre', 'Historia')->update(['cona_nombre' => 'Historia de ANFECA', 'cona_activo' => false]);
        $orden = DB::table('coordinacion_nacional')->orderBy('cona_orden')->pluck('cona_nombre')->all();

        $this->seed(CatalogosInicialesSeeder::class);

        $this->assertDatabaseHas('zona_regional', ['zore_numero' => 1, 'zore_nombre' => 'Noroeste ANFECA']);
        $this->assertDatabaseHas('entidad_federativa', ['enfe_clave' => '26', 'enfe_id_zona_regional' => $zona2]);
        $this->assertDatabaseHas('coordinacion_nacional', ['cona_nombre' => 'Historia de ANFECA', 'cona_activo' => false]);
        $this->assertDatabaseMissing('coordinacion_nacional', ['cona_nombre' => 'Historia']);
        $this->assertSame($orden, DB::table('coordinacion_nacional')->orderBy('cona_orden')->pluck('cona_nombre')->all());
        $this->assertSame(7, DB::table('zona_regional')->count());
        $this->assertSame(32, DB::table('entidad_federativa')->count());
    }

    public function test_el_orden_de_un_directorio_no_se_reinicia(): void
    {
        $this->seed(CatalogosInicialesSeeder::class);
        $this->seed(PuestosDirectoriosSeeder::class);
        $cnd = (int) DB::table('tipo_directorio')->where('tidi_nombre', 'Consejo Nacional Directivo')->value('tidi_id_tipo_directorio');

        // Se cambió el orden: el primero pasa al final
        $primero = (int) DB::table('puesto_directorio')->where('pudi_id_tipo_directorio', $cnd)->orderBy('pudi_orden')->value('pudi_id_puesto');
        $maximo = (int) DB::table('puesto_directorio')->where('pudi_id_tipo_directorio', $cnd)->max('pudi_orden');
        DB::table('puesto_directorio')->where('pudi_id_puesto', $primero)->where('pudi_id_tipo_directorio', $cnd)->update(['pudi_orden' => $maximo + 1]);
        $orden = DB::table('puesto_directorio')->where('pudi_id_tipo_directorio', $cnd)->orderBy('pudi_orden')->pluck('pudi_id_puesto')->all();

        $this->seed(PuestosDirectoriosSeeder::class);

        $this->assertSame($orden, DB::table('puesto_directorio')->where('pudi_id_tipo_directorio', $cnd)->orderBy('pudi_orden')->pluck('pudi_id_puesto')->all());
    }

    public function test_con_el_sistema_en_uso_no_vuelve_a_crear_un_cargo_renombrado(): void
    {
        $this->seed(CatalogosInicialesSeeder::class);
        $this->seed(CargosBaseSeeder::class);
        $this->crearCuenta(Rol::SUPERADMINISTRADOR);

        // En la reestructuración, «Director Regional» cambió de nombre
        DB::table('cargo')->where('carg_nombre_m', 'Director Regional')->update(['carg_nombre_m' => 'Director de Zona', 'carg_nombre_f' => 'Directora de Zona']);
        $cargos = DB::table('cargo')->count();
        $puestos = DB::table('puesto')->count();

        $this->seed(CargosBaseSeeder::class);
        $this->seed(PuestosDirectoriosSeeder::class);

        $this->assertSame($cargos, DB::table('cargo')->count());
        $this->assertSame($puestos, DB::table('puesto')->count());
        $this->assertDatabaseMissing('cargo', ['carg_nombre_m' => 'Director Regional']);
    }
}
