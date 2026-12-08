{{--
    Domicilio con el catálogo de SEPOMEX: al escribir los 5 números del código
    postal se llenan la entidad y el municipio, y aparece la lista de colonias.
    La zona se sugiere desde la entidad y se puede cambiar
    (resources/js/modulos/domicilio.js). Si la colonia no está en la lista,
    se elige «Otra colonia» y se escribe (se guarda solo para ese código postal).

    Props:
      domicilio   datos actuales (DomicilioService::datos) o null
      zonas       zonas para elegir (null = sin campo de zona, por ejemplo organizaciones)
      zona        zona elegida
      obligatorio si el domicilio es obligatorio (una matriz no lo necesita)
      enVentana   dentro de una ventana: sin tarjeta propia (la ventana ya tiene título)
      conTitulo   en una ventana con otros datos: se muestra el subtítulo "Domicilio"
      numero      en un formulario por secciones: se muestra como sección numerada (x-seccion-formulario)
--}}
@props(['domicilio' => null, 'zonas' => null, 'zona' => null, 'obligatorio' => true, 'enVentana' => false, 'conTitulo' => false, 'numero' => null])

@php
    $cp = old('codigo_postal', $domicilio?->codigo_postal);
    $coloniaElegida = (int) old('colonia', $domicilio?->colonia_id);
    // Reabierto tras un error con «Otra colonia»: se conserva lo escrito
    $otraElegida = str_starts_with((string) old('colonia'), 'otra-') ? (string) old('colonia') : null;
    $zonaElegida = (int) old('zona', $zona);
@endphp

@if ($numero)
<section class="tarjeta bloque" id="seccion-domicilio" aria-labelledby="seccion-domicilio-titulo" data-seccion data-domicilio
         data-url-codigo-postal="{{ route('codigos-postales.show', ['codigo' => '00000']) }}" data-obligatorio="{{ $obligatorio ? 'si' : 'no' }}">
    <header class="bloque__cabecera">
        <span class="bloque__numero" aria-hidden="true">{{ $numero }}</span>
        <div class="bloque__leyenda">
            <h2 id="seccion-domicilio-titulo" class="bloque__nombre">Domicilio <span class="campo__opcional" data-domicilio-opcional @if ($obligatorio) hidden @endif>(opcional para una matriz)</span></h2>
            <p class="bloque__descripcion">Con el código postal se llenan la entidad, el municipio y las colonias.</p>
        </div>
    </header>
@else
<fieldset @class(['tarjeta seccion-formulario' => ! $enVentana, 'seccion-ventana' => $enVentana]) data-domicilio data-url-codigo-postal="{{ route('codigos-postales.show', ['codigo' => '00000']) }}"
          data-obligatorio="{{ $obligatorio ? 'si' : 'no' }}">
    <legend @class(['seccion-formulario__titulo' => ! $enVentana, 'seccion-ventana__titulo' => $enVentana && $conTitulo, 'solo-lectores' => $enVentana && ! $conTitulo])>Domicilio <span class="seccion-formulario__nota" data-domicilio-opcional @if ($obligatorio) hidden @endif>(opcional para una matriz)</span></legend>
