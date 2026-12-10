@extends('layouts.app')

@section('title', 'Hoja de conteo')

@section('content')
@php
    $query = ['warehouse_id' => $warehouse->id, 'category_id' => $categoryId, 'solo' => $solo ? 1 : 0, 'filtrado' => 1, 'ciego' => $ciego ? 1 : 0, 'orden' => $orden];
@endphp

<style>
    @media print {
        .no-imprimir { display: none !important; }
        aside, nav, header, footer { display: none !important; }
        .hoja { border: 0 !important; box-shadow: none !important; }
        .hoja table { font-size: 11px; }
        .hoja tr { page-break-inside: avoid; }
    }
</style>

<div class="space-y-5">
    <div class="no-imprimir">
        <h2 class="text-2xl font-bold text-gray-900">Hoja de conteo de inventario</h2>
        <p class="text-sm text-gray-500">Genere la lista de una bodega para contar a mano y compare después con la existencia del sistema.</p>
    </div>

    <form method="GET" action="{{ route('inventory.count-sheet') }}" class="no-imprimir flex flex-wrap items-end gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
        <input type="hidden" name="filtrado" value="1">
        <div>
            <label class="mb-1 block text-xs font-medium text-gray-600">Bodega</label>
            <select name="warehouse_id" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                @foreach($warehouses as $w)
                    <option value="{{ $w->id }}" @selected($w->id === $warehouse->id)>{{ $w->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="mb-1 block text-xs font-medium text-gray-600">Categoría</label>
            <select name="category_id" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                <option value="">Todas</option>
                @foreach($categories as $c)
                    <option value="{{ $c->id }}" @selected($categoryId === (int) $c->id)>{{ $c->nombre }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="mb-1 block text-xs font-medium text-gray-600">Ordenar por</label>
            <select name="orden" class="rounded-lg border border-gray-300 px-3 py-2 text-sm">
                <option value="estante" @selected($orden === 'estante')>Estante (recorrido)</option>
                <option value="nombre" @selected($orden === 'nombre')>Nombre</option>
                <option value="codigo" @selected($orden === 'codigo')>Código</option>
                <option value="categoria" @selected($orden === 'categoria')>Categoría</option>
            </select>
        </div>
        <label class="flex items-center gap-2 pb-2 text-sm text-gray-700">
            <input type="checkbox" name="solo" value="1" @checked($solo)> Solo con existencia
        </label>
        <label class="flex items-center gap-2 pb-2 text-sm text-gray-700">
            <input type="checkbox" name="ciego" value="1" @checked($ciego)> Conteo a ciegas (sin existencia)
        </label>
        <div class="flex flex-wrap gap-2">
            <button class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Generar</button>
            <button type="button" onclick="window.print()" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Imprimir</button>
            <a href="{{ route('inventory.count-sheet.pdf', $query) }}" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">PDF</a>
            <a href="{{ route('inventory.count-sheet.csv', $query) }}" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">CSV</a>
        </div>
    </form>

    @if($errors->any())
        <div class="no-imprimir rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700">{{ $errors->first() }}</div>
    @endif

    <div class="hoja rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
        <div class="mb-4 flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-lg font-bold text-gray-900">{{ $company?->name }}</p>
                <p class="text-sm text-gray-700">Hoja de conteo de inventario · Bodega: <strong>{{ $warehouse->name }}</strong></p>
                <p class="text-xs text-gray-500">Generada el {{ $generado->format('d/m/Y H:i') }} · {{ count($filas) }} producto(s){{ $ciego ? ' · conteo a ciegas' : '' }}</p>
            </div>
            <div class="text-sm text-gray-700">
                <p>Contó: ______________________________</p>
                <p class="mt-2">Revisó: _____________________________</p>
                <p class="mt-2">Fecha del conteo: ____ / ____ / ________</p>
            </div>
        </div>

        <table class="min-w-full border-collapse text-sm">
            <thead>
                <tr class="bg-gray-100 text-left text-xs font-semibold uppercase text-gray-700">
                    <th class="border border-gray-300 px-2 py-1.5">#</th>
                    <th class="border border-gray-300 px-2 py-1.5">Código</th>
                    <th class="border border-gray-300 px-2 py-1.5">Producto</th>
                    <th class="border border-gray-300 px-2 py-1.5">Categoría</th>
                    <th class="border border-gray-300 px-2 py-1.5">Estante</th>
                    @unless($ciego)<th class="border border-gray-300 px-2 py-1.5 text-right">Sistema</th>@endunless
                    <th class="border border-gray-300 px-2 py-1.5 text-center" style="width:80px">Contado</th>
                    <th class="border border-gray-300 px-2 py-1.5 text-center" style="width:70px">Dif.</th>
                    <th class="border border-gray-300 px-2 py-1.5" style="width:130px">Observaciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse($filas as $i => $f)
                    <tr>
                        <td class="border border-gray-300 px-2 py-1.5 text-gray-500">{{ $i + 1 }}</td>
                        <td class="border border-gray-300 px-2 py-1.5">{{ $f['codigo'] }}</td>
                        <td class="border border-gray-300 px-2 py-1.5 font-medium">{{ $f['nombre'] }}</td>
                        <td class="border border-gray-300 px-2 py-1.5">{{ $f['categoria'] }}</td>
                        <td class="border border-gray-300 px-2 py-1.5">{{ $f['estante'] }}</td>
                        @unless($ciego)<td class="border border-gray-300 px-2 py-1.5 text-right">{{ $f['existencia'] }}</td>@endunless
                        <td class="border border-gray-300 px-2 py-1.5"></td>
                        <td class="border border-gray-300 px-2 py-1.5"></td>
                        <td class="border border-gray-300 px-2 py-1.5"></td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="border border-gray-300 px-2 py-6 text-center text-gray-500">No hay productos para esos filtros en esta bodega.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
