<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Hoja de conteo</title>
    <style>
        @page { margin: 28px 30px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111; }
        h1 { font-size: 14px; margin: 0 0 2px; }
        .sub { font-size: 9px; color: #444; margin: 0 0 8px; }
        .firmas { width: 100%; margin: 8px 0 10px; }
        .firmas td { font-size: 9px; padding: 3px 0; }
        table.lista { width: 100%; border-collapse: collapse; }
        table.lista th { background: #eee; text-align: left; font-size: 8px; text-transform: uppercase; border: 1px solid #999; padding: 4px; }
        table.lista td { border: 1px solid #999; padding: 4px; height: 15px; }
        .r { text-align: right; }
        tr { page-break-inside: avoid; }
    </style>
</head>
<body>
    <h1>{{ $company?->name }}</h1>
    <p class="sub">Hoja de conteo de inventario · Bodega: <strong>{{ $warehouse->name }}</strong> · Generada el {{ $generado->format('d/m/Y H:i') }} · {{ count($filas) }} producto(s){{ $ciego ? ' · conteo a ciegas' : '' }}</p>
    <table class="firmas">
        <tr>
            <td>Contó: ______________________________</td>
            <td>Revisó: ______________________________</td>
            <td>Fecha del conteo: ____ / ____ / ________</td>
        </tr>
    </table>

    <table class="lista">
        <thead>
            <tr>
                <th style="width:22px">#</th>
                <th style="width:55px">Código</th>
                <th>Producto</th>
                <th style="width:70px">Categoría</th>
                <th style="width:45px">Estante</th>
                @unless($ciego)<th style="width:40px" class="r">Sistema</th>@endunless
                <th style="width:50px">Contado</th>
                <th style="width:40px">Dif.</th>
                <th style="width:90px">Observaciones</th>
            </tr>
        </thead>
        <tbody>
            @foreach($filas as $i => $f)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $f['codigo'] }}</td>
                    <td>{{ $f['nombre'] }}</td>
                    <td>{{ $f['categoria'] }}</td>
                    <td>{{ $f['estante'] }}</td>
                    @unless($ciego)<td class="r">{{ $f['existencia'] }}</td>@endunless
                    <td></td><td></td><td></td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
