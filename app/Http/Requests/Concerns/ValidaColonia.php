<?php

namespace App\Http\Requests\Concerns;

use App\Rules\TextoSeguro;
use App\Support\TextoCatalogo;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * La colonia de un domicilio: una del catálogo de Correos (su número) o,
 * si no aparece en la lista del código postal, una escrita a mano
 * (colonia = "otra-<municipio>" y su nombre en colonia_otra). La escrita se
 * guarda solo para ese código postal y ese municipio; el catálogo de Correos
 * no cambia (ver DomicilioService::coloniaEscrita).
 */
trait ValidaColonia
{
    /**
     * Reglas de colonia, colonia_otra y codigo_postal.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function reglasDeColonia(bool $obligatoria): array
    {
        $escrita = $this->municipioDeColoniaEscrita() !== null;

        return [
            'colonia' => [Rule::requiredIf($obligatoria), 'nullable', function (string $atributo, mixed $valor, Closure $falla) use ($escrita): void {
                if ($escrita) {
                    // El municipio debe ser de ese código postal
                    $valido = DB::table('colonia')->where('colo_codigo_postal', (string) $this->input('codigo_postal'))
                        ->where('colo_id_alcaldia_municipio', $this->municipioDeColoniaEscrita())->exists();
                    if (! $valido) {
                        $falla('Escribe un código postal válido y vuelve a elegir «Otra colonia».');
                    }
                } elseif (! ctype_digit((string) $valor) || ! DB::table('colonia')->where('colo_id_colonia', (int) $valor)->exists()) {
                    $falla('Elige una colonia de la lista.');
                }
            }],
            'colonia_otra' => [Rule::requiredIf($escrita), Rule::excludeIf(! $escrita), 'nullable', 'string', new TextoSeguro, 'max:100'],
            'codigo_postal' => [Rule::requiredIf($escrita), 'nullable', 'string', 'regex:/^[0-9]{5}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function mensajesDeColonia(): array
    {
        return [
            'colonia.required' => 'Escribe el código postal y elige la colonia.',
            'colonia_otra.required' => 'Escribe el nombre de la colonia.',
            'colonia_otra.max' => 'El nombre de la colonia puede tener hasta 100 caracteres.',
            'codigo_postal.regex' => 'El código postal tiene 5 números.',
        ];
    }

    /**
     * La colonia lista para DomicilioService: su número, o lo necesario para
     * guardar la escrita a mano.
     *
     * @param  array<string, mixed>  $datos  validados
     * @return int|array{codigo_postal: string, municipio: int, nombre: string}
     */
    protected function coloniaElegida(array $datos): int|array
    {
        $municipio = $this->municipioDeColoniaEscrita();

        return $municipio === null ? (int) $datos['colonia'] : [
            'codigo_postal' => (string) $datos['codigo_postal'],
            'municipio' => $municipio,
            'nombre' => TextoCatalogo::limpiar($datos['colonia_otra']),
        ];
    }

    /** El municipio de "otra-<municipio>", o null si se eligió una colonia de la lista. */
    private function municipioDeColoniaEscrita(): ?int
    {
        return preg_match('/^otra-([0-9]{1,9})$/', (string) $this->input('colonia'), $m) ? (int) $m[1] : null;
    }
}
