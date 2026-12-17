<?php

declare(strict_types=1);

namespace Identidad\Infrastructure\Persistence;

use App\Persistence\TablaConEsquema;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $hash
 * @property string $id_de_sesion
 * @property CarbonImmutable $emitido_en
 * @property CarbonImmutable|null $usado_en
 * @property CarbonImmutable|null $descartado_en
 */
final class TokenDeRenovacionRecord extends Model
{
    use TablaConEsquema;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $primaryKey = 'hash';

    protected $guarded = [];

    protected $casts = [
        'emitido_en' => 'immutable_datetime',
        'usado_en' => 'immutable_datetime',
        'descartado_en' => 'immutable_datetime',
    ];

    public function getTable(): string
    {
        return $this->tablaEn('identidad', 'tokens_de_renovacion');
    }
}
