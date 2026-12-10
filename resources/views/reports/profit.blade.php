@extends('layouts.app')

@section('title', 'Utilidad')

@section('content')
@php
    $m = fn ($v) => '$'.number_format((float) $v, 2);
    $t = $reporte['totales'];
    $titulo = ['dia' => 'Día', 'mes' => 'Mes', 'producto' => 'Producto'][$agrupar];
    $query = ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(), 'agrupar' => $agrupar, 'warehouse_id' => $warehouseId];
@endphp

<div class="space-y-5">
    <div>
        <h2 class="text-2xl font-bold text-gray-900">Utilidad</h2>
        <p class="text-sm text-gray-500">Ventas netas (sin IVA) menos el costo de lo vendido. Solo ventas completadas; las anuladas no cuentan.</p>
    </div>

    <form method="GET" action="{{ route('reports.profit') }}" class="flex flex-wrap items-end gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
        <div>
            <label class="mb-1 block text-xs font-medium text-gray-600">Desde</label>
            <input type="date" name="desde" value="{{ $desde->toDateString() }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
        </div>
        <div>
            <label class="mb-1 block text-xs font-medium text-gray-600">Hasta</label>
            <input type="date" name="hasta" value="{{ $hasta->toDateString() }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
        </div>
        <div>
            <label class="mb-1 block text-xs font-medium text-gray-600">Agrupar por</label>
            <select name="agrupar" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                <option value="dia" @selected($agrupar === 'dia')>Día</option>
                <option value="mes" @selected($agrupar === 'mes')>Mes</option>
                <option value="producto" @selected($agrupar === 'producto')>Producto</option>
            </select>
        </div>
        <div>
            <label class="mb-1 block text-xs font-medium text-gray-600">Bodega</label>
            <select name="warehouse_id" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                <option value="">Todas</option>
                @foreach($warehouses as $w)
                    <option value="{{ $w->id }}" @selected($warehouseId === $w->id)>{{ $w->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="flex gap-2">
            <button class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Ver</button>
            <a href="{{ route('reports.profit.export', $query) }}" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Exportar CSV</a>
        </div>
    </form>

    @if($errors->any())
        <div class="rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700">{{ $errors->first() }}</div>
    @endif

    @if($reporte['estimadas'] > 0)
        <div class="rounded border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            <strong>{{ $reporte['estimadas'] }}</strong> línea(s) de venta de este período son anteriores al registro del costo por venta:
            se calculó su costo con el <strong>costo actual</strong> del producto, así que ese tramo es una <strong>estimación</strong>.
        </div>
    @endif
    @if($reporte['sin_costo'] > 0)
        <div class="rounded border border-red-200 bg-red-50 p-3 text-sm text-red-800">
            <strong>{{ $reporte['sin_costo'] }}</strong> línea(s) se vendieron con costo $0.00, lo que <strong>infla la utilidad</strong>.
            Productos sin costo: {{ implode(', ', $reporte['productos_sin_costo']) }}{{ $reporte['sin_costo'] > count($reporte['productos_sin_costo']) ? '…' : '' }}.
            Registre el costo con una compra o en el producto.
        </div>
    @endif

    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
            <p class="text-xs uppercase tracking-wide text-gray-500">Ventas netas</p>
            <p class="mt-2 text-2xl font-bold text-gray-900">{{ $m($t['ventas_netas']) }}</p>
            @if($t['devoluciones'] > 0)<p class="text-xs text-gray-500">tras {{ $m($t['devoluciones']) }} en devoluciones</p>@endif
        </div>
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
            <p class="text-xs uppercase tracking-wide text-gray-500">Costo de lo vendido</p>
            <p class="mt-2 text-2xl font-bold text-gray-900">{{ $m($t['costo_neto']) }}</p>
        </div>
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 shadow-sm">
            <p class="text-xs uppercase tracking-wide text-emerald-700">Utilidad bruta</p>
            <p class="mt-2 text-2xl font-bold {{ $t['utilidad'] < 0 ? 'text-red-700' : 'text-emerald-900' }}">{{ $m($t['utilidad']) }}</p>
        </div>
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
            <p class="text-xs uppercase tracking-wide text-gray-500">Margen</p>
            <p class="mt-2 text-2xl font-bold text-gray-900">{{ $t['margen'] === null ? '—' : number_format($t['margen'], 1).' %' }}</p>
            <p class="text-xs text-gray-500">{{ number_format($t['documentos']) }} documentos · {{ rtrim(rtrim(number_format($t['unidades'], 2), '0'), '.') }} unidades</p>
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-4 py-2 text-left text-xs font-semibold uppercase text-gray-600">{{ $titulo }}</th>
                        <th class="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-600">Docs</th>
                        <th class="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-600">Unid.</th>
                        <th class="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-600">Ventas</th>
                        <th class="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-600">Devol.</th>
                        <th class="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-600">Ventas netas</th>
                        <th class="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-600">Costo</th>
                        <th class="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-600">Utilidad</th>
                        <th class="px-4 py-2 text-right text-xs font-semibold uppercase text-gray-600">Margen</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($reporte['filas'] as $f)
                        <tr>
                            <td class="px-4 py-2">
                                @if($agrupar === 'dia'){{ \Illuminate\Support\Carbon::parse($f['periodo'])->format('d/m/Y') }}
                                @elseif($agrupar === 'mes'){{ \Illuminate\Support\Carbon::parse($f['periodo'].'-01')->translatedFormat('F Y') }}
                                @else{{ $f['etiqueta'] }}@endif
                            </td>
                            <td class="px-4 py-2 text-right">{{ number_format($f['documentos']) }}</td>
                            <td class="px-4 py-2 text-right">{{ rtrim(rtrim(number_format($f['unidades'], 2), '0'), '.') }}</td>
                            <td class="px-4 py-2 text-right">{{ $m($f['ventas']) }}</td>
                            <td class="px-4 py-2 text-right text-gray-500">{{ $f['devoluciones'] > 0 ? $m($f['devoluciones']) : '—' }}</td>
                            <td class="px-4 py-2 text-right font-medium">{{ $m($f['ventas_netas']) }}</td>
                            <td class="px-4 py-2 text-right">{{ $m($f['costo_neto']) }}</td>
                            <td class="px-4 py-2 text-right font-semibold {{ $f['utilidad'] < 0 ? 'text-red-700' : 'text-emerald-700' }}">{{ $m($f['utilidad']) }}</td>
                            <td class="px-4 py-2 text-right text-gray-600">{{ $f['margen'] === null ? '—' : number_format($f['margen'], 1).' %' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="px-4 py-8 text-center text-gray-500">Sin ventas en el período seleccionado.</td></tr>
                    @endforelse
                </tbody>
                @if(count($reporte['filas']) > 0)
                    <tfoot class="bg-gray-50 font-semibold">
                        <tr>
                            <td class="px-4 py-2">Total</td>
                            <td class="px-4 py-2 text-right">{{ number_format($t['documentos']) }}</td>
                            <td class="px-4 py-2 text-right">{{ rtrim(rtrim(number_format($t['unidades'], 2), '0'), '.') }}</td>
                            <td class="px-4 py-2 text-right">{{ $m($t['ventas']) }}</td>
                            <td class="px-4 py-2 text-right">{{ $m($t['devoluciones']) }}</td>
                            <td class="px-4 py-2 text-right">{{ $m($t['ventas_netas']) }}</td>
                            <td class="px-4 py-2 text-right">{{ $m($t['costo_neto']) }}</td>
                            <td class="px-4 py-2 text-right {{ $t['utilidad'] < 0 ? 'text-red-700' : 'text-emerald-700' }}">{{ $m($t['utilidad']) }}</td>
                            <td class="px-4 py-2 text-right">{{ $t['margen'] === null ? '—' : number_format($t['margen'], 1).' %' }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>

    <p class="text-xs text-gray-500">
        Las devoluciones restan en el día en que se procesan. Lo devuelto sin abrir regresa a inventario (reduce el costo);
        lo dañado, vencido o con desperfecto queda como costo (pérdida). No incluye notas de débito ni el sistema histórico anterior.
    </p>
</div>
@endsection
