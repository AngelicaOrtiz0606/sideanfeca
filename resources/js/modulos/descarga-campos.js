/*
 * Descarga con campos a elegir ([data-descarga-campos]), por ejemplo el CSV
 * de instituciones: «Marcar todos» y «Quitar todos»; sin ningún campo no se
 * descarga (avisa); al descargar se cierra la ventana.
 */
document.querySelectorAll('form[data-descarga-campos]').forEach((formulario) => {
    const casillas = [...formulario.querySelectorAll('input[name="campos[]"]')];
    const aviso = formulario.querySelector('[data-sin-campos]');

    formulario.querySelectorAll('[data-marcar-campos]').forEach((boton) => {
        boton.addEventListener('click', () => {
            casillas.forEach((casilla) => { casilla.checked = boton.dataset.marcarCampos === 'todos'; });
            aviso.hidden = true;
        });
    });

    formulario.addEventListener('change', () => { aviso.hidden = true; });

    formulario.addEventListener('submit', (evento) => {
        if (!casillas.some((casilla) => casilla.checked)) {
            evento.preventDefault();
            aviso.hidden = false;
            return;
        }
        // La descarga no cambia de pantalla: se cierra la ventana
        setTimeout(() => formulario.closest('dialog')?.close());
    });
});
