# Pizzería v2 · API

Laravel 12 + Sanctum + MariaDB 10.11. Todas las rutas viven en `/api/v2`.
La referencia de endpoints para la app está en [docs/API.md](docs/API.md).

## Desarrollo local

```sh
cp .env.example .env        # ajusta DB_* a tu MariaDB local
php artisan key:generate
php artisan migrate         # carga database/sql/03 y 04
php artisan pizzeria:crear-admin
php artisan serve --port=8010
```

Pruebas (usan una MariaDB real; ver `phpunit.xml`):

```sh
podman run -d --name pz-api-test -e MARIADB_ROOT_PASSWORD=test -e MARIADB_DATABASE=pizzeria_test -p 33100:3306 docker.io/library/mariadb:10.11
php artisan test
```

## Instalación en el servidor (Debian, nginx, PHP-FPM, MariaDB 10.11)

Requiere PHP 8.2 o más nuevo con `pdo_mysql`, `mbstring`, `openssl`, `intl`, `gd` y `zip`.
Funciona en i686 (32 bits): el dinero y las cantidades se calculan con decimales exactos, sin enteros grandes.

1. **Base de datos.** Sigue [database/sql/README.md](database/sql/README.md). Mientras v1 siga en uso, crea una base aparte (`pizzeria_v2`).
2. **Código.** Copia esta carpeta al servidor (por ejemplo `/var/www/pizzeria-v2/api`) y ejecuta:
   ```sh
   composer install --no-dev --optimize-autoloader
   cp .env.example .env && nano .env      # DB_*, APP_URL, CORS_ALLOWED_ORIGINS
   php artisan key:generate
   php artisan migrate --force            # si ya cargaste el SQL a mano, no hace nada
   php artisan storage:link
   php artisan pizzeria:crear-admin       # pide la contraseña de forma oculta
   php artisan config:cache && php artisan route:cache
   chown -R www-data:www-data storage bootstrap/cache
   ```
3. **Firebase.** Copia la cuenta de servicio fuera de `public/` y apúntala en `.env`:
   ```sh
   install -m 640 -o root -g www-data pizzeria-pos-64c96-firebase-adminsdk-*.json /etc/pizzeria/firebase.json
   # .env → FIREBASE_CREDENTIALS_PATH=/etc/pizzeria/firebase.json
   ```
   Después de configurarla, desde la app: Mi cuenta → Dispositivos → "Probar aviso".
4. **nginx.** Agrega una ubicación al sitio existente (no toca v1):
   ```nginx
   location ^~ /api/v2 {
       root /var/www/pizzeria-v2/api/public;
       try_files $uri /index.php?$query_string;
   }
   location ^~ /storage/ {
       alias /var/www/pizzeria-v2/api/public/storage/;
   }
   location = /index.php {
       root /var/www/pizzeria-v2/api/public;
       include fastcgi_params;
       fastcgi_param SCRIPT_FILENAME $document_root/index.php;
       fastcgi_pass unix:/run/php/php-fpm.sock;   # el mismo socket que usa v1
   }
   ```
   Si v1 ya usa `/storage/` o `/index.php` en el mismo dominio, sirve v2 en un subdominio (por ejemplo `api2.tu-dominio`).
5. **Tareas programadas.** Avisan a cocina de los pedidos programados, revisan caducidades y existencias (cada hora) y vencen los puntos de lealtad (diario, `pizzeria:vencer-puntos`):
   ```sh
   crontab -u www-data -e
   * * * * * cd /var/www/pizzeria-v2/api && php artisan schedule:run >> /dev/null 2>&1
   ```

## Decisiones de diseño

- **El esquema está en un solo lugar:** `database/sql/03_esquema_v2.sql`. La migración inicial lo carga; los cambios futuros van en migraciones nuevas.
- **El precio lo pone el servidor.** La app manda qué se pidió (tamaño, sabores, extras); `OrderPricer` calcula el precio y los insumos.
- **Inventario por lotes (FEFO)** con bloqueo de filas: dos ventas simultáneas no pueden gastar el mismo insumo. Se verificó con 25 pedidos en paralelo y solo 15 unidades: se vendieron 15 y 10 se rechazaron.
- **Idempotencia** en pedidos, compras y producción (`Idempotency-Key`): un reintento por mala señal no duplica la operación.
- **Avisos push** con FCM HTTP v1 cuando la transacción se confirma. Si Firebase falla, la venta no se afecta; cada envío queda en `push_deliveries` y los tokens inválidos se desactivan solos.
- **Errores** siempre en español, con `message` (qué pasó y qué hacer), `code` (para la app) y `errors` por campo. Nunca se muestran detalles técnicos.
