# Descarga de eventos en JSON

Estos endpoints descargan un archivo `.json` con **toda** la información de uno o varios eventos: datos generales, montos, cliente, lugar, transporte, ficha de entrega, ficha logística, productos, reservas de stock, pagos e historial.

Sirven para que el equipo del Galpón suba ese archivo a Claude en lugar de sacarle fotos a la ficha de entrega en papel.

> Solo se exportan **eventos**, es decir, presupuestos aprobados (`id_budget_status = 3`). Si pedís el ID de un presupuesto que no está aprobado, la respuesta es `404`.

---

## 1. Endpoints

Todos requieren el JWT de un administrador (`Authorization: Bearer {token}`), igual que el resto de `/api/event`.

| Método | Ruta | Uso |
|---|---|---|
| `GET` | `/api/event/{id}/export-json` | Descarga **un** evento |
| `GET` | `/api/event/export-json?ids=12,15,20` | Descarga **varios** eventos elegidos, en un solo archivo |
| `GET` | `/api/event/export-json?start_date=YYYY-MM-DD&end_date=YYYY-MM-DD` | Descarga todos los eventos de un **rango de fechas**, en un solo archivo |

### Parámetros de `/api/event/export-json`

| Parámetro | Tipo | Descripción |
|---|---|---|
| `ids` | string o array | IDs de los eventos. Se puede mandar como `?ids=12,15,20` o como `?ids[]=12&ids[]=15`. **Si viene, tiene prioridad sobre el rango de fechas.** |
| `start_date` | `YYYY-MM-DD` | Fecha desde (inclusive), sobre la fecha del evento (`date_event`) |
| `end_date` | `YYYY-MM-DD` | Fecha hasta (inclusive) |

Hay que mandar `ids` **o** `start_date` + `end_date`. Si no viene ninguno de los dos, la respuesta es `400`.

Los eventos vienen ordenados por fecha del evento. Los IDs que no existen o que no están aprobados se ignoran sin error. Si ninguno corresponde a un evento, la respuesta es `404`.

---

## 2. Respuesta

### Éxito (`200`)

La respuesta es el **archivo JSON directamente**, no viene envuelto en `{ message, data }` como en el resto de la API. Trae estos headers:

```
Content-Type: application/json; charset=UTF-8
Content-Disposition: attachment; filename="evento_13007_20261130_211247.json"
Access-Control-Expose-Headers: Content-Disposition
```

Nombres de archivo que genera el back:
- Un evento: `evento_{id}_{YYYYMMDD_HHMMSS}.json`
- Varios eventos: `eventos_{YYYYMMDD_HHMMSS}.json`

El header `Content-Disposition` está expuesto por CORS, así que el front puede leerlo y usar ese nombre (ver ejemplos más abajo).

### Errores

Los errores sí vienen en el formato estándar de la API:

```json
{
  "message": "Evento no encontrado",
  "data": null,
  "error": { "error": "Evento no encontrado" }
}
```

| Código | Cuándo |
|---|---|
| `400` | `/export-json` sin `ids` ni rango completo de fechas |
| `401` / `403` | Token inválido o el usuario no es administrador |
| `404` | El evento no existe o no está aprobado, o ningún evento coincide con los filtros |
| `500` | Error inesperado |

> **Ojo:** si la request se hace con `responseType: 'blob'`, el cuerpo del error también llega como `Blob`. Para mostrar el mensaje hay que parsearlo primero (ver ejemplo).

---

## 3. Ejemplos de uso en el front

### Axios: descargar un evento

```ts
async function downloadEventJson(id: number) {
  const res = await api.get(`/event/${id}/export-json`, { responseType: 'blob' });
  saveBlob(res.data, getFileName(res.headers['content-disposition'], `evento_${id}.json`));
}
```

### Axios: descargar varios eventos seleccionados

```ts
async function downloadEventsJson(ids: number[]) {
  const res = await api.get('/event/export-json', {
    params: { ids: ids.join(',') },
    responseType: 'blob',
  });
  saveBlob(res.data, getFileName(res.headers['content-disposition'], 'eventos.json'));
}
```

### Axios: descargar por rango de fechas

