{{--
    Instituciones: lista con filtros (en el servidor, porque pueden ser cientos).
    A la vista solo el buscador (se aplica al dejar de escribir) y el botón
    "Filtros", que abre su ventana (tipo, universidad y facultad en cascada,
    participación, año, estado y zona). Lo elegido se ve debajo como etiquetas
    que se quitan con su ×; "Borrar filtros" quita todo.
    La columna Tipo dice qué es cada una (Universidad, Facultad o Campus; el
    campus, con su municipio o alcaldía); debajo del nombre, a qué pertenece.
    Cada fila: Consultar (ficha de solo lectura), Editar (el formulario del
    registro, ya lleno), Desactivar o Activar y Borrar. Desactivar y Activar
    piden la fecha (cierran o abren su periodo de participación). Borrar solo
    si no tiene personas, sedes ni puestos.
--}}
@extends('layouts.admin')

@section('titulo', 'Instituciones')

@php
    $hayFiltros = collect($filtros)->filter()->isNotEmpty();
    $etiquetasParticipacion = ['Matriz' => 'Matrices', 'Afiliada' => 'Afiliadas', 'Observadora' => 'Observadoras'];
    $etiquetasTipo = ['Universidad' => 'Universidades', 'Facultad' => 'Facultades', 'Campus' => 'Campus'];
@endphp

