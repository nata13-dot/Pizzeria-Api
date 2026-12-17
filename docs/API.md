# API v2 · Referencia para la app

Base: `/api/v2`. JSON en ambos sentidos. Autenticación: `Authorization: Bearer <token>`.
Las fechas y horas van en UTC (ISO 8601); `business_date` es la fecha local de la sucursal (`YYYY-MM-DD`).
Dinero y cantidades llegan como **texto decimal** (`"189.00"`, `"250.000"`) para no perder exactitud.

## Errores

Todas las respuestas de error tienen la misma forma:

```json
{ "message": "Texto para mostrar tal cual", "code": "insufficient_stock",
  "errors": { "items.0.flavors": ["Elige un sabor para Pizza grande."] },
  "details": { "missing": [ ... ] } }
```

| HTTP | Cuándo | Qué hace la app |
|---|---|---|
| 401 `unauthenticated` / `user_inactive` | Sesión vencida o usuario desactivado | Ir a iniciar sesión **conservando el carrito** |
| 403 `forbidden` | Sin permiso | Mostrar `message` |
| 403 `password_change_required` | Contraseña temporal | Ir a "Cambiar contraseña" |
| 403 `approval_required` | Hace falta un administrador | Pedir usuario y contraseña del admin y reenviar en `approval` |
| 409 `insufficient_stock` | Falta insumo | Mostrar `details.missing`; si `details.can_override`, ofrecer "Vender de todas formas" (`allow_shortage: true`) |
| 409 `cash_closed` | Cobro en efectivo sin caja abierta | Ofrecer "Abrir caja" |
| 409 `invalid_transition` | Otro dispositivo ya cambió el pedido | Actualizar la pantalla |
| 422 `validation` y otros | Datos incorrectos | Marcar los campos de `errors` y llevar el foco al primero |
| 429 `too_many_attempts` | Demasiados intentos | Esperar un minuto |
| 503 `busy` | Bloqueo temporal en la base | Reintentar con la **misma** `Idempotency-Key` |

## Idempotencia

`POST /orders`, `POST /purchases` y `POST /production/batches` requieren el encabezado `Idempotency-Key` (un UUID por operación).
Genera la clave **al abrir la pantalla de cobro** y reúsala en cada reintento. Si la operación ya existía, responde `200` con `"replayed": true` y el mismo registro.

## Sesión

| | |
|---|---|
| `POST /auth/login` `{username, password, device_name}` | → `{token, expires_at, user, permissions[], branch, features}`. `user.role.home_module` indica la pantalla inicial. 5 intentos por minuto. |
| `GET /me` | Mismo perfil, sin token. |
| `PUT /me/password` `{current_password, password, password_confirmation}` | Mínimo 8 caracteres, con letras y números. Cierra las demás sesiones. |
| `PUT /me/preferences` `{font_scale?, receipt_font_size?, sounds?}` | |
| `POST /auth/logout` | |

Permisos: `pos.sell`, `orders.view`, `orders.cancel`, `orders.discount`, `orders.courtesy`, `orders.stock_override`, `kitchen.use`, `delivery.use`, `delivery.assign`, `cash.operate`, `cash.history`, `customers.manage`, `loyalty.adjust`, `catalog.manage`, `recipes.manage`, `inventory.view`, `inventory.adjust`, `ingredients.manage`, `purchases.manage`, `production.manage`, `reports.view`, `users.manage`, `settings.manage`.
Muestra en el menú solo los módulos cuyo permiso tiene el usuario.

## Punto de venta

`GET /pos/catalog` → `{categories[{products[{sizes[{id, price, min_flavors, max_flavors, included_flavors, extra_flavor_price, allows_half_and_half, extras[{id, name, kind, price}]}], flavors[]}]}], combos[{items[{id, quantity, flavor_ids|null}], available_today}], zones[], settings{half_and_half_price, ...}, version, business_date}`.
Guárdalo en caché y vuelve a pedirlo cuando cambie `version`.

`GET /pos/customers?phone=5512` → hasta 8 clientes con sus direcciones (desde 4 dígitos).

### Crear pedido · `POST /orders`

