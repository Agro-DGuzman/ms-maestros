<?php

declare(strict_types=1);

namespace Identidad\Application\Auth\IniciarSesion;

use Core\Contracts\Request;
use Core\Contracts\RequestHandler;
use Core\Results\Result;
use Core\Results\ResultWithValue;
use Identidad\Application\Contracts\BovedaDeContrasenas;
use Identidad\Application\Contracts\DirectorioDeContactos;
use Identidad\Application\Contracts\EmisorDeToken;
use Identidad\Application\Contracts\RelojDelSistema;
use Identidad\Application\Contracts\TokenEmitido;
use Identidad\Domain\Desafios\DesafioDeIngreso;
use Identidad\Domain\Desafios\DesafioErrors;
use Identidad\Domain\Desafios\DesafioRepository;
use Identidad\Domain\Dispositivos\Dispositivo;
use Identidad\Domain\Dispositivos\IdDeInstalacion;
use Identidad\Domain\Dispositivos\Plataforma;
use Identidad\Domain\Dispositivos\TokenPush;
use Identidad\Domain\Sesiones\IdDeSesion;
use Identidad\Domain\Sesiones\SesionDeAplicacion;
use Identidad\Domain\Sesiones\SesionRepository;
use Maestros\Domain\Contactos\IdDePersona;

final readonly class IniciarSesionHandler implements RequestHandler
{
    public function __construct(
        private DesafioRepository $desafios,
        private DirectorioDeContactos $directorio,
        private BovedaDeContrasenas $boveda,
        private EmisorDeToken $emisor,
        private SesionRepository $sesiones,
        private RelojDelSistema $reloj,
        private int $diasDeSesion,
    ) {}

    public function handle(Request $peticion): Result
    {
        assert($peticion instanceof IniciarSesion);

        $ahora = $this->reloj->ahora();
        $desafio = $this->desafios->find($peticion->idDeDesafio);

        // Un desafío inexistente responde igual que uno mal resuelto.
        if (! $desafio instanceof DesafioDeIngreso) {
            return ResultWithValue::failure(DesafioErrors::codigoInvalido());
        }

        $resuelto = $desafio->resolver($peticion->codigo, $ahora);
        $this->desafios->save($desafio);   // persiste el intento, acertado o no

        if ($resuelto->isFailure()) {
            return ResultWithValue::failure($resuelto->error);
        }

        // La persona es el número. Uno que no entra (no habilitado, en dos
        // grupos, de nadie) responde lo mismo que un código equivocado, para no
        // distinguir un caso del otro. El contexto se pide antes de abrir la
        // sesión, para no dejar abierta una que no sirve.
        $persona = IdDePersona::deCelular($desafio->celular());
        $contexto = $this->directorio->contexto($persona);
        $contrasena = $this->boveda->leer($persona);

        if ($contexto === null || $contrasena === null) {
            return ResultWithValue::failure(DesafioErrors::codigoInvalido());
        }

        $token = $this->emisor->emitirPara($persona, $contrasena);

        if ($token->isFailure()) {
            return ResultWithValue::failure($token->error);
        }

        $dispositivo = $peticion->instalacionId === null ? null : Dispositivo::registrar(
            IdDeInstalacion::desde($peticion->instalacionId),
            Plataforma::tryFrom((string) $peticion->plataforma) ?? Plataforma::Android,
            $peticion->tokenPush === null ? null : TokenPush::desde($peticion->tokenPush),
        );

        // Un teléfono es de la última sesión que lo registró (NP4): si no, en
        // un teléfono compartido le llegarían a una persona los avisos de otra.
        if ($dispositivo !== null) {
            foreach ($this->sesiones->abiertasConInstalacion($dispositivo->instalacion(), $ahora) as $anterior) {
                $anterior->desvincularDispositivo();
                $this->sesiones->save($anterior);
            }
        }

        // Y el token también: reinstalar da otra instalación, pero Firebase puede
        // devolver el mismo token, y entonces el push de quien estaba antes
        // sonaría en el teléfono de quien entra.
        $tokenPush = $dispositivo?->tokenPush();

        if ($tokenPush !== null) {
            foreach ($this->sesiones->abiertasConEsteTokenPush($tokenPush, $ahora) as $conElMismo) {
                $conElMismo->quitarTokenPush();
                $this->sesiones->save($conElMismo);
            }
        }

        $sesion = SesionDeAplicacion::abrir(
            IdDeSesion::nueva(),
            $persona,
            $dispositivo,
            $ahora,
            $ahora->modify('+'.$this->diasDeSesion.' days'),
        );

        $emitido = $token->value();
        assert($emitido instanceof TokenEmitido);

        $sesion->asociarRefresh($emitido->refreshToken, $ahora);
        $this->sesiones->save($sesion);

        return ResultWithValue::of([
            'token' => $emitido,
            'sesion' => $sesion,
            'contexto' => $contexto,
        ]);
    }
}