@section('contenido')
    <header class="pagina__encabezado">
        <div>
            <h1 class="pagina__titulo">Instituciones</h1>
            <p class="pagina__texto">Matrices, afiliadas y observadoras, con sus facultades y campus.</p>
        </div>

        <div class="pagina__acciones">
            <button type="button" class="boton boton--secundario" data-abrir-dialogo="dialogo-csv" @disabled($instituciones->isEmpty())>
                <x-icono nombre="descargar" />
                Descargar CSV
            </button>
            <a href="{{ route('instituciones.create') }}" class="boton boton--primario">
                <x-icono nombre="mas" />
                Nueva institución
            </a>
        </div>
    </header>

    <x-aviso-estado />

    <section class="tarjeta tarjeta--tabla" aria-label="Lista de instituciones">
        @php
            // Los filtros se eligen en la ventana "Filtros"; aquí solo se ve el buscador y lo elegido, como etiquetas.
            $elegidos = collect($filtros)->except('texto')->filter();
            $universidadElegida = $universidades->firstWhere('id', $filtros['universidad']);
            $facultadElegida = $facultades->firstWhere('id', $filtros['facultad']);
            $zonaElegida = $zonas->firstWhere('id', $filtros['zona']);
            $etiquetasActivas = array_filter([
                'tipo' => $filtros['tipo'] ? ['Tipo', $etiquetasTipo[$filtros['tipo']]] : null,
                'universidad' => $universidadElegida ? ['Universidad', $universidadElegida->nombre] : null,
                'facultad' => $facultadElegida ? ['Facultad', $facultadElegida->nombre] : null,
                'participacion' => $filtros['participacion'] ? ['Participación', $etiquetasParticipacion[$filtros['participacion']]] : null,
                'anio' => $filtros['anio'] ? ['Participó en', (string) $filtros['anio']] : null,
                'estado' => $filtros['estado'] ? ['Estado', ucfirst($filtros['estado'])] : null,
                'zona' => $zonaElegida ? ['Zona', "{$zonaElegida->numero} · {$zonaElegida->nombre}"] : null,
            ]);
        @endphp
        <form method="GET" action="{{ route('instituciones.index') }}" class="filtros filtros--servidor" role="search" data-filtros-servidor>
            <label for="buscar-institucion" class="solo-lectores">Buscar por nombre o número</label>
            <input id="buscar-institucion" name="texto" type="search" class="campo__entrada filtros__buscar"
                   placeholder="Buscar por nombre o número" value="{{ $filtros['texto'] }}" maxlength="100"
                   data-filtro-escrito @if ($filtros['texto'] !== null) autofocus @endif>

            {{-- Lo elegido en la ventana se conserva al buscar --}}
            @foreach ($elegidos as $nombreFiltro => $valor)
                <input type="hidden" name="{{ $nombreFiltro }}" value="{{ $valor }}">
            @endforeach

            <button type="button" @class(['filtros__mas', 'filtros__mas--en-uso' => $elegidos->isNotEmpty()]) data-abrir-dialogo="dialogo-filtros">
                <x-icono nombre="ordenar" />
                Filtros
                @if ($elegidos->isNotEmpty())
                    <span class="filtros__mas-cifra">{{ $elegidos->count() }}<span class="solo-lectores"> en uso</span></span>
                @endif
            </button>

            {{-- Lo elegido, cada uno con su × para quitarlo, y "Borrar filtros" para quitar todo --}}
            @if ($hayFiltros)
                <div class="filtros__pie">
                    @if ($etiquetasActivas)
                        <ul class="filtros__activos" aria-label="Filtros en uso">
                            @foreach ($etiquetasActivas as $nombreFiltro => [$etiqueta, $valor])
                                <li class="filtro-activo">
                                    <span>{{ $etiqueta }}: <strong>{{ $valor }}</strong></span>
                                    <a href="{{ route('instituciones.index', collect($filtros)->filter()->except($nombreFiltro)->all()) }}" class="filtro-activo__quitar">
                                        <x-icono nombre="cerrar" />
                                        <span class="solo-lectores">Quitar el filtro {{ $etiqueta }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <a href="{{ route('instituciones.index') }}" class="boton boton--discreto filtros__borrar">
                        <x-icono nombre="cerrar" />
                        Borrar filtros
                    </a>
                </div>
            @endif
        </form>

        @if ($instituciones->isEmpty())
            <p class="vacio vacio--en-tabla">
                {{ $hayFiltros ? 'Ninguna institución coincide con los filtros.' : 'Todavía no hay instituciones. Registra la primera con Nueva institución.' }}
            </p>
        @else
            <table class="tabla">
                <thead>
                    <tr>
                        <th scope="col">Número</th>
                        <th scope="col">Institución</th>
                        <th scope="col">Tipo</th>
                        <th scope="col">Titular</th>
                        <th scope="col">Participación</th>
                        <th scope="col">Zona</th>
                        <th scope="col" class="tabla__acciones"><span class="solo-lectores">Acciones</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($instituciones as $institucion)
                        <tr @class(['tabla__fila--inactiva' => ! $institucion->activa])>
                            <td data-etiqueta="Número">
                                @if ($institucion->numero)
                                    <span class="numero-afiliacion">{{ $institucion->numero }}</span>
                                @else
                                    <span class="tabla__vacio" aria-label="Sin número">—</span>
                                @endif
                            </td>
                            <th scope="row" data-etiqueta="Institución">
                                <a href="{{ route('instituciones.show', $institucion->id) }}" class="tabla__principal tabla__enlace">{{ $institucion->nombre }}</a>
                                {{-- A qué pertenece --}}
                                @if ($institucion->universidad)
                                    <span class="tabla__detalle">{{ $institucion->ruta }}</span>
                                @endif
                            </th>
                            {{-- Qué es; un campus, también dónde está (municipio o alcaldía) --}}
                            <td data-etiqueta="Tipo">
                                <span class="etiqueta-tipo">{{ $institucion->tipo }}</span>
                                @if ($institucion->tipo === 'Campus' && $institucion->localidad)
                                    <span class="tabla__detalle">{{ $institucion->localidad }}</span>
                                @endif
                            </td>
                            <td data-etiqueta="Titular">
                                @if ($institucion->titular)
                                    <span class="tabla__principal">{{ $institucion->titular->nombre }}</span>
                                    <span class="tabla__detalle">{{ $institucion->titular->cargo }}</span>
                                @else
                                    <span class="tabla__vacio">Sin titular</span>
                                @endif
                            </td>
                            {{-- Participación y, debajo, si está activa (así cabe la columna Tipo) --}}
                            <td data-etiqueta="Participación">
                                <span class="participacion participacion--{{ strtolower($institucion->participacion) }}">{{ $institucion->participacion }}</span>
                                <span @class(['estado', 'estado--activo' => $institucion->activa, 'tabla__estado-debajo'])>{{ $institucion->activa ? 'Activa' : 'Desactivada' }}</span>
                            </td>
                            <td data-etiqueta="Zona">
                                @if ($institucion->zona_numero)
                                    <span class="numero-zona" title="Zona {{ $institucion->zona_numero }} · {{ $institucion->zona_nombre }}">{{ $institucion->zona_numero }}</span>
                                @else
                                    <span class="tabla__vacio">—</span>
                                @endif
                            </td>
                            <td class="tabla__acciones">
                                <div class="acciones-fila">
                                    <a href="{{ route('instituciones.show', $institucion->id) }}" class="accion accion--consultar">
                                        <x-icono nombre="ojo" />
                                        <span class="accion__texto">Consultar <span class="solo-lectores">{{ $institucion->nombre }}</span></span>
                                    </a>
                                    <a href="{{ route('instituciones.edit', $institucion->id) }}" class="accion accion--editar">
                                        <x-icono nombre="lapiz" />
                                        <span class="accion__texto">Editar <span class="solo-lectores">{{ $institucion->nombre }}</span></span>
                                    </a>

                                    @php
                                        $hoy = now()->toDateString();
                                    @endphp
                                    @if ($institucion->activa)
                                        <button type="button" class="accion accion--desactivar"
                                                data-abrir-dialogo="dialogo-estado-institucion"
                                                data-accion="{{ route('instituciones.estado', $institucion->id) }}"
                                                data-titulo="¿Desactivar {{ $institucion->nombre }}?"
                                                data-texto="No se borra: conserva su número de afiliación, su historial y sus personas. Su periodo de participación se cierra en esa fecha."
                                                data-etiqueta="Deja de participar el" data-boton="Desactivar"
                                                data-valores="{{ json_encode(['activa' => '0', '_id' => $institucion->id, 'fecha' => $hoy]) }}"
                                                data-atributos="{{ json_encode(['fecha' => ['min' => $institucion->periodo_desde ?? '1900-01-01']]) }}">
                                            <x-icono nombre="pausa" />
                                            <span class="accion__texto">Desactivar <span class="solo-lectores">{{ $institucion->nombre }}</span></span>
                                        </button>
                                    @else
                                        <button type="button" class="accion accion--activar"
                                                data-abrir-dialogo="dialogo-estado-institucion"
                                                data-accion="{{ route('instituciones.estado', $institucion->id) }}"
                                                data-titulo="¿Activar {{ $institucion->nombre }}?"
                                                data-texto="Se abre un periodo nuevo de participación desde esa fecha."
                                                data-etiqueta="Vuelve a participar desde" data-boton="Activar"
                                                data-valores="{{ json_encode(['activa' => '1', '_id' => $institucion->id, 'fecha' => $hoy]) }}"
                                                data-atributos="{{ json_encode(['fecha' => ['min' => $institucion->ultimo_fin ?? '1900-01-01']]) }}">
                                            <x-icono nombre="restaurar" />
                                            <span class="accion__texto">Activar <span class="solo-lectores">{{ $institucion->nombre }}</span></span>
                                        </button>
                                    @endif

                                    <button type="button" @class(['accion', 'accion--borrar', 'accion--bloqueada' => $institucion->motivo_para_no_borrar])
                                            data-abrir-dialogo="dialogo-borrar"
                                            data-accion="{{ route('instituciones.destroy', $institucion->id) }}"
                                            data-titulo="¿Borrar {{ $institucion->nombre }}?"
                                            data-bloqueo="{{ $institucion->motivo_para_no_borrar }}"
                                            data-valores="{{ json_encode(['_id' => $institucion->id, 'motivo' => '']) }}">
                                        <x-icono nombre="papelera" />
                                        <span class="accion__texto">Borrar <span class="solo-lectores">{{ $institucion->nombre }}</span></span>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <x-paginacion :paginas="$instituciones" />
        @endif
    </section>

    @include('instituciones._dialogo-csv')
    @include('instituciones._dialogo-filtros')
    @include('instituciones._dialogo-estado', ['instituciones' => $instituciones->getCollection()])
    @php
        $borrarConError = $errors->has('motivo') ? $instituciones->getCollection()->firstWhere('id', (int) old('_id')) : null;
    @endphp
    @include('catalogos._dialogo-borrar', [
        'motivos' => $motivos,
        'abrir' => $borrarConError !== null,
        'accion' => $borrarConError ? route('instituciones.destroy', $borrarConError->id) : '',
        'titulo' => $borrarConError ? "¿Borrar {$borrarConError->nombre}?" : 'Borrar institución',
    ])
@endsection
