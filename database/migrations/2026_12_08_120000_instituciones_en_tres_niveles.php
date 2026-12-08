<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Instituciones en tres niveles: Universidad › Facultad › Campus.
 *
 * - Una facultad también puede ser matriz (agrupa a sus campus, sin número).
 *   Como pertenece a una universidad, una matriz ya puede tener padre; lo que
 *   nunca tiene es número de afiliación.
 * - Un campus pertenece a una universidad o a una facultad.
 * - Una facultad siempre pertenece a una universidad.
 * - Un campus no tiene sedes, y una institución con facultades debe seguir
 *   siendo universidad.
 *
 * Que la universidad (o facultad) padre sea matriz lo revisa Laravel, para no
 * bloquear la edición de registros que ya existían antes de esta regla.
 * No cambia ningún dato.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table INSTITUCION_EDUCATIVA drop constraint CKC_INED_MATRIZ;
            alter table INSTITUCION_EDUCATIVA add constraint CKC_INED_MATRIZ check (
                INED_PARTICIPACION <> 'Matriz' or INED_NUM_AFILIACION is null
            );

            create or replace function validar_institucion()
            returns trigger as $$
            declare
                v_tipo       varchar(15);
                v_tipo_padre varchar(15);
            begin
                select TIIE_NOMBRE into v_tipo
                from TIPO_INSTITUCION_EDUCATIVA
                where TIIE_ID_TIPO_INSTITUCION = new.INED_ID_TIPO_INSTITUCION;

                if new.INED_PARTICIPACION = 'Matriz' and v_tipo not in ('Universidad', 'Facultad') then
                    raise exception 'Solo una universidad o una facultad puede ser matriz.';
                end if;

                if v_tipo in ('Facultad', 'Campus') then
                    if new.INED_ID_INSTITUCION_PADRE is null then
                        raise exception 'Facultades y campus deben pertenecer a una universidad.';
                    end if;

                    select t.TIIE_NOMBRE into v_tipo_padre
                    from INSTITUCION_EDUCATIVA i
                    join TIPO_INSTITUCION_EDUCATIVA t
                      on t.TIIE_ID_TIPO_INSTITUCION = i.INED_ID_TIPO_INSTITUCION
                    where i.INED_ID_INSTITUCION_EDUCATIVA = new.INED_ID_INSTITUCION_PADRE;

                    if v_tipo = 'Facultad' and v_tipo_padre <> 'Universidad' then
                        raise exception 'Una facultad debe pertenecer a una universidad.';
                    end if;

                    if v_tipo = 'Campus' and v_tipo_padre not in ('Universidad', 'Facultad') then
                        raise exception 'Un campus debe pertenecer a una universidad o a una facultad.';
                    end if;
                elsif new.INED_ID_INSTITUCION_PADRE is not null then
                    raise exception 'Solo facultades y campus pueden pertenecer a otra institución.';
                end if;

                -- Lo que ya depende de ella: un campus no tiene sedes, y quien tiene facultades es universidad
                if tg_op = 'UPDATE' and v_tipo <> 'Universidad' and exists (
                    select 1
                    from INSTITUCION_EDUCATIVA h
                    join TIPO_INSTITUCION_EDUCATIVA th
                      on th.TIIE_ID_TIPO_INSTITUCION = h.INED_ID_TIPO_INSTITUCION
                    where h.INED_ID_INSTITUCION_PADRE = new.INED_ID_INSTITUCION_EDUCATIVA
                      and (th.TIIE_NOMBRE = 'Facultad' or v_tipo = 'Campus')
                ) then
                    raise exception 'Tiene facultades o campus registrados: no puede cambiar a ese tipo.';
                end if;

                return new;
            end;
            $$ language plpgsql;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            alter table INSTITUCION_EDUCATIVA drop constraint CKC_INED_MATRIZ;
            alter table INSTITUCION_EDUCATIVA add constraint CKC_INED_MATRIZ check (
                INED_PARTICIPACION <> 'Matriz'
                or (INED_NUM_AFILIACION is null and INED_ID_INSTITUCION_PADRE is null)
            );

            create or replace function validar_institucion()
            returns trigger as $$
            declare
                v_tipo       varchar(15);
                v_tipo_padre varchar(15);
            begin
                select TIIE_NOMBRE into v_tipo
                from TIPO_INSTITUCION_EDUCATIVA
                where TIIE_ID_TIPO_INSTITUCION = new.INED_ID_TIPO_INSTITUCION;

                if new.INED_PARTICIPACION = 'Matriz' and v_tipo <> 'Universidad' then
                    raise exception 'Solo una universidad puede ser matriz.';
                end if;

                if v_tipo in ('Facultad', 'Campus') then
                    if new.INED_ID_INSTITUCION_PADRE is null then
                        raise exception 'Facultades y campus deben pertenecer a una universidad.';
                    end if;

                    select t.TIIE_NOMBRE into v_tipo_padre
                    from INSTITUCION_EDUCATIVA i
                    join TIPO_INSTITUCION_EDUCATIVA t
                      on t.TIIE_ID_TIPO_INSTITUCION = i.INED_ID_TIPO_INSTITUCION
                    where i.INED_ID_INSTITUCION_EDUCATIVA = new.INED_ID_INSTITUCION_PADRE;

                    if v_tipo_padre <> 'Universidad' then
                        raise exception 'El padre de una facultad o campus debe ser una universidad.';
                    end if;
                elsif new.INED_ID_INSTITUCION_PADRE is not null then
                    raise exception 'Solo facultades y campus pueden tener una universidad padre.';
                end if;

                return new;
            end;
            $$ language plpgsql;
            SQL);
    }
};
