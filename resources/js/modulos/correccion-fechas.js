/*
 * Ventana «Corregir fechas» de un historial (designaciones, razones
 * sociales): el botón que la abre dice con data-con-fin="1" si el periodo ya
 * terminó. Solo entonces se muestra y se pide «Último día»; el periodo
 * vigente no tiene fin (para terminarlo hay su propia acción).
 */
document.querySelectorAll('dialog[data-corregir-fechas]').forEach((dialogo) => {
    dialogo.addEventListener('dialogo:preparado', (evento) => {
        const conFin = evento.detail.boton.dataset.conFin === '1';
        const campo = dialogo.querySelector('[data-campo-hasta]');
        const hasta = campo?.querySelector('input');
        if (!campo || !hasta) {
            return;
        }
        campo.hidden = !conFin;
        hasta.disabled = !conFin;
    });
});
