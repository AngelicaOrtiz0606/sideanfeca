{{--
    Descargar las instituciones en CSV: se eligen los campos (agrupados) y se
    descargan todas las de la lista con sus filtros actuales, no solo la
    página que se ve. Incluye las desactivadas, salvo que se filtre por estado.
    descarga-campos.js: Marcar todos / Quitar todos y cerrar al descargar.
    Parámetros: $camposCsv (clave => [encabezado, grupo]), $camposPredeterminados, $filtros.
--}}
<dialog id="dialogo-csv" class="dialogo dialogo--amplio" aria-labelledby="dialogo-csv-titulo">
    <form method="GET" action="{{ route('instituciones.csv') }}" class="formulario" data-descarga-campos>
        @foreach (collect($filtros)->filter() as $nombre => $valor)
            <input type="hidden" name="{{ $nombre }}" value="{{ $valor }}">
        @endforeach

        <h2 id="dialogo-csv-titulo" class="dialogo__titulo">Descargar instituciones en CSV</h2>
        <p class="dialogo__texto">
            Elige los datos que quieres en el archivo. Se descargan todas las instituciones de la lista
            {{ collect($filtros)->filter()->isNotEmpty() ? 'con los filtros que tienes ahora' : '(activas y desactivadas)' }}, no solo esta página.
            Del titular solo salen sus contactos visibles.
        </p>

        <div class="descarga-campos__acciones">
            <button type="button" class="boton boton--discreto" data-marcar-campos="todos">Marcar todos</button>
            <button type="button" class="boton boton--discreto" data-marcar-campos="ninguno">Quitar todos</button>
        </div>

        @foreach (collect($camposCsv)->groupBy(fn ($campo) => $campo[1], true) as $grupo => $campos)
            <fieldset class="selector-entidades">
                <legend class="campo__etiqueta">{{ $grupo }}</legend>
                <ul class="selector-entidades__lista">
                    @foreach ($campos as $clave => [$encabezado])
                        <li>
                            <label for="campo-csv-{{ $clave }}" class="opcion-entidad">
                                <input id="campo-csv-{{ $clave }}" type="checkbox" name="campos[]" value="{{ $clave }}"
                                       @checked(in_array($clave, $camposPredeterminados, true))>
                                <span class="opcion-entidad__nombre">{{ $encabezado }}</span>
                            </label>
                        </li>
                    @endforeach
                </ul>
            </fieldset>
        @endforeach

        <p class="campo__retro" data-tipo="error" data-sin-campos hidden>Elige al menos un dato.</p>

        <div class="dialogo__acciones">
            <button type="button" class="boton boton--secundario" data-cerrar-dialogo>Cancelar</button>
            <button type="submit" class="boton boton--primario">
                <x-icono nombre="descargar" />
                Descargar CSV
            </button>
        </div>
    </form>
</dialog>