```json
{
  "type": "pickup | delivery",
  "channel": "counter | phone | whatsapp | other",
  "scheduled_for": "2026-12-15 20:00",            // hora LOCAL, opcional
  "customer": { "phone": "5512345678", "name": "Ana" },   // o "customer_id"
  "contact_name": "Ana", "contact_phone": "5512345678",
  "delivery": { "address_id": 3 } | { "address": "Calle 1 #2", "references": "...", "zone_id": 1,
                "collect_on_delivery": true, "cash_to_bring": 500 },
  "items": [
    { "size_id": 1, "quantity": 1, "flavors": [3, 4], "extras": [7], "notes": "bien dorada" },
    { "type": "combo", "combo_id": 2, "parts": [
        { "combo_item_id": 5, "flavors": [3], "extras": [] },
        { "combo_item_id": 5, "flavors": [4] } ] }
  ],
  "discount": 20, "discount_reason": "Cliente frecuente",
  "redeem_points": 10,
  "courtesy": false,
  "allow_shortage": false,
  "payments": [ { "method": "cash", "amount": 254, "received_amount": 300 },
                { "method": "transfer", "amount": 50, "reference": "ABC123" } ],
  "approval": { "username": "admin", "password": "..." }
}
```

Reglas que aplica el servidor (la app solo las anticipa en pantalla):
- **Mitad y mitad:** tamaño con `allows_half_and_half` y más de 1 sabor → se suma `half_and_half_price`, igual para cualquier tamaño.
- **Varios sabores sin mitad y mitad** (ej. alitas): el precio incluye `included_flavors` sabores (24 alitas = 3; por defecto 1) y se cobra `extra_flavor_price` por cada sabor de más.
- **Paquetes:** cada pieza sigue las reglas de sabores de su tamaño (mínimo, máximo, incluidos) y suma esos mismos cargos al precio del paquete.
- **Paquetes:** una entrada en `parts` por pieza (`quantity` del combo_item); los extras se cobran aparte.
- `payments` es opcional: se puede cobrar después (`POST /orders/{id}/payments`) o al entregar.
- Respuesta `201` con el pedido completo: `daily_number` (el número que se dice en voz alta), `total`, `pending_amount`, `payments[].change_amount`.

### Después de crear

| | |
|---|---|
| `POST /orders/{id}/payments` `{payments:[...]}` | Cobrar lo que falta. |
| `POST /orders/{id}/status` `{status, payments?}` | `preparing`/`ready` (cocina), `out_for_delivery` (reparto), `completed` (mostrador o repartidor; exige el pedido pagado, se puede cobrar en la misma llamada). |
| `POST /orders/{id}/cancel` `{reason, approval?}` | Antes de que cocina lo empiece, los insumos regresan al inventario; después, no. Anula los pagos y revierte los puntos. |
| `PUT /orders/{id}/driver` `{driver_id\|null}` | Asignar repartidor. |
| `GET /orders?date=&status=a,b&type=&search=` | Lista paginada. `search` acepta número del día, nombre o teléfono. |
| `GET /orders/{id}` · `GET /orders/{id}/receipt` | Detalle · datos para imprimir. Cocina y reparto no reciben pagos. |
| `GET /kitchen/orders` | Tablero de cocina (consultar cada 5–10 s). Sin precios, salvo que la configuración lo permita. |
| `GET /delivery/orders` | Pedidos a domicilio activos, con `amount_to_collect`. El repartidor ve los suyos y los sin asignar. |

Estados: `confirmed` (Recibido) → `preparing` (Preparando) → `ready` (Listo) → `out_for_delivery` (En camino) → `completed` (Entregado); `cancelled`.
Pago (independiente): `unpaid`, `partial`, `paid`, `courtesy`.

## Caja

`GET /cash/current` → `{session|null}` con `summary{opening_amount, cash_sales, transfer_sales, cash_in, cash_out, expected_cash, unpaid_orders, ...}` y `movements[]`.
`POST /cash/open {opening_amount}` · `POST /cash/movements {direction: in|out, category: expense|withdrawal|deposit|other, amount, description}` · `DELETE /cash/movements/{id}` · `POST /cash/{id}/close {counted_cash, notes?}` → `difference`. Historial: `GET /cash/sessions`.

## Inventario, compras y producción

