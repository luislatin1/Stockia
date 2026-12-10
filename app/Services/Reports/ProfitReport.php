<?php

namespace App\Services\Reports;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Utilidad bruta: ventas netas (SIN IVA) − costo de lo vendido, por día, mes o producto.
 *
 *  Ventas netas   = Σ líneas de venta (monto gravado + exento + no sujeto, ya con descuento)
 *                   − devoluciones de producto (cantidad × precio neto de la línea)
 *                   − ajustes de valor (notas de crédito de monto, sin mover producto).
 *  Costo vendido  = Σ cantidad × costo unitario − costo de lo devuelto que SÍ volvió a inventario
 *                   (lo devuelto dañado/vencido/con desperfecto no reingresa: queda como costo, es una pérdida).
 *
 * Costo unitario = el guardado en la línea al vender (`sale_items.costo_unitario`); en ventas anteriores a ese
 * cambio, el costo actual de la bodega, y la línea se cuenta como ESTIMADA.
 * Una devolución resta en el día en que se procesa, no en el de la venta original.
 * Solo ventas "completed": las canceladas o anuladas no cuentan (ni sus devoluciones).
 * Fuera de alcance por ahora: notas de débito (cargos adicionales) y las ventas del sistema histórico (legacy).
 */
class ProfitReport
{
    public function __construct(private readonly int $companyId)
    {
    }

    /**
     * @param  string  $agrupar  dia | mes | producto
     * @return array{filas: array, totales: array, estimadas: int, sin_costo: int, productos_sin_costo: array, productos: array}
     */
    public function build(CarbonInterface $desde, CarbonInterface $hasta, ?int $warehouseId = null, string $agrupar = 'dia'): array
    {
        $ini = $desde->copy()->startOfDay()->format('Y-m-d H:i:s');
        $fin = $hasta->copy()->endOfDay()->format('Y-m-d H:i:s');

        $porDia = $this->ventasPorDia($ini, $fin, $warehouseId);
        $devPorDia = $this->devolucionesPorDia($ini, $fin, $warehouseId);

        $dias = [];
        foreach ($porDia as $r) {
            $dias[$r->d] = array_merge($this->fila((string) $r->d), [
                'documentos' => (int) $r->docs, 'unidades' => (float) $r->unidades, 'ventas' => (float) $r->venta, 'costo' => (float) $r->costo,
            ]);
        }
        foreach ($devPorDia as $r) {
            $dias[$r->d] ??= $this->fila((string) $r->d);
            $dias[$r->d]['devoluciones'] = (float) $r->dev_venta + (float) $r->dev_valor;
            $dias[$r->d]['costo_devuelto'] = (float) $r->dev_costo;
        }
        ksort($dias);

        $filas = $agrupar === 'mes' ? $this->aMeses($dias) : array_values($dias);
        $filas = array_map(fn ($f) => $this->cerrar($f), $filas);

        $productos = $this->porProducto($ini, $fin, $warehouseId);
        if ($agrupar === 'producto') {
            $filas = $productos;
        }

        $calidad = $this->calidadDelCosto($ini, $fin, $warehouseId);

        return [
            'filas' => $filas,
            'totales' => $this->totales(array_values($dias)),
            'estimadas' => $calidad['estimadas'],
            'sin_costo' => $calidad['sin_costo'],
            'productos_sin_costo' => $calidad['productos'],
            'productos' => $productos,
        ];
    }

    // ------------------------------------------------------------------ SQL

