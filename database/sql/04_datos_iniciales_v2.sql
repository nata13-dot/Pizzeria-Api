-- =====================================================================
-- Pizzería v2 · Datos iniciales
-- Solo lo necesario para arrancar: sucursal, roles, permisos y avisos.
-- El catálogo (productos, insumos, recetas) empieza vacío.
-- El usuario administrador NO se crea aquí (ver README.md, paso 5): así
-- nunca existe una contraseña conocida en el código.
-- =====================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

START TRANSACTION;

-- Sucursal ------------------------------------------------------------
INSERT INTO branches (id, name, code, timezone, active, created_at, updated_at)
VALUES (1, 'Principal', 'MAIN', 'America/Mexico_City', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP());

INSERT INTO branch_settings (branch_id, created_at, updated_at)
VALUES (1, UTC_TIMESTAMP(), UTC_TIMESTAMP());

INSERT INTO business_profiles (branch_id, display_name, created_at, updated_at)
VALUES (1, 'Mi Pizzería', UTC_TIMESTAMP(), UTC_TIMESTAMP());

-- Permisos --------------------------------------------------------------
INSERT INTO permissions (slug, module, name, created_at, updated_at) VALUES
  ('pos.sell',               'pos',        'Tomar pedidos y cobrar',                         UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('orders.view',            'orders',     'Ver pedidos',                                    UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('orders.cancel',          'orders',     'Cancelar pedidos',                               UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('orders.discount',        'orders',     'Aplicar descuentos',                             UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('orders.courtesy',        'orders',     'Autorizar cortesías',                            UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('orders.stock_override',  'orders',     'Autorizar venta cuando falta un insumo',         UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('kitchen.use',            'kitchen',    'Ver y avanzar pedidos en cocina',                UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('delivery.use',           'delivery',   'Ver y entregar pedidos a domicilio',             UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('delivery.assign',        'delivery',   'Asignar repartidor',                             UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('cash.operate',           'cash',       'Abrir y cerrar caja; registrar entradas y salidas', UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('cash.history',           'cash',       'Ver cortes de caja anteriores',                  UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('customers.manage',       'customers',  'Registrar y editar clientes',                    UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('loyalty.adjust',         'customers',  'Ajustar puntos de un cliente',                   UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('catalog.manage',         'catalog',    'Productos, precios y paquetes',                  UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('recipes.manage',         'recipes',    'Recetas de productos',                           UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('inventory.view',         'inventory',  'Ver inventario',                                 UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('inventory.adjust',       'inventory',  'Registrar mermas y conteos',                     UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('ingredients.manage',     'inventory',  'Dar de alta y editar insumos',                   UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('purchases.manage',       'purchases',  'Registrar compras',                              UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('production.manage',      'production', 'Registrar producción (masa, salsas…)',           UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('reports.view',           'reports',    'Ver reportes de ventas y costos',                UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('users.manage',           'users',      'Usuarios y permisos',                            UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('settings.manage',        'settings',   'Configuración del negocio',                      UTC_TIMESTAMP(), UTC_TIMESTAMP());

-- Roles -----------------------------------------------------------------
INSERT INTO roles (slug, name, description, home_module, is_system, created_at, updated_at) VALUES
  ('administrador', 'Administrador', 'Acceso completo',                         'dashboard', 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('cajero',        'Cajero',        'Toma pedidos, cobra y maneja la caja',    'pos',       1, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('cocina',        'Cocina',        'Prepara pedidos y producción',            'kitchen',   1, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('repartidor',    'Repartidor',    'Entrega pedidos a domicilio',             'delivery',  1, UTC_TIMESTAMP(), UTC_TIMESTAMP());

INSERT INTO role_permission (role_id, permission_id)
SELECT r.id, p.id FROM roles r CROSS JOIN permissions p WHERE r.slug = 'administrador';

INSERT INTO role_permission (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
  ON p.slug IN ('pos.sell','orders.view','delivery.assign','cash.operate','customers.manage','inventory.view')
WHERE r.slug = 'cajero';

INSERT INTO role_permission (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
  ON p.slug IN ('kitchen.use','production.manage','inventory.view')
WHERE r.slug = 'cocina';

INSERT INTO role_permission (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p
  ON p.slug IN ('delivery.use')
WHERE r.slug = 'repartidor';

-- Quién recibe cada notificación push ---------------------------------------
INSERT INTO role_notification_events (role_id, event)
SELECT id, 'order_to_kitchen' FROM roles WHERE slug = 'cocina';

INSERT INTO role_notification_events (role_id, event)
SELECT id, 'order_ready_for_delivery' FROM roles WHERE slug = 'repartidor';

INSERT INTO role_notification_events (role_id, event)
SELECT id, 'order_ready_for_pickup' FROM roles WHERE slug = 'cajero';

INSERT INTO role_notification_events (role_id, event)
SELECT r.id, e.event FROM roles r
JOIN (SELECT 'stock_low' AS event UNION ALL SELECT 'stock_expiring' UNION ALL
      SELECT 'order_cancelled' UNION ALL SELECT 'cash_difference' UNION ALL SELECT 'cash_closed') e
WHERE r.slug = 'administrador';

-- Categorías de insumos (para que el primer alta no empiece en blanco) -------
INSERT INTO ingredient_categories (name, expiry_alert_days, sort_order, created_at, updated_at) VALUES
  ('Lácteos y quesos',     3, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('Carnes y embutidos',   2, 2, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('Verduras y frutas',    2, 3, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('Harinas y masas',      5, 4, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('Salsas y aderezos',    3, 5, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('Bebidas',             15, 6, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('Empaques y desechables', 0, 7, UTC_TIMESTAMP(), UTC_TIMESTAMP()),
  ('Otros',                3, 8, UTC_TIMESTAMP(), UTC_TIMESTAMP());

COMMIT;
