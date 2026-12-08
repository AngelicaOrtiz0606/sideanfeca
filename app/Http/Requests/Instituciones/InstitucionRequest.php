<?php

namespace App\Http\Requests\Instituciones;

use App\Http\Requests\Concerns\ValidaColonia;
use App\Rules\NoRepetidoEnCatalogo;
use App\Rules\TextoSeguro;
use App\Services\Instituciones\InstitucionService;
use App\Support\TextoCatalogo;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Registro y edición de una institución (sección 4 del documento):
 * - Matriz: una universidad o una facultad que agrupa a sus sedes; sin número;
 *   domicilio y zona opcionales.
 * - Afiliada: número de 7 dígitos sin repetirse; domicilio y zona obligatorios.
 * - Observadora: sin número; domicilio y zona obligatorios.
 * - Tres niveles: una facultad pertenece a una universidad matriz; un campus,
 *   a una universidad matriz o a una facultad (campo «universidad»: a qué
 *   pertenece). Al editar se respeta la que ya tenía.
 * - Dos universidades no se llaman igual; facultades y campus sí pueden.
 *
 * Al editar, la participación no se cambia aquí (tiene su propia acción con
 * historial): se usa la que la institución tiene hoy.
 */
class InstitucionRequest extends FormRequest
{
    use ValidaColonia;

    private ?object $actual = null;

