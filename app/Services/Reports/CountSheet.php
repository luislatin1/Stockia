<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Datos de la hoja de conteo físico de inventario de UNA bodega: productos con su existencia en el sistema,
 * categoría y estante (si el módulo de inventario con ubicaciones está instalado).
 */
class CountSheet
{
    public const ORDENES = ['estante', 'nombre', 'codigo', 'categoria'];

    public function __construct(private readonly int $companyId)
    {
    }

    /**
     * @return array<int, array{id:int, codigo:string, nombre:string, categoria:string, estante:string, existencia:int, minimo:int}>
     */
    public function rows(int $warehouseId, ?int $categoryId = null, bool $soloConExistencia = true, string $orden = 'estante'): array
    {
        $q = DB::table('product_warehouse as pw')
            ->join('products as p', 'p.id', '=', 'pw.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('pw.company_id', $this->companyId)
            ->where('pw.warehouse_id', $warehouseId)
            ->when($categoryId, fn ($q) => $q->where('p.category_id', $categoryId))
            ->when($soloConExistencia, fn ($q) => $q->where('pw.stock', '>', 0))
            ->select('p.id', 'p.codigo', 'p.sku', 'p.barcode', 'p.name', 'c.nombre as categoria', 'pw.stock', 'pw.min_stock');

        $productos = $q->get();
        $estantes = $this->estantes($warehouseId, $productos->pluck('id')->all());

        $filas = $productos->map(fn ($r) => [
            'id' => (int) $r->id,
            'codigo' => (string) ($r->codigo ?: ($r->sku ?: ($r->barcode ?: ''))),
            'nombre' => (string) $r->name,
            'categoria' => (string) ($r->categoria ?? ''),
            'estante' => $estantes[(int) $r->id] ?? '',
            'existencia' => (int) $r->stock,
            'minimo' => (int) $r->min_stock,
        ])->all();

        usort($filas, function ($a, $b) use ($orden) {
            // Los productos sin estante van al final cuando se ordena por estante.
            $clave = fn ($f) => match ($orden) {
                'nombre' => [mb_strtolower($f['nombre'])],
                'codigo' => [$f['codigo'] === '' ? 1 : 0, $f['codigo'], mb_strtolower($f['nombre'])],
                'categoria' => [mb_strtolower($f['categoria']), mb_strtolower($f['nombre'])],
                default => [$f['estante'] === '' ? 1 : 0, $f['estante'], mb_strtolower($f['nombre'])],
            };

            return strnatcasecmp(implode("\x1F", array_map('strval', $clave($a))), implode("\x1F", array_map('strval', $clave($b))));
        });

        return $filas;
    }

    /** Estantes por producto ("A-3, B-1"); vacío si el módulo de ubicaciones no está instalado. */
    private function estantes(int $warehouseId, array $productIds): array
    {
        if ($productIds === [] || ! Schema::hasTable('product_locations')) {
            return [];
        }

        $mapa = [];
        $filas = DB::table('product_locations')
            ->where('company_id', $this->companyId)->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)->orderBy('estante')->get(['product_id', 'estante']);

        foreach ($filas as $f) {
            $mapa[(int) $f->product_id][] = $f->estante;
        }

        return array_map(fn ($e) => implode(', ', array_unique($e)), $mapa);
    }
}
