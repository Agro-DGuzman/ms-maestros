<?php

declare(strict_types=1);

namespace Identidad\Domain\Sesiones;

use DateTimeImmutable;

/**
 * Un refresh token que se emitió para una sesión. Solo el hash: el token en
 * claro no se guarda nunca. Deja de estar vigente cuando se usa para renovar o
 * cuando se descarta porque se usó otro de la misma sesión.
 */
final readonly class TokenDeRenovacion
{
    public function __construct(
        public string $hash,
        public DateTimeImmutable $emitidoEn,
        public ?DateTimeImmutable $usadoEn = null,
        public ?DateTimeImmutable $descartadoEn = null,
    ) {}

    public static function hashDe(string $refreshToken): string
    {
        return hash('sha256', $refreshToken);
    }

    public function estaVigente(): bool
    {
        return $this->usadoEn === null && $this->descartadoEn === null;
    }

    public function dejoDeSerVigenteEn(): ?DateTimeImmutable
    {
        return $this->usadoEn ?? $this->descartadoEn;
    }

    public function usadoEl(DateTimeImmutable $momento): self
    {
        return new self($this->hash, $this->emitidoEn, $momento, $this->descartadoEn);
    }

    public function descartadoEl(DateTimeImmutable $momento): self
    {
        return new self($this->hash, $this->emitidoEn, $this->usadoEn, $momento);
    }
}
