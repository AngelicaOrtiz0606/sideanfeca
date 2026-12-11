/*
 * SIDEANFECA: JavaScript principal.
 *
 * Solo reúne los módulos. Cada uno se activa por sí mismo cuando encuentra en
 * la página los elementos que le corresponden (atributos data-*), así que
 * cargarlos todos en todas las pantallas no causa problemas.
 *
 *   menu-movil.js               menú lateral en teléfono y tableta
 *   campo-contrasenia.js        botón Mostrar / Ocultar y aviso de mayúsculas
 *   validacion-formularios.js   validación discreta y botón inactivo
 *   boton-subir.js              botón flotante para subir
 *   contadores.js               números que se cuentan en la pantalla de inicio
 *   dialogos.js                 ventanas de confirmación (borrar)
 *   cambio-de-zona.js           pregunta antes de pasar una entidad a otra zona
 *   ordenar-lista.js            cambiar el orden arrastrando o con flechas
 *   cargo-nivel.js              nivel del cargo en su ventana
 *   nombres-unicos.js           aviso inmediato de nombres repetidos en catálogos
 *   domicilio.js                código postal → entidad, municipio, colonias y zona
 *   institucion-formulario.js   formulario de institución: muestra solo lo que aplica
 *   filtros-servidor.js         filtros de listas largas (se aplican al cambiar)
 *   filtros-ventana.js          ventana «Filtros»: universidad y facultad en cascada
 *   buscador-universidad.js     buscar la universidad escribiendo (con zona y entidad)
 *   numero-sugerido.js          número de afiliación sugerido (año, zona y consecutivo)
 *   puesto-formulario.js        ventana de puesto: muestra lo que aplica según el nivel del cargo
 *   persona-formulario.js       formulario de persona: pertenencia, aviso de CURP y filas de contacto
 *   pestanas.js                 pestañas de una consulta (sin recargar, con flechas)
 *   regreso-seguro.js           la flecha de regreso no muestra pantallas con sesión ya cerrada
 *   copiar-correos.js           copiar los correos de un directorio
 *   usuario-formulario.js       cuenta de usuario: CURP y aviso de persona ya registrada
 *   descarga-campos.js          descargar en CSV eligiendo los campos (instituciones)
 *   correccion-fechas.js        corregir fechas de un historial: pide el último día solo si ya terminó
 *
 * vue.js va primero: monta las partes hechas con Vue (por ejemplo, las filas
 * de designación) antes de que la validación revise los campos.
 */
import './vue.js';
import './modulos/menu-movil.js';
import './modulos/campo-contrasenia.js';
import './modulos/validacion-formularios.js';
import './modulos/boton-subir.js';
import './modulos/contadores.js';
import './modulos/regreso-seguro.js';
import './modulos/dialogos.js';
import './modulos/cambio-de-zona.js';
import './modulos/ordenar-lista.js';
import './modulos/cargo-nivel.js';
import './modulos/nombres-unicos.js';
import './modulos/domicilio.js';
import './modulos/institucion-formulario.js';
import './modulos/filtros-servidor.js';
import './modulos/filtros-ventana.js';
import './modulos/buscador-universidad.js';
import './modulos/pestanas.js';
import './modulos/numero-sugerido.js';
import './modulos/puesto-formulario.js';
import './modulos/persona-formulario.js';
import './modulos/copiar-correos.js';
import './modulos/usuario-formulario.js';
import './modulos/descarga-campos.js';
import './modulos/correccion-fechas.js';
