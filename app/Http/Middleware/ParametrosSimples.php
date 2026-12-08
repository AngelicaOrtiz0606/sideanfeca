<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ningún filtro de la dirección (?texto=, ?zona=, ?page=…) recibe una lista:
 * si alguien escribe ?texto[]=a a mano, ese parámetro se ignora como si no
 * viniera, en vez de terminar en un error del servidor.
 *
 * La excepción es ?campos[]= (los datos elegidos para descargar un CSV), que
 * sí es una lista, pero solo de textos: si trae listas dentro, se ignora.
 *
 * Solo toca la dirección: los formularios que envían listas (designaciones,
 * contactos, grados) van en el cuerpo de la petición y no cambian.
 */
class ParametrosSimples
{
    /** Parámetros de la dirección que pueden ser una lista de textos. */
    private const LISTAS = ['campos'];

    public function handle(Request $request, Closure $next): Response
    {
        foreach ($request->query->all() as $nombre => $valor) {
            if (is_array($valor) && ! (in_array($nombre, self::LISTAS, true) && array_is_list($valor) && array_filter($valor, 'is_array') === [])) {
                $request->query->remove($nombre);
            }
        }

        return $next($request);
    }
}
