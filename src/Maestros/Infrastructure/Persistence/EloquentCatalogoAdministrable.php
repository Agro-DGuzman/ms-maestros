<?php

declare(strict_types=1);

namespace Maestros\Infrastructure\Persistence;

use App\Persistence\ComparacionSinAcentos;
use App\Persistence\FechaEnUtc;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Maestros\Application\Productos\CatalogoAdministrable;
use Maestros\Application\Productos\EnlacesDeProducto;
use Maestros\Application\Productos\FiltroDeEnlaces;
use Maestros\Application\Productos\ProductoAdministrable;

/**
 * Lista todo el catálogo, también lo que la App no ve: el área tiene que poder
 * cargar la imagen de un producto antes de que tenga código o categoría.
 */
final class EloquentCatalogoAdministrable implements CatalogoAdministrable
{
    use ComparacionSinAcentos;
    use FechaEnUtc;

    public function listar(?string $texto, FiltroDeEnlaces $filtro): array
    {
        $consulta = $this->consulta();

        $texto = $texto === null ? '' : trim($texto);

        if ($texto !== '') {
            $patron = $this->patronQueContiene($texto);
            $nombre = $this->comoTextoInsensible('p.nombre');
            $codigo = $this->comoTextoInsensible('p.codigo_articulo');

            $consulta->where(function (Builder $q) use ($patron, $nombre, $codigo): void {
                $q->whereRaw($nombre." LIKE ? ESCAPE '\\'", [$patron])
                    ->orWhereRaw($codigo." LIKE ? ESCAPE '\\'", [$patron]);
            });
        }

        match ($filtro) {
            FiltroDeEnlaces::SinImagen => $this->sinValor($consulta, 'p.imagen_url'),
            FiltroDeEnlaces::SinDocumentos => $consulta->where(function (Builder $q): void {
                $this->sinValor($q, 'p.ficha_tecnica_url');
                $this->sinValor($q, 'p.hoja_seguridad_url');
                $this->sinValor($q, 'p.registro_sanitario_url');
            }),
            FiltroDeEnlaces::Ocultos => $consulta->whereNotNull('p.oculto_el'),
            FiltroDeEnlaces::Todos => null,
        };

        return array_values(array_map(
            fn (object $fila): ProductoAdministrable => $this->aProducto((array) $fila),
            $consulta->orderBy('p.nombre')->orderBy('p.id_producto')->get()->all(),
        ));
    }

    public function buscar(int $id): ?ProductoAdministrable
    {
        $fila = $this->consulta()->where('p.id_producto', $id)->first();

        return $fila === null ? null : $this->aProducto((array) $fila);
    }

    public function guardarEnlaces(int $id, EnlacesDeProducto $enlaces): void
    {
        DB::table($this->tabla('producto'))->where('id_producto', $id)->update([
            'imagen_url' => $enlaces->imagen,
            'ficha_tecnica_url' => $enlaces->fichaTecnica,
            'hoja_seguridad_url' => $enlaces->hojaDeSeguridad,
            'registro_sanitario_url' => $enlaces->registroSanitario,
            'actualizado_en' => now(),
        ]);
    }

    public function guardarDescripcion(int $id, ?string $descripcion): void
    {
        DB::table($this->tabla('producto'))->where('id_producto', $id)->update([
            'descripcion' => $descripcion,
            'actualizado_en' => now(),
        ]);
    }

    public function ocultar(int $id, DateTimeImmutable $momento): bool
    {
        // El whereNull es la condición: si ya estaba oculto, no toca nada y
        // la base dice que no cambió.
        return DB::table($this->tabla('producto'))
            ->where('id_producto', $id)
            ->whereNull('oculto_el')
            ->update(['oculto_el' => self::enUtc($momento), 'actualizado_en' => now()]) === 1;
    }

    public function mostrar(int $id): bool
    {
        return DB::table($this->tabla('producto'))
            ->where('id_producto', $id)
            ->whereNotNull('oculto_el')
            ->update(['oculto_el' => null, 'actualizado_en' => now()]) === 1;
    }

    public function darDeBaja(int $id, DateTimeImmutable $momento): void
    {
        DB::table($this->tabla('producto'))->where('id_producto', $id)->update([
            'dado_de_baja_el' => self::enUtc($momento),
            'vigente_desde' => self::enUtc($momento),
            'actualizado_en' => now(),
        ]);
    }

    /** El left join deja la categoría en null si falta o si apunta a una que no existe. */
    private function consulta(): Builder
    {
        return DB::table($this->tabla('producto').' as p')
            ->leftJoin($this->tabla('categoria').' as c', 'c.codigo', '=', 'p.codigo_categoria')
            ->select([
                'p.id_producto', 'p.codigo_articulo', 'p.nombre', 'p.activo',
                'p.dado_de_baja_el', 'p.oculto_el', 'p.origen_esquema', 'p.descripcion',
                'p.imagen_url', 'p.ficha_tecnica_url', 'p.hoja_seguridad_url', 'p.registro_sanitario_url',
                'c.nombre as categoria_nombre',
            ]);
    }

    /** Vacío cuenta como ausente: una carga a mano puede dejar '' en vez de NULL. */
    private function sinValor(Builder $consulta, string $columna): void
    {
        $consulta->where(fn (Builder $q) => $q->whereNull($columna)->orWhere($columna, ''));
    }

    /** @param array<string, mixed> $fila */
    private function aProducto(array $fila): ProductoAdministrable
    {
        return new ProductoAdministrable(
            id: is_numeric($fila['id_producto'] ?? null) ? (int) $fila['id_producto'] : 0,
            itemCode: $this->textoOpcional($fila, 'codigo_articulo'),
            nombre: $this->textoOpcional($fila, 'nombre') ?? '',
            categoria: $this->textoOpcional($fila, 'categoria_nombre'),
            activo: (bool) ($fila['activo'] ?? false),
            dadoDeBaja: ($fila['dado_de_baja_el'] ?? null) !== null,
            llegoDeSap: $this->textoOpcional($fila, 'origen_esquema') !== null,
            descripcion: $this->textoOpcional($fila, 'descripcion'),
            enlaces: new EnlacesDeProducto(
                $this->textoOpcional($fila, 'imagen_url'),
                $this->textoOpcional($fila, 'ficha_tecnica_url'),
                $this->textoOpcional($fila, 'hoja_seguridad_url'),
                $this->textoOpcional($fila, 'registro_sanitario_url'),
            ),
            ocultoEl: $this->fechaOpcional($fila, 'oculto_el'),
        );
    }

    /** @param array<string, mixed> $fila */
    private function fechaOpcional(array $fila, string $clave): ?DateTimeImmutable
    {
        $valor = $fila[$clave] ?? null;

        return is_string($valor) && $valor !== '' ? new DateTimeImmutable($valor) : null;
    }

    /** @param array<string, mixed> $fila */
    private function textoOpcional(array $fila, string $clave): ?string
    {
        $valor = $fila[$clave] ?? null;

        if (! is_string($valor) && ! is_int($valor)) {
            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    private function tabla(string $nombre): string
    {
        return DB::getDriverName() === 'sqlsrv' ? "maestros.{$nombre}" : "maestros_{$nombre}";
    }
}
