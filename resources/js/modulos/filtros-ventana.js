/*
 * Ventana "Filtros" de una lista (form[data-filtros-ventana]):
 * - universidad y facultad en cascada: al elegir una universidad solo se
 *   ofrecen sus facultades (con su nombre corto) y, si la facultad elegida
 *   no es de ella, se quita; sin universidad, cada facultad dice la suya;
 * - «Quitar todos» deja todas sus listas en Todas;
 * - los filtros vacíos no se mandan, para que la dirección quede limpia.
 * Al abrirse vuelve a lo que está aplicado (data-reiniciar), y la cascada se
 * acomoda otra vez.
 */
document.querySelectorAll('form[data-filtros-ventana]').forEach((formulario) => {
    const universidad = formulario.querySelector('[data-filtro-universidad]');
    const facultad = formulario.querySelector('[data-filtro-facultad]');

    const acomodar = () => {
        if (!universidad || !facultad) {
            return;
        }
        const elegida = universidad.value;
        let visibles = 0;
        facultad.querySelectorAll('option[data-universidad]').forEach((opcion) => {
            const suya = elegida === '' || opcion.dataset.universidad === elegida;
            opcion.hidden = !suya;
            opcion.disabled = !suya;
            if (suya) {
                visibles++;
            }
            if (!opcion.dataset.completo) {
                opcion.dataset.completo = opcion.textContent;
            }
            opcion.textContent = elegida === '' ? opcion.dataset.completo : opcion.dataset.nombre;
        });
        if (facultad.selectedOptions[0]?.disabled) {
            facultad.value = '';
        }
        facultad.disabled = visibles === 0;
    };

    universidad?.addEventListener('change', acomodar);
    formulario.closest('dialog')?.addEventListener('dialogo:preparado', acomodar);
    acomodar();

    formulario.querySelector('[data-quitar-filtros]')?.addEventListener('click', () => {
        formulario.querySelectorAll('select').forEach((lista) => {
            lista.value = '';
        });
        acomodar();
    });

    formulario.addEventListener('submit', () => {
        formulario.querySelectorAll('input, select').forEach((campo) => {
            if (campo.name && campo.value === '') {
                campo.disabled = true;
            }
        });
    });
});
