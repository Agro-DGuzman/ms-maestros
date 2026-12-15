<?php

declare(strict_types=1);

namespace Tests\Soporte;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Un catálogo chico que cubre cada caso de visibilidad: tres productos que la
 * App tiene que ver y tres que no, cada uno oculto por una razón distinta.
 */
final class CatalogoDeEjemplo
{
    public static function sembrar(): void
    {
        // Las categorías son datos: vienen del catálogo de la web, no de una
        // lista fija. `insecticidas` queda sin productos a propósito.
        DB::table(self::tabla('categoria'))->insert([
            ['codigo' => 'herbicidas', 'nombre' => 'Herbicidas'],
            ['codigo' => 'semillas', 'nombre' => 'Semillas'],
            ['codigo' => 'insecticidas', 'nombre' => 'Insecticidas'],
        ]);

        $gliforte = self::producto([
            'codigo_articulo' => 'A-0142',
            'nombre' => 'Gliforte 68 SG',
            'codigo_categoria' => 'herbicidas',
            'presentacion' => 'Bolsa 10 Kg',
            'descripcion' => 'Herbicida sistémico no selectivo de amplio espectro.',
            'ingrediente_activo' => 'Glifosato sal de amonio 68%',
            'formulacion' => 'Gránulos solubles (SG)',
            'dosis_referencial' => '1,5 – 3,0 Kg/ha',
            'registro_entidad' => 'SENASAG',
            'registro_numero' => '1842-H',
            'imagen_url' => 'https://cdn.agropartners.com.bo/productos/A-0142.webp',
            'ficha_tecnica_url' => 'https://docs.agropartners.com.bo/A-0142-tds.pdf',
            'hoja_seguridad_url' => 'https://docs.agropartners.com.bo/A-0142-msds.pdf',
        ]);
        self::cultivos($gliforte, ['Soja', 'Barbecho químico']);

        self::producto([
            'codigo_articulo' => 'S-0101',
            'nombre' => 'Sorgo Jisunú 101',
            'codigo_categoria' => 'semillas',
            'presentacion' => 'Bolsa 20 Kg',
            'registro_entidad' => 'INIAF',
            'registro_numero' => 'SG-101',
            'registro_sanitario_url' => 'https://docs.agropartners.com.bo/S-0101-registro.pdf',
        ]);

        // Lo mínimo que puede tener un producto visible: sin presentación, sin
        // registro, sin imagen y sin documentos.
        self::producto([
            'codigo_articulo' => 'A-0219',
            'nombre' => 'Atrazina 90 WG',
            'codigo_categoria' => 'herbicidas',
        ]);

        // Queda afuera solo por la baja, como lo deja un DELETE de la ingesta:
        // activo en SAP, con la vigencia fijada en el momento de la baja.
        self::producto([
            'codigo_articulo' => 'A-0300',
            'nombre' => 'Dado de baja',
            'codigo_categoria' => 'herbicidas',
            'activo' => true,
            'dado_de_baja_el' => '2026-10-10 12:00:00',
            'vigente_desde' => '2026-10-10 12:00:00',
            'ficha_tecnica_url' => 'https://docs.agropartners.com.bo/A-0300-tds.pdf',
        ]);
        self::producto(['codigo_articulo' => null, 'nombre' => 'Sin código SAP todavía', 'codigo_categoria' => 'herbicidas']);
        self::producto(['codigo_articulo' => 'A-0400', 'nombre' => 'Sin categoría todavía', 'codigo_categoria' => null]);
    }

    /** El back-office edita por id: un producto puede no tener código todavía. */
    public static function idDe(string $nombre): int
    {
        $id = DB::table(self::tabla('producto'))->where('nombre', $nombre)->value('id_producto');

        if (! is_numeric($id)) {
            throw new RuntimeException("No hay un producto «{$nombre}» en el catálogo de ejemplo");
        }

        return (int) $id;
    }

    /** Lo que hace el back-office al ocultar, sin pasar por él: para probar la regla sola. */
    public static function ocultar(string $nombre): void
    {
        $tocados = DB::table(self::tabla('producto'))->where('nombre', $nombre)->update(['oculto_el' => '2026-12-15 12:00:00']);

        if ($tocados === 0) {
            throw new RuntimeException("No hay un producto «{$nombre}» en el catálogo de ejemplo");
        }
    }

    public static function tabla(string $nombre): string
    {
        return DB::getDriverName() === 'sqlsrv' ? "maestros.{$nombre}" : "maestros_{$nombre}";
    }

    /**
     * El catálogo de ejemplo es el que ya existía cuando se migró: la
     * migración lo marcó como anunciado (NP12). Sin la columna —la prueba de
     * esa misma migración la quita— se siembra sin marca.
     *
     * @param  array<string, mixed>  $columnas
     */
    private static function producto(array $columnas): int
    {
        if (Schema::hasColumn(self::tabla('producto'), 'anunciado_el')) {
            $columnas += ['anunciado_el' => '2026-11-01 00:00:00'];
        }

        return (int) DB::table(self::tabla('producto'))->insertGetId($columnas, 'id_producto');
    }

    /** @param list<string> $cultivos */
    private static function cultivos(int $producto, array $cultivos): void
    {
        foreach ($cultivos as $cultivo) {
            DB::table(self::tabla('producto_cultivo'))->insert(['id_producto' => $producto, 'cultivo' => $cultivo]);
        }
    }
}
