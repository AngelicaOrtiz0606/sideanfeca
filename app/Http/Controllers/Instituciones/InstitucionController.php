<?php

namespace App\Http\Controllers\Instituciones;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalogos\EliminarRequest;
use App\Http\Requests\Instituciones\CorreccionRazonSocialRequest;
use App\Http\Requests\Instituciones\EstadoInstitucionRequest;
use App\Http\Requests\Instituciones\InstitucionRequest;
use App\Http\Requests\Instituciones\ParticipacionRequest;
use App\Http\Requests\Instituciones\RazonSocialRequest;
use App\Services\Instituciones\ExportacionInstituciones;
use App\Services\Instituciones\InstitucionService;
use App\Support\Paginacion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Instituciones (privilegio gestionar_instituciones, revisado en la ruta).
 * Registrar va en pantalla propia, paso a paso. Se consultan por pestañas y
 * cada sección de la consulta se edita en su propia ventana.
 * Se desactivan (conservan su número); solo se borran si no tienen personas,
 * sedes ni puestos (por ejemplo, una captura por error).
 */
class InstitucionController extends Controller
{
    public function __construct(private readonly InstitucionService $instituciones) {}

    public function index(Request $request): View
    {
        $filtros = $this->filtros($request);

        return view('instituciones.index', [
            'instituciones' => $this->instituciones->listado($filtros),
            'filtros' => $filtros,
            'participaciones' => InstitucionService::PARTICIPACIONES,
            'tipos' => InstitucionService::TIPOS,
            'universidades' => $this->instituciones->universidadesParaFiltro(),
            // Todas: en la ventana "Más filtros" la lista se acota al elegir la universidad
            'facultades' => $this->instituciones->facultadesParaFiltro(),
            'zonas' => $this->zonas(),
            'anios' => $this->instituciones->anios(),
            'motivos' => EliminarRequest::MOTIVOS,
            'camposCsv' => ExportacionInstituciones::CAMPOS,
            'camposPredeterminados' => ExportacionInstituciones::PREDETERMINADOS,
        ]);
    }

