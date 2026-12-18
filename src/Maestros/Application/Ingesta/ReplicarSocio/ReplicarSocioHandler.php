<?php

declare(strict_types=1);

namespace Maestros\Application\Ingesta\ReplicarSocio;

use Core\Contracts\Request;
use Core\Contracts\RequestHandler;
use Core\Results\DomainException;
use Core\Results\Result;
use Core\Results\ResultWithValue;
use Maestros\Application\Eventos\RegistroDeSocioActualizado;
use Maestros\Application\Ingesta\IngestaErrors;
use Maestros\Application\Ingesta\OperacionDeIngesta;
use Maestros\Application\Ingesta\ResultadoDeIngesta;
use Maestros\Application\Ingesta\SocioIngresado;
use Maestros\Application\Ingesta\Vigencia;
use Maestros\Domain\Contactos\Celular;
use Maestros\Domain\Contactos\ContactoRepository;
use Maestros\Domain\Contactos\IdDePersona;
use Maestros\Domain\Contactos\PersonaDeContacto;
use Maestros\Domain\Grupos\GrupoEconomico;
use Maestros\Domain\Grupos\GrupoRepository;
use Maestros\Domain\Grupos\IdDeGrupo;
use Maestros\Domain\Socios\CodigoDeSocio;
use Maestros\Domain\Socios\LineaDeCredito;
use Maestros\Domain\Socios\RazonSocial;
use Maestros\Domain\Socios\Socio;
use Maestros\Domain\Socios\SocioErrors;
use Maestros\Domain\Socios\SocioRepository;

/**
 * Escribe lo que SAP confirmó sobre un socio: grupo, socio y contactos, en ese
 * orden y en una transacción (D14).
 *
 * Todo lo que puede fallar se decide antes de la primera escritura: un
 * `Result` fallido confirma la transacción, y un grupo escrito antes de una
 * validación fallida quedaría huérfano.
 */
