<?php

declare(strict_types=1);

namespace Identidad\Application\Auth\RenovarSesion;

use Core\Contracts\Request;
use Core\Contracts\RequestHandler;
use Core\Results\Result;
use Core\Results\ResultWithValue;
use Identidad\Application\Contracts\DirectorioDeContactos;
use Identidad\Application\Contracts\EmisorDeToken;
use Identidad\Application\Contracts\RelojDelSistema;
use Identidad\Application\Contracts\TokenEmitido;
use Identidad\Domain\Sesiones\Presentacion;
use Identidad\Domain\Sesiones\SesionDeAplicacion;
use Identidad\Domain\Sesiones\SesionErrors;
use Identidad\Domain\Sesiones\SesionRepository;
use Identidad\Domain\Sesiones\TokenDeRenovacion;
use Psr\Log\LoggerInterface;

final readonly class RenovarSesionHandler implements RequestHandler
{
    public function __construct(
        private SesionRepository $sesiones,
        private EmisorDeToken $emisor,
        private RelojDelSistema $reloj,
        private DirectorioDeContactos $directorio,
        private LoggerInterface $log,
    ) {}

    public function handle(Request $peticion): Result
    {
        assert($peticion instanceof RenovarSesion);

        $ahora = $this->reloj->ahora();
        $sesion = $this->sesiones->porRefreshHashParaRenovar(TokenDeRenovacion::hashDe($peticion->refreshToken));

        if (! $sesion instanceof SesionDeAplicacion || ! $sesion->estaAbierta($ahora)) {
            return ResultWithValue::failure(SesionErrors::refreshInvalido());
        }

        $presentacion = $sesion->presentar($peticion->refreshToken, $ahora);

        // No se sabe si lo presenta el dueño o quien lo copió: quedan afuera los
        // dos. El reuso cierra la sesión pase lo que pase con Keycloak.
        if ($presentacion === Presentacion::Reuso) {
            $sesion->cerrar($ahora);
            $this->sesiones->save($sesion);
            $this->emisor->revocar($peticion->refreshToken);
            $this->log->warning('Sesión cerrada por reuso del refresh token', [
                'persona' => $sesion->persona()->value(),
                'sesion' => $sesion->idDeSesion()->value(),
            ]);

            return ResultWithValue::failure(SesionErrors::refreshInvalido());
        }

        if ($presentacion === Presentacion::Desconocido) {
            return ResultWithValue::failure(SesionErrors::refreshInvalido());
        }

        // La sesión dura 30 días y el token 5 minutos: si la renovación no
        // preguntara, una baja en SAP no cortaría nada hasta que la sesión
        // venciera sola. Se cierra, y reactivarla después no la revive.
        if ($this->directorio->contexto($sesion->persona()) === null) {
            $sesion->cerrar($ahora);
            $this->sesiones->save($sesion);

            return ResultWithValue::failure(SesionErrors::refreshInvalido());
        }

        // Nada se escribe antes de que Keycloak responda: un Result fallido
        // confirma la transacción, y un corte de Keycloak dejaría tokens usados
        // que después contarían como reuso.
        $token = $this->emisor->renovar($peticion->refreshToken);

        if ($token->isFailure()) {
            return ResultWithValue::failure($token->error);
        }

        $emitido = $token->value();
        assert($emitido instanceof TokenEmitido);

        $sesion->renovar($peticion->refreshToken, $emitido->refreshToken, $ahora);
        $this->sesiones->save($sesion);

        return $token;
    }
}
