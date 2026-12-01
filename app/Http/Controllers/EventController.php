<?php

namespace App\Http\Controllers;

use App\Exports\BudgetsExport;
use App\Http\Responses\ApiResponse;
use App\Models\Budget;
use App\Models\Payment;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Excel as ExcelFormat;

class EventController extends Controller
{
    public function index(Request $request)
{
    try {
        $perPage = $request->query('per_page');
        $page = $request->query('page', 1);
        $startDate = $request->query('start_date', now()->toDateString());

        $query = Budget::with([
            'place',
            'client',
            'budgetStatus',
            'budgetDeliveryData',
            'logisticsSheet',
            'payments.paymentType',
            'payments.paymentMethod',
            'payments.paymentStatus',
            'payments.user'
        ])
        ->where('id_budget_status', 3);

        // Buscador por ID de presupuesto o nombre del cliente
        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function($q) use ($search) {
                // Buscar por ID de presupuesto
                $q->where('id', 'like', '%' . $search . '%')
                  // Buscar por nombre del cliente (campo client_name en budgets)
                  ->orWhere('client_name', 'like', '%' . $search . '%');
            });
        }

        // Filtros
        if ($request->has('place')) {
            $query->where('id_place', $request->input('place'));
        }

        if ($request->has('client')) {
            $query->where('id_client', $request->input('client'));
        }

        if ($request->has('date_event')) {
            $query->whereDate('date_event', $request->input('date_event'));
        }

        if ($request->has('start_date')) {
            $query->whereDate('date_event', '>=', $startDate);
        }

        if ($request->has('pending_balance') && $request->input('pending_balance') == 1) {
            $query->where(function ($q) {
                $q->where('total', '>', 0)
                    ->whereRaw('(
                        SELECT COALESCE(SUM(p.amount), 0) 
                        FROM payments p 
                        WHERE p.id_budget = budgets.id 
                        AND p.id_payment_status = 1
                    ) < budgets.total');
            });
        }

        if ($request->has('pending_balance') && $request->input('pending_balance') == 0) {
            $query->where(function ($q) {
                $q->where('total', '=', 0)
                    ->orWhereRaw('(
                        SELECT COALESCE(SUM(p.amount), 0)
                        FROM payments p
                        WHERE p.id_budget = budgets.id
                        AND p.id_payment_status = 1
                    ) >= budgets.total');
            });
        }

        // Ordenar por cercanía a start_date usando una subconsulta
        $query->orderByRaw('ABS(UNIX_TIMESTAMP(date_event) - UNIX_TIMESTAMP(?)) ASC', [$startDate]);

        // Ejecutar query
        if ($perPage) {
            $budgets = $query->paginate($perPage, ['*'], 'page', $page);
            $data = collect($budgets->items());
            $meta_data = [
                'page' => $budgets->currentPage(),
                'per_page' => $budgets->perPage(),
                'total' => $budgets->total(),
                'last_page' => $budgets->lastPage(),
            ];
        } else {
            $data = $query->get();
            $meta_data = null;
        }