```ts
async function downloadEventsJsonByRange(startDate: string, endDate: string) {
  const res = await api.get('/event/export-json', {
    params: { start_date: startDate, end_date: endDate },
    responseType: 'blob',
  });
  saveBlob(res.data, getFileName(res.headers['content-disposition'], 'eventos.json'));
}
```

### Helpers

```ts
function getFileName(contentDisposition: string | undefined, fallback: string): string {
  const match = contentDisposition?.match(/filename="?([^"]+)"?/);
  return match ? match[1] : fallback;
}

function saveBlob(blob: Blob, fileName: string) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = fileName;
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}

// Para leer el mensaje de error cuando se usó responseType: 'blob'
async function getBlobErrorMessage(error: any): Promise<string> {
  const data = error?.response?.data;
  if (data instanceof Blob) {
    try {
      const json = JSON.parse(await data.text());
      return json?.error?.error ?? json?.message ?? 'Error al descargar';
    } catch {
      return 'Error al descargar';
    }
  }
  return error?.response?.data?.message ?? 'Error al descargar';
}
```

### Sugerencias de UI

- **Detalle del evento:** un botón "Descargar JSON" que llame a `/event/{id}/export-json`.
- **Listado de eventos:** una selección múltiple con checkboxes y una acción "Descargar seleccionados" que llame a `/export-json?ids=...`. También se puede ofrecer descargar por rango de fechas, reutilizando los filtros de fecha que ya tiene el listado.
- Para rangos grandes el archivo puede pesar varios MB (un evento ronda los 20–40 KB). Conviene mostrar un estado de carga mientras se descarga.

---

## 4. Estructura del archivo

```jsonc
{
  "descripcion": "Exportación completa de eventos (presupuestos aprobados) de Galpón Pueyrredón. ...",
  "generado_el": "2026-11-30 21:12:47",
  "cantidad_eventos": 1,
  "eventos": [
    {
      "evento": { /* id, id_budget, version_number, date_event, time_event, days, quoted_days,
                     client_name, client_mail, client_phone, observations, volume,
                     products_has_stock, products_has_prices, created_at, updated_at,
                     estado: { id, name } */ },
      "montos": { /* total_price_products, client_bonification, total_bonification,
                     transportation_cost, subtotal, iva, total, ... */ },
      "resumen_pagos": { "total": 1720059.77, "pagado": 0.0, "saldo_pendiente": 1720059.77 },
      "cliente": { /* datos del cliente + client_type, client_class, contacts[] */ },
      "lugar": { /* datos del lugar + place_type, province, locality, place_collection_type, place_area, tolls[] */ },
      "transporte": { /* o null */ },
      "tarifa_transporte_cliente_lugar": { "tarifa": { /* o null */ }, "item": { /* o null */ } },
      "ficha_de_entrega": { /* budget_delivery_data + event_type, locality (o null) */ },
      "ficha_logistica": { /* ficha completa (mismos campos que GET de la ficha) +
                              public_url, insurance_document_url, assembly_plan_url,
                              insurance_additional_documents_urls (o null si no tiene ficha) */ },
      "productos": [
        {
          "id_product": 10, "quantity": 50, "price": "1200.00", "line_total": 60000,
          "product": { /* datos del producto + product_line, product_type, product_furniture,
                          product_status, attribute_values[], main_image, combo_items[] */ }
        }
      ],
      "reservas_de_stock": [ /* products_use_stock del evento, con product */ ],
      "pagos": [ /* pagos con payment_type, payment_method, payment_status, user, status_history[] */ ],
      "historial": [ /* auditoría del presupuesto: action, observations, date, time, user */ ]
    }
  ]
}
```

Notas:
- Los montos de `montos` vienen como **string** (así están en la base). Los de `resumen_pagos` y `line_total` vienen como **número**.
- `pagado` solo suma los pagos con `id_payment_status = 1`, el mismo criterio que usa el filtro de saldo pendiente del listado de eventos.
- De los usuarios (en pagos e historial) solo se incluyen `id`, `user`, `name`, `lastname` y `email`.
- Las URLs de archivos de la ficha logística son absolutas y se pueden abrir directamente.
