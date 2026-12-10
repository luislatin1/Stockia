# Reportes: utilidad y hoja de conteo

Solicitados por el contador (2026-12-10). Pendiente aparte: mejorar los libros de IVA (ver abajo).

## Utilidad (Reportes > Utilidad, `reports.profit`)
Utilidad bruta = **ventas netas (sin IVA) − costo de lo vendido**, por día, mes o producto, con filtro de rango y bodega y exportación CSV.

- **Ventas netas** = suma de las líneas de venta (gravado + exento + no sujeto, ya con descuento) − devoluciones − ajustes de valor.
- **Costo** = cantidad × costo unitario − costo de lo devuelto **que volvió a inventario**. Lo devuelto dañado, vencido o con desperfecto no reingresa: queda como costo (pérdida).
- **Costo unitario congelado:** desde la migración `2026_12_10_100000` cada línea de venta guarda el costo de la bodega al venderse (`sale_items.costo_unitario`, lo fija el modelo `SaleItem` al crearse, así que cubre POS, ventas web y API). Las ventas anteriores quedan en NULL y usan el costo ACTUAL de la bodega: el reporte avisa cuántas líneas son **estimadas**.
- El costo de la bodega (`product_warehouse.cost`) es hoy el de la **última compra** (no promedio): la utilidad hereda esa política. **Decisión pendiente con el contador:** costo promedio ponderado o PEPS (ver módulo de Contabilidad pendiente).
- Las devoluciones restan el día en que se procesan, no el de la venta original. Solo cuentan ventas `completed`: las canceladas o anuladas desaparecen con sus devoluciones.
- Avisa de líneas vendidas con costo $0 (inflan la utilidad) y lista los productos.
- **Fuera de alcance:** notas de débito (cargos adicionales) y el sistema histórico anterior (`legacy_sales`, sin costo ni desglose de IVA confiable).
- Código: `app/Services/Reports/ProfitReport.php` (consultas portables MySQL/SQLite), `ProfitReportController`, vista `reports/profit`.

## Hoja de conteo (Inventario > Hoja de conteo, `inventory.count-sheet`)
Lista imprimible de una bodega para contar a mano: código, producto, categoría, estante, existencia en sistema, columnas en blanco (contado, diferencia, observaciones) y líneas de firma. Filtros: bodega, categoría, solo con existencia, **conteo a ciegas** (oculta la existencia), orden por estante (recorrido; los sin estante al final), nombre, código o categoría. Salidas: pantalla/imprimir, PDF y CSV. Los estantes salen del módulo de inventario (`product_locations`) si está instalado.
Código: `app/Services/Reports/CountSheet.php`, `InventoryCountController`, vistas `inventory/count-sheet*`. No registra los conteos ni genera ajustes de inventario (queda como mejora).

## Permisos
`reports-profit` y `inventory-count` (Admin y SuperAdmin por defecto; ajustables por usuario como el resto).

## Libros de IVA: pendiente
Existen en DTE > Libros de IVA (contribuyente, consumidor final, compras; pantalla y CSV por mes) pero son básicos: salen de la tabla de ventas, no de los DTE aceptados; sin número de control/código de generación/sello; sin notas de crédito y débito, retenciones ni percepciones; exportaciones mezcladas con consumidor final; sin tratamiento de anulados ni sujeto excluido en compras; sin PDF. Plan: reconstruirlos desde los DTE aceptados por fecha de generación (Normativa 10.2). **Falta el formato/plantilla que usa el contador** (columnas exactas).

Pruebas: `tests/Feature/ReportesTest.php`.
