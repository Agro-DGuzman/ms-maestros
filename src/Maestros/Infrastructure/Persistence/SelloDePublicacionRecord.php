<?php

declare(strict_types=1);

namespace Maestros\Infrastructure\Persistence;

use App\Persistence\TablaConEsquema;
use Illuminate\Database\Eloquent\Model;

/**
 * Sin cast de fecha a propósito: los casts de Eloquent en SQL Server
 * formatean sin fracción, y el sello vive de sus microsegundos. Se escribe y
 * se lee con `InstanteUtc`.
 *
 * @property string $codigo_de_socio
 * @property string $publicado_hasta
 */
final class SelloDePublicacionRecord extends Model
{
    use TablaConEsquema;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $primaryKey = 'codigo_de_socio';

    protected $guarded = [];

    public function getTable(): string
    {
        return $this->tablaEn('maestros', 'sellos_de_publicacion');
    }
}
