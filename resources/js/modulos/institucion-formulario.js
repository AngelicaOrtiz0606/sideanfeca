/*
 * Formulario de institución ([data-institucion]): muestra solo lo que aplica.
 * - Al registrar se avanza paso a paso: tipo → participación → lo demás.
 * - A qué pertenece: solo para facultad (una universidad matriz) o campus
 *   (una universidad matriz o una facultad); el buscador ofrece solo esas.
 * - Matriz: solo para universidad o facultad (en un campus se desactiva).
 * - Número de afiliación: solo para afiliada.
 * - Domicilio y zona: obligatorios, salvo para una matriz.
 * - Al editar, si se cambia la participación se pide confirmar que es una
 *   corrección por error de captura (el cambio aprobado va en «Pasar a afiliada»).
 * Los campos ocultos se desactivan, así no se envían ni se validan.
 * Lo usan el registro y la ventana "Identificación" de la consulta.
 */
const formulario = document.querySelector('form[data-institucion]');

if (formulario) {
    const tipos = [...formulario.querySelectorAll('input[data-tipo]')];
    const participaciones = [...formulario.querySelectorAll('input[data-participacion]')];
    const fija = formulario.querySelector('[data-participacion-fija]');
    const domicilio = formulario.querySelector('[data-domicilio]');

    const mostrar = (selector, visible) => {
        formulario.querySelectorAll(selector).forEach((bloque) => {
            bloque.hidden = !visible;
            // Los campos con data-control-propio los activa su propio módulo (por ejemplo, el número escrito)
            bloque.querySelectorAll('input:not([data-control-propio]), select').forEach((campo) => { campo.disabled = !visible; });
        });
    };

    const actualizar = () => {
        const tipo = tipos.find((r) => r.checked)?.value ?? '';
        const matrizPosible = tipo !== 'Campus';

        const matriz = participaciones.find((r) => r.value === 'Matriz');
        if (matriz) {
            matriz.disabled = !matrizPosible;
            if (!matrizPosible && matriz.checked) {
                matriz.checked = false;
            }
            const aviso = formulario.querySelector('[data-aviso-matriz]');
            if (aviso) {
                aviso.hidden = matrizPosible;
            }
        }

        const participacion = fija?.value ?? participaciones.find((r) => r.checked)?.value ?? '';

        // Paso a paso (solo al registrar; al editar la participación ya está fija)
        if (!fija) {
            const conParticipacion = tipo !== '' && participacion !== '';
            formulario.querySelectorAll('[data-paso-participacion]').forEach((bloque) => { bloque.hidden = tipo === ''; });
            formulario.querySelectorAll('[data-paso-resto]').forEach((bloque) => { bloque.hidden = !conParticipacion; });
            const guia = formulario.querySelector('[data-guia]');
            if (guia) {
                guia.hidden = conParticipacion;
                guia.textContent = tipo === '' ? 'Elige el tipo de institución para continuar.' : 'Ahora elige su participación para continuar.';
            }
        }

        mostrar('[data-solo-con-universidad]', tipo === 'Facultad' || tipo === 'Campus');

        // A qué pertenece: la etiqueta, la ayuda y las opciones dependen del tipo
        const pertenencia = formulario.querySelector('[data-pertenencia]');
        if (pertenencia && (tipo === 'Facultad' || tipo === 'Campus')) {
            pertenencia.querySelector('[data-pertenencia-etiqueta]').textContent = pertenencia.dataset[`etiqueta${tipo}`];
            pertenencia.querySelector('[data-pertenencia-ayuda]').textContent = pertenencia.dataset[`ayuda${tipo}`];
            const buscador = pertenencia.querySelector('[data-buscador-universidad]');
            const tipos = tipo === 'Facultad' ? 'Universidad' : 'Universidad,Facultad';
            if (buscador.dataset.tipos !== tipos) {
                buscador.dataset.tipos = tipos;
                buscador.dispatchEvent(new Event('buscador:tipos'));
            }
        }
        mostrar('[data-solo-afiliada]', participacion === 'Afiliada');

        // Al editar, cambiar la participación es corregir un error de captura: se pide confirmarlo
        const correccion = formulario.querySelector('[data-correccion]');
        if (correccion) {
            mostrar('[data-correccion]', participacion !== '' && participacion !== correccion.dataset.actual);
        }

        if (domicilio) {
            const obligatorio = participacion !== 'Matriz';
            domicilio.querySelectorAll('[name="codigo_postal"], [name="colonia"], [name="calle"], [name="num_ext"], [name="zona"]').forEach((campo) => {
                campo.required = obligatorio;
                campo.closest('.campo')?.querySelectorAll('.campo__obligatorio, .campo__obligatorio + .solo-lectores').forEach((marca) => { marca.hidden = !obligatorio; });
            });
            domicilio.querySelector('[data-domicilio-opcional]').hidden = obligatorio;
        }

        formulario.dispatchEvent(new Event('change', { bubbles: true }));
    };

    [...tipos, ...participaciones].forEach((radio) => radio.addEventListener('change', actualizar));
    // En una ventana que vuelve a sus datos guardados (reset), se ajusta de nuevo
    formulario.addEventListener('reset', () => setTimeout(actualizar));
    actualizar();
}