        return ApiResponse::paginate('Eventos obtenidos correctamente', 200, $data, $meta_data, [
            'request' => $request,
            'module' => 'event',
            'endpoint' => 'Obtener eventos aprobados',
        ]);
    } catch (\Exception $e) {
        return ApiResponse::create('Error al obtener eventos', 500, ['error' => $e->getMessage()], [
            'request' => $request,
            'module' => 'event',
            'endpoint' => 'Obtener eventos aprobados',
        ]);
    }
}

    public function show($id)
    {
        try {
            $budget = Budget::with([
                'client.contacts',
                'place.locality',
                'place.province',
                'budgetDeliveryData.locality',
                'budgetProducts.product',
                'payments.paymentType',
                'payments.paymentMethod',
                'payments.paymentStatus',
                'logisticsSheet'
            ])->where('id_budget_status', 3) // O ID del estado aprobado
                ->findOrFail($id);

            return ApiResponse::create('Evento obtenido correctamente', 200, $budget, [
                'module' => 'event',
                'endpoint' => 'Obtener evento por ID',
            ]);
        } catch (\Exception $e) {
            return ApiResponse::create('Error al obtener el evento', 500, ['error' => $e->getMessage()], [
                'module' => 'event',
                'endpoint' => 'Obtener evento por ID',
            ]);
        }
    }

    //Hacer endpoint dentro de eventos para recibir una fecha desde y una fecha hasta y generar un excel. Se deja un ejemplo del excel a generar

    public function exportEvents(Request $request)
    {
        try {
            $startDate = $request->query('start_date');
            $endDate = $request->query('end_date');

            if (!$startDate || !$endDate) {
                return response()->json(['error' => 'Debe proporcionar una fecha de inicio y una fecha de fin'], 400);
            }

            $budgets = Budget::with(['place', 'client', 'budgetStatus', 'budgetDeliveryData', 'payments'])
                ->where('id_budget_status', 3) // O ID del estado aprobado
                ->whereBetween('date_event', [$startDate, $endDate])
                ->get();

            // Aquí se generaría el archivo Excel con los datos obtenidos
            $fileName = 'events_' . now()->format('Ymd_His') . '.xlsx';
            $directory = public_path('storage/events');

            // Crear el directorio si no existe
            if (!file_exists(public_path('storage/events'))) {
                mkdir(public_path('storage/events'), 0755, true);
            };

            $filePath = $directory . '/' . $fileName;

            $writer = Excel::raw(new BudgetsExport($budgets), ExcelFormat::XLSX);
            file_put_contents($filePath, $writer);
            // Por simplicidad, retornamos los datos en formato JSON
            return ApiResponse::create('Archivo exportado correctamente', 200, [
                'file_url' => 'events/' . $fileName
            ], [
                'request' => $request,
                'module' => 'event',
                'endpoint' => 'Exportar eventos por fecha',
            ]);
        } catch (\Exception $e) {
            return ApiResponse::create('Error al exportar eventos', 500, ['error' => $e->getMessage()], [
                'module' => 'event',
                'endpoint' => 'Exportar eventos por fecha',
            ]);
        }
    }

    /**
     * Descarga un archivo .json con TODA la información de un evento
     * (presupuesto aprobado): cliente, lugar, transporte, ficha de entrega,
     * ficha logística, productos (con combos, atributos, línea, tipo, etc.),
     * reservas de stock, pagos e historial. Pensado para subirlo a Claude en
     * lugar de sacarle fotos a la ficha de entrega en papel.
     */
    public function exportJsonById(Request $request, $id)
    {
        try {
            $events = $this->eventsForJsonExport()->where('id', $id)->get();

            if ($events->isEmpty()) {
                return ApiResponse::create('Evento no encontrado', 404, ['error' => 'Evento no encontrado'], [
                    'request' => $request,
                    'module' => 'event',
                    'endpoint' => 'Exportar evento a JSON',
                ]);
            }

            return $this->jsonDownload($events, 'evento_' . $id . '_' . now()->format('Ymd_His') . '.json');
        } catch (\Exception $e) {
            return ApiResponse::create('Error al exportar el evento', 500, ['error' => $e->getMessage()], [
                'request' => $request,
                'module' => 'event',
                'endpoint' => 'Exportar evento a JSON',
            ]);
        }
    }

    /**
     * Igual que exportJsonById pero para varios eventos en un único archivo.
     * Acepta `ids` (array o lista separada por comas: ?ids=12,15,20) o un
     * rango `start_date` + `end_date` (sobre la fecha del evento).
     */
    public function exportJson(Request $request)
    {
        try {
            $ids = $request->query('ids');
            if (is_string($ids)) {
                $ids = explode(',', $ids);
            }
            $ids = collect($ids ?? [])->map(fn ($v) => (int) trim($v))->filter()->unique()->values();

            $startDate = $request->query('start_date');
            $endDate = $request->query('end_date');

            if ($ids->isEmpty() && (!$startDate || !$endDate)) {
                return ApiResponse::create('Parámetros inválidos', 400, ['error' => 'Debe enviar ids o un rango start_date / end_date'], [
                    'request' => $request,
                    'module' => 'event',
                    'endpoint' => 'Exportar eventos a JSON',
                ]);
            }

            $query = $this->eventsForJsonExport();
            if ($ids->isNotEmpty()) {
                $query->whereIn('id', $ids);
            } else {
                $query->whereDate('date_event', '>=', $startDate)
                    ->whereDate('date_event', '<=', $endDate);
            }

            $events = $query->orderBy('date_event')->get();

            if ($events->isEmpty()) {
                return ApiResponse::create('No se encontraron eventos', 404, ['error' => 'No se encontraron eventos con los filtros indicados'], [
                    'request' => $request,
                    'module' => 'event',
                    'endpoint' => 'Exportar eventos a JSON',
                ]);
            }

            return $this->jsonDownload($events, 'eventos_' . now()->format('Ymd_His') . '.json');
        } catch (\Exception $e) {
            return ApiResponse::create('Error al exportar eventos', 500, ['error' => $e->getMessage()], [
                'request' => $request,
                'module' => 'event',
                'endpoint' => 'Exportar eventos a JSON',
            ]);
        }
    }

    /**
     * Query base de eventos (presupuestos aprobados) con todas las
     * relaciones necesarias para el export, cargadas de una vez.
     * De usuarios solo se traen columnas seguras (el modelo User no oculta
     * el password).
     */
    private function eventsForJsonExport()
    {
        $safeUser = fn ($q) => $q->select('id', 'user', 'name', 'lastname', 'email');

        return Budget::with([
            'budgetStatus',
            'client.clientType',
            'client.clientClass',
            'client.contacts',
            'place.placeType',
            'place.province',
            'place.locality',
            'place.placeCollectionType',
            'place.placeArea',
            'place.tolls',
            'transportation',
            'clientPlaceTransportPrice',
            'clientPlaceTransportPriceItem',
            'budgetDeliveryData.eventType',
            'budgetDeliveryData.locality',
            'logisticsSheet',
            'budgetProducts.product.productLine',
            'budgetProducts.product.productType',
            'budgetProducts.product.productFurniture',
            'budgetProducts.product.productStatus',
            'budgetProducts.product.productStock',
            'budgetProducts.product.attributeValues',
            'budgetProducts.product.mainImage',
            'budgetProducts.product.comboItems.product',
            'productUseStock.product',
            'payments.paymentType',
            'payments.paymentMethod',
            'payments.paymentStatus',
            'payments.user' => $safeUser,
            'payments.statusHistory.paymentStatus',
            'payments.statusHistory.user' => $safeUser,
            'audith.user' => $safeUser,
        ])->where('id_budget_status', 3);
    }

    private function jsonDownload($events, string $fileName)
    {
        $payload = [
            'descripcion' => 'Exportación completa de eventos (presupuestos aprobados) de Galpón Pueyrredón. '
                . 'Cada evento incluye: datos generales y montos, cliente, lugar, transporte, ficha de entrega, '
                . 'ficha logística, productos (con combos y atributos), reservas de stock, pagos e historial.',
            'generado_el' => now()->format('Y-m-d H:i:s'),
            'cantidad_eventos' => $events->count(),
            'eventos' => $events->map(fn (Budget $budget) => $this->buildEventExport($budget))->values(),
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return response($json, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ]);
    }

    private function buildEventExport(Budget $budget): array
    {
        $paidAmount = (float) $budget->payments->where('id_payment_status', 1)->sum('amount');
        $total = (float) $budget->total;

        $logisticsSheet = null;
        if ($budget->logisticsSheet) {
            $sheet = $budget->logisticsSheet;
            $sheet->setRelation('budget', $budget);
            $fileUrl = fn ($path) => $path ? asset($path) : null;

            $logisticsSheet = array_merge($sheet->toPresentedArray(), [
                'public_url' => LogisticsSheetController::publicUrl($sheet),
                'insurance_document_url' => $fileUrl($sheet->insurance_document_path),
                'assembly_plan_url' => $fileUrl($sheet->assembly_plan_path),
                'insurance_additional_documents_urls' => collect($sheet->insurance_additional_documents ?? [])
                    ->map(fn ($doc) => is_array($doc) ? array_merge($doc, ['url' => $fileUrl($doc['path'] ?? null)]) : $fileUrl($doc))
                    ->values(),
            ]);
            unset($logisticsSheet['budget']);
        }

        $products = $budget->budgetProducts->map(function ($item) {
            $line = $item->toArray();
            $line['line_total'] = round((float) $item->price * (float) $item->quantity, 2);
            return $line;
        })->values();

        return [
            'evento' => $budget->only([
                'id', 'id_budget', 'version_number', 'date_event', 'time_event', 'days', 'quoted_days',
                'client_name', 'client_mail', 'client_phone', 'observations', 'volume',
                'products_has_stock', 'products_has_prices', 'created_at', 'updated_at',
            ]) + ['estado' => $budget->budgetStatus],
            'montos' => $budget->only([
                'total_price_products', 'client_bonification', 'client_bonification_edited', 'total_bonification',
                'transportation_cost', 'transportation_cost_edited', 'subtotal', 'iva', 'total',
            ]),
            'resumen_pagos' => [
                'total' => $total,
                'pagado' => round($paidAmount, 2),
                'saldo_pendiente' => round($total - $paidAmount, 2),
            ],
            'cliente' => $budget->client,
            'lugar' => $budget->place,
            'transporte' => $budget->transportation,
            'tarifa_transporte_cliente_lugar' => [
                'tarifa' => $budget->clientPlaceTransportPrice,
                'item' => $budget->clientPlaceTransportPriceItem,
            ],
            'ficha_de_entrega' => $budget->budgetDeliveryData,
            'ficha_logistica' => $logisticsSheet,
            'productos' => $products,
            'reservas_de_stock' => $budget->productUseStock,
            'pagos' => $budget->payments,
            'historial' => $budget->audith,
        ];
    }

}
