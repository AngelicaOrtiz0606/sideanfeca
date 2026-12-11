{{--
    Ventana "Filtros" de la lista de instituciones (como la de descargar en
    CSV): qué institución (tipo, universidad y facultad, en cascada), su
    participación (participación, año y estado) y su ubicación (zona). Se
    aplican con «Aplicar filtros» y conservan lo escrito en el buscador.
    filtros-ventana.js: al elegir una universidad solo se ofrecen sus
    facultades, «Quitar todos» los deja en Todas, y los vacíos no se mandan.
    Parámetros: $filtros, $tipos, $etiquetasTipo, $universidades, $facultades,
    $participaciones, $etiquetasParticipacion, $anios, $zonas.
--}}
<dialog id="dialogo-filtros" class="dialogo dialogo--amplio" aria-labelledby="dialogo-filtros-titulo" data-reiniciar>
    <form method="GET" action="{{ route('instituciones.index') }}" class="formulario" data-filtros-ventana>
        @if ($filtros['texto'] !== null)
            <input type="hidden" name="texto" value="{{ $filtros['texto'] }}">
        @endif

        <h2 id="dialogo-filtros-titulo" class="dialogo__titulo">Filtrar instituciones</h2>
        <p class="dialogo__texto">Elige los filtros y presiona «Aplicar filtros».</p>

        <fieldset class="filtros-ventana__grupo">
            <legend class="filtros-ventana__titulo">Institución</legend>
            <div class="filtros-ventana__rejilla">
                <div class="campo">
                    <label for="filtro-tipo" class="campo__etiqueta">Tipo</label>
                    <select id="filtro-tipo" name="tipo" class="campo__entrada">
                        <option value="">Todos</option>
                        @foreach ($tipos as $tipo)
                            <option value="{{ $tipo }}" @selected($filtros['tipo'] === $tipo)>{{ $etiquetasTipo[$tipo] }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="campo">
                    <label for="filtro-universidad" class="campo__etiqueta">Universidad</label>
                    <select id="filtro-universidad" name="universidad" class="campo__entrada" data-filtro-universidad>
                        <option value="">Todas</option>
                        @foreach ($universidades as $universidad)
                            <option value="{{ $universidad->id }}" @selected($filtros['universidad'] === (int) $universidad->id)>{{ $universidad->nombre }}</option>
                        @endforeach
                    </select>
                </div>

                {{-- Cada facultad dice de qué universidad es; al elegir una universidad, solo quedan las suyas (con su nombre corto) --}}
                <div class="campo">
                    <label for="filtro-facultad" class="campo__etiqueta">Facultad</label>
                    <select id="filtro-facultad" name="facultad" class="campo__entrada" data-filtro-facultad @disabled($facultades->isEmpty())>
                        <option value="">Todas</option>
                        @foreach ($facultades as $facultad)
                            <option value="{{ $facultad->id }}" data-universidad="{{ $facultad->universidad_id }}" data-nombre="{{ $facultad->nombre }}"
                                    @selected($filtros['facultad'] === (int) $facultad->id)>{{ $facultad->nombre }}@if ($facultad->universidad) · {{ $facultad->universidad }}@endif</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </fieldset>

        <fieldset class="filtros-ventana__grupo">
            <legend class="filtros-ventana__titulo">Participación</legend>
            <div class="filtros-ventana__rejilla">
                <div class="campo">
                    <label for="filtro-participacion" class="campo__etiqueta">Participación</label>
                    <select id="filtro-participacion" name="participacion" class="campo__entrada">
                        <option value="">Todas</option>
                        @foreach ($participaciones as $participacion)
                            <option value="{{ $participacion }}" @selected($filtros['participacion'] === $participacion)>{{ $etiquetasParticipacion[$participacion] }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="campo">
                    <label for="filtro-anio" class="campo__etiqueta">Participó en</label>
                    <select id="filtro-anio" name="anio" class="campo__entrada">
                        <option value="">Cualquier año</option>
                        @foreach ($anios as $anio)
                            <option value="{{ $anio }}" @selected($filtros['anio'] === $anio)>{{ $anio }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="campo">
                    <label for="filtro-estado" class="campo__etiqueta">Estado</label>
                    <select id="filtro-estado" name="estado" class="campo__entrada">
                        <option value="">Todas</option>
                        <option value="activas" @selected($filtros['estado'] === 'activas')>Activas</option>
                        <option value="desactivadas" @selected($filtros['estado'] === 'desactivadas')>Desactivadas</option>
                    </select>
                </div>
            </div>
        </fieldset>

        <fieldset class="filtros-ventana__grupo">
            <legend class="filtros-ventana__titulo">Ubicación</legend>
            <div class="filtros-ventana__rejilla">
                <div class="campo">
                    <label for="filtro-zona" class="campo__etiqueta">Zona</label>
                    <select id="filtro-zona" name="zona" class="campo__entrada">
                        <option value="">Todas</option>
                        @foreach ($zonas as $zona)
                            <option value="{{ $zona->id }}" @selected($filtros['zona'] === $zona->id)>Zona {{ $zona->numero }} · {{ $zona->nombre }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </fieldset>

        <div class="dialogo__acciones">
            <button type="button" class="boton boton--discreto filtros-ventana__quitar" data-quitar-filtros>Quitar todos</button>
            <button type="button" class="boton boton--secundario" data-cerrar-dialogo>Cancelar</button>
            <button type="submit" class="boton boton--primario">Aplicar filtros</button>
        </div>
    </form>
</dialog>
