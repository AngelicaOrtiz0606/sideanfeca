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
 * Criterios de M4 (instituciones), lote 2: consulta y cambios con historial.
 * - El cambio de razón social cierra el periodo anterior sin traslape.
 * - La participación actual y su historial se actualizan juntas.
 */
class CambiosConHistorialTest extends TestCase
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

    // ---- Consulta ----

    public function test_la_consulta_muestra_sus_datos_e_historiales_por_pestanas(): void
    {
        $unam = $this->registrarMatriz();
        $fca = $this->registrarAfiliada($unam);

        $this->actingAs($this->admin)->get("/instituciones/{$unam}")->assertOk()
            ->assertSee('Universidad Nacional Autónoma de México')
            ->assertSee('https://www.unam.mx')
            ->assertSeeInOrder(['General', 'Participación', 'Razón social', 'Sedes'])
            ->assertSee('Facultad de Contaduría y Administración'); // en la pestaña Sedes

        // Una facultad tiene pestaña de campus (aún sin campus), su universidad y su domicilio
        $this->actingAs($this->admin)->get("/instituciones/{$fca}?pestana=participacion")->assertOk()
            ->assertSeeInOrder(['General', 'Participación', 'Razón social', 'Campus'])
            ->assertSee('No tiene campus registrados.')
            ->assertSee('Universidad Nacional Autónoma de México')
            ->assertSee('Av. Universidad 3000')
            ->assertSee('1 de marzo de 1996 – hoy');
    }

    public function test_la_consulta_de_una_institucion_que_no_existe_da_404(): void
    {
        $this->actingAs($this->admin)->get('/instituciones/999999')->assertNotFound();
    }

    public function test_sin_privilegio_no_se_puede_consultar_ni_cambiar(): void
    {
        $unam = $this->registrarMatriz();
        // Se le quita al rol el privilegio de gestionar instituciones
        DB::table('rol_privilegio')
            ->where('ropr_id_rol', $this->admin->usua_id_rol)
            ->where('ropr_id_privilegio', DB::table('privilegio')->where('priv_nombre', Privilegio::GestionarInstituciones->value)->value('priv_id_privilegio'))
            ->update(['ropr_activo' => false]);

        $this->actingAs($this->admin)->get("/instituciones/{$unam}")->assertForbidden();
        $this->actingAs($this->admin)->patch("/instituciones/{$unam}/razon-social", ['razon_social' => 'Otra', 'desde' => '2020-01-01'])->assertForbidden();
        $this->actingAs($this->admin)->patch("/instituciones/{$unam}/participacion", ['participacion' => 'Observadora', 'desde' => '2020-01-01'])->assertForbidden();
        $this->assertSame(1, DB::table('institucion_nombre')->where('instn_id_institucion', $unam)->count());
    }

    // ---- Cambio de razón social ----

    public function test_el_cambio_de_razon_social_cierra_el_periodo_anterior_sin_traslape(): void
    {
        $unam = $this->registrarMatriz();

        $this->actingAs($this->admin)->patch("/instituciones/{$unam}/razon-social", ['razon_social' => '  Universidad   Nacional de México ', 'desde' => '2001-05-10'])
            ->assertRedirect("/instituciones/{$unam}/edit")
            ->assertSessionHasNoErrors();

        $periodos = DB::table('institucion_nombre')->where('instn_id_institucion', $unam)->orderBy('instn_fecha_inicio')
            ->get()->map(fn ($n) => [$n->instn_nombre, $n->instn_fecha_inicio, $n->instn_fecha_fin])->all();

        // La anterior termina el día previo; la nueva queda vigente (escrita sin espacios de sobra)
        $this->assertSame([
            ['Universidad Nacional Autónoma de México', '1959-01-01', '2001-05-09'],
            ['Universidad Nacional de México', '2001-05-10', null],
        ], $periodos);

        $bitacora = $this->ultimaBitacora();
        $this->assertSame(['Modificacion', 'INSTITUCION_EDUCATIVA', $unam], [$bitacora->bita_accion, $bitacora->bita_tabla, (int) $bitacora->bita_referencia]);
        $this->assertSame([
            ['Razón social', 'Universidad Nacional Autónoma de México', 'Universidad Nacional de México'],
            ['Razón social vigente desde', '1959-01-01', '2001-05-10'],
        ], $this->detalles((int) $bitacora->bita_id_bitacora));

        // La lista ya muestra el nombre nuevo
        $this->assertSame(['Universidad Nacional de México'], $this->filas('/instituciones'));
    }

    public function test_dos_cambios_seguidos_dejan_tres_periodos_sin_traslape(): void
    {
        $unam = $this->registrarMatriz();
        $this->cambiarNombre($unam, 'Nombre Dos', '2000-01-01');
        $this->cambiarNombre($unam, 'Nombre Tres', '2010-06-15');

        $fechas = DB::table('institucion_nombre')->where('instn_id_institucion', $unam)->orderBy('instn_fecha_inicio')
            ->get(['instn_fecha_inicio', 'instn_fecha_fin'])->map(fn ($n) => [$n->instn_fecha_inicio, $n->instn_fecha_fin])->all();

        $this->assertSame([['1959-01-01', '1999-12-31'], ['2000-01-01', '2010-06-14'], ['2010-06-15', null]], $fechas);
    }

    public function test_una_razon_social_del_historial_se_corrige_y_sus_vecinas_se_mueven_sin_huecos(): void
    {
        $unam = $this->registrarMatriz();
        $this->cambiarNombre($unam, 'Nombre Dos', '2000-01-01');
        $this->cambiarNombre($unam, 'Nombre Tres', '2010-06-15');
        [$primera, $segunda, $vigente] = DB::table('institucion_nombre')->where('instn_id_institucion', $unam)->orderBy('instn_fecha_inicio')->pluck('instn_id_institucion_nombre')->all();
        $corregir = fn (int $periodo, array $datos) => $this->actingAs($this->admin)->from("/instituciones/{$unam}?pestana=razon-social")
            ->patch("/instituciones/{$unam}/razones-sociales/{$periodo}", $datos + ['_id' => $periodo]);

        $this->actingAs($this->admin)->get("/instituciones/{$unam}?pestana=razon-social")->assertOk()
            ->assertSee('data-abrir-dialogo="dialogo-razon-social"', false)
            ->assertSee('data-accion="'.url("/instituciones/{$unam}/razones-sociales/{$segunda}").'"', false);

        // La de en medio: escrita mal y con fechas equivocadas. La anterior y la siguiente se mueven
        $corregir($segunda, ['nombre' => ' Nombre  2 ', 'desde' => '1999-07-01', 'hasta' => '2010-12-31'])
            ->assertRedirect("/instituciones/{$unam}?pestana=razon-social")
            ->assertSessionHas('estado', 'Se corrigió la razón social del historial. Queda en la bitácora como error de captura.');
        $this->assertSame([
            ['Universidad Nacional Autónoma de México', '1959-01-01', '1999-06-30'],
            ['Nombre 2', '1999-07-01', '2010-12-31'],
            ['Nombre Tres', '2011-01-01', null],
        ], $this->nombres($unam));
        $bitacora = $this->ultimaBitacora();
        $this->assertSame('Error de captura', $bitacora->bita_motivo);
        $this->assertSame([
            ['Razón social corregida', 'Nombre Dos', 'Nombre 2'],
            ['Periodo de la razón social', 'Nombre Dos: 01/01/2000 – 14/06/2010', 'Nombre 2: 01/07/1999 – 31/12/2010'],
            ['Periodo de la razón social anterior', 'Universidad Nacional Autónoma de México: 01/01/1959 – 31/12/1999', 'Universidad Nacional Autónoma de México: 01/01/1959 – 30/06/1999'],
            ['Periodo de la razón social siguiente', 'Nombre Tres: 15/06/2010 – hoy', 'Nombre Tres: 01/01/2011 – hoy'],
        ], $this->detalles((int) $bitacora->bita_id_bitacora));

        // Moverla hacia atrás también alarga la anterior y la siguiente, sin dejar huecos
        $corregir($segunda, ['nombre' => 'Nombre 2', 'desde' => '2000-01-01', 'hasta' => '2010-06-14'])->assertSessionHasNoErrors();
        $this->assertSame([['1959-01-01', '1999-12-31'], ['2000-01-01', '2010-06-14'], ['2010-06-15', null]], array_map(fn ($n) => [$n[1], $n[2]], $this->nombres($unam)));

        // Ninguna se queda sin días
        $corregir($segunda, ['nombre' => 'Nombre 2', 'desde' => '1959-01-01', 'hasta' => '2010-06-14'])
            ->assertSessionHasErrorsIn('razon', ['desde' => 'Debe ser después del 01/01/1959, cuando empezó «Universidad Nacional Autónoma de México»; si no, esa razón social se quedaría sin días.']);
        $corregir($segunda, ['nombre' => 'Nombre 2', 'desde' => '2000-01-01', 'hasta' => now()->toDateString()])
            ->assertSessionHasErrorsIn('razon', ['hasta' => 'Debe ser antes de hoy; si no, «Nombre Tres» se quedaría sin días.']);

        // La vigente no tiene último día; la primera puede empezar antes
        $corregir($vigente, ['nombre' => 'Nombre Tres', 'desde' => '2010-06-15', 'hasta' => '2020-01-01'])->assertSessionHasErrorsIn('razon', 'hasta');
        $corregir($primera, ['nombre' => 'Universidad Nacional Autónoma de México', 'desde' => '1950-01-01', 'hasta' => '1999-12-31'])->assertSessionHasNoErrors();
        $this->assertSame('1950-01-01', $this->nombres($unam)[0][1]);

        // Sin cambios, o un texto peligroso: no se guarda
        $corregir($primera, ['nombre' => 'Universidad Nacional Autónoma de México', 'desde' => '1950-01-01', 'hasta' => '1999-12-31'])->assertSessionHasErrorsIn('razon', ['nombre' => 'No cambió nada.']);
        $corregir($primera, ['nombre' => '=cmd', 'desde' => '1950-01-01', 'hasta' => '1999-12-31'])->assertSessionHasErrorsIn('razon', 'nombre');

        // Un periodo de otra institución no se toca
        $udg = $this->registrarObservadora();
        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/razones-sociales/{$primera}", ['nombre' => 'X', 'desde' => '2000-01-01', 'hasta' => '2001-01-01'])->assertNotFound();

        // Tras un error, la ventana se abre sola con lo escrito
        $corregir($segunda, ['nombre' => 'Nombre 2', 'desde' => '1940-01-01', 'hasta' => '2010-06-14']);
        $pagina = $this->actingAs($this->admin)->get("/instituciones/{$unam}?pestana=razon-social")->assertSee('value="1940-01-01"', false)
            ->assertSeeText('Debe ser después del 01/01/1950, cuando empezó «Universidad Nacional Autónoma de México»', false)->getContent();
        $this->assertMatchesRegularExpression('/<dialog id="dialogo-razon-social"[^>]*data-abrir-al-cargar/', $pagina);
    }

    public function test_dos_universidades_no_quedan_con_el_mismo_nombre_al_corregir(): void
    {
        $this->registrarObservadora();
        $unam = $this->registrarMatriz();
        $vigente = (int) DB::table('institucion_nombre')->where('instn_id_institucion', $unam)->value('instn_id_institucion_nombre');

        $this->actingAs($this->admin)->patch("/instituciones/{$unam}/razones-sociales/{$vigente}", ['nombre' => 'universidad de guadalajara', 'desde' => '1959-01-01'])
            ->assertSessionHasErrorsIn('razon', ['nombre' => 'Ya existe la universidad «Universidad de Guadalajara».']);
    }

    public function test_la_fecha_del_cambio_de_razon_social_no_puede_ser_anterior_a_la_vigente_ni_futura(): void
    {
        $unam = $this->registrarMatriz();

        $this->actingAs($this->admin)->patch("/instituciones/{$unam}/razon-social", ['razon_social' => 'Otro nombre', 'desde' => '1950-01-01'])
            ->assertSessionHasErrors(['desde' => 'La fecha no puede ser anterior a cuando empezó la razón social vigente (01/01/1959).']);

        $this->actingAs($this->admin)->patch("/instituciones/{$unam}/razon-social", ['razon_social' => 'Otro nombre', 'desde' => now()->addDay()->toDateString()])
            ->assertSessionHasErrors(['desde' => 'La fecha no puede ser futura.']);

        $this->assertSame(1, DB::table('institucion_nombre')->where('instn_id_institucion', $unam)->count());
    }

    public function test_la_misma_razon_social_o_un_texto_peligroso_se_rechazan(): void
    {
        $unam = $this->registrarMatriz();

        $this->actingAs($this->admin)->patch("/instituciones/{$unam}/razon-social", ['razon_social' => 'UNIVERSIDAD NACIONAL AUTONOMA DE MEXICO', 'desde' => '2001-01-01'])
            ->assertSessionHasErrors(['razon_social' => 'Es la misma razón social que la vigente. Para corregir cómo está escrita, usa Editar.']);

        $this->actingAs($this->admin)->patch("/instituciones/{$unam}/razon-social", ['razon_social' => '<script>alert(1)</script>', 'desde' => '2001-01-01'])
            ->assertSessionHasErrors('razon_social');

        $this->assertSame(1, DB::table('institucion_nombre')->where('instn_id_institucion', $unam)->count());
    }

    public function test_un_cambio_el_mismo_dia_en_que_empezo_solo_corrige_la_vigente(): void
    {
        $unam = $this->registrarMatriz();

        $this->cambiarNombre($unam, 'UNAM corregida', '1959-01-01');

        $this->assertSame([['UNAM corregida', '1959-01-01', null]], DB::table('institucion_nombre')->where('instn_id_institucion', $unam)
            ->get()->map(fn ($n) => [$n->instn_nombre, $n->instn_fecha_inicio, $n->instn_fecha_fin])->all());
    }

    // ---- Cambio de participación: solo de observadora a afiliada ----

    public function test_la_participacion_actual_y_su_historial_se_actualizan_juntas(): void
    {
        $udg = $this->registrarObservadora();

        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/participacion", ['participacion' => 'Afiliada', 'numero' => '1400001', 'desde' => '2020-02-01'])
            ->assertRedirect("/instituciones/{$udg}/edit")
            ->assertSessionHasNoErrors()
            ->assertSessionHas('estado', 'Ahora es afiliada desde el 01/02/2020, con el número de afiliación 1400001.');

        // La actual cambia con su número…
        $this->assertDatabaseHas('institucion_educativa', ['ined_id_institucion_educativa' => $udg, 'ined_participacion' => 'Afiliada', 'ined_num_afiliacion' => '1400001']);
        // …y en la misma operación el periodo anterior se cierra el día previo y se abre el nuevo
        $this->assertSame([
            ['Observadora', '2010-08-15', '2020-01-31'],
            ['Afiliada', '2020-02-01', null],
        ], $this->periodos($udg));

        $bitacora = $this->ultimaBitacora();
        $this->assertSame([
            ['Participación', 'Observadora', 'Afiliada'],
            ['Participa como tal desde', '2010-08-15', '2020-02-01'],
            ['Número de afiliación', null, '1400001'],
        ], $this->detalles((int) $bitacora->bita_id_bitacora));

        // El filtro por año ve ambos periodos
        $this->assertSame(['Universidad de Guadalajara'], $this->filas('/instituciones?participacion=Observadora&anio=2019'));
        $this->assertSame([], $this->filas('/instituciones?participacion=Observadora&anio=2021'));
        $this->assertSame(['Universidad de Guadalajara'], $this->filas('/instituciones?participacion=Afiliada&anio=2021'));
    }

    public function test_una_afiliada_jamas_vuelve_a_ser_observadora_y_una_matriz_no_cambia(): void
    {
        $unam = $this->registrarMatriz();
        $fca = $this->registrarAfiliada($unam);

        foreach ([[$fca, 'Observadora'], [$fca, 'Matriz'], [$unam, 'Afiliada'], [$unam, 'Observadora']] as [$id, $participacion]) {
            $this->actingAs($this->admin)->patch("/instituciones/{$id}/participacion", ['participacion' => $participacion, 'numero' => '1400001', 'desde' => '2020-01-01'])
                ->assertSessionHasErrors('participacion');
        }

        $this->assertSame([['Afiliada', '1996-03-01', null]], $this->periodos($fca));
        $this->assertSame([['Matriz', '1959-01-01', null]], $this->periodos($unam));
        $this->assertSame('2607002', DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $fca)->value('ined_num_afiliacion'));

        // Ni siquiera se ofrece el botón
        $this->actingAs($this->admin)->get("/instituciones/{$fca}/edit")->assertDontSee('Pasar a afiliada');
    }

    public function test_una_observadora_no_puede_volverse_matriz(): void
    {
        $udg = $this->registrarObservadora();

        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/participacion", ['participacion' => 'Matriz', 'desde' => '2020-01-01'])
            ->assertSessionHasErrors(['participacion' => 'Solo una observadora puede pasar a afiliada.']);
        $this->assertSame([['Observadora', '2010-08-15', null]], $this->periodos($udg));
    }

    public function test_al_volverse_afiliada_necesita_numero_de_7_digitos_sin_repetir(): void
    {
        $unam = $this->registrarMatriz();
        $this->registrarAfiliada($unam);
        $udg = $this->registrarObservadora();

        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/participacion", ['participacion' => 'Afiliada', 'numero_modo' => 'manual', 'desde' => '2020-01-01'])
            ->assertSessionHasErrors(['numero' => 'Una afiliada necesita su número de afiliación de 7 dígitos.']);
        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/participacion", ['participacion' => 'Afiliada', 'numero' => '123', 'desde' => '2020-01-01'])
            ->assertSessionHasErrors(['numero' => 'El número de afiliación tiene exactamente 7 dígitos.']);
        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/participacion", ['participacion' => 'Afiliada', 'numero' => '2607002', 'desde' => '2020-01-01'])
            ->assertSessionHasErrors(['numero' => 'El número 2607002 ya pertenece a otra institución.']);

        $this->assertSame([['Observadora', '2010-08-15', null]], $this->periodos($udg));
    }

    public function test_la_fecha_no_puede_ser_anterior_al_periodo_actual(): void
    {
        $udg = $this->registrarObservadora();

        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/participacion", ['participacion' => 'Afiliada', 'numero' => '1400001', 'desde' => '2009-01-01'])
            ->assertSessionHasErrors(['desde' => 'La fecha no puede ser anterior a cuando empezó como observadora (15/08/2010).']);
    }

    public function test_una_observadora_desactivada_no_pasa_a_afiliada(): void
    {
        $udg = $this->registrarObservadora();
        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/estado", ['activa' => '0', 'fecha' => '2015-01-01'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/participacion", ['participacion' => 'Afiliada', 'numero' => '1400001', 'desde' => '2020-01-01'])
            ->assertSessionHasErrors(['participacion' => 'Está desactivada. Actívala primero; después podrás hacerla afiliada.']);

        // Editar lo explica con el botón gris
        $this->actingAs($this->admin)->get("/instituciones/{$udg}/edit")
            ->assertSee('boton--bloqueado', false)
            ->assertSee('Está desactivada. Actívala primero; después podrás hacerla afiliada.');
    }

    public function test_pasar_a_afiliada_el_mismo_dia_en_que_empezo_corrige_ese_periodo(): void
    {
        $udg = $this->registrarObservadora();

        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/participacion", ['participacion' => 'Afiliada', 'numero' => '1400001', 'desde' => '2010-08-15'])
            ->assertSessionHasNoErrors();

        $this->assertSame([['Afiliada', '2010-08-15', null]], $this->periodos($udg));
    }

    public function test_al_pasar_a_afiliada_el_sistema_asigna_el_numero_con_su_ano_y_zona(): void
    {
        $udg = $this->registrarObservadora(); // zona 4

        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/participacion", ['participacion' => 'Afiliada', 'numero_modo' => 'automatico', 'desde' => '2022-03-01'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('estado', 'Ahora es afiliada desde el 01/03/2022, con el número de afiliación 2204001.');
    }

    // ---- Consultar (solo lectura) y Editar (el formulario completo) ----

    public function test_la_consulta_es_de_solo_lectura_y_editar_abre_el_formulario_lleno(): void
    {
        $udg = $this->registrarObservadora();

        $this->actingAs($this->admin)->get("/instituciones/{$udg}")->assertOk()
            ->assertSee('href="'.route('instituciones.edit', $udg).'"', false)
            // Lo único que se cambia en la consulta: corregir el historial de razones sociales
            ->assertSee('<dialog id="dialogo-razon-social"', false)
            ->assertDontSee('id="dialogo-estado"', false)
            ->assertDontSee('Pasar a afiliada');

        $this->actingAs($this->admin)->get("/instituciones/{$udg}/edit")->assertOk()
            ->assertSee('value="Universidad de Guadalajara"', false)
            ->assertSee('Registrar cambio de nombre')
            ->assertSee('Pasar a afiliada');
    }

    public function test_editar_guarda_el_formulario_completo_y_regresa_a_la_consulta(): void
    {
        $udg = $this->registrarObservadora();

        $this->actingAs($this->admin)->put("/instituciones/{$udg}", $this->observadoraEditada(['sitio_web' => 'https://www.udg.mx', 'num_ext' => '975', 'zona' => $this->zona(7)]))
            ->assertRedirect("/instituciones/{$udg}")
            ->assertSessionHas('estado', 'Se guardaron los cambios.');

        $institucion = DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $udg)->first();
        $this->assertSame(['https://www.udg.mx', $this->zona(7)], [$institucion->ined_sitio_web, (int) $institucion->ined_id_zona_regional]);
        $this->assertSame('975', DB::table('domicilio')->where('domi_id_domicilio', $institucion->ined_id_domicilio)->value('domi_num_ext'));

        // La razón social se corrige en su campo, sin historial
        $this->actingAs($this->admin)->put("/instituciones/{$udg}", $this->observadoraEditada(['razon_social' => 'Universidad de Guadalajara (UdeG)']))->assertSessionHasNoErrors();
        $this->assertSame([['Universidad de Guadalajara (UdeG)', '2010-08-15', null]], DB::table('institucion_nombre')->where('instn_id_institucion', $udg)
            ->get()->map(fn ($n) => [$n->instn_nombre, $n->instn_fecha_inicio, $n->instn_fecha_fin])->all());
    }

    public function test_editar_corrige_la_participacion_sin_historial(): void
    {
        $udg = $this->registrarObservadora();

        // Sin confirmar que es un error de captura, no se cambia
        $this->actingAs($this->admin)->put("/instituciones/{$udg}", $this->observadoraEditada(['participacion' => 'Afiliada']))
            ->assertSessionHasErrors(['correccion_participacion' => 'Confirma que la participación se capturó mal. Si la institución fue aprobada como afiliada, usa «Pasar a afiliada».']);

        // Se capturó como observadora, pero era afiliada: sin número, se le asigna el siguiente (año y zona del periodo)
        $this->actingAs($this->admin)->put("/instituciones/{$udg}", $this->observadoraEditada(['participacion' => 'Afiliada', 'correccion_participacion' => '1']))
            ->assertSessionHasNoErrors();
        $institucion = DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $udg)->first();
        $this->assertSame('Afiliada', $institucion->ined_participacion);
        $this->assertMatchesRegularExpression('/^1004\d{3}$/', $institucion->ined_num_afiliacion);
        // Se corrige su periodo vigente: el historial no gana un periodo nuevo
        $this->assertSame([['Afiliada', '2010-08-15', null]], $this->periodos($udg));
        $this->assertContains(['Participación (corrección)', 'Observadora', 'Afiliada'], $this->detalles($this->ultimaBitacora()->bita_id_bitacora));

        // Y de regreso: una observadora no tiene número
        $this->actingAs($this->admin)->put("/instituciones/{$udg}", $this->observadoraEditada(['participacion' => 'Observadora', 'correccion_participacion' => '1']))->assertSessionHasNoErrors();
        $this->assertNull(DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $udg)->value('ined_num_afiliacion'));

        // Un campus no puede ser matriz
        $this->actingAs($this->admin)->put("/instituciones/{$udg}", $this->observadoraEditada(['participacion' => 'Matriz', 'tipo' => 'Campus', 'correccion_participacion' => '1']))
            ->assertSessionHasErrors(['tipo' => 'Solo una universidad o una facultad puede ser matriz.']);
    }

    public function test_los_cambios_con_historial_regresan_a_editar(): void
    {
        $udg = $this->registrarObservadora();

        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/razon-social", ['razon_social' => 'Universidad de Guadalajara (UdeG)', 'desde' => '2020-01-01'])
            ->assertRedirect("/instituciones/{$udg}/edit");
        $this->actingAs($this->admin)->patch("/instituciones/{$udg}/participacion", ['participacion' => 'Afiliada', 'numero_modo' => 'automatico', 'desde' => '2021-01-01'])
            ->assertRedirect("/instituciones/{$udg}/edit");
    }

    public function test_una_universidad_o_facultad_con_sedes_no_cambia_de_tipo(): void
    {
        $unam = $this->registrarMatriz();
        $fca = $this->registrarAfiliada($unam);
        $udg = $this->registrarObservadora();
        $campus = fn (int $padre, string $nombre) => $this->registrar(['tipo' => 'Campus', 'universidad' => $padre, 'participacion' => 'Observadora', 'desde' => '2015-01-01',
            'razon_social' => $nombre, 'sector' => 'Publica', 'colonia' => $this->colonia, 'calle' => 'Calle 1', 'num_ext' => '1', 'zona' => $this->zona(4)]);
        $campus($unam, 'Campus Norte');
        $campus($fca, 'Campus Sur');

        // La universidad tiene facultades y campus: sigue siendo universidad
        $this->actingAs($this->admin)->put("/instituciones/{$unam}", ['tipo' => 'Facultad', 'universidad' => $udg, 'razon_social' => 'Universidad Nacional Autónoma de México', 'sector' => 'Publica'])
            ->assertSessionHasErrors(['tipo' => 'Tiene facultades o campus, así que sigue siendo universidad.']);

        // La facultad tiene un campus: sigue siendo facultad
        $this->actingAs($this->admin)->put("/instituciones/{$fca}", ['tipo' => 'Campus', 'universidad' => $unam, 'razon_social' => 'Facultad de Contaduría y Administración', 'sector' => 'Publica',
            'colonia' => $this->colonia, 'calle' => 'Av. Universidad', 'num_ext' => '3000', 'zona' => $this->zona(7)])
            ->assertSessionHasErrors(['tipo' => 'Tiene campus, así que sigue siendo facultad.']);

        $tipoDe = fn (int $id) => DB::table('institucion_educativa as i')->join('tipo_institucion_educativa as t', 't.tiie_id_tipo_institucion', '=', 'i.ined_id_tipo_institucion')
            ->where('i.ined_id_institucion_educativa', $id)->value('t.tiie_nombre');
        $this->assertSame(['Universidad', 'Facultad'], [$tipoDe($unam), $tipoDe($fca)]);

        // La base también lo impide: un campus no tiene sedes
        $this->expectExceptionMessage('Tiene facultades o campus registrados: no puede cambiar a ese tipo.');
        DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $fca)
            ->update(['ined_id_tipo_institucion' => DB::table('tipo_institucion_educativa')->where('tiie_nombre', 'Campus')->value('tiie_id_tipo_institucion')]);
    }

    /**
     * El formulario de edición de la observadora, como lo envía la pantalla, con estos cambios.
     *
     * @param  array<string, mixed>  $cambios
     * @return array<string, mixed>
     */
    private function observadoraEditada(array $cambios = []): array
    {
        return $cambios + ['tipo' => 'Universidad', 'razon_social' => 'Universidad de Guadalajara', 'sector' => 'Publica',
            'colonia' => $this->colonia, 'calle' => 'Av. Juárez', 'num_ext' => '976', 'zona' => $this->zona(4)];
    }

    // ---- Ayudas ----

    private function registrarMatriz(): int
    {
        return $this->registrar(['tipo' => 'Universidad', 'participacion' => 'Matriz', 'desde' => '1959-01-01', 'razon_social' => 'Universidad Nacional Autónoma de México', 'sector' => 'Publica', 'sitio_web' => 'https://www.unam.mx']);
    }

    private function registrarAfiliada(int $universidad): int
    {
        return $this->registrar(['tipo' => 'Facultad', 'universidad' => $universidad, 'participacion' => 'Afiliada', 'numero' => '2607002', 'desde' => '1996-03-01',
            'razon_social' => 'Facultad de Contaduría y Administración', 'sector' => 'Publica', 'colonia' => $this->colonia, 'calle' => 'Av. Universidad', 'num_ext' => '3000', 'zona' => $this->zona(7)]);
    }

    private function registrarObservadora(): int
    {
        return $this->registrar(['tipo' => 'Universidad', 'participacion' => 'Observadora', 'desde' => '2010-08-15', 'razon_social' => 'Universidad de Guadalajara', 'sector' => 'Publica',
            'colonia' => $this->colonia, 'calle' => 'Av. Juárez', 'num_ext' => '976', 'zona' => $this->zona(4)]);
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function registrar(array $datos): int
    {
        $this->actingAs($this->admin)->post('/instituciones', $datos)->assertSessionHasNoErrors();

        return (int) DB::table('institucion_nombre')->where('instn_nombre', $datos['razon_social'])->whereNull('instn_fecha_fin')->value('instn_id_institucion');
    }

    private function cambiarNombre(int $id, string $nombre, string $desde): void
    {
        $this->actingAs($this->admin)->patch("/instituciones/{$id}/razon-social", ['razon_social' => $nombre, 'desde' => $desde])->assertSessionHasNoErrors();
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: ?string}>
     */
    private function nombres(int $id): array
    {
        return DB::table('institucion_nombre')->where('instn_id_institucion', $id)->orderBy('instn_fecha_inicio')
            ->get()->map(fn ($n) => [$n->instn_nombre, $n->instn_fecha_inicio, $n->instn_fecha_fin])->all();
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: ?string}>
     */
    private function periodos(int $id): array
    {
        return DB::table('institucion_participacion')->where('inpa_id_institucion', $id)->orderBy('inpa_fecha_inicio')
            ->get()->map(fn ($p) => [$p->inpa_tipo, $p->inpa_fecha_inicio, $p->inpa_fecha_fin])->all();
    }

    /**
     * Nombres de las instituciones que aparecen en la lista (solo las filas de la tabla).
     *
     * @return array<int, string>
     */
    private function filas(string $direccion): array
    {
        preg_match_all('/class="tabla__principal[^"]*">([^<]*)</', $this->actingAs($this->admin)->get($direccion)->assertOk()->getContent(), $coincidencias);

        return array_map('trim', $coincidencias[1]);
    }

    private function zona(int $numero): int
    {
        return (int) DB::table('zona_regional')->where('zore_numero', $numero)->value('zore_id_zona_regional');
    }

    private function ultimaBitacora(): object
    {
        return DB::table('bitacora')->orderByDesc('bita_id_bitacora')->first();
    }

    /**
     * @return array<int, array{0: string, 1: ?string, 2: ?string}>
     */
    private function detalles(int $idBitacora): array
    {
        return DB::table('bitacora_detalle')->where('bide_id_bitacora', $idBitacora)->orderBy('bide_id_detalle')->get()
            ->map(fn (object $d) => [$d->bide_campo, $d->bide_anterior, $d->bide_nuevo])->all();
    }
}
