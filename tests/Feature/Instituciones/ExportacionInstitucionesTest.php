<?php

namespace Tests\Feature\Instituciones;

use App\Enums\Privilegio;
use App\Models\Rol;
use App\Models\Usuario;
use Database\Seeders\CatalogosInicialesSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\CreaCuentas;
use Tests\TestCase;

/**
 * Descargar las instituciones en CSV eligiendo los campos:
 * - Todas las de la lista con sus filtros (no solo la página), también las desactivadas.
 * - Del titular solo salen sus contactos visibles; una persona oculta no sale.
 * - Un texto que Excel tomaría como fórmula se descarga como texto.
 */
class ExportacionInstitucionesTest extends TestCase
{
    use CreaCuentas;
    use DatabaseTransactions;

    private Usuario $admin;

    private int $colonia;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->crearCuenta(Rol::ADMINISTRADOR);
        $this->seed(CatalogosInicialesSeeder::class);

        $cdmx = (int) DB::table('entidad_federativa')->where('enfe_nombre', 'Ciudad de México')->value('enfe_id_entidad_federativa');
        $municipio = (int) DB::table('alcaldia_municipio')->insertGetId(['almu_id_entidad_federativa' => $cdmx, 'almu_clave' => '003', 'almu_nombre' => 'Coyoacán'], 'almu_id_alcaldia_municipio');
        $this->colonia = (int) DB::table('colonia')->insertGetId(['colo_id_alcaldia_municipio' => $municipio, 'colo_codigo_postal' => '04510', 'colo_id_asenta_cpcons' => '0001', 'colo_nombre' => 'Ciudad Universitaria'], 'colo_id_colonia');
    }

    public function test_la_lista_ofrece_descargar_con_los_campos_predeterminados_marcados(): void
    {
        $this->registrar($this->matriz());

        $this->actingAs($this->admin)->get('/instituciones?participacion=Matriz')->assertOk()
            ->assertSee('data-abrir-dialogo="dialogo-csv"', false)
            ->assertSee('action="'.route('instituciones.csv').'"', false)
            // Los filtros de la lista viajan con la descarga
            ->assertSee('<input type="hidden" name="participacion" value="Matriz">', false)
            ->assertSeeInOrder(['Identificación', 'Participación', 'Ubicación', 'Titular', 'Otros'])
            ->assertSeeText('Razones sociales anteriores');

        // Los predeterminados vienen marcados; los demás no
        $html = $this->actingAs($this->admin)->get('/instituciones')->getContent();
        $this->assertMatchesRegularExpression('/value="numero"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="sitio_web"\s+checked/', $html);
    }

    public function test_descarga_los_campos_elegidos_de_todas_incluidas_las_desactivadas(): void
    {
        $unam = $this->registrar($this->matriz());
        $fca = $this->registrar($this->afiliada($unam, '2607002'));
        $this->actingAs($this->admin)->patch("/instituciones/{$fca}/estado", ['activa' => '0', 'fecha' => '2023-06-30']);

        $respuesta = $this->actingAs($this->admin)->get('/instituciones/csv?'.http_build_query(['campos' => ['razon_social', 'numero', 'pertenece', 'estado', 'dejo_el', 'historial_participacion', 'zona', 'entidad', 'colonia', 'calle', 'sedes', 'inventado']]));

        $respuesta->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertDownload('instituciones-'.now()->format('Y-m-d').'.csv');
        $csv = $respuesta->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}", $csv);
        // En el orden de los grupos, sin el campo que no existe
        $this->assertSame([
            ['No. de afiliación', 'Razón social', 'Pertenece a', 'Estado', 'Dejó de participar el', 'Historial de participación', 'Zona regional', 'Entidad', 'Colonia', 'Calle y números', 'Facultades o campus'],
            ['2607002', 'Facultad de Contaduría y Administración', $this->nombreActual($unam), 'Desactivada', '30/06/2023', 'Afiliada 01/03/1996 – 30/06/2023', 'Zona 7 · '.$this->nombreDeZona(7), 'Ciudad de México', 'Ciudad Universitaria', 'Av. Universidad 3000', '0'],
            ['', $this->nombreActual($unam), '', 'Activa', '', 'Matriz 01/01/1959 – hoy', '', '', '', '', '1'],
        ], $this->renglones($csv));
    }

    public function test_respeta_los_filtros_y_sin_campos_usa_los_predeterminados(): void
    {
        $unam = $this->registrar($this->matriz());
        $this->registrar($this->afiliada($unam, '2607002'));

        $renglones = $this->renglones($this->actingAs($this->admin)->get('/instituciones/csv?participacion=Matriz')->streamedContent());

        $this->assertSame(['No. de afiliación', 'Razón social', 'Tipo', 'Pertenece a', 'Participación', 'Estado', 'Zona regional', 'Entidad', 'Titular', 'Correos del titular'], $renglones[0]);
        $this->assertSame([['Universidad Nacional Autónoma de México']], array_map(fn ($r) => [$r[1]], array_slice($renglones, 1)));
        $this->assertCount(1, $this->renglones($this->actingAs($this->admin)->get('/instituciones/csv?estado=desactivadas')->streamedContent()));
        // Campos escritos a mano con listas dentro: se ignoran, sin error
        $this->assertSame($renglones[0], $this->renglones($this->actingAs($this->admin)->get('/instituciones/csv?campos[0][]=numero&campos[1]=tipo')->streamedContent())[0]);
    }

    public function test_del_titular_solo_salen_sus_contactos_visibles_y_una_persona_oculta_no_sale(): void
    {
        $unam = $this->registrar($this->matriz());
        $cargo = (int) DB::table('cargo')->insertGetId(['carg_nombre_m' => 'Rector', 'carg_nombre_f' => 'Rectora', 'carg_nivel' => 'Institucional', 'carg_activo' => true], 'carg_id_cargo');
        $puesto = (int) DB::table('puesto')->insertGetId(['pues_id_cargo' => $cargo, 'pues_id_institucion_educativa' => $unam, 'pues_titularidad' => true], 'pues_id_puesto');
        $rosa = (int) DB::table('persona')->insertGetId(['pers_nombre' => 'Rosa', 'pers_primer_apellido' => 'Gómez', 'pers_genero' => 'F', 'pers_id_institucion_educativa' => $unam], 'pers_id_persona');
        DB::table('designacion')->insert(['desi_id_puesto' => $puesto, 'desi_id_persona' => $rosa, 'desi_fecha_inicio' => '2024-01-01']);
        $this->contacto($rosa, 'Correo', 'rosa@unam.mx', true);
        $this->contacto($rosa, 'Correo', 'privado@correo.mx', false);
        $this->contacto($rosa, 'Teléfono', '5556221234', true, '55', '101');
        $this->contacto($rosa, 'Celular', '5512345678', false);

        $direccion = '/instituciones/csv?'.http_build_query(['campos' => ['razon_social', 'titular', 'cargo_titular', 'telefonos', 'celulares', 'correos', 'personas']]);
        $this->assertSame(
            ['Universidad Nacional Autónoma de México', 'Rosa Gómez', 'Rectora', '(55) 5556221234 ext. 101', '', 'rosa@unam.mx', '1'],
            $this->renglones($this->actingAs($this->admin)->get($direccion)->streamedContent())[1],
        );

        DB::table('persona')->where('pers_id_persona', $rosa)->update(['pers_oculta_admin' => true]);
        $this->assertSame(
            ['Universidad Nacional Autónoma de México', '', '', '', '', '', '1'],
            $this->renglones($this->actingAs($this->admin)->get($direccion)->streamedContent())[1],
        );
    }

    public function test_un_texto_que_parece_formula_se_descarga_como_texto(): void
    {
        // El formulario ya no deja escribirlo, pero pudo llegar de una importación
        $unam = $this->registrar($this->matriz());
        DB::table('institucion_nombre')->where('instn_id_institucion', $unam)->update(['instn_nombre' => '=HYPERLINK("http://malo")']);

        $csv = $this->actingAs($this->admin)->get('/instituciones/csv?campos[]=razon_social')->streamedContent();

        $this->assertSame("'=HYPERLINK(\"http://malo\")", $this->renglones($csv)[1][0]);
    }

    public function test_sin_el_privilegio_no_descarga(): void
    {
        DB::table('rol_privilegio')
            ->where('ropr_id_rol', $this->admin->usua_id_rol)
            ->where('ropr_id_privilegio', DB::table('privilegio')->where('priv_nombre', Privilegio::GestionarInstituciones->value)->value('priv_id_privilegio'))
            ->update(['ropr_activo' => false]);

        $this->actingAs($this->admin)->get('/instituciones/csv')->assertForbidden();
    }

    /**
     * @return array<string, mixed>
     */
    private function matriz(): array
    {
        return ['tipo' => 'Universidad', 'participacion' => 'Matriz', 'desde' => '1959-01-01', 'razon_social' => 'Universidad Nacional Autónoma de México', 'sector' => 'Publica', 'sitio_web' => 'https://www.unam.mx'];
    }

    /**
     * @return array<string, mixed>
     */
    private function afiliada(int $universidad, string $numero): array
    {
        return ['tipo' => 'Facultad', 'universidad' => $universidad, 'participacion' => 'Afiliada', 'numero' => $numero, 'desde' => '1996-03-01',
            'razon_social' => 'Facultad de Contaduría y Administración', 'sector' => 'Publica', 'colonia' => $this->colonia, 'calle' => 'Av. Universidad', 'num_ext' => '3000',
            'zona' => (int) DB::table('zona_regional')->where('zore_numero', 7)->value('zore_id_zona_regional')];
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function registrar(array $datos): int
    {
        $this->actingAs($this->admin)->post('/instituciones', $datos)->assertSessionHasNoErrors();

        return (int) DB::table('institucion_nombre')->where('instn_nombre', $datos['razon_social'])->whereNull('instn_fecha_fin')->value('instn_id_institucion');
    }

    private function nombreActual(int $id): string
    {
        return (string) DB::table('institucion_nombre')->where('instn_id_institucion', $id)->whereNull('instn_fecha_fin')->value('instn_nombre');
    }

    private function nombreDeZona(int $numero): string
    {
        return (string) DB::table('zona_regional')->where('zore_numero', $numero)->value('zore_nombre');
    }

    private function contacto(int $persona, string $tipo, string $valor, bool $visible, ?string $lada = null, ?string $extension = null): void
    {
        DB::table('contacto')->insert([
            'cont_id_persona' => $persona, 'cont_id_tipo_contacto' => DB::table('tipo_contacto')->where('tico_nombre', $tipo)->value('tico_id_tipo_contacto'),
            'cont_valor' => $valor, 'cont_lada' => $lada, 'cont_extension' => $extension, 'cont_visible' => $visible,
        ]);
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function renglones(string $csv): array
    {
        $lineas = preg_split('/\R/', trim(substr($csv, 3)));

        return array_map(fn (string $linea) => str_getcsv($linea, escape: ''), $lineas);
    }
}
