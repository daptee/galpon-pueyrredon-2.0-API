# Integración Ficha Logística → TeamUp

Plan de implementación para cargar y mantener automáticamente en TeamUp las entregas y retiros de cada evento, a partir de la información del presupuesto y de la ficha logística.

Basado en el documento "Ficha Logística – Integración con Team Up" (Mariano, Galpón).

---

## 1. Objetivo

- Crear en TeamUp, sin carga manual, una entrada de **entrega** y una de **retiro** por cada evento confirmado.
- Ir completando esas entradas a medida que el cliente carga la ficha logística (la carga es incremental).
- **No pisar nunca** lo que el equipo carga a mano en TeamUp: horario programado, vehículo, equipo, responsable, incidentes y roturas.
- Sobrevivir a las nuevas versiones del presupuesto sin borrar y recrear la entrada.
- Poder correr una **carga inicial / nivelación** a demanda.

---

## 2. Lo que sabemos de la API de TeamUp

| Tema | Detalle |
|---|---|
| Autenticación | Header `Teamup-Token: <API_KEY>`. La key se pide gratis en https://teamup.com/api-keys/request. El uso de la API está incluido en los planes pagos. |
| URL base | `https://api.teamup.com/{calendarKey}/...`. La calendar key tiene que tener permiso de escritura. |
| Eventos | Crear, leer, actualizar, borrar y listar por rango de fechas (`/{calendarKey}/events`). |
| Campos de evento | `subcalendar_ids` (obligatorio), `start_dt` y `end_dt` (obligatorios), `all_day`, `title`, `location`, `notes`, `custom` (campos personalizados), `remote_id`. |
| `remote_id` | ID externo del evento. Permite actualizar sin guardar el ID de TeamUp: se pasa `eventId = 0` junto con `remoteId`. |
| Subcalendarios | Los IDs se obtienen con `GET /{calendarKey}/configuration`. **El color va por subcalendario.** |
| Campos personalizados | Pueden ser texto, texto con formato, opción (simple o múltiple) o número. La cantidad depende del plan. |
| Webhooks | Disponibles. En los planes Basic y Plus solo cubren eventos futuros. |
| Adjuntos | No se pueden subir por la API. Seguros y plano de armado van como **links dentro de `notes`**. |
| Rate limit | No publican números. Si hay exceso, la API responde `429`. |

### Pendiente de verificar con una API key real

- [ ] Formato exacto del objeto `custom`: las claves son los IDs de los campos y los valores de opción son los IDs de las opciones.
- [ ] Si `PUT` reemplaza el evento entero (es decir, si un campo omitido se borra) y si exige `version`.
- [ ] Cómo se buscan eventos por `remote_id` al listar.
- [ ] Qué permisos hacen falta en la calendar key para crear y modificar.

---

## 3. Cómo se arma cada dato hoy en el sistema

| Dato (doc. Mariano) | Origen en el sistema |
|---|---|
| Lugar | `budget.place.name` |
| Dirección / link a Maps | `budget.place.address` y `logistics_sheets.address_maps_link` |
| Cliente | `budget.client_name` (y `budget.client`) |
| Volumen de mobiliario | `budgets.volume` (`BudgetVolumeService`) |
| Fecha y hora del evento | `LogisticsSheet::eventStartDatetime()`. Si la ficha no la tiene, usa `budget.date_event` + `time_event`. |
| Rangos de entrega | `logistics_sheets.delivery_windows`: JSON con hasta 3 objetos `{datetime_from, datetime_to}` |
| Rangos de retiro | `logistics_sheets.pickup_windows`: mismo formato |
| Armado / retiro | Define el subcalendario (color) |
| Observaciones | `accessibility_comments`, `additional_requirements`, `budgets.observations`, `budget_delivery_data.additional_order_details` y `additional_delivery_details` (**a definir cuáles**) |
| Contactos | `budget_delivery_data.coordination_contact/cellphone_coordination` y `reception_contact/cellphone_reception` |
| Seguros | `insurance_document_path` y `insurance_additional_documents` (URL pública con `asset($path)`) |
| Plano de armado | `assembly_plan_path` |

