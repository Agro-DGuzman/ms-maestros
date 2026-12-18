<?php

declare(strict_types=1);

namespace Maestros\Application\Ingesta\PublicarSocios;

use Core\Contracts\EscrituraDeMaquina;
use Core\Contracts\Request;

/**
 * Pone en el outbox la foto de cada socio que ms-comercial tiene que tener (EM5).
 *
 * Sin `RequiereTransaccion` a propósito: el handler abre una transacción por
 * socio. Una sola sobre miles de socios los dejaba bloqueados hasta el final
 * de la corrida, y cada ingesta de uno ya publicado esperaba o chocaba con
 * ella. Un corte a mitad de camino deja publicados los anteriores, y volver
 * a correrla es seguro: cada evento sale con un sello nuevo.
 */
final readonly class PublicarSocios implements EscrituraDeMaquina, Request {}
