<?php

namespace Database\Seeders;

use Illuminate\Support\Facades\DB;

/**
 * Para los seeders que llenan catálogos que ANFECA administra por su nombre
 * (cargos, organizaciones, puestos de los directorios): solo trabajan al
 * instalar. En cuanto existe una cuenta de usuario, el sistema ya está en uso
 * y esos datos se cambian desde las pantallas (así quedan en la bitácora);
 * el seeder avisa y no toca nada. Así, si se renombra un cargo en la
 * reestructuración, correr el seeder por error no vuelve a crear el anterior.
 */
trait SoloAlInstalar
{
    protected function sistemaEnUso(string $catalogo): bool
    {
        if (! DB::table('usuario')->exists()) {
            return false;
        }

        $this->command?->warn("El sistema ya está en uso: {$catalogo} no se modifica con este seeder. Los cambios se hacen desde las pantallas del sistema.");

        return true;
    }
}