    /**
     * Las instituciones de la lista, con sus filtros (todas, no solo la
     * página), en CSV con los campos elegidos (UTF-8 con BOM para Excel).
     */
    public function csv(Request $request, ExportacionInstituciones $exportacion): StreamedResponse
    {
        $campos = array_values(array_intersect(array_keys(ExportacionInstituciones::CAMPOS), (array) $request->query('campos', [])));
        $campos = $campos === [] ? ExportacionInstituciones::PREDETERMINADOS : $campos;
        $filtros = $this->filtros($request);

        return response()->streamDownload(function () use ($exportacion, $campos, $filtros): void {
            $salida = fopen('php://output', 'w');
            fwrite($salida, "\u{FEFF}");
            fputcsv($salida, $exportacion->encabezados($campos), escape: '');
            foreach ($exportacion->renglones($filtros, $campos) as $renglon) {
                fputcsv($salida, array_map($this->seguroParaHojaDeCalculo(...), $renglon), escape: '');
            }
            fclose($salida);
        }, 'instituciones-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Filtros válidos de la lista (lo demás se ignora). Universidad y
     * facultad van en cascada: si la facultad elegida no es de la
     * universidad elegida (por ejemplo, porque se cambió la universidad),
     * la facultad se quita.
     *
     * @return array{texto: ?string, tipo: ?string, universidad: ?int, facultad: ?int, participacion: ?string, zona: ?int, estado: ?string, anio: ?int}
     */
    private function filtros(Request $request): array
    {
        $universidad = ctype_digit((string) $request->query('universidad')) ? (int) $request->query('universidad') : null;
        $facultad = ctype_digit((string) $request->query('facultad')) ? (int) $request->query('facultad') : null;
        if ($facultad !== null && $universidad !== null
            && $this->instituciones->facultadesParaFiltro($universidad)->doesntContain(fn (object $f) => (int) $f->id === $facultad)) {
            $facultad = null;
        }

        return [
            'texto' => trim((string) $request->query('texto')) ?: null,
            'tipo' => in_array($request->query('tipo'), InstitucionService::TIPOS, true) ? $request->query('tipo') : null,
            'universidad' => $universidad,
            'facultad' => $facultad,
            'participacion' => in_array($request->query('participacion'), InstitucionService::PARTICIPACIONES, true) ? $request->query('participacion') : null,
            'zona' => ctype_digit((string) $request->query('zona')) ? (int) $request->query('zona') : null,
            'estado' => in_array($request->query('estado'), ['activas', 'desactivadas'], true) ? $request->query('estado') : null,
            'anio' => ctype_digit((string) $request->query('anio')) ? (int) $request->query('anio') : null,
        ];
    }

    /** Un texto que empieza con = + - @ se toma como fórmula en Excel: se le antepone un apóstrofo. */
    private function seguroParaHojaDeCalculo(?string $valor): string
    {
        $valor = (string) $valor;

        return preg_match('/^[=+\-@\t\r]/', $valor) ? "'".$valor : $valor;
    }

    public function create(): View
    {
        return $this->formulario(null);
    }

    /**
     * Editar: el mismo formulario del registro, ya lleno. Desde aquí también
     * se registran el cambio de nombre y el paso a afiliada (con historial).
     */
    public function edit(int $institucion): View
    {
        $encontrada = $this->instituciones->buscar($institucion);
        abort_if($encontrada === null, 404);

        return $this->formulario($encontrada);
    }

    public function store(InstitucionRequest $request): RedirectResponse
    {
        $datos = $request->datos();
        $id = $this->instituciones->registrar($request->user(), $datos);
        $numero = $this->instituciones->buscar($id)?->numero;

        $mensaje = "Se registró {$datos['razon_social']}".($numero ? " con el número de afiliación {$numero}" : '').'.';

        return redirect()->route('instituciones.index')->with('estado', $mensaje);
    }

    /**
     * Consulta (solo lectura, salvo corregir el historial de razones
     * sociales): pestañas General, Personas, Participación, Razón social y
     * Sedes (en una universidad) o Campus (en una facultad).
     */
    public function show(Request $request, int $institucion): View
    {
        $encontrada = $this->instituciones->buscar($institucion);
        abort_if($encontrada === null, 404);

        // Una universidad tiene facultades y campus; una facultad, campus
        $conSedes = in_array($encontrada->tipo, ['Universidad', 'Facultad'], true);
        $pestanas = ['general' => 'General', 'personas' => 'Personas', 'participacion' => 'Participación', 'razon-social' => 'Razón social']
            + ($conSedes ? ['sedes' => $encontrada->tipo === 'Facultad' ? 'Campus' : 'Sedes'] : []);
        $pestana = array_key_exists((string) $request->query('pestana'), $pestanas) ? (string) $request->query('pestana') : 'general';

        return view('instituciones.consulta', [
            'institucion' => $encontrada,
            'pestanas' => $pestanas,
            'pestana' => $pestana,
            'participaciones' => $this->instituciones->historialParticipacion($institucion),
            'nombres' => $this->instituciones->historialNombres($institucion),
            'sedes' => Paginacion::de($conSedes ? $this->instituciones->sedes($institucion) : collect(), 'pagina_sedes'),
            'personas' => Paginacion::de($this->instituciones->personas($institucion), 'pagina_personas'),
            'sectores' => InstitucionService::SECTORES,
        ]);
    }

    public function cambiarRazonSocial(RazonSocialRequest $request, int $institucion): RedirectResponse
    {
        $encontrada = $this->instituciones->buscar($institucion);
        abort_if($encontrada === null, 404);

        $nombre = $request->razonSocial();
        $desde = (string) $request->validated('desde');
        $this->instituciones->cambiarRazonSocial($request->user(), $institucion, $nombre, $desde);

        return redirect()->route('instituciones.edit', $institucion)
            ->with('estado', 'Se registró el cambio de razón social desde el '.date('d/m/Y', strtotime($desde)).'.');
    }

    /**
     * Corrige una razón social del historial (un error de captura): cómo está
     * escrita y sus fechas; las vecinas se mueven para no dejar huecos.
     */
    public function corregirRazonSocial(CorreccionRazonSocialRequest $request, int $institucion, int $periodo): RedirectResponse
    {
        $this->instituciones->corregirRazonSocial($request->user(), $institucion, $periodo, $request->nombre(), (string) $request->validated('desde'), $request->hasta());

        return redirect()->route('instituciones.show', ['institucion' => $institucion, 'pestana' => 'razon-social'])
            ->with('estado', 'Se corrigió la razón social del historial. Queda en la bitácora como error de captura.');
    }

    public function cambiarParticipacion(ParticipacionRequest $request, int $institucion): RedirectResponse
    {
        $encontrada = $request->institucion();
        abort_if($encontrada === null, 404);

        $participacion = (string) $request->validated('participacion');
        $desde = (string) $request->validated('desde');
        $this->instituciones->cambiarParticipacion($request->user(), $institucion, $participacion, $request->numero(), $desde);

        return redirect()->route('instituciones.edit', $institucion)
            ->with('estado', 'Ahora es afiliada desde el '.date('d/m/Y', strtotime($desde)).', con el número de afiliación '.$this->instituciones->buscar($institucion)?->numero.'.');
    }

    public function update(InstitucionRequest $request, int $institucion): RedirectResponse
    {
        abort_if($this->instituciones->buscar($institucion) === null, 404);

        $this->instituciones->actualizar($request->user(), $institucion, $request->datos());

        return redirect()->route('instituciones.show', $institucion)->with('estado', 'Se guardaron los cambios.');
    }

    public function cambiarEstado(EstadoInstitucionRequest $request, int $institucion): RedirectResponse
    {
        $encontrada = $this->instituciones->buscar($institucion);
        abort_if($encontrada === null, 404);

        $activa = $request->boolean('activa');
        $fecha = (string) $request->validated('fecha');
        $this->instituciones->cambiarEstado($request->user(), $institucion, $activa, $fecha);

        $dia = date('d/m/Y', strtotime($fecha));

        return back()->with('estado', $activa
            ? "Se activó {$encontrada->nombre}: vuelve a participar desde el {$dia}."
            : "Se desactivó {$encontrada->nombre}: dejó de participar el {$dia}. Conserva su número y su historial.");
    }

    public function destroy(EliminarRequest $request, int $institucion): RedirectResponse
    {
        $encontrada = $this->instituciones->buscar($institucion);
        abort_if($encontrada === null, 404);

        if (! $this->instituciones->eliminar($request->user(), $institucion, $request->motivo())) {
            return redirect()->route('instituciones.index')
                ->with('aviso', $this->instituciones->motivoParaNoBorrar($institucion) ?? 'No se pudo borrar la institución.');
        }

        return redirect()->route('instituciones.index')->with('estado', "Se borró {$encontrada->nombre}.");
    }

    private function formulario(?object $institucion): View
    {
        return view('instituciones.formulario', [
            'institucion' => $institucion,
            'tipos' => InstitucionService::TIPOS,
            'participaciones' => InstitucionService::PARTICIPACIONES,
            'sectores' => InstitucionService::SECTORES,
            'universidades' => $this->instituciones->padresPosibles($institucion?->universidad_id)->reject(fn ($u) => $u->id === $institucion?->id)->values(),
            'numerosUsados' => $this->instituciones->numerosUsados(),
            'zonas' => $this->zonas(),
            'motivoTipo' => $institucion ? $this->instituciones->motivoParaNoCambiarTipo($institucion) : null,
            'inicios' => $institucion ? $this->instituciones->iniciosVigentes($institucion->id) : null,
            'posibles' => $institucion ? $this->instituciones->participacionesPosibles($institucion) : [],
            'motivoParticipacion' => $institucion ? $this->instituciones->motivoParaNoCambiarParticipacion($institucion) : null,
        ]);
    }

    private function zonas()
    {
        return DB::table('zona_regional')->orderBy('zore_numero')->get(['zore_id_zona_regional as id', 'zore_numero as numero', 'zore_nombre as nombre']);
    }
}
