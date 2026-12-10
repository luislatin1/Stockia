<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Currency;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Reports\CountSheet;
use App\Services\Reports\ProfitReport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Reporte de utilidad (día/mes/producto) y hoja de conteo de inventario. */
class ReportesTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Warehouse $bodega;

    private Warehouse $bodega2;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $currency = Currency::firstOrCreate(['code' => 'USD'], ['name' => 'Dolar', 'symbol' => '$']);
        $this->company = Company::create(['name' => 'Empresa de Prueba', 'currency_id' => $currency->id]);
        $this->bodega = Warehouse::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Central', 'code' => 'B-1', 'is_active' => true]);
        $this->bodega2 = Warehouse::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => 'Sucursal', 'code' => 'B-2', 'is_active' => true]);

        $this->admin = $this->usuario('SuperAdmin');
    }

    private function usuario(string $rol): User
    {
        $u = User::factory()->create();
        $cu = DB::table('company_user')->insertGetId(['company_id' => $this->company->id, 'user_id' => $u->id, 'role' => $rol, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$this->bodega, $this->bodega2] as $w) {
            DB::table('company_user_warehouse')->insert(['company_user_id' => $cu, 'warehouse_id' => $w->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $u;
    }

    private function entrar(?User $u = null): void
    {
        $this->actingAs($u ?? $this->admin)->withSession(['current_company_id' => $this->company->id, 'current_warehouse_id' => $this->bodega->id]);
    }

    private function producto(string $nombre, float $costo, int $stock = 10, ?Warehouse $w = null, ?int $categoria = null): Product
    {
        $p = Product::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'name' => $nombre, 'price' => 20, 'stock' => 0, 'category_id' => $categoria]);
        DB::table('product_warehouse')->insert([
            'company_id' => $this->company->id, 'product_id' => $p->id, 'warehouse_id' => ($w ?? $this->bodega)->id,
            'stock' => $stock, 'min_stock' => 0, 'cost' => $costo, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $p;
    }

    /** Venta completada con una línea; `neto` es el valor de la línea SIN IVA. */
    private function venta(Product $p, int $cant, float $neto, string $fecha, string $estado = 'completed', ?Warehouse $w = null, array $linea = []): array
    {
        $sale = new Sale();
        $sale->forceFill([
            'company_id' => $this->company->id, 'warehouse_id' => ($w ?? $this->bodega)->id, 'status' => $estado, 'document_type' => 'factura', 'tipo_dte' => '01',
            'subtotal' => $neto, 'gravadas' => $neto, 'iva' => round($neto * .13, 2), 'total' => round($neto * 1.13, 2), 'payment_method' => 'cash',
            'numero_interno' => 'V-'.uniqid(), 'created_at' => $fecha.' 10:00:00', 'updated_at' => $fecha.' 10:00:00',
        ])->save();

        $item = new SaleItem();
        $item->forceFill($linea + [
            'sale_id' => $sale->id, 'product_id' => $p->id, 'quantity' => $cant, 'price' => $neto / $cant, 'precio_unitario' => $neto / $cant,
            'monto_gravado' => $neto, 'monto_exento' => 0, 'monto_no_sujeto' => 0, 'subtotal' => $neto, 'total_item' => round($neto * 1.13, 2),
        ])->save();

        return [$sale->fresh(), $item->fresh()];
    }

    private function devolucion(Sale $sale, SaleItem $item, int $cant, string $fecha, bool $reingresa = true, ?float $valor = null): void
    {
        $a = DB::table('sale_adjustments')->insertGetId([
            'sale_id' => $sale->id, 'company_id' => $this->company->id, 'warehouse_id' => $sale->warehouse_id, 'processed_by_user_id' => $this->admin->id,
            'action_type' => 'return_items', 'created_at' => $fecha.' 15:00:00', 'updated_at' => $fecha.' 15:00:00',
        ]);
        DB::table('sale_adjustment_items')->insert([
            'sale_adjustment_id' => $a, 'sale_item_id' => $item->id, 'product_id' => $item->product_id, 'quantity' => $cant,
            'credit_amount' => $valor, 'product_condition' => $valor !== null ? 'n/a' : ($reingresa ? 'unopened' : 'damaged'),
            'restocked' => $reingresa && $valor === null, 'created_at' => $fecha.' 15:00:00', 'updated_at' => $fecha.' 15:00:00',
        ]);
    }

    private function reporte(string $desde, string $hasta, ?int $bodega = null, string $agrupar = 'dia'): array
    {
        return (new ProfitReport($this->company->id))->build(Carbon::parse($desde), Carbon::parse($hasta), $bodega, $agrupar);
    }

    // ------------------------------------------------------------- utilidad

    public function test_utilidad_basica_ventas_menos_costo_y_margen(): void
    {
        $p = $this->producto('Camisa', 6.00);
        $this->venta($p, 3, 30.00, '2026-12-03');

        $r = $this->reporte('2026-12-01', '2026-12-31');

        $f = $r['filas'][0];
        $this->assertSame('2026-12-03', $f['periodo']);
        $this->assertEquals([30.0, 18.0, 12.0, 40.0], [$f['ventas_netas'], $f['costo_neto'], $f['utilidad'], $f['margen']]);
        $this->assertSame([1, 3.0], [$f['documentos'], $f['unidades']]);
        $this->assertEquals(12.0, $r['totales']['utilidad']);
        $this->assertSame(0, $r['estimadas']);
    }

    public function test_el_costo_se_congela_al_vender_y_un_cambio_posterior_no_altera_el_pasado(): void
    {
        $p = $this->producto('Camisa', 6.00);
        [, $item] = $this->venta($p, 3, 30.00, '2026-12-03');
        $this->assertEquals(6.0, (float) $item->costo_unitario, 'se guardó el costo de la bodega al crear la línea');

        DB::table('product_warehouse')->where('product_id', $p->id)->update(['cost' => 9.00]); // sube el costo

        $this->assertEquals(18.0, $this->reporte('2026-12-01', '2026-12-31')['filas'][0]['costo_neto'], 'la venta vieja sigue costando 6');
    }

    public function test_las_ventas_sin_costo_guardado_usan_el_costo_actual_y_se_marcan_estimadas(): void
    {
        $p = $this->producto('Camisa', 6.00);
        [, $item] = $this->venta($p, 3, 30.00, '2026-12-03');
        DB::table('sale_items')->where('id', $item->id)->update(['costo_unitario' => null]); // venta anterior al cambio
        DB::table('product_warehouse')->where('product_id', $p->id)->update(['cost' => 9.00]);

        $r = $this->reporte('2026-12-01', '2026-12-31');

        $this->assertEquals(27.0, $r['filas'][0]['costo_neto'], 'costo actual 9 × 3');
        $this->assertSame(1, $r['estimadas']);
    }

    public function test_exento_no_sujeto_y_ventas_viejas_sin_desglose_cuentan_como_venta(): void
    {
        $p = $this->producto('Pan', 1.00);
        $this->venta($p, 1, 10.00, '2026-12-04', 'completed', null, ['monto_gravado' => 0, 'monto_exento' => 10.0]);
        $this->venta($p, 1, 5.00, '2026-12-04', 'completed', null, ['monto_gravado' => 0, 'monto_no_sujeto' => 5.0]);
        $this->venta($p, 1, 7.00, '2026-12-04', 'completed', null, ['monto_gravado' => 0, 'monto_exento' => 0, 'subtotal' => 7.0]); // sin desglose DTE

        $this->assertEquals(22.0, $this->reporte('2026-12-04', '2026-12-04')['totales']['ventas']);
    }

    public function test_las_ventas_canceladas_o_anuladas_no_cuentan(): void
    {
        $p = $this->producto('Camisa', 6.00);
        $this->venta($p, 1, 10.00, '2026-12-05');
        $this->venta($p, 1, 99.00, '2026-12-05', 'cancelled');
        $this->venta($p, 1, 99.00, '2026-12-05', 'annulled');

        $r = $this->reporte('2026-12-05', '2026-12-05');
        $this->assertEquals(10.0, $r['totales']['ventas']);
        $this->assertSame(1, $r['totales']['documentos']);
    }

    public function test_devolucion_sin_abrir_resta_venta_y_costo_el_dia_que_se_procesa(): void
    {
        $p = $this->producto('Camisa', 6.00);
        [$sale, $item] = $this->venta($p, 3, 30.00, '2026-12-03');
        $this->devolucion($sale, $item, 1, '2026-12-05');

        $r = $this->reporte('2026-12-01', '2026-12-31');
        $porDia = array_column($r['filas'], null, 'periodo');

        $this->assertEquals(12.0, $porDia['2026-12-03']['utilidad']);
        $this->assertEquals(10.0, $porDia['2026-12-05']['devoluciones']);
        $this->assertEquals(-4.0, $porDia['2026-12-05']['utilidad'], 'ese día: −10 de venta, −6 de costo que volvió a inventario');
        $this->assertEquals(8.0, $r['totales']['utilidad'], 'total: (30−10) − (18−6)');
    }

    public function test_lo_devuelto_danado_no_reingresa_y_queda_como_perdida(): void
    {
        $p = $this->producto('Camisa', 6.00);
        [$sale, $item] = $this->venta($p, 3, 30.00, '2026-12-03');
        $this->devolucion($sale, $item, 1, '2026-12-05', false);

        $t = $this->reporte('2026-12-01', '2026-12-31')['totales'];

        $this->assertEquals(20.0, $t['ventas_netas']);
        $this->assertEquals(18.0, $t['costo_neto'], 'el costo no baja: el producto no volvió a inventario');
        $this->assertEquals(2.0, $t['utilidad']);
    }

    public function test_el_ajuste_de_valor_resta_venta_sin_tocar_costo(): void
    {
        $p = $this->producto('Camisa', 6.00);
        [$sale, $item] = $this->venta($p, 3, 30.00, '2026-12-03');
        $this->devolucion($sale, $item, 0, '2026-12-04', true, 5.00);

        $t = $this->reporte('2026-12-01', '2026-12-31')['totales'];

        $this->assertEquals([25.0, 18.0, 7.0], [$t['ventas_netas'], $t['costo_neto'], $t['utilidad']]);
    }

    public function test_devoluciones_de_ventas_anuladas_no_cuentan(): void
    {
        $p = $this->producto('Camisa', 6.00);
        [$sale, $item] = $this->venta($p, 3, 30.00, '2026-12-03', 'annulled');
        $this->devolucion($sale, $item, 1, '2026-12-05');

        $t = $this->reporte('2026-12-01', '2026-12-31')['totales'];
        $this->assertEquals([0.0, 0.0], [$t['ventas_netas'], $t['costo_neto']]);
    }

    public function test_agrupa_por_mes_y_por_producto(): void
    {
        $a = $this->producto('Alfa', 2.00);
        $b = $this->producto('Beta', 9.00);
        $this->venta($a, 2, 20.00, '2026-11-30'); // 20 − 4 = 16
        $this->venta($a, 1, 10.00, '2026-12-01'); // 10 − 2 = 8
        $this->venta($b, 1, 12.00, '2026-12-15'); // 12 − 9 = 3

        $meses = $this->reporte('2026-11-01', '2026-12-31', null, 'mes')['filas'];
        $this->assertSame(['2026-11', '2026-12'], array_column($meses, 'periodo'));
        $this->assertEquals([16.0, 11.0], array_column($meses, 'utilidad'));
        $this->assertSame([1, 2], array_column($meses, 'documentos'));

        $productos = $this->reporte('2026-11-01', '2026-12-31', null, 'producto')['filas'];
        $this->assertSame(['Alfa', 'Beta'], array_column($productos, 'etiqueta'), 'ordenado por utilidad');
        $this->assertEquals([24.0, 3.0], array_column($productos, 'utilidad'));
        $this->assertEquals(80.0, $productos[0]['margen']);
    }

    public function test_filtra_por_bodega_y_el_rango_incluye_el_dia_final_completo(): void
    {
        $p = $this->producto('Camisa', 6.00);
        $p2 = $this->producto('Camisa B', 4.00, 10, $this->bodega2);
        $this->venta($p, 1, 10.00, '2026-12-10', 'completed', $this->bodega);
        $this->venta($p2, 1, 10.00, '2026-12-10', 'completed', $this->bodega2);
        $this->venta($p, 1, 10.00, '2026-12-11', 'completed', $this->bodega); // fuera del rango

        $this->assertEquals(20.0, $this->reporte('2026-12-10', '2026-12-10')['totales']['ventas'], 'las dos bodegas, y el día final entero');
        $r = $this->reporte('2026-12-10', '2026-12-10', $this->bodega2->id);
        $this->assertEquals([10.0, 6.0], [$r['totales']['ventas'], $r['totales']['utilidad']]);
    }

    public function test_avisa_de_productos_vendidos_sin_costo(): void
    {
        $sin = $this->producto('Regalo sin costo', 0.00);
        $con = $this->producto('Con costo', 5.00);
        $this->venta($sin, 1, 10.00, '2026-12-06');
        $this->venta($con, 1, 10.00, '2026-12-06');

        $r = $this->reporte('2026-12-06', '2026-12-06');
        $this->assertSame(1, $r['sin_costo']);
        $this->assertSame(['Regalo sin costo'], $r['productos_sin_costo']);
    }

    public function test_otra_empresa_no_se_mezcla(): void
    {
        $p = $this->producto('Camisa', 6.00);
        $this->venta($p, 1, 10.00, '2026-12-06');

        $otra = (new ProfitReport($this->company->id + 999))->build(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
        $this->assertSame([], $otra['filas']);
    }

    // ------------------------------------------------------------- pantallas utilidad

    public function test_pantalla_y_csv_de_utilidad(): void
    {
        $p = $this->producto('Camisa', 6.00);
        $this->venta($p, 3, 30.00, '2026-12-03');
        $this->entrar();

        $this->get(route('reports.profit', ['desde' => '2026-12-01', 'hasta' => '2026-12-31']))
            ->assertOk()->assertSee('Utilidad bruta', false)->assertSee('$12.00', false)->assertSee('40.0 %', false);

        $csv = $this->get(route('reports.profit.export', ['desde' => '2026-12-01', 'hasta' => '2026-12-31', 'agrupar' => 'producto']));
        $csv->assertOk();
        $contenido = $csv->streamedContent();
        $this->assertStringContainsString('Producto;Documentos', $contenido);
        $this->assertStringContainsString('Camisa;1;3;30.00;0.00;30.00;18.00;0.00;18.00;12.00;40.00', $contenido);
        $this->assertStringContainsString('TOTAL', $contenido);
    }

    public function test_solo_administradores_ven_los_reportes_y_se_validan_los_filtros(): void
    {
        $this->entrar($this->usuario('Vendedor'));
        // El middleware de rol redirige a quien no es administrador; en ningún caso ve el reporte.
        $this->assertNotSame(200, $this->get(route('reports.profit'))->getStatusCode());
        $this->assertNotSame(200, $this->get(route('inventory.count-sheet'))->getStatusCode());
        $this->assertNotSame(200, $this->get(route('inventory.count-sheet.csv'))->getStatusCode());

        $this->entrar();
        $this->get(route('reports.profit', ['desde' => '2026-12-10', 'hasta' => '2026-12-01']))->assertSessionHasErrors('hasta');

        $ajena = Company::create(['name' => 'Otra', 'currency_id' => $this->company->currency_id]);
        $w = Warehouse::withoutGlobalScopes()->create(['company_id' => $ajena->id, 'name' => 'Ajena', 'code' => 'X-1', 'is_active' => true]);
        $this->get(route('reports.profit', ['warehouse_id' => $w->id]))->assertSessionHasErrors('warehouse_id');
    }

    // ------------------------------------------------------------- hoja de conteo

    private function categoria(string $nombre): int
    {
        return DB::table('categories')->insertGetId(['company_id' => $this->company->id, 'nombre' => $nombre, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function estante(Product $p, string $estante, ?Warehouse $w = null): void
    {
        DB::table('product_locations')->insert(['company_id' => $this->company->id, 'product_id' => $p->id, 'warehouse_id' => ($w ?? $this->bodega)->id, 'estante' => $estante, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_la_hoja_lista_los_productos_de_la_bodega_con_su_existencia(): void
    {
        $abarrotes = $this->categoria('Abarrotes');
        $a = $this->producto('Arroz', 1, 12, null, $abarrotes);
        $b = $this->producto('Frijol', 1, 0, null, $abarrotes);   // sin existencia
        $c = $this->producto('Sal', 1, 7, $this->bodega2);        // otra bodega

        $filas = (new CountSheet($this->company->id))->rows($this->bodega->id);
        $this->assertSame(['Arroz'], array_column($filas, 'nombre'), 'solo con existencia, solo de esa bodega');
        $this->assertSame([12, 'Abarrotes'], [$filas[0]['existencia'], $filas[0]['categoria']]);

        $todos = (new CountSheet($this->company->id))->rows($this->bodega->id, null, false);
        $this->assertSame(['Arroz', 'Frijol'], array_column($todos, 'nombre'));
    }

    public function test_filtra_por_categoria_y_ordena_por_estante_con_los_sin_estante_al_final(): void
    {
        $abarrotes = $this->categoria('Abarrotes');
        $licores = $this->categoria('Licores');
        $x = $this->producto('Zeta', 1, 5, null, $abarrotes);
        $y = $this->producto('Alfa', 1, 5, null, $abarrotes);
        $z = $this->producto('Medio', 1, 5, null, $licores);
        $this->estante($x, 'A-1');
        $this->estante($y, 'B-2');
        // $z sin estante

        $hoja = new CountSheet($this->company->id);
        $this->assertSame(['Zeta', 'Alfa', 'Medio'], array_column($hoja->rows($this->bodega->id), 'nombre'), 'por estante; sin estante al final');
        $this->assertSame(['Alfa', 'Medio', 'Zeta'], array_column($hoja->rows($this->bodega->id, null, true, 'nombre'), 'nombre'));
        $this->assertSame(['Zeta', 'Alfa'], array_column($hoja->rows($this->bodega->id, $abarrotes), 'nombre'));
    }

    public function test_pantalla_de_conteo_con_y_sin_existencia_a_ciegas(): void
    {
        $this->producto('Arroz Premium', 1, 12);
        $this->entrar();

        $this->get(route('inventory.count-sheet'))->assertOk()->assertSee('Arroz Premium', false)->assertSee('Contó:', false)->assertSee('text-right">Sistema</th>', false);
        $ciego = $this->get(route('inventory.count-sheet', ['ciego' => 1, 'filtrado' => 1]));
        $ciego->assertOk()->assertSee('Arroz Premium', false)->assertDontSee('text-right">Sistema</th>', false)->assertSee('conteo a ciegas', false);
    }

    public function test_csv_de_conteo_y_pdf(): void
    {
        $this->producto('Arroz Premium', 1, 12);
        $this->entrar();

        $csv = $this->get(route('inventory.count-sheet.csv'));
        $csv->assertOk();
        $this->assertStringContainsString('Código;Producto;Categoría;Estante;"Existencia sistema";Contado;Diferencia;Observaciones', $csv->streamedContent());

        $ciego = $this->get(route('inventory.count-sheet.csv', ['ciego' => 1]))->streamedContent();
        $this->assertStringNotContainsString('Existencia sistema', $ciego);
        $this->assertStringContainsString('Arroz Premium', $ciego);

        $pdf = $this->get(route('inventory.count-sheet.pdf'));
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }
}
