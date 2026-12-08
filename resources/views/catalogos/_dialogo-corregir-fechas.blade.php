{{--
    Corregir un periodo del historial por un error de captura: sus fechas y,
    si se pide, su nombre (razón social). La abre el botón «Corregir» de cada
    periodo (dialogos.js); con data-con-fin="1" pide también el último día
    (correccion-fechas.js), porque el periodo vigente no tiene fin.
    Los errores usan su propia bolsa ($bolsa), así no se mezclan con los de
    otros formularios de la página, y vuelven a abrir la ventana.

    Parámetros: $dialogo (id), $bolsa, $titulo, $texto, $ayuda (qué pasa con
    los periodos vecinos), $accion y $conFin (para reabrirla tras un error),
    $campoNombre (etiqueta del campo de nombre; null si no se corrige el
    nombre). No se llama $nombre porque las consultas ya usan esa variable y
    Blade la pasaría aquí sin querer.
--}}
@php
    $errores = $errors->getBag($bolsa);
    $abrir = $errores->any();
    $campoNombre ??= null;
@endphp
<dialog id="{{ $dialogo }}" class="dialogo" aria-labelledby="{{ $dialogo }}-titulo" @if ($abrir) data-abrir-al-cargar @endif data-corregir-fechas>
    <form method="POST" action="{{ $abrir ? $accion : '' }}" class="formulario" novalidate data-validar>
        @csrf
        @method('PATCH')
        <input type="hidden" name="_id" value="{{ $abrir ? old('_id') : '' }}">

        <h2 id="{{ $dialogo }}-titulo" class="dialogo__titulo">{{ $titulo }}</h2>
        <p class="dialogo__texto" data-dialogo-texto>{{ $texto }}</p>

        @if ($abrir)
            <div class="aviso aviso--error" role="alert" tabindex="-1" data-errores>
                <x-icono nombre="alerta" />
                <ul class="aviso__lista">
                    @foreach ($errores->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($campoNombre !== null)
            <div class="campo">
                <label for="{{ $dialogo }}-nombre" class="campo__etiqueta">{{ $campoNombre }} <x-obligatorio /></label>
                <input id="{{ $dialogo }}-nombre" name="nombre" type="text" class="campo__entrada" required maxlength="200" autocomplete="off"
                       value="{{ $abrir ? old('nombre') : '' }}" @if ($errores->has('nombre')) aria-invalid="true" @endif>
            </div>
        @endif

        <div class="formulario__fila">
            <div class="campo">
                <label for="{{ $dialogo }}-desde" class="campo__etiqueta">Desde <x-obligatorio /></label>
                <input id="{{ $dialogo }}-desde" name="desde" type="date" class="campo__entrada" required min="1900-01-01" max="{{ now()->toDateString() }}"
                       value="{{ $abrir ? old('desde') : '' }}" @if ($errores->has('desde')) aria-invalid="true" @endif>
            </div>

            <div class="campo" data-campo-hasta @unless ($abrir && $conFin) hidden @endunless>
                <label for="{{ $dialogo }}-hasta" class="campo__etiqueta">Último día <x-obligatorio /></label>
                <input id="{{ $dialogo }}-hasta" name="hasta" type="date" class="campo__entrada" required min="1900-01-01"
                       value="{{ $abrir ? old('hasta') : '' }}" @disabled(! ($abrir && $conFin)) @if ($errores->has('hasta')) aria-invalid="true" @endif>
            </div>
        </div>

        <p class="campo__ayuda">{{ $ayuda }}</p>

        <div class="dialogo__acciones">
            <button type="button" class="boton boton--secundario" data-cerrar-dialogo>Cancelar</button>
            <button type="submit" class="boton boton--primario">
                <x-icono nombre="calendario" />
                Guardar corrección
            </button>
        </div>
    </form>
</dialog>