@endif

    <div class="formulario__rejilla">
        <div class="campo">
            <label for="codigo_postal" class="campo__etiqueta">Código postal <x-obligatorio /></label>
            <input id="codigo_postal" name="codigo_postal" type="text" inputmode="numeric" maxlength="5" pattern="[0-9]{5}" autocomplete="postal-code"
                   class="campo__entrada campo__entrada--numerica" value="{{ $cp }}" placeholder="Ej. 04510" data-codigo-postal
                   data-mensaje-formato="El código postal tiene 5 números." @required($obligatorio)>
            <p class="campo__ayuda">Llena la entidad, el municipio y las colonias.</p>
        </div>

        <div class="campo">
            <span class="campo__etiqueta">Entidad</span>
            <output class="campo__salida" data-entidad>{{ $domicilio?->entidad ?? '—' }}</output>
        </div>

        <div class="campo">
            <span class="campo__etiqueta">Municipio o alcaldía</span>
            <output class="campo__salida" data-municipio>{{ $domicilio?->municipio ?? '—' }}</output>
        </div>

        {{-- Sin zona (por ejemplo, organizaciones), la colonia ocupa toda la fila --}}
        <div @class(['campo', 'campo--mitad' => $zonas !== null, 'campo--completo' => $zonas === null])>
            <label for="colonia" class="campo__etiqueta">Colonia <x-obligatorio /></label>
            <select id="colonia" name="colonia" class="campo__entrada" data-colonias @required($obligatorio)
                    @if ($errors->has('colonia')) aria-invalid="true" @endif>
                @if ($domicilio)
                    <option value="{{ $domicilio->colonia_id }}" selected>{{ $domicilio->colonia }}</option>
                @elseif ($otraElegida)
                    <option value="{{ $otraElegida }}" selected>Otra colonia (escribirla)</option>
                @elseif ($coloniaElegida)
                    {{-- Reabierto tras un error: se conserva la colonia elegida mientras se recargan las demás --}}
                    <option value="{{ $coloniaElegida }}" selected>Cargando colonias…</option>
                @else
                    <option value="">Primero escribe el código postal</option>
                @endif
            </select>
            <p class="campo__retro" data-tipo="error" data-retro-cp hidden></p>
            <p class="campo__ayuda">¿No aparece? Elige «Otra colonia» al final de la lista y escríbela.</p>
        </div>

        {{-- Otra colonia, escrita a mano (solo si se eligió «Otra colonia») --}}
        <div class="campo campo--completo" data-colonia-otra @unless ($otraElegida) hidden @endunless>
            <label for="colonia_otra" class="campo__etiqueta">Nombre de la colonia <x-obligatorio /></label>
            <input id="colonia_otra" name="colonia_otra" type="text" maxlength="100" data-texto-seguro
                   class="campo__entrada" value="{{ old('colonia_otra') }}" @disabled(! $otraElegida) @required($otraElegida)
                   @if ($errors->has('colonia_otra')) aria-invalid="true" @endif>
            <p class="campo__ayuda">Se guarda solo para este código postal; el catálogo de Correos no cambia.</p>
        </div>

        @if ($zonas !== null)
            <div class="campo campo--mitad">
                <label for="zona" class="campo__etiqueta">Zona regional <x-obligatorio /></label>
                <select id="zona" name="zona" class="campo__entrada" data-zona @required($obligatorio)
                        @if ($errors->has('zona')) aria-invalid="true" @endif>
                    <option value="">Elige la zona</option>
                    @foreach ($zonas as $z)
                        <option value="{{ $z->id }}" data-numero="{{ $z->numero }}" @selected($zonaElegida === $z->id)>Zona {{ $z->numero }} · {{ $z->nombre }}</option>
                    @endforeach
                </select>
                <p class="campo__ayuda" data-zona-sugerida>Se sugiere sola según la entidad; la puedes cambiar.</p>
            </div>
        @endif

        <div class="campo campo--ancho">
            <label for="calle" class="campo__etiqueta">Calle <x-obligatorio /></label>
            <input id="calle" name="calle" type="text" maxlength="100" autocomplete="address-line1" data-texto-seguro
                   class="campo__entrada" value="{{ old('calle', $domicilio?->calle) }}" @required($obligatorio)
                   @if ($errors->has('calle')) aria-invalid="true" @endif>
        </div>

        <div class="campo">
            <label for="num_ext" class="campo__etiqueta">Número exterior <x-obligatorio /></label>
            <input id="num_ext" name="num_ext" type="text" maxlength="20" data-texto-seguro
                   class="campo__entrada" value="{{ old('num_ext', $domicilio?->num_ext) }}" @required($obligatorio)
                   @if ($errors->has('num_ext')) aria-invalid="true" @endif>
        </div>

        <div class="campo campo--ancho">
            <label for="num_int" class="campo__etiqueta">Número interior <span class="campo__opcional">(opcional)</span></label>
            <input id="num_int" name="num_int" type="text" maxlength="60" placeholder="Torre, piso, suite..." data-texto-seguro
                   class="campo__entrada" value="{{ old('num_int', $domicilio?->num_int) }}">
        </div>

    </div>
@if ($numero)
</section>
@else
</fieldset>
@endif
