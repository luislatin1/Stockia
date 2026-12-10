<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Warehouse;
use App\Services\Reports\CountSheet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventoryCountController extends Controller
{
    public function index(Request $request)
    {
        [$companyId, $warehouse, $categoryId, $solo, $ciego, $orden] = $this->filtros($request);

        return view('inventory.count-sheet', [
            'warehouses' => Warehouse::where('company_id', $companyId)->orderBy('name')->get(),
            'categories' => DB::table('categories')->where('company_id', $companyId)->orderBy('nombre')->get(['id', 'nombre']),
            'filas' => (new CountSheet($companyId))->rows($warehouse->id, $categoryId, $solo, $orden),
            'warehouse' => $warehouse,
            'categoryId' => $categoryId,
            'solo' => $solo,
            'ciego' => $ciego,
            'orden' => $orden,
            'company' => Company::find($companyId),
            'generado' => now(),
        ]);
    }

    public function pdf(Request $request)
    {
        if (! app()->bound('dompdf.wrapper')) {
            return redirect()->route('inventory.count-sheet')->withErrors('PDF no disponible: instala barryvdh/laravel-dompdf.');
        }

        [$companyId, $warehouse, $categoryId, $solo, $ciego, $orden] = $this->filtros($request);

        $pdf = app('dompdf.wrapper');
        $pdf->setPaper('letter', 'portrait');
        $pdf->loadView('inventory.count-sheet-pdf', [
            'filas' => (new CountSheet($companyId))->rows($warehouse->id, $categoryId, $solo, $orden),
            'warehouse' => $warehouse,
            'ciego' => $ciego,
            'company' => Company::find($companyId),
            'generado' => now(),
        ]);

        return $pdf->stream('hoja-de-conteo-'.$warehouse->id.'-'.now()->format('Ymd').'.pdf');
    }

    public function csv(Request $request): StreamedResponse
    {
        [$companyId, $warehouse, $categoryId, $solo, $ciego, $orden] = $this->filtros($request);
        $filas = (new CountSheet($companyId))->rows($warehouse->id, $categoryId, $solo, $orden);

        return response()->streamDownload(function () use ($filas, $ciego) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_merge(['Código', 'Producto', 'Categoría', 'Estante'], $ciego ? [] : ['Existencia sistema'], ['Contado', 'Diferencia', 'Observaciones']), ';');
            foreach ($filas as $f) {
                fputcsv($out, array_merge([$f['codigo'], $f['nombre'], $f['categoria'], $f['estante']], $ciego ? [] : [$f['existencia']], ['', '', '']), ';');
            }
            fclose($out);
        }, 'hoja_de_conteo_'.$warehouse->id.'_'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0:int, 1:Warehouse, 2:?int, 3:bool, 4:bool, 5:string} */
    private function filtros(Request $request): array
    {
        $companyId = (int) session('current_company_id');

        $v = $request->validate([
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where(fn ($q) => $q->where('company_id', $companyId))],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where(fn ($q) => $q->where('company_id', $companyId))],
            'orden' => ['nullable', 'in:'.implode(',', CountSheet::ORDENES)],
        ]);

        $warehouse = Warehouse::where('company_id', $companyId)->find($v['warehouse_id'] ?? (int) session('current_warehouse_id'))
            ?? Warehouse::where('company_id', $companyId)->orderBy('id')->firstOrFail();

        // La casilla "solo con existencia" viene marcada por defecto; el formulario envía solo=0 al desmarcarla.
        $solo = $request->has('filtrado') ? $request->boolean('solo') : true;

        return [$companyId, $warehouse, ! empty($v['category_id']) ? (int) $v['category_id'] : null, $solo, $request->boolean('ciego'), $v['orden'] ?? 'estante'];
    }
}