final readonly class ReplicarSocioHandler implements RequestHandler
{
    public function __construct(
        private SocioRepository $socios,
        private GrupoRepository $grupos,
        private ContactoRepository $contactos,
        private RegistroDeSocioActualizado $registro,
    ) {}

    public function handle(Request $peticion): Result
    {
        assert($peticion instanceof ReplicarSocio);

        $cuerpo = $peticion->socio;
        $reemplazar = $peticion->operacion === OperacionDeIngesta::Reemplazar;

        if ($reemplazar && $peticion->cardCodeDeLaRuta !== $cuerpo->cardCode) {
            return ResultWithValue::failure(IngestaErrors::cardCodeNoCoincide());
        }

        $codigo = CodigoDeSocio::desde($cuerpo->cardCode);
        $existente = $this->socios->find($codigo);
        $vigente = $existente instanceof Socio && $existente->dadoDeBajaEl() === null;

        if (! $reemplazar && $vigente) {
            return ResultWithValue::failure(IngestaErrors::socioYaExiste($cuerpo->cardCode));
        }

        if ($reemplazar && ! $vigente) {
            return ResultWithValue::failure(SocioErrors::noEncontrado($cuerpo->cardCode));
        }

        // Una réplica nunca retrocede, tampoco detrás de una baja (la baja fijó
        // su vigencia en el momento en que se hizo), y la vigencia va antes que
        // el tipo: un envío viejo de cuando era un lead no puede dar de baja a
        // quien SAP ya convirtió en cliente.
        if ($existente instanceof Socio && ! Vigencia::esMasNuevo($cuerpo->vigenteDesde, $existente->vigenteDesde())) {
            return ResultWithValue::of(ResultadoDeIngesta::IgnoradoPorViejo);
        }

        // Solo los clientes son socios: un proveedor o un lead no se conserva,
        // y un socio que deja de ser cliente se da de baja.
        if ($cuerpo->tipoSap !== 'C') {
            if (! $existente instanceof Socio || ! $vigente) {
                return ResultWithValue::of(ResultadoDeIngesta::NoConservado);
            }

            $this->socios->save($existente->dadoDeBaja($peticion->momento));
            $this->contactos->darDeBajaLosQueNoVinieron($codigo, [], $peticion->momento);
            $this->publicar($codigo);

            return ResultWithValue::of(ResultadoDeIngesta::DadoDeBaja);
        }

        // Todo lo que puede lanzar, armado antes de escribir.
        $razonSocial = RazonSocial::desde($cuerpo->razonSocial);
        $lineaDeCredito = LineaDeCredito::desde($cuerpo->lineaDeCredito);
        $grupo = $cuerpo->grupo === null ? null : IdDeGrupo::desde($cuerpo->grupo->codigo);
        $ids = array_map(static fn ($c): IdDePersona => IdDePersona::deContactoSap($c->codigo), $cuerpo->contactos);

        $grupoCambio = $cuerpo->grupo !== null && $grupo !== null && $this->escribirGrupo($grupo, $cuerpo);

        $this->socios->save(Socio::replica(
            $codigo,
            $razonSocial,
            $grupo,
            $cuerpo->vigenteDesde,
            activo: $cuerpo->activo,
            origenEsquema: $cuerpo->origenEsquema,
            origenEventoId: $cuerpo->origenEventoId,
            lineaDeCredito: $lineaDeCredito,
        ));

        foreach ($cuerpo->contactos as $i => $contacto) {
            // `replicar` y no `save`: la habilitación la decide el back-office
            // y la ingesta no la escribe, ni siquiera con el valor que leyó
            // (una concedida en el medio quedaría pisada).
            $this->contactos->replicar(PersonaDeContacto::replica(
                $ids[$i],
                $codigo,
                $contacto->nombre,
                self::celular($contacto->celular),
                null,
                $cuerpo->vigenteDesde,
                activa: $contacto->activo,
            ));
        }

        $this->contactos->darDeBajaLosQueNoVinieron($codigo, array_values($ids), $peticion->momento);
        $this->publicar($codigo);

        if ($grupoCambio && $grupo !== null) {
            $this->publicarElRestoDelGrupo($grupo, $codigo);
        }

        return ResultWithValue::of(ResultadoDeIngesta::Aplicado);
    }

    /**
     * El evento sale de lo guardado y no del cuerpo, con el sello de
     * publicación (NG1). En la misma transacción, así un corte no deja socio
     * sin evento.
     */
    private function publicar(CodigoDeSocio $codigo): void
    {
        $this->registro->registrar($codigo);
    }

    /**
     * El grupo entra solo dentro de un socio, así que un nombre nuevo llegaría
     * a comercial solo en el socio que lo trajo (NG2). El grupo se lee una vez:
     * el más grande tiene cientos de socios.
     */
    private function publicarElRestoDelGrupo(IdDeGrupo $id, CodigoDeSocio $ingresado): void
    {
        $grupo = $this->grupos->find($id);
        assert($grupo instanceof GrupoEconomico);

        foreach ($this->socios->conLineaYSinBajaDelGrupo($id) as $socio) {
            if (! $socio->codigoDeSocio()->equals($ingresado)) {
                $this->registro->registrar($socio->codigoDeSocio(), $grupo);
            }
        }
    }

    /**
     * El grupo tiene su propia vigencia (D14): dos socios del mismo grupo se
     * leen en momentos distintos, y un nombre viejo no pisa uno nuevo.
     *
     * Dice si cambió lo que se publica del grupo: un grupo que no estaba
     * guardado (sus socios salieron con `grupoEconomico: null`) o con otro
     * nombre u otro segmento.
     */
    private function escribirGrupo(IdDeGrupo $id, SocioIngresado $cuerpo): bool
    {
        assert($cuerpo->grupo !== null);

        $guardado = $this->grupos->find($id);

        if ($guardado instanceof GrupoEconomico && ! Vigencia::esMasNuevo($cuerpo->vigenteDesde, $guardado->vigenteDesde())) {
            return false;
        }

        $nuevo = GrupoEconomico::replica($id, $cuerpo->grupo->nombre, $cuerpo->vigenteDesde, $cuerpo->grupo->segmento);
        $this->grupos->save($nuevo);

        // Contra lo que quedó guardado y no contra el cuerpo: el grupo recorta y
        // guarda un segmento vacío como null, y comparar el crudo republicaba
        // el grupo entero en cada envío.
        return ! $guardado instanceof GrupoEconomico
            || $guardado->nombre() !== $nuevo->nombre()
            || $guardado->segmento() !== $nuevo->segmento();
    }

    /** Un celular que no es un móvil boliviano no rechaza al socio: el contacto queda sin celular. */
    private static function celular(?string $celular): ?Celular
    {
        if ($celular === null || trim($celular) === '') {
            return null;
        }

        try {
            return Celular::desdeLocalBoliviano($celular);
        } catch (DomainException) {
            return null;
        }
    }
}
