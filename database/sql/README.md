# Pizzería v2 · Base de datos

Estos archivos están en `v2/api/database/sql/`. La API los carga con `php artisan migrate` (paso 3 y 4 juntos); también se pueden ejecutar a mano.

MariaDB 10.11 (la del servidor). También se probó en 10.3 y 11.4.

| Archivo | Qué hace |
|---|---|
| `01_respaldo_v1.sh` | Respalda toda la base actual en un `.sql.gz` y verifica que no esté vacío. |
| `02_eliminar_tablas_v1.sql` | Borra las 67 tablas de v1 (lista explícita). **Esto no se puede deshacer.** |
| `03_esquema_v2.sql` | Crea las 58 tablas de v2. Si alguna ya existe, falla en vez de sobrescribirla. |
| `04_datos_iniciales_v2.sql` | Crea la sucursal, la configuración, los roles, los permisos, quién recibe cada aviso y las categorías de insumos. |

## Cuándo ejecutar cada cosa

Si borras las tablas de v1, la app actual deja de funcionar ese mismo momento. Por eso:

**Ahora (mientras se construyen la API y la app v2):** crea una base aparte y trabaja ahí.

```sh
sudo mariadb -e "CREATE DATABASE pizzeria_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mariadb -u USUARIO -p pizzeria_v2 < 03_esquema_v2.sql
mariadb -u USUARIO -p pizzeria_v2 < 04_datos_iniciales_v2.sql
```

**El día del cambio a v2** (con la API y la app v2 ya listas), sobre la base actual:

```sh
sh 01_respaldo_v1.sh NOMBRE_BD USUARIO          # 1. respaldo; cópialo fuera del servidor
mariadb -u USUARIO -p NOMBRE_BD < 02_eliminar_tablas_v1.sql   # 2. debe terminar sin listar tablas
mariadb -u USUARIO -p NOMBRE_BD < 03_esquema_v2.sql
mariadb -u USUARIO -p NOMBRE_BD < 04_datos_iniciales_v2.sql
```

Paso 5: crear el primer administrador con `php artisan pizzeria:crear-admin`, que pide la contraseña de forma oculta. En la base nunca queda guardada una contraseña conocida.

## Cómo está organizada

- **Sucursal y configuración:** `branches`, `branch_settings` (precio de mitad y mitad, puntos, tiempos), `business_profiles` (datos del ticket).
- **Acceso:** `users`, `roles`, `permissions`, `role_permission`.
- **Avisos (Firebase):** `devices` (token FCM por dispositivo), `role_notification_events` (quién recibe qué), `notifications` (bandeja dentro de la app), `push_deliveries` (resultado de cada envío).
- **Catálogo:** `product_categories` → `products` → `product_sizes` (precio) y `flavors`. Extras: `extras` + `size_extras` (precio según el tamaño).
- **Recetas:** `size_recipe_items` (base del tamaño) + `flavor_recipe_items` (lo propio de cada sabor, que en mitad y mitad se multiplica por 0.5) + `size_extra_recipe_items`.
- **Paquetes:** `combos` (días de la semana y vigencia) → `combo_items` (un sabor por pieza) → `combo_item_flavors` (sabores permitidos).
- **Inventario:** `ingredients` (unidad g/ml/pza), `ingredient_presentations`, `inventory_stock` (existencia actual), `inventory_batches` (lotes y caducidad; las salidas toman primero lo que caduca antes, FEFO), `inventory_movements` (kárdex), `stock_alerts`.
- **Compras y producción:** `suppliers`, `purchases`, `purchase_items`, `production_recipes`, `production_recipe_items`, `production_batches`.
- **Clientes:** `customers` (se identifican por teléfono), `customer_addresses`, `delivery_zones` (costo de envío), `loyalty_movements` (puntos).
- **Pedidos:** `orders`, `order_deliveries`, `order_items` (los paquetes tienen piezas hijas), `order_item_flavors`, `order_item_extras`, `order_payments`, `order_status_history`.
- **Caja:** `cash_sessions` (solo una abierta a la vez) y `cash_movements`.
- **Otros:** `audit_logs` y las tablas internas de Laravel.

## Reglas que la base protege por sí misma

Aunque la API tuviera un error, la base rechaza:

- abrir una segunda caja, o cerrarla sin contar el efectivo;
- pedidos con un total que no cuadra, con costo de envío en pedidos para llevar, con número del día repetido o duplicados por reintento (también aplica a compras y producción);
- cancelar sin motivo ni responsable, o dar una cortesía sin que alguien la autorice;
- cobrar en efectivo sin caja abierta, o recibir menos dinero del que se cobra;
- un lote con existencia negativa, o una salida de inventario que no dice de dónde viene;
- puntos ganados dos veces por el mismo pedido, o un saldo de puntos negativo;
- teléfonos con un formato que no sea solo dígitos, o tokens FCM repetidos;
- borrar productos o usuarios que ya tienen ventas (se desactivan con `active = 0`).

## Convenciones

- Las horas se guardan en UTC y `business_date` se guarda aparte, con la zona horaria de la sucursal.
- Los pedidos guardan nombre y precio de cada cosa al momento de vender.
- Las imágenes van en archivos; en la base solo se guarda la ruta.

## Pasar los datos del sistema anterior (v1)

Se hace una sola vez, sobre la base v2 recién creada (`php artisan migrate`), antes de crear productos a mano.

1. Pon en `.env` los datos `V1_DB_*` de la base anterior. Se abre en modo de solo lectura: la v1 no cambia.
2. `php artisan pizzeria:importar-v1 --simular`: revisa todo y muestra qué pasaría, sin guardar nada.
3. `php artisan pizzeria:importar-v1`: lo guarda todo en una sola transacción. Si algo falla, no entra nada.

Qué se pasa: insumos (kg y l se convierten a g y ml), recetas de producción, categorías, productos con su foto, tamaños, sabores, recetas, orillas como extras con su receta, paquetes, mitad y mitad, sabor extra de alitas, tiempos de cocina y reparto, puntos, zonas de reparto y los datos del negocio.

La receta de la v1 venía completa por tamaño y sabor. Aquí se separa: lo que comparten todos los sabores de un tamaño queda como base, y a cada sabor le queda lo que agrega. Si un sabor no agrega nada, se marca como «solo la base».

Qué no se pasa: productos, tamaños y paquetes desactivados o de prueba, ventas, clientes, usuarios, existencias y el logo (se sube en Ajustes). El comando lista al final lo que conviene revisar, por ejemplo los sabores sin receta, que no se podrán vender hasta completarla.