    /**
     * La institución tal como está hoy (solo al editar).
     */
    public function actual(): ?object
    {
        $id = $this->idInstitucion();

        return $id === null ? null : ($this->actual ??= app(InstitucionService::class)->buscar($id));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $id = $this->idInstitucion();
        $participacion = $this->participacion();
        $conDomicilio = $participacion !== 'Matriz' || $this->filled('colonia') || $this->filled('calle') || $this->filled('num_ext');

        return [
            'tipo' => ['required', Rule::in(InstitucionService::TIPOS)],
            'universidad' => [
                Rule::requiredIf(in_array($this->input('tipo'), ['Facultad', 'Campus'], true)),
                Rule::prohibitedIf($this->input('tipo') === 'Universidad'),
                'nullable', 'integer',
                Rule::exists('institucion_educativa', 'ined_id_institucion_educativa'),
            ],
            // Al editar se puede corregir (un error de captura); el cambio con historial tiene su propia acción
            'participacion' => [$id === null ? 'required' : 'nullable', Rule::in(InstitucionService::PARTICIPACIONES)],
            'desde' => $id === null ? ['required', 'date', 'after_or_equal:1900-01-01', 'before_or_equal:today'] : ['prohibited'],
            'numero_modo' => ['nullable', Rule::in(['automatico', 'manual'])],
            'numero' => [
                Rule::excludeIf($this->numeroAutomatico()),
                // Al corregir a afiliada una que no lo era, el número puede ir vacío: se asigna el siguiente
                Rule::requiredIf($participacion === 'Afiliada' && ($id === null || $this->actual()?->participacion === 'Afiliada')),
                Rule::prohibitedIf($participacion !== 'Afiliada' && $participacion !== null),
                'nullable', 'string', 'regex:/^[0-9]{7}$/',
                new NoRepetidoEnCatalogo('institucion_educativa', 'ined_num_afiliacion', 'ined_id_institucion_educativa', $id, 'El número :existente ya pertenece a otra institución.'),
            ],
            'razon_social' => ['required', 'string', new TextoSeguro, 'max:200'],
            'sector' => ['required', Rule::in(array_keys(InstitucionService::SECTORES))],
            'sitio_web' => ['nullable', 'string', 'max:200', 'url:http,https'],
            'zona' => [Rule::requiredIf($participacion !== 'Matriz'), 'nullable', 'integer', Rule::exists('zona_regional', 'zore_id_zona_regional')],
            ...$this->reglasDeColonia($conDomicilio),
            'calle' => [Rule::requiredIf($conDomicilio), 'nullable', 'string', new TextoSeguro, 'max:100'],
            'num_ext' => [Rule::requiredIf($conDomicilio), 'nullable', 'string', new TextoSeguro, 'max:20'],
            'num_int' => ['nullable', 'string', new TextoSeguro, 'max:60'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $instituciones = app(InstitucionService::class);
                $tipo = $this->input('tipo');
                $actual = $this->actual();

                if ($this->participacion() === 'Matriz' && $tipo === 'Campus' && ! $validator->errors()->has('tipo')) {
                    $validator->errors()->add('tipo', 'Solo una universidad o una facultad puede ser matriz.');
                }

                $id = $this->idInstitucion();
                $padre = (int) $this->input('universidad');
                if ($id !== null && $padre === $id) {
                    $validator->errors()->add('universidad', 'Una institución no puede pertenecer a sí misma.');
                } elseif (in_array($tipo, ['Facultad', 'Campus'], true) && $padre > 0 && ! $validator->errors()->has('universidad')) {
                    $motivo = $instituciones->motivoParaNoPertenecer($tipo, $padre, $actual?->universidad_id);
                    if ($motivo !== null) {
                        $validator->errors()->add('universidad', $motivo);
                    }
                }

                // Dos universidades no se llaman igual; facultades y campus sí (una en cada región)
                if ($tipo === 'Universidad' && ! $validator->errors()->has('razon_social') && is_string($this->input('razon_social'))) {
                    $repetida = $instituciones->universidadRepetida(TextoCatalogo::limpiar($this->input('razon_social')), $id);
                    if ($repetida !== null) {
                        $validator->errors()->add('razon_social', "Ya existe la universidad «{$repetida}».");
                    }
                }

                // Una universidad matriz con sedes sigue siendo matriz: sus facultades dependen de ella
                if ($actual !== null && $actual->tipo === 'Universidad' && $actual->participacion === 'Matriz'
                    && $this->participacion() !== 'Matriz' && $instituciones->cuantasSedes($actual->id) > 0) {
                    $validator->errors()->add('participacion', 'Tiene facultades o campus registrados, así que sigue siendo matriz.');
                }

                // Cambiar la participación al editar es corregir un error de captura: se confirma
                if ($actual !== null && $this->participacion() !== $actual->participacion && ! $this->boolean('correccion_participacion')) {
                    $validator->errors()->add('correccion_participacion', 'Confirma que la participación se capturó mal. Si la institución fue aprobada como afiliada, usa «Pasar a afiliada».');
                }

                if ($actual !== null && $this->input('tipo') !== $actual->tipo && ! $validator->errors()->has('tipo')) {
                    $motivo = $instituciones->motivoParaNoCambiarTipo($actual);
                    if ($motivo !== null) {
                        $validator->errors()->add('tipo', $motivo);
                    }
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tipo.required' => 'Elige el tipo de institución.',
            'universidad.required' => 'Elige a qué pertenece: la universidad de la facultad, o la universidad o facultad del campus.',
            'universidad.prohibited' => 'Una universidad no pertenece a otra institución.',
            'universidad.exists' => 'Elige una institución de la lista.',
            'participacion.required' => 'Elige la participación: matriz, afiliada u observadora.',
            'desde.required' => 'Escribe desde cuándo participa.',
            'desde.before_or_equal' => 'La fecha desde la que participa no puede ser futura.',
            'numero.required' => 'Una afiliada necesita su número de afiliación de 7 dígitos.',
            'numero.regex' => 'El número de afiliación tiene exactamente 7 dígitos.',
            'numero.prohibited' => 'Solo las afiliadas tienen número de afiliación.',
            'razon_social.required' => 'Escribe la razón social.',
            'razon_social.max' => 'La razón social puede tener hasta 200 caracteres.',
            'sector.required' => 'Elige el sector: pública o privada.',
            'sitio_web.url' => 'El sitio web debe empezar con http:// o https://, por ejemplo https://www.unam.mx.',
            'zona.required' => 'Elige la zona regional.',
            ...$this->mensajesDeColonia(),
            'calle.required' => 'Escribe la calle.',
            'num_ext.required' => 'Escribe el número exterior.',
        ];
    }

    /**
     * Datos listos para InstitucionService (textos sin espacios de sobra).
     *
     * @return array<string, mixed>
     */
    public function datos(): array
    {
        $datos = $this->validated();
        $conDomicilio = ! empty($datos['colonia']);

        return [
            'tipo' => $datos['tipo'],
            'universidad' => in_array($datos['tipo'], ['Facultad', 'Campus'], true) ? (int) $datos['universidad'] : null,
            'participacion' => $this->participacion(),
            'desde' => $datos['desde'] ?? null,
            // Null en una afiliada nueva = el servicio asigna el siguiente consecutivo al guardar
            'numero' => $this->participacion() === 'Afiliada' && ! $this->numeroAutomatico() ? (($datos['numero'] ?? null) ?: null) : null,
            'razon_social' => TextoCatalogo::limpiar($datos['razon_social']),
            'sector' => $datos['sector'],
            'sitio_web' => ($datos['sitio_web'] ?? null) ?: null,
            'zona' => isset($datos['zona']) ? (int) $datos['zona'] : null,
            'domicilio' => $conDomicilio ? [
                'colonia' => $this->coloniaElegida($datos),
                'calle' => TextoCatalogo::limpiar($datos['calle']),
                'num_ext' => TextoCatalogo::limpiar($datos['num_ext']),
                'num_int' => TextoCatalogo::limpiar($datos['num_int'] ?? null) ?: null,
            ] : null,
        ];
    }

    /**
     * Participación que manda: la elegida (al registrar o al corregirla al
     * editar); si no viene una válida al editar, la actual.
     */
    public function participacion(): ?string
    {
        $elegida = $this->input('participacion');
        if (in_array($elegida, InstitucionService::PARTICIPACIONES, true)) {
            return $elegida;
        }

        $id = $this->idInstitucion();

        return $id === null ? null : DB::table('institucion_educativa')->where('ined_id_institucion_educativa', $id)->value('ined_participacion');
    }

    /**
     * Al registrar una afiliada, el número lo asigna el sistema (año + zona +
     * consecutivo) salvo que se elija "Escribir el número" (numero_modo=manual).
     * Si no se envía el modo, se toma como manual cuando ya trae un número.
     */
    public function numeroAutomatico(): bool
    {
        if ($this->idInstitucion() !== null || $this->participacion() !== 'Afiliada') {
            return false;
        }

        $modo = $this->input('numero_modo');

        return $modo === 'automatico' || ($modo === null && blank($this->input('numero')));
    }

    private function idInstitucion(): ?int
    {
        $id = $this->route('institucion');

        return $id === null ? null : (int) $id;
    }
}