`EventController::buildEventExport()` ([EventController.php:342](../app/Http/Controllers/EventController.php#L342)) ya junta todo esto y sirve de base para el armado del payload.

---

## 4. Diseño

### 4.1 Identidad: se usa la ficha, no el presupuesto

- El `remote_id` del evento usa el ID de la ficha logística:
  - `ficha-{logistics_sheet_id}-entrega`
  - `ficha-{logistics_sheet_id}-retiro`
- Al aprobar una versión, la ficha se **reasigna** al presupuesto aprobado y conserva su `id` ([BudgetController.php:516-537](../app/Http/Controllers/BudgetController.php#L516-L537)). Por eso el evento de TeamUp sigue enlazado y no se pierden los datos manuales.

**Problema a corregir antes:** si varias versiones del árbol tienen ficha, en el loop de aprobación gana la última procesada. No necesariamente es la que tiene datos ni la que ya está sincronizada con TeamUp. Hay que elegir la ficha a conservar con este criterio:
1. la que ya tiene sincronización con TeamUp;
2. si ninguna la tiene, la que tiene mayor `completion_percentage`;
3. si empatan, la más reciente.

### 4.2 Una entrada para la entrega y otra para el retiro

- **Al crear:** `start_dt`/`end_dt` toman la **primera ventana** del cliente. Si todavía no hay ventanas, se usa la fecha del evento con `all_day = true`.
- Todas las ventanas sugeridas (1 a 3) se escriben en `notes` y en un campo personalizado "Rangos sugeridos".
- **Después de creado, el sistema no toca más `start_dt`/`end_dt`**, porque es el horario que programa el equipo.

### 4.3 Qué campos actualiza el sistema y cuáles no

| Los actualiza el sistema | No los toca después de crear el evento |
|---|---|
| `title` (ej. `ENTREGA · Cliente · Lugar · #Presupuesto`) | `start_dt` / `end_dt` (horario programado) |
| `location` | Vehículo |
| `notes` (resumen, ventanas, contactos, observaciones y links a seguros y plano) | Equipo |
| Campos personalizados con datos del sistema: volumen, fecha del evento, rangos sugeridos, N° de presupuesto | Responsable |
| Subcalendario, solo con la regla de 4.4 | Incidentes / Roturas |
| | Cualquier otro campo personalizado manual |

Cada actualización hace `GET` del evento, mezcla solo los campos del sistema y guarda con `PUT`. Así no se pierde nada aunque `PUT` reemplace el evento completo.

### 4.4 Colores (subcalendarios)

Se usan cuatro subcalendarios, que hay que confirmar con el cliente:

| Estado | Entrega | Retiro |
|---|---|---|
| Sin información logística | Amarillo | Azul |
| Con rango horario | Rojo | Gris |

Regla: el sistema mueve el evento de "sin info" a "con info" cuando la ficha tiene la primera ventana cargada, **y solo si el evento sigue en el subcalendario "sin info"**. Si alguien lo cambió a mano (por ejemplo a otro tono de rojo), no se toca.

### 4.5 Disparadores

| Momento | Dónde | Acción |
|---|---|---|
| Aprobación del presupuesto (status 3) | `BudgetController::store`, `update` y `updateStatus` (bloque duplicado, ver 4.6) | Crear o actualizar entrega y retiro |
| El cliente guarda la ficha | `LogisticsSheetPublicController::update()` | Actualizar |
| Se editan los datos de entrega | `BudgetDeliveryDataController::store/update` | Actualizar |
| Cambios de presupuesto aprobado (observaciones, contacto, productos/volumen) | `updateObservations`, `updateContact`, etc. | Actualizar |
| Cancelación | `updateStatus` → 4 | **A definir:** borrar el evento o moverlo a un estado "Cancelado" |
| Nivelación | Comando + endpoint | Recorrer los eventos confirmados de hoy en adelante y crear o actualizar |

Solo se sincronizan presupuestos **aprobados**. Los borradores y los enviados no van a TeamUp.

### 4.6 Refactor previo

El bloque de aprobación (cerrar las otras versiones, mover la ficha, los pagos y los datos de entrega, y enviar el mail) está copiado tres veces en `BudgetController`. Hay que pasarlo a un `BudgetApprovalService::approve(Budget $budget)` y conectar ahí la sincronización. Esto también corrige el problema de 4.1.

---

## 5. Implementación

### 5.1 Configuración (`.env`)

```env
TEAMUP_ENABLED=false
TEAMUP_API_URL=https://api.teamup.com
TEAMUP_API_KEY=
TEAMUP_CALENDAR_KEY=
TEAMUP_SUBCAL_DELIVERY_PENDING=
TEAMUP_SUBCAL_DELIVERY_READY=
TEAMUP_SUBCAL_PICKUP_PENDING=
TEAMUP_SUBCAL_PICKUP_READY=
TEAMUP_SYNC_SECRET=
```

Los IDs de los campos personalizados se resuelven con `/configuration` por nombre (con cache) o se agregan como variables extra si hace falta. Conviene centralizar todo en `config/teamup.php` en lugar de llamar a `env()` desde los controladores.

### 5.2 Tabla `teamup_sync` (`database/sql/teamup_sync.sql`)

| Columna | Tipo | Nota |
|---|---|---|
| `id` | PK | |
| `id_logistics_sheet` | FK | |
| `type` | ENUM('delivery','pickup') | UNIQUE junto con `id_logistics_sheet` |
| `teamup_event_id` | VARCHAR | ID devuelto por TeamUp |
| `remote_id` | VARCHAR | `ficha-{id}-{tipo}` |
| `payload_hash` | CHAR(64) | Hash del último payload enviado. Si no cambió, no se llama a la API. |
| `last_synced_at` | DATETIME | |
| `last_error` | TEXT NULL | |
| `status` | ENUM('ok','error','deleted') | |

### 5.3 Clases nuevas

- `app/Services/Teamup/TeamupClient.php`: wrapper de `Http::withHeaders(['Teamup-Token' => ...])` con `getEvent`, `createEvent`, `updateEvent`, `deleteEvent`, `listEvents` y `getConfiguration`. Incluye reintento ante `429` y `5xx`.
- `app/Services/Teamup/TeamupEventMapper.php`: arma el payload (título, notas, location, campos personalizados) a partir de la ficha. Reutiliza la lógica de `buildEventExport()`.
- `app/Services/Teamup/TeamupSyncService.php`:
  - `syncSheet(LogisticsSheet $sheet)` crea o actualiza la entrega y el retiro, aplicando las reglas de 4.3 y 4.4.
  - `removeSheet(LogisticsSheet $sheet)` maneja la cancelación.
  - `reconcile(?Carbon $from)` hace la nivelación.
- `app/Services/BudgetApprovalService.php`: ver 4.6.

### 5.4 Ejecución sin bloquear

Hoy no hay colas ni scheduler. Para que un error de TeamUp no rompa el guardado de la ficha:

- La sincronización se dispara con `dispatch(fn () => ...)->afterResponse()` o, como mínimo, dentro de un `try/catch` que registra el error en `teamup_sync.last_error` y en el log.
- Si se pasa a colas, `TeamupSyncService` no cambia; solo cambia cómo se dispara.

### 5.5 Carga inicial y nivelación

- Comando: `php artisan teamup:sync {--from=today} {--sheet=} {--dry-run}`.
- Endpoint para el cron externo, con el mismo patrón que los recordatorios: `GET /api/teamup/sync?secret=...`.
- La nivelación recorre los presupuestos aprobados con fecha de evento desde hoy en adelante y ejecuta `syncSheet`. Es idempotente, así que se puede correr cuantas veces haga falta.
- Opcional: un endpoint de admin para forzar la sincronización de una ficha desde el frontend.

---

## 6. Fases

| Fase | Entregable |
|---|---|
| 0. Relevamiento | API key, calendar key, subcalendarios y campos personalizados actuales, respuestas a la sección 7. Probar la API con Postman para cerrar lo pendiente de la sección 2. |
| 1. Refactor | `BudgetApprovalService` y corrección de qué ficha se conserva al aprobar. |
| 2. Base | `config/teamup.php`, tabla `teamup_sync`, `TeamupClient` y `TeamupEventMapper`. |
| 3. Sync | `TeamupSyncService` y disparadores en aprobación, ficha y datos de entrega. |
| 4. Nivelación | Comando artisan, endpoint con secret y `--dry-run`. |
| 5. Prueba | Calendario TeamUp de prueba, carga inicial en `--dry-run`, después real, y validación con el equipo. |
| 6. (Opcional) Webhooks | Recibir cambios desde TeamUp, por ejemplo para registrar incidentes o roturas en el sistema. |

---

## 7. Preguntas para el cliente

1. ¿En qué plan de TeamUp están? ¿Nos pueden generar la API key y una calendar key con permiso de escritura?
2. ¿Qué subcalendarios y colores usan hoy y qué significa cada uno, incluidos los distintos tonos de rojo y gris?
3. ¿Ya tienen campos personalizados (Estado, Vehículo, Equipo, Responsable, Incidentes, Roturas)? ¿Cuáles, y de qué tipo?
4. Cuando se cancela un presupuesto aprobado, ¿borramos la entrada o la pasamos a un estado o color "Cancelado"?
5. ¿Se sincroniza solo desde la aprobación, o también quieren ver presupuestos enviados todavía sin aprobar?
6. ¿Qué entra en "Observaciones"? Hoy esa información está repartida en varios campos (ver sección 3).
7. Si el cliente carga más de un rango horario, ¿alcanza con la primera ventana más las demás en notas, o quieren una entrada por ventana?
8. ¿Hay entradas existentes en TeamUp que haya que enlazar con el sistema en la carga inicial para no duplicarlas? Si las hay, ¿con qué dato las identificamos?

---

## 8. Riesgos

- **Duplicados en la carga inicial:** si ya existen entradas creadas a mano, la nivelación crearía otras nuevas. Hay que enlazarlas antes o acordar un corte por fecha.
- **Zona horaria:** las fechas se guardan en hora de Argentina (`config/app.php`), pero `.env.example` dice `APP_TIMEZONE=UTC`. Hay que enviar las fechas a TeamUp con la zona horaria explícita.
- **Ediciones manuales del subcalendario o del título:** quedan cubiertas por las reglas de 4.3 y 4.4, pero hay que validarlas con el equipo.
- **Límites de la API:** el `payload_hash` evita llamadas innecesarias y la nivelación debe espaciar los requests.
