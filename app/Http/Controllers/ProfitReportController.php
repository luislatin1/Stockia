<?php

namespace App\Http\Controllers;

use App\Models\Warehouse;
use App\Services\Reports\ProfitReport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfitReportController extends Controller
{
    public function index(Request $request)
    {
        [$companyId, $desde, $hasta, $warehouseId, $agrupar] = $this->filtros($request);
        $reporte = (new ProfitReport($companyId))->build($desde, $hasta, $warehouseId, $agrupar);

        return view('reports.profit', [
            'reporte' => $reporte,
            'desde' => $desde,
            'hasta' => $hasta,
            'agrupar' => $agrupar,
            'warehouseId' => $warehouseId,
            'warehouses' => Warehouse::where('company_id', $companyId)->orderBy('name')->get(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        [$companyId, $desde, $hasta, $warehouseId, $agrupar] = $this->filtros($request);
        $reporte = (new ProfitReport($companyId))->build($desde, $hasta, $warehouseId, $agrupar);
        $nombre = sprintf('utilidad_%s_%s_a_%s.csv', $agrupar, $desde->format('Ymd'), $hasta->format('Ymd'));

        return response()->streamDownload(function () use ($reporte, $agrupar) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $titulo = ['dia' => 'Día', 'mes' => 'Mes', 'producto' => 'Producto'][$agrupar];
            fputcsv($out, [$titulo, 'Documentos', 'Unidades', 'Ventas (sin IVA)', 'Devoluciones', 'Ventas netas', 'Costo', 'Costo devuelto', 'Costo neto', 'Utilidad', 'Margen %'], ';');
            $n = fn ($v) => number_format((float) $v, 2, '.', '');
            foreach (array_merge($reporte['filas'], [array_merge($reporte['totales'], ['etiqueta' => 'TOTAL'])]) as $f) {
                fputcsv($out, [$f['etiqueta'], $f['documentos'], $f['unidades'], $n($f['ventas']), $n($f['devoluciones']), $n($f['ventas_netas']),
                    $n($f['costo']), $n($f['costo_devuelto']), $n($f['costo_neto']), $n($f['utilidad']), $f['margen'] === null ? '' : $n($f['margen'])], ';');
            }
            fclose($out);
        }, $nombre, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0:int, 1:Carbon, 2:Carbon, 3:?int, 4:string} */
    private function filtros(Request $request): array
    {
        $companyId = (int) session('current_company_id');

        $v = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde'],
            'agrupar' => ['nullable', 'in:dia,mes,producto'],
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where(fn ($q) => $q->where('company_id', $companyId))],
        ]);

        $desde = Carbon::parse($v['desde'] ?? now()->startOfMonth()->toDateString())->startOfDay();
        $hasta = Carbon::parse($v['hasta'] ?? now()->toDateString())->endOfDay();
        abort_if($desde->diffInDays($hasta) > 800, 422, 'El rango máximo es de unos 2 años.');

        return [$companyId, $desde, $hasta, ! empty($v['warehouse_id']) ? (int) $v['warehouse_id'] : null, $v['agrupar'] ?? 'dia'];
    }
}