    private function netoLinea(string $a = 'si'): string
    {
        return "(CASE WHEN (COALESCE({$a}.monto_gravado,0) + COALESCE({$a}.monto_exento,0) + COALESCE({$a}.monto_no_sujeto,0)) > 0
                      THEN (COALESCE({$a}.monto_gravado,0) + COALESCE({$a}.monto_exento,0) + COALESCE({$a}.monto_no_sujeto,0))
                      ELSE COALESCE({$a}.subtotal,0) END)";
    }

    private function costoUnitario(): string
    {
        return 'COALESCE(si.costo_unitario, pw.cost, 0)';
    }

    private function baseVentas(string $ini, string $fin, ?int $warehouseId)
    {
        return DB::table('sales as s')
            ->join('sale_items as si', 'si.sale_id', '=', 's.id')
            ->leftJoin('product_warehouse as pw', function ($j) {
                $j->on('pw.product_id', '=', 'si.product_id')->on('pw.warehouse_id', '=', 's.warehouse_id');
            })
            ->where('s.company_id', $this->companyId)
            ->where('s.status', 'completed')
            ->whereBetween('s.created_at', [$ini, $fin])
            ->when($warehouseId, fn ($q) => $q->where('s.warehouse_id', $warehouseId));
    }

    private function baseDevoluciones(string $ini, string $fin, ?int $warehouseId)
    {
        return DB::table('sale_adjustment_items as ai')
            ->join('sale_adjustments as a', 'a.id', '=', 'ai.sale_adjustment_id')
            ->join('sales as s', 's.id', '=', 'a.sale_id')
            ->join('sale_items as si', 'si.id', '=', 'ai.sale_item_id')
            ->leftJoin('product_warehouse as pw', function ($j) {
                $j->on('pw.product_id', '=', 'si.product_id')->on('pw.warehouse_id', '=', 's.warehouse_id');
            })
            ->where('s.company_id', $this->companyId)
            ->where('s.status', 'completed')
            ->whereBetween('a.created_at', [$ini, $fin])
            ->when($warehouseId, fn ($q) => $q->where('s.warehouse_id', $warehouseId));
    }

    private function ventasPorDia(string $ini, string $fin, ?int $warehouseId)
    {
        $neto = $this->netoLinea();

        return $this->baseVentas($ini, $fin, $warehouseId)
            ->selectRaw("DATE(s.created_at) as d, COUNT(DISTINCT s.id) as docs, SUM(si.quantity) as unidades,
                SUM({$neto}) as venta, SUM(si.quantity * {$this->costoUnitario()}) as costo")
            ->groupBy(DB::raw('DATE(s.created_at)'))->get();
    }

    private function devolucionesPorDia(string $ini, string $fin, ?int $warehouseId)
    {
        $neto = $this->netoLinea();

        return $this->baseDevoluciones($ini, $fin, $warehouseId)
            ->selectRaw("DATE(a.created_at) as d,
                SUM(ai.quantity * ({$neto} / NULLIF(si.quantity, 0))) as dev_venta,
                SUM(COALESCE(ai.credit_amount, 0)) as dev_valor,
                SUM(CASE WHEN ai.restocked = 1 THEN ai.quantity * {$this->costoUnitario()} ELSE 0 END) as dev_costo")
            ->groupBy(DB::raw('DATE(a.created_at)'))->get();
    }

    private function porProducto(string $ini, string $fin, ?int $warehouseId): array
    {
        $neto = $this->netoLinea();
        $costo = $this->costoUnitario();

        $ventas = $this->baseVentas($ini, $fin, $warehouseId)
            ->join('products as p', 'p.id', '=', 'si.product_id')
            ->selectRaw("si.product_id, p.name as nombre, p.codigo as codigo, COUNT(DISTINCT s.id) as docs, SUM(si.quantity) as unidades,
                SUM({$neto}) as venta, SUM(si.quantity * {$costo}) as costo")
            ->groupBy('si.product_id', 'p.name', 'p.codigo')->get();

        $devoluciones = $this->baseDevoluciones($ini, $fin, $warehouseId)
            ->selectRaw("si.product_id,
                SUM(ai.quantity * ({$neto} / NULLIF(si.quantity, 0))) as dev_venta,
                SUM(COALESCE(ai.credit_amount, 0)) as dev_valor,
                SUM(CASE WHEN ai.restocked = 1 THEN ai.quantity * {$costo} ELSE 0 END) as dev_costo")
            ->groupBy('si.product_id')->get()->keyBy('product_id');

        $filas = [];
        foreach ($ventas as $r) {
            $d = $devoluciones->get($r->product_id);
            $filas[] = $this->cerrar([
                'periodo' => (string) $r->product_id,
                'etiqueta' => trim(($r->codigo ? "{$r->codigo} · " : '').$r->nombre),
                'documentos' => (int) $r->docs, 'unidades' => (float) $r->unidades,
                'ventas' => (float) $r->venta, 'devoluciones' => $d ? (float) $d->dev_venta + (float) $d->dev_valor : 0.0,
                'costo' => (float) $r->costo, 'costo_devuelto' => $d ? (float) $d->dev_costo : 0.0,
            ]);
        }
        usort($filas, fn ($a, $b) => $b['utilidad'] <=> $a['utilidad']);

        return $filas;
    }

    /** Cuántas líneas usaron costo estimado (venta anterior al guardado del costo) y cuántas no tienen costo. */
    private function calidadDelCosto(string $ini, string $fin, ?int $warehouseId): array
    {
        $r = $this->baseVentas($ini, $fin, $warehouseId)
            ->selectRaw("SUM(CASE WHEN si.costo_unitario IS NULL THEN 1 ELSE 0 END) as estimadas,
                SUM(CASE WHEN {$this->costoUnitario()} = 0 THEN 1 ELSE 0 END) as sin_costo")->first();

        $productos = $this->baseVentas($ini, $fin, $warehouseId)
            ->join('products as p', 'p.id', '=', 'si.product_id')
            ->whereRaw("{$this->costoUnitario()} = 0")
            ->distinct()->orderBy('p.name')->limit(15)->pluck('p.name')->all();

        return ['estimadas' => (int) ($r->estimadas ?? 0), 'sin_costo' => (int) ($r->sin_costo ?? 0), 'productos' => $productos];
    }

    // ------------------------------------------------------------------ armado

    private function fila(string $periodo, ?string $etiqueta = null): array
    {
        return ['periodo' => $periodo, 'etiqueta' => $etiqueta ?? $periodo, 'documentos' => 0, 'unidades' => 0.0, 'ventas' => 0.0,
            'devoluciones' => 0.0, 'costo' => 0.0, 'costo_devuelto' => 0.0];
    }

    /** Suma los días de cada mes (los documentos son la suma de los de cada día: un documento es de un solo día). */
    private function aMeses(array $dias): array
    {
        $meses = [];
        foreach ($dias as $dia => $f) {
            $mes = substr((string) $dia, 0, 7);
            $meses[$mes] ??= $this->fila($mes);
            foreach (['documentos', 'unidades', 'ventas', 'devoluciones', 'costo', 'costo_devuelto'] as $k) {
                $meses[$mes][$k] += $f[$k];
            }
        }
        ksort($meses);

        return array_values($meses);
    }

    private function cerrar(array $f): array
    {
        $f['ventas_netas'] = round($f['ventas'] - $f['devoluciones'], 2);
        $f['costo_neto'] = round($f['costo'] - $f['costo_devuelto'], 2);
        $f['utilidad'] = round($f['ventas_netas'] - $f['costo_neto'], 2);
        $f['margen'] = $f['ventas_netas'] > 0 ? round($f['utilidad'] / $f['ventas_netas'] * 100, 2) : null;
        foreach (['ventas', 'devoluciones', 'costo', 'costo_devuelto'] as $k) {
            $f[$k] = round($f[$k], 2);
        }

        return $f;
    }

    private function totales(array $dias): array
    {
        $t = $this->fila('total', 'Total');
        foreach ($dias as $f) {
            foreach (['documentos', 'unidades', 'ventas', 'devoluciones', 'costo', 'costo_devuelto'] as $k) {
                $t[$k] += $f[$k];
            }
        }

        return $this->cerrar($t);
    }
}
