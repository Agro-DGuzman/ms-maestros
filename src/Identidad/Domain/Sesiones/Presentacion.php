<?php

declare(strict_types=1);

namespace Identidad\Domain\Sesiones;

/** Qué es un refresh token cuando alguien lo presenta para renovar la sesión. */
enum Presentacion
{
    case Vigente;

    /** Ya se usó o se descartó hace poco: una respuesta perdida o dos pedidos a la vez. */
    case Reintento;

    /** Ya se usó o se descartó hace más de la tolerancia: alguien lo copió. */
    case Reuso;

    case Desconocido;
}
