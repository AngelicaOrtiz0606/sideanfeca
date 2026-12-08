<?php

namespace App\Http\Requests\Instituciones;

use App\Rules\TextoSeguro;
use App\Services\Instituciones\InstitucionService;
use App\Support\TextoCatalogo;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/**
 * Corregir una razón social del historial (un error de captura): cómo está
 * escrita y sus fechas. Las razones sociales van una tras otra sin huecos:
 * al mover el inicio se mueve el fin de la anterior, y al mover el fin se
 * mueve el inicio de la siguiente. Ninguna puede quedarse sin días.
 * La vigente no tiene fin. Los errores van en su propia bolsa.
 */
class CorreccionRazonSocialRequest extends FormRequest
{
    protected $errorBag = 'razon';

    public function authorize(): bool
    {
        return true; // El privilegio ya lo revisa la ruta
    }

    /** Un periodo que no es de esa institución no existe para ella. */
    protected function prepareForValidation(): void
    {
        abort_if($this->periodos()['actual'] === null, 404);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $vigente = $this->periodos()['actual']?->hasta === null;

        return [
            'nombre' => ['required', 'string', new TextoSeguro, 'max:200'],
            'desde' => ['required', 'date', 'after_or_equal:1900-01-01', 'before_or_equal:today'],
            'hasta' => [$vigente ? 'prohibited' : 'required', 'date', 'after_or_equal:desde', 'before_or_equal:today'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                ['anterior' => $anterior, 'actual' => $actual, 'siguiente' => $siguiente] = $this->periodos();

                $desde = (string) $this->input('desde');
                $hasta = $actual->hasta === null ? null : (string) $this->input('hasta');
                if ($anterior !== null && ! $validator->errors()->has('desde') && $desde <= $anterior->desde) {
                    $validator->errors()->add('desde', "Debe ser después del {$this->fecha($anterior->desde)}, cuando empezó «{$anterior->nombre}»; si no, esa razón social se quedaría sin días.");
                }
                // La siguiente empieza al día siguiente: debe conservar al menos un día (la vigente, hasta hoy)
                if ($siguiente !== null && $hasta !== null && ! $validator->errors()->has('hasta')) {
                    $limite = $siguiente->hasta ?? now()->toDateString();
                    if ($hasta >= $limite) {
                        $validator->errors()->add('hasta', ($siguiente->hasta === null ? 'Debe ser antes de hoy' : "Debe ser antes del {$this->fecha($limite)}")
                            ."; si no, «{$siguiente->nombre}» se quedaría sin días.");
                    }
                }

                $nombre = TextoCatalogo::limpiar((string) $this->input('nombre'));
                if (! $validator->errors()->has('nombre') && $actual->hasta === null && TextoCatalogo::clave($nombre) !== TextoCatalogo::clave($actual->nombre)) {
                    // Dos universidades no se llaman igual; facultades y campus sí pueden
                    $tipo = DB::table('institucion_educativa as i')->join('tipo_institucion_educativa as t', 't.tiie_id_tipo_institucion', '=', 'i.ined_id_tipo_institucion')
                        ->where('i.ined_id_institucion_educativa', (int) $this->route('institucion'))->value('t.tiie_nombre');
                    $repetida = $tipo === 'Universidad' ? app(InstitucionService::class)->universidadRepetida($nombre, (int) $this->route('institucion')) : null;
                    if ($repetida !== null) {
                        $validator->errors()->add('nombre', "Ya existe la universidad «{$repetida}».");
                    }
                }

                if (! $validator->errors()->any() && $nombre === $actual->nombre && $desde === $actual->desde && $hasta === $actual->hasta) {
                    $validator->errors()->add('nombre', 'No cambió nada.');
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
            'nombre.required' => 'Escribe la razón social.',
            'nombre.max' => 'La razón social puede tener hasta 200 caracteres.',
            'desde.required' => 'Escribe desde cuándo se usó.',
            'desde.date' => 'Escribe una fecha válida.',
            'desde.after_or_equal' => 'La fecha no puede ser anterior a 1900.',
            'desde.before_or_equal' => 'La fecha no puede ser futura.',
            'hasta.required' => 'Escribe el último día en que se usó.',
            'hasta.prohibited' => 'Es la razón social vigente: no tiene último día. Si la institución cambió de nombre, usa «Registrar cambio de nombre» en Editar.',
            'hasta.date' => 'Escribe una fecha válida.',
            'hasta.after_or_equal' => 'El último día no puede ser anterior a su inicio.',
            'hasta.before_or_equal' => 'La fecha no puede ser futura.',
        ];
    }

    public function nombre(): string
    {
        return TextoCatalogo::limpiar((string) $this->validated('nombre'));
    }

    public function hasta(): ?string
    {
        return $this->periodos()['actual']?->hasta === null ? null : (string) $this->validated('hasta');
    }

    /**
     * @return array{anterior: ?object, actual: ?object, siguiente: ?object}
     */
    public function periodos(): array
    {
        return app(InstitucionService::class)->periodoDeRazonSocial((int) $this->route('institucion'), (int) $this->route('periodo'));
    }

    private function fecha(string $dia): string
    {
        return date('d/m/Y', strtotime($dia));
    }
}
