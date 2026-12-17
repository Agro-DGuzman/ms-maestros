<?php

declare(strict_types=1);

namespace Identidad\Domain\Sesiones;

use Core\Domain\AggregateRoot;
use DateTimeImmutable;
use Identidad\Domain\Dispositivos\Dispositivo;
use Identidad\Domain\Dispositivos\TokenPush;
use LogicException;
use Maestros\Domain\Contactos\IdDePersona;

/**
 * El período durante el cual una persona opera la App desde un dispositivo.
 * Es entidad y no objeto de valor porque importa *cuál*: se audita, se
 * revoca, se correlaciona.
 *
 * El dispositivo puede perderse antes del cierre: un teléfono es de la última
 * sesión que lo registró (NP4), así que a otro que entra en el mismo teléfono
 * no le llegan los avisos de quien estaba antes.
 */
final class SesionDeAplicacion extends AggregateRoot
{
    /**
     * Cuánto después de dejar de ser vigente un refresh token todavía cuenta
     * como reintento y no como copia: una respuesta perdida con mala señal, o
     * dos renovaciones a la vez. Es una regla de seguridad, no un ajuste.
     */
    public const TOLERANCIA_DE_REINTENTO_EN_SEGUNDOS = 120;

    /**
     * @param  list<TokenDeRenovacion>  $tokensDeRenovacion  los que se cargaron: no hace falta
     *                                                       conocer los usados hace mucho
     */
    private function __construct(
        IdDeSesion $id,
        private readonly IdDePersona $persona,
        private ?Dispositivo $dispositivo,
        private readonly DateTimeImmutable $iniciadaEn,
        private readonly DateTimeImmutable $expiraEn,
        private ?DateTimeImmutable $cerradaEn,
        private ?string $refreshHash = null,
        private ?DateTimeImmutable $tokenPushActualizadoEn = null,
        private array $tokensDeRenovacion = [],
    ) {
        parent::__construct($id);
    }

    public static function abrir(
        IdDeSesion $id,
        IdDePersona $persona,
        ?Dispositivo $dispositivo,
        DateTimeImmutable $iniciadaEn,
        DateTimeImmutable $expiraEn,
    ): self {
        $tokenEn = $dispositivo?->tokenPush() === null ? null : $iniciadaEn;

        return new self($id, $persona, $dispositivo, $iniciadaEn, $expiraEn, null, null, $tokenEn);
    }

    /** @param  list<TokenDeRenovacion>  $tokensDeRenovacion */
    public static function reconstituir(
        IdDeSesion $id,
        IdDePersona $persona,
        ?Dispositivo $dispositivo,
        DateTimeImmutable $iniciadaEn,
        DateTimeImmutable $expiraEn,
        ?DateTimeImmutable $cerradaEn,
        ?string $refreshHash = null,
        ?DateTimeImmutable $tokenPushActualizadoEn = null,
        array $tokensDeRenovacion = [],
    ): self {
        return new self(
            $id, $persona, $dispositivo, $iniciadaEn, $expiraEn, $cerradaEn,
            $refreshHash, $tokenPushActualizadoEn, $tokensDeRenovacion,
        );
    }

    /** Cerrar también desregistra el teléfono de las notificaciones (NP5). */
    public function cerrar(DateTimeImmutable $ahora): void
    {
        $this->cerradaEn ??= $ahora;
        $this->quitarTokenPush();
    }

    /** Sin dispositivo no hay a qué atarle el token: la App lo manda siempre en el login (NP19). */
    public function cambiarTokenPush(TokenPush $token, DateTimeImmutable $ahora): void
    {
        if ($this->dispositivo === null) {
            return;
        }

        $this->dispositivo = $this->dispositivo->conToken($token);
        $this->tokenPushActualizadoEn = $ahora;
    }

    public function quitarTokenPush(): void
    {
        $this->dispositivo = $this->dispositivo?->conToken(null);
        $this->tokenPushActualizadoEn = null;
    }

    public function desvincularDispositivo(): void
    {
        $this->dispositivo = null;
        $this->tokenPushActualizadoEn = null;
    }

