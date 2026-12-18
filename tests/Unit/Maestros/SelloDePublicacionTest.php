<?php

declare(strict_types=1);

use Maestros\Application\Eventos\SelloDePublicacion;

function enUtcConMicros(DateTimeImmutable $instante): string
{
    return $instante->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
}

it('sin sello sale la vigencia mas un microsegundo', function () {
    expect(enUtcConMicros(SelloDePublicacion::siguiente(new DateTimeImmutable('2026-10-05T12:00:00Z'), null)))
        ->toBe('2026-10-05T12:00:00.000001Z');
});

it('con un sello mas viejo que la vigencia sale la vigencia mas un microsegundo', function () {
    expect(enUtcConMicros(SelloDePublicacion::siguiente(new DateTimeImmutable('2026-10-05T13:00:00Z'), new DateTimeImmutable('2026-10-05T12:00:00.000001Z'))))
        ->toBe('2026-10-05T13:00:00.000001Z');
});

it('con un sello mas nuevo que la vigencia sale el sello mas un microsegundo', function () {
    expect(enUtcConMicros(SelloDePublicacion::siguiente(new DateTimeImmutable('2026-10-05T12:00:00Z'), new DateTimeImmutable('2026-10-05T12:00:00.000004Z'))))
        ->toBe('2026-10-05T12:00:00.000005Z');
});

it('una vigencia con desfase sale en UTC', function () {
    $siguiente = SelloDePublicacion::siguiente(new DateTimeImmutable('2026-10-05T08:00:00-04:00'), null);

    expect($siguiente->getTimezone()->getName())->toBe('UTC')
        ->and($siguiente->format('Y-m-d\TH:i:s.u\Z'))->toBe('2026-10-05T12:00:00.000001Z');
});
