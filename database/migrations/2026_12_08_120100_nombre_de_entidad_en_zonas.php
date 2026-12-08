<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Nombre con el que una entidad federativa aparece en las pantallas de zonas
 * regionales. ANFECA nombra así a algunas (en la Zona 4, «Guadalajara» en
 * lugar de «Jalisco»). Los domicilios siguen usando el nombre oficial del
 * catálogo (ENFE_NOMBRE). Vacío = se usa el nombre oficial.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table ENTIDAD_FEDERATIVA add column ENFE_NOMBRE_EN_ZONA VARCHAR(60) null;
            comment on column ENTIDAD_FEDERATIVA.ENFE_NOMBRE_EN_ZONA is
                'Nombre en las pantallas de zonas (vacío = ENFE_NOMBRE). Los domicilios usan siempre ENFE_NOMBRE.';
            update ENTIDAD_FEDERATIVA set ENFE_NOMBRE_EN_ZONA = 'Guadalajara'
             where ENFE_CLAVE = '14' and ENFE_NOMBRE_EN_ZONA is null;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('alter table ENTIDAD_FEDERATIVA drop column ENFE_NOMBRE_EN_ZONA;');
    }
};