- `GET /inventory?status=attention|low|out&search=&category_id=` → `{data[{name, unit, stock, min_stock, status: ok|low|out, next_expiry}], summary{out, low, expiring}}`. Responde "¿qué tengo?" y "¿qué me falta?".
- `POST /inventory/adjustments`: `{ingredient_id, type: waste|expired|internal_use, quantity, note}` · `{type: count, counted_quantity}` · `{type: initial, quantity, unit_cost?, expires_on?}`.
- `GET /inventory/movements?ingredient_id=&from=&to=` (kárdex) · `GET /inventory/ingredients/{id}/batches`.
- `GET /purchases/suggestions` → "Comprar lo que falta", con la cantidad sugerida redondeada a la presentación.
- `POST /purchases` `{purchased_on, paid_with: cash_register|owner|transfer|credit, supplier_id?, items[{ingredient_id, presentation_id?, presentation_quantity? | quantity?, total_cost | unit_price, expires_on?}]}`. `cash_register` saca el dinero de la caja abierta.
- `POST /purchases/{id}/cancel {reason}`: solo si no se ha usado nada de lo comprado.
- `POST /production/batches {production_recipe_id, batches}`: gasta los ingredientes y crea un lote del insumo resultante, con su costo.

Unidades: `g`, `ml`, `pza`. Muestra kg/L cuando la cantidad sea de 1000 o más.

## Catálogo y recetas (administración)

- Alta guiada: `POST /products {category_id, name, sizes[{name, price, min_flavors, max_flavors, included_flavors, extra_flavor_price, allows_half_and_half}], flavors[{name, base_only}]}`.
- `PUT /sizes/{id}/extras {extras[{extra_id, price}]}`: qué extras ofrece cada tamaño.
- Recetas: `GET /recipes` (qué falta) → `GET /recipes/products/{id}` → `PUT /recipes/sizes/{size}/base {items[{ingredient_id, quantity}]}` → `PUT /recipes/flavors/{flavor}/sizes/{size}` → `PUT /recipes/size-extras/{id}`. `POST /recipes/products/{id}/copy {from_size_id, to_size_ids[], factor}` copia y escala una receta a otros tamaños.
- Paquetes: `POST/PUT /combos {name, price, available_days[mon..sun], starts_on?, ends_on?, items[{size_id, quantity, flavor_ids?}]}`.
- Imágenes: `POST /products/{id}/image` y `POST /combos/{id}/image` (multipart, campo `image`, máximo 1.5 MB).

## Avisos (Firebase)

1. Al iniciar sesión, obtén el token FCM y regístralo: `POST /devices {fcm_token, platform: android|web, name, app_version, sound}`. Si el token cambia, vuelve a registrarlo; si el dispositivo lo usaba otra persona, pasa al usuario actual.
2. Canales de Android que debe crear la app:
   - `pedidos_<sonido>` (importancia alta), con `<sonido>` en `default`, `campana`, `cocina`, `suave` o `ding`.
   - `avisos` (importancia normal), para inventario y caja.
3. `data` de cada aviso: `event`, `notification_id` y, según el caso, `order_id` y `screen` (`kitchen`, `delivery`, `orders`, `inventory` o `cash`). Al tocar el aviso, abre esa pantalla.
4. `PUT /devices/{id} {sound, muted_events[]}` · `POST /devices/{id}/test` (prueba real) · `GET /notifications` (bandeja, con `unread_count`) · `POST /notifications/read {ids?}`.

| Evento | Quién lo recibe por defecto |
|---|---|
| `order_to_kitchen` | Cocina |
| `order_ready_for_delivery` | Repartidor (el asignado, o todos si no hay uno asignado) |
| `order_ready_for_pickup` | Cajero |
| `stock_low`, `stock_expiring`, `order_cancelled`, `cash_difference`, `cash_closed` | Administrador |

Se cambia por puesto en `PUT /roles/{id} {notification_events[]}`.

## Reportes

`GET /dashboard` (cómo va el día) · `GET /reports/sales?from=&to=` (ventas, ticket promedio, costo estimado, utilidad, por día, por hora, por tipo, por canal, por forma de pago y productos más vendidos) · `GET /audit`.

## Puntos de lealtad

- Ajustes (`PUT /settings`): `loyalty_enabled`, `loyalty_amount_per_point` (cada $X = 1 punto), `loyalty_point_value` ($ por punto al canjear), `loyalty_points_expire_days` (entero 1–3650 o `null` = no vencen).
- `GET /customers/{id}/loyalty` → movimientos paginados `{type: earn|redeem|reverse_earn|reverse_redeem|expire|adjust, points, balance_after, expires_on, note, created_at}`.
- Vencimiento: `php artisan pizzeria:vencer-puntos` (programado diario). Lo usado se descuenta primero de los puntos que vencen antes; correrlo varias veces no vence de más.