    /**
     * Solo el hash: el refresh token en claro nunca se guarda. La columna vieja
     * se sigue escribiendo para que volver a la revisión anterior no saque a
     * nadie de la App.
     */
    public function asociarRefresh(string $refreshToken, DateTimeImmutable $ahora): void
    {
        $this->tokensDeRenovacion[] = new TokenDeRenovacion(TokenDeRenovacion::hashDe($refreshToken), $ahora);
        $this->refreshHash = TokenDeRenovacion::hashDe($refreshToken);
    }

    public function presentar(string $refreshToken, DateTimeImmutable $ahora): Presentacion
    {
        $hash = TokenDeRenovacion::hashDe($refreshToken);
        $token = $this->tokenRegistrado($hash);

        if ($token instanceof TokenDeRenovacion) {
            $dejoDeSerVigente = $token->dejoDeSerVigenteEn();

            if ($dejoDeSerVigente === null) {
                return Presentacion::Vigente;
            }

            $tolerancia = $dejoDeSerVigente->modify('+'.self::TOLERANCIA_DE_REINTENTO_EN_SEGUNDOS.' seconds');

            return $ahora <= $tolerancia ? Presentacion::Reintento : Presentacion::Reuso;
        }

        // Una sesión abierta antes de que existiera el registro de tokens solo
        // tiene el último en la columna vieja: ese es el vigente.
        return $hash === $this->refreshHash ? Presentacion::Vigente : Presentacion::Desconocido;
    }

    /**
     * Si el presentado estaba vigente, queda usado y los demás vigentes se
     * descartan: la renovación que llega primero decide la cadena. En un
     * reintento no se toca nada, para que la tolerancia se siga contando desde
     * que el token dejó de ser vigente y no se estire reintento tras reintento.
     */
    public function renovar(string $presentado, string $nuevo, DateTimeImmutable $ahora): void
    {
        $presentacion = $this->presentar($presentado, $ahora);

        if ($presentacion !== Presentacion::Vigente && $presentacion !== Presentacion::Reintento) {
            throw new LogicException('Solo se renueva con un refresh token vigente o con un reintento');
        }

        if ($presentacion === Presentacion::Vigente) {
            $hash = TokenDeRenovacion::hashDe($presentado);

            if (! $this->tokenRegistrado($hash) instanceof TokenDeRenovacion) {
                // Venía de la columna vieja: no se sabe cuándo se emitió.
                $this->tokensDeRenovacion[] = new TokenDeRenovacion($hash, $ahora);
            }

            $this->tokensDeRenovacion = array_map(
                fn (TokenDeRenovacion $t): TokenDeRenovacion => match (true) {
                    ! $t->estaVigente() => $t,
                    $t->hash === $hash => $t->usadoEl($ahora),
                    default => $t->descartadoEl($ahora),
                },
                $this->tokensDeRenovacion,
            );
        }

        $this->asociarRefresh($nuevo, $ahora);
    }

    /** @return list<TokenDeRenovacion> */
    public function tokensDeRenovacion(): array
    {
        return $this->tokensDeRenovacion;
    }

    private function tokenRegistrado(string $hash): ?TokenDeRenovacion
    {
        foreach ($this->tokensDeRenovacion as $token) {
            if ($token->hash === $hash) {
                return $token;
            }
        }

        return null;
    }

    public function refreshHash(): ?string
    {
        return $this->refreshHash;
    }

    public function estaAbierta(DateTimeImmutable $ahora): bool
    {
        return $this->cerradaEn === null && $ahora <= $this->expiraEn;
    }

    public function idDeSesion(): IdDeSesion
    {
        $id = $this->id();
        assert($id instanceof IdDeSesion);

        return $id;
    }

    public function persona(): IdDePersona
    {
        return $this->persona;
    }

    public function dispositivo(): ?Dispositivo
    {
        return $this->dispositivo;
    }

    public function tokenPush(): ?TokenPush
    {
        return $this->dispositivo?->tokenPush();
    }

    public function tokenPushActualizadoEn(): ?DateTimeImmutable
    {
        return $this->tokenPushActualizadoEn;
    }

    public function iniciadaEn(): DateTimeImmutable
    {
        return $this->iniciadaEn;
    }

    public function expiraEn(): DateTimeImmutable
    {
        return $this->expiraEn;
    }

    public function cerradaEn(): ?DateTimeImmutable
    {
        return $this->cerradaEn;
    }
}
