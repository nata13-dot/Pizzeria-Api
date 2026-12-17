-- =====================================================================
-- Pizzería v2 · Esquema de base de datos
-- Motor: MariaDB 10.3 o más nueva · InnoDB · utf8mb4
--
-- Reglas generales
--   * Todas las fechas y horas (DATETIME) se guardan en UTC. La "fecha de
--     negocio" (business_date) la calcula la API con la zona horaria de la
--     sucursal y se guarda aparte, así los reportes y la caja no dependen de
--     la zona horaria del servidor.
--   * Dinero: DECIMAL(12,2). Cantidades de inventario: DECIMAL(14,3) en la
--     unidad base del insumo (g, ml o pza).
--   * Los pedidos guardan una "foto" de nombres y precios (snapshot), así un
--     cambio de precio no altera ventas pasadas.
--   * No se borra información de negocio: se desactiva (active = 0) o se
--     cancela con quién, cuándo y por qué.
--   * Cada tabla de detalle se borra en cascada con su encabezado; todo lo
--     demás usa RESTRICT para impedir borrados accidentales.
--
-- Ejecutar sobre una base vacía (ver README.md).
-- =====================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
-- 1. Sucursal, configuración y negocio
-- ---------------------------------------------------------------------

CREATE TABLE branches (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name          VARCHAR(120) NOT NULL,
  code          VARCHAR(20)  NOT NULL,
  address       VARCHAR(255) NULL,
  phone         VARCHAR(20)  NULL,
  timezone      VARCHAR(64)  NOT NULL DEFAULT 'America/Mexico_City',
  active        TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME NULL,
  updated_at    DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY branches_code_unique (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Una fila por sucursal con valores tipados (en v1 eran claves sueltas en JSON).
CREATE TABLE branch_settings (
  branch_id                     BIGINT UNSIGNED NOT NULL,
  half_and_half_price           DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT 'Costo fijo de mitad y mitad, igual para cualquier tamaño',
  kitchen_lead_minutes          SMALLINT UNSIGNED NOT NULL DEFAULT 30 COMMENT 'Minutos antes de la hora programada en que el pedido entra a cocina',
  delivery_lead_minutes         SMALLINT UNSIGNED NOT NULL DEFAULT 20,
  show_prices_in_kitchen        TINYINT(1) NOT NULL DEFAULT 0,
  courtesy_requires_admin       TINYINT(1) NOT NULL DEFAULT 1,
  allow_sale_without_stock      TINYINT(1) NOT NULL DEFAULT 0 COMMENT '0 = pedir autorización de administrador si falta insumo',
  loyalty_enabled               TINYINT(1) NOT NULL DEFAULT 1,
  loyalty_amount_per_point      DECIMAL(12,2) NOT NULL DEFAULT 10.00 COMMENT 'Cada $X pagados = 1 punto',
  loyalty_point_value           DECIMAL(12,2) NOT NULL DEFAULT 1.00  COMMENT 'Valor en $ de 1 punto al canjear',
  loyalty_points_expire_days    SMALLINT UNSIGNED NULL COMMENT 'NULL = no caducan',
  low_stock_check_minutes       SMALLINT UNSIGNED NOT NULL DEFAULT 60,
  created_at                    DATETIME NULL,
  updated_at                    DATETIME NULL,
  PRIMARY KEY (branch_id),
  CONSTRAINT branch_settings_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id) ON DELETE CASCADE,
  CONSTRAINT branch_settings_money_ck CHECK (half_and_half_price >= 0 AND loyalty_amount_per_point > 0 AND loyalty_point_value >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Datos que aparecen en el ticket.
CREATE TABLE business_profiles (
  branch_id        BIGINT UNSIGNED NOT NULL,
  display_name     VARCHAR(120) NOT NULL,
  phone            VARCHAR(20)  NULL,
  whatsapp         VARCHAR(20)  NULL,
  address          VARCHAR(255) NULL,
  logo_path        VARCHAR(255) NULL COMMENT 'Ruta en el almacenamiento de archivos, no la imagen en sí',
  primary_color    CHAR(7) NOT NULL DEFAULT '#CF4B32',
  receipt_footer   VARCHAR(500) NULL,
  social_links     JSON NULL,
  created_at       DATETIME NULL,
  updated_at       DATETIME NULL,
  PRIMARY KEY (branch_id),
  CONSTRAINT business_profiles_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id) ON DELETE CASCADE,
  CONSTRAINT business_profiles_social_ck CHECK (social_links IS NULL OR JSON_VALID(social_links))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2. Usuarios, roles y permisos
-- ---------------------------------------------------------------------

CREATE TABLE roles (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  slug         VARCHAR(40)  NOT NULL,
  name         VARCHAR(80)  NOT NULL,
  description  VARCHAR(255) NULL,
  home_module  VARCHAR(40)  NOT NULL DEFAULT 'pos' COMMENT 'Pantalla con la que abre la app este rol',
  is_system    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = rol base, no se puede borrar',
  created_at   DATETIME NULL,
  updated_at   DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY roles_slug_unique (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE permissions (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  slug         VARCHAR(60)  NOT NULL,
  module       VARCHAR(40)  NOT NULL,
  name         VARCHAR(120) NOT NULL COMMENT 'Texto que ve el administrador',
  created_at   DATETIME NULL,
  updated_at   DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY permissions_slug_unique (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE role_permission (
  role_id        BIGINT UNSIGNED NOT NULL,
  permission_id  BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  KEY role_permission_permission_idx (permission_id),
  CONSTRAINT role_permission_role_fk FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE,
  CONSTRAINT role_permission_permission_fk FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id        BIGINT UNSIGNED NOT NULL,
  role_id          BIGINT UNSIGNED NOT NULL,
  name             VARCHAR(120) NOT NULL,
  username         VARCHAR(50)  NOT NULL,
  password         VARCHAR(255) NOT NULL,
  must_change_password TINYINT(1) NOT NULL DEFAULT 1,
  active           TINYINT(1)   NOT NULL DEFAULT 1,
  preferences      JSON NULL COMMENT 'Tamaño de letra, tamaño de ticket, etc.',
  last_login_at    DATETIME NULL,
  remember_token   VARCHAR(100) NULL,
  created_at       DATETIME NULL,
  updated_at       DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY users_username_unique (username),
  KEY users_branch_role_idx (branch_id, role_id),
  KEY users_role_idx (role_id),
  CONSTRAINT users_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT users_role_fk FOREIGN KEY (role_id) REFERENCES roles (id),
  CONSTRAINT users_preferences_ck CHECK (preferences IS NULL OR JSON_VALID(preferences))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 3. Notificaciones (Firebase Cloud Messaging)
-- ---------------------------------------------------------------------

-- Un registro por dispositivo (celular, tablet o navegador) con su token FCM.
CREATE TABLE devices (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id           BIGINT UNSIGNED NOT NULL,
  name              VARCHAR(120) NOT NULL COMMENT 'Ej. "Tablet cocina"',
  platform          ENUM('android','ios','web') NOT NULL,
  fcm_token         VARCHAR(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  app_version       VARCHAR(30) NULL,
  sound             VARCHAR(40) NOT NULL DEFAULT 'default' COMMENT 'Tono del canal de Android',
  muted_events      JSON NULL COMMENT 'Eventos que este dispositivo no quiere recibir',
  active            TINYINT(1) NOT NULL DEFAULT 1,
  last_seen_at      DATETIME NULL,
  token_failed_at   DATETIME NULL COMMENT 'FCM respondió UNREGISTERED/INVALID; se desactiva',
  created_at        DATETIME NULL,
  updated_at        DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY devices_fcm_token_unique (fcm_token),
  KEY devices_user_active_idx (user_id, active),
  CONSTRAINT devices_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT devices_muted_ck CHECK (muted_events IS NULL OR JSON_VALID(muted_events))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Qué roles reciben cada evento.
CREATE TABLE role_notification_events (
  role_id   BIGINT UNSIGNED NOT NULL,
  event     ENUM('order_to_kitchen','order_ready_for_delivery','order_ready_for_pickup',
                 'stock_low','stock_expiring','order_cancelled','cash_difference','cash_closed') NOT NULL,
  PRIMARY KEY (role_id, event),
  CONSTRAINT role_notification_events_role_fk FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bandeja de avisos dentro de la app (y registro de lo que se envió por push).
CREATE TABLE notifications (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id    BIGINT UNSIGNED NOT NULL,
  user_id      BIGINT UNSIGNED NOT NULL,
  event        VARCHAR(40)  NOT NULL,
  title        VARCHAR(120) NOT NULL,
  body         VARCHAR(500) NOT NULL,
  data         JSON NULL COMMENT 'Ej. {"order_id":15} para abrir la pantalla correcta',
  read_at      DATETIME NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY notifications_user_unread_idx (user_id, read_at, created_at),
  KEY notifications_branch_idx (branch_id),
  CONSTRAINT notifications_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT notifications_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT notifications_data_ck CHECK (data IS NULL OR JSON_VALID(data))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Resultado de cada envío a FCM: sirve para diagnosticar "no me llegó".
CREATE TABLE push_deliveries (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  notification_id  BIGINT UNSIGNED NOT NULL,
  device_id        BIGINT UNSIGNED NOT NULL,
  status           ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  fcm_message_id   VARCHAR(255) NULL,
  error_code       VARCHAR(60)  NULL,
  attempts         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  sent_at          DATETIME NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY push_deliveries_unique (notification_id, device_id),
  KEY push_deliveries_device_idx (device_id),
  CONSTRAINT push_deliveries_notification_fk FOREIGN KEY (notification_id) REFERENCES notifications (id) ON DELETE CASCADE,
  CONSTRAINT push_deliveries_device_fk FOREIGN KEY (device_id) REFERENCES devices (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 4. Inventario: insumos, presentaciones, lotes y movimientos
-- ---------------------------------------------------------------------

CREATE TABLE ingredient_categories (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name                VARCHAR(80) NOT NULL,
  expiry_alert_days   SMALLINT UNSIGNED NOT NULL DEFAULT 3,
  sort_order          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  active              TINYINT(1) NOT NULL DEFAULT 1,
  created_at          DATETIME NULL,
  updated_at          DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ingredient_categories_name_unique (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Insumo: todo lo que se compra, se produce o se gasta (queso, masa, caja, refresco).
-- Unidad base fija: g, ml o pza. La app muestra kg/L cuando conviene.
CREATE TABLE ingredients (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  category_id         BIGINT UNSIGNED NULL,
  name                VARCHAR(120) NOT NULL,
  unit                ENUM('g','ml','pza') NOT NULL,
  min_stock           DECIMAL(14,3) NOT NULL DEFAULT 0 COMMENT 'Por debajo de esto: "hay que comprar"',
  shelf_life_days     SMALLINT UNSIGNED NULL COMMENT 'Caducidad sugerida al recibir; NULL = no caduca',
  expiry_alert_days   SMALLINT UNSIGNED NULL COMMENT 'NULL = usar el de la categoría',
  is_produced         TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = se elabora en Producción (masa, salsa)',
  last_unit_cost      DECIMAL(14,6) NOT NULL DEFAULT 0 COMMENT 'Costo por unidad base de la última entrada',
  active              TINYINT(1) NOT NULL DEFAULT 1,
  created_at          DATETIME NULL,
  updated_at          DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ingredients_name_unique (name),
  KEY ingredients_category_idx (category_id),
  CONSTRAINT ingredients_category_fk FOREIGN KEY (category_id) REFERENCES ingredient_categories (id) ON DELETE SET NULL,
  CONSTRAINT ingredients_stock_ck CHECK (min_stock >= 0 AND last_unit_cost >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE suppliers (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(120) NOT NULL,
  phone       VARCHAR(20)  NULL,
  notes       VARCHAR(500) NULL,
  active      TINYINT(1) NOT NULL DEFAULT 1,
  created_at  DATETIME NULL,
  updated_at  DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY suppliers_name_unique (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cómo se compra un insumo: "Bolsa 5 kg" = 5000 g.
CREATE TABLE ingredient_presentations (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  ingredient_id     BIGINT UNSIGNED NOT NULL,
  supplier_id       BIGINT UNSIGNED NULL,
  name              VARCHAR(80)   NOT NULL,
  content_quantity  DECIMAL(14,3) NOT NULL COMMENT 'Cantidad en la unidad base del insumo',
  last_price        DECIMAL(12,2) NULL,
  active            TINYINT(1) NOT NULL DEFAULT 1,
  created_at        DATETIME NULL,
  updated_at        DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY ingredient_presentations_unique (ingredient_id, name),
  KEY ingredient_presentations_supplier_idx (supplier_id),
  CONSTRAINT ingredient_presentations_ingredient_fk FOREIGN KEY (ingredient_id) REFERENCES ingredients (id),
  CONSTRAINT ingredient_presentations_supplier_fk FOREIGN KEY (supplier_id) REFERENCES suppliers (id) ON DELETE SET NULL,
  CONSTRAINT ingredient_presentations_qty_ck CHECK (content_quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existencia total por sucursal. Es la suma de los lotes; la API la actualiza
-- en la misma transacción que cada movimiento (con SELECT ... FOR UPDATE).
CREATE TABLE inventory_stock (
  branch_id      BIGINT UNSIGNED NOT NULL,
  ingredient_id  BIGINT UNSIGNED NOT NULL,
  quantity       DECIMAL(14,3) NOT NULL DEFAULT 0,
  updated_at     DATETIME NULL,
  PRIMARY KEY (branch_id, ingredient_id),
  KEY inventory_stock_ingredient_idx (ingredient_id),
  CONSTRAINT inventory_stock_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT inventory_stock_ingredient_fk FOREIGN KEY (ingredient_id) REFERENCES ingredients (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 5. Compras
-- ---------------------------------------------------------------------

CREATE TABLE purchases (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id         BIGINT UNSIGNED NOT NULL,
  supplier_id       BIGINT UNSIGNED NULL,
  user_id           BIGINT UNSIGNED NOT NULL,
  idempotency_key   VARCHAR(100) NOT NULL COMMENT 'Evita registrar la misma compra dos veces si se reintenta',
  purchased_on      DATE NOT NULL,
  paid_with         ENUM('cash_register','owner','transfer','credit') NOT NULL COMMENT 'cash_register = sale de la caja abierta',
  total             DECIMAL(12,2) NOT NULL DEFAULT 0,
  receipt_path      VARCHAR(255) NULL,
  notes             VARCHAR(500) NULL,
  status            ENUM('registered','cancelled') NOT NULL DEFAULT 'registered',
  cancelled_by      BIGINT UNSIGNED NULL,
  cancelled_at      DATETIME NULL,
  cancel_reason     VARCHAR(255) NULL,
  created_at        DATETIME NULL,
  updated_at        DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY purchases_idempotency_unique (branch_id, idempotency_key),
  KEY purchases_branch_date_idx (branch_id, purchased_on),
  KEY purchases_supplier_idx (supplier_id),
  KEY purchases_user_idx (user_id),
  KEY purchases_cancelled_by_idx (cancelled_by),
  CONSTRAINT purchases_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT purchases_supplier_fk FOREIGN KEY (supplier_id) REFERENCES suppliers (id),
  CONSTRAINT purchases_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT purchases_cancelled_by_fk FOREIGN KEY (cancelled_by) REFERENCES users (id),
  CONSTRAINT purchases_total_ck CHECK (total >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE purchase_items (
  id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  purchase_id            BIGINT UNSIGNED NOT NULL,
  ingredient_id          BIGINT UNSIGNED NOT NULL,
  presentation_id        BIGINT UNSIGNED NULL,
  presentation_quantity  DECIMAL(12,3) NULL COMMENT 'Ej. 3 bolsas',
  quantity               DECIMAL(14,3) NOT NULL COMMENT 'En unidad base del insumo',
  total_cost             DECIMAL(12,2) NOT NULL,
  unit_cost              DECIMAL(14,6) NOT NULL COMMENT 'total_cost / quantity',
  expires_on             DATE NULL,
  created_at             DATETIME NULL,
  updated_at             DATETIME NULL,
  PRIMARY KEY (id),
  KEY purchase_items_purchase_idx (purchase_id),
  KEY purchase_items_ingredient_idx (ingredient_id),
  KEY purchase_items_presentation_idx (presentation_id),
  CONSTRAINT purchase_items_purchase_fk FOREIGN KEY (purchase_id) REFERENCES purchases (id) ON DELETE CASCADE,
  CONSTRAINT purchase_items_ingredient_fk FOREIGN KEY (ingredient_id) REFERENCES ingredients (id),
  CONSTRAINT purchase_items_presentation_fk FOREIGN KEY (presentation_id) REFERENCES ingredient_presentations (id),
  CONSTRAINT purchase_items_qty_ck CHECK (quantity > 0 AND total_cost >= 0 AND unit_cost >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 6. Producción (masa, salsas y otros insumos elaborados)
-- ---------------------------------------------------------------------

CREATE TABLE production_recipes (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  output_ingredient_id  BIGINT UNSIGNED NOT NULL COMMENT 'Insumo que resulta (debe tener is_produced = 1)',
  name                  VARCHAR(120) NOT NULL,
  yield_quantity        DECIMAL(14,3) NOT NULL COMMENT 'Cuánto rinde una tanda, en unidad base del insumo resultante',
  shelf_life_days       SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  instructions          TEXT NULL,
  active                TINYINT(1) NOT NULL DEFAULT 1,
  created_at            DATETIME NULL,
  updated_at            DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY production_recipes_name_unique (name),
  KEY production_recipes_output_idx (output_ingredient_id),
  CONSTRAINT production_recipes_output_fk FOREIGN KEY (output_ingredient_id) REFERENCES ingredients (id),
  CONSTRAINT production_recipes_yield_ck CHECK (yield_quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE production_recipe_items (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  production_recipe_id  BIGINT UNSIGNED NOT NULL,
  ingredient_id         BIGINT UNSIGNED NOT NULL,
  quantity              DECIMAL(14,3) NOT NULL COMMENT 'Por una tanda',
  PRIMARY KEY (id),
  UNIQUE KEY production_recipe_items_unique (production_recipe_id, ingredient_id),
  KEY production_recipe_items_ingredient_idx (ingredient_id),
  CONSTRAINT production_recipe_items_recipe_fk FOREIGN KEY (production_recipe_id) REFERENCES production_recipes (id) ON DELETE CASCADE,
  CONSTRAINT production_recipe_items_ingredient_fk FOREIGN KEY (ingredient_id) REFERENCES ingredients (id),
  CONSTRAINT production_recipe_items_qty_ck CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE production_batches (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id             BIGINT UNSIGNED NOT NULL,
  production_recipe_id  BIGINT UNSIGNED NOT NULL,
  user_id               BIGINT UNSIGNED NOT NULL,
  idempotency_key       VARCHAR(100) NOT NULL,
  batches               DECIMAL(10,3) NOT NULL DEFAULT 1 COMMENT 'Cuántas tandas',
  output_quantity       DECIMAL(14,3) NOT NULL,
  unit_cost             DECIMAL(14,6) NOT NULL DEFAULT 0,
  produced_at           DATETIME NOT NULL,
  expires_on            DATE NULL,
  notes                 VARCHAR(500) NULL,
  created_at            DATETIME NULL,
  updated_at            DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY production_batches_idempotency_unique (branch_id, idempotency_key),
  KEY production_batches_recipe_idx (production_recipe_id),
  KEY production_batches_user_idx (user_id),
  KEY production_batches_branch_date_idx (branch_id, produced_at),
  CONSTRAINT production_batches_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT production_batches_recipe_fk FOREIGN KEY (production_recipe_id) REFERENCES production_recipes (id),
  CONSTRAINT production_batches_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT production_batches_qty_ck CHECK (batches > 0 AND output_quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lote: cada entrada de un insumo, con su caducidad. Las salidas toman primero
-- lo que caduca antes (FEFO).
CREATE TABLE inventory_batches (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id            BIGINT UNSIGNED NOT NULL,
  ingredient_id        BIGINT UNSIGNED NOT NULL,
  source               ENUM('purchase','production','adjustment','initial') NOT NULL,
  purchase_item_id     BIGINT UNSIGNED NULL,
  production_batch_id  BIGINT UNSIGNED NULL,
  received_at          DATETIME NOT NULL,
  expires_on           DATE NULL,
  initial_quantity     DECIMAL(14,3) NOT NULL,
  remaining_quantity   DECIMAL(14,3) NOT NULL,
  unit_cost            DECIMAL(14,6) NOT NULL DEFAULT 0,
  created_at           DATETIME NULL,
  updated_at           DATETIME NULL,
  PRIMARY KEY (id),
  KEY inventory_batches_fefo_idx (branch_id, ingredient_id, remaining_quantity, expires_on),
  KEY inventory_batches_expiry_idx (branch_id, expires_on),
  KEY inventory_batches_ingredient_idx (ingredient_id),
  KEY inventory_batches_purchase_item_idx (purchase_item_id),
  KEY inventory_batches_production_idx (production_batch_id),
  CONSTRAINT inventory_batches_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT inventory_batches_ingredient_fk FOREIGN KEY (ingredient_id) REFERENCES ingredients (id),
  CONSTRAINT inventory_batches_purchase_item_fk FOREIGN KEY (purchase_item_id) REFERENCES purchase_items (id),
  CONSTRAINT inventory_batches_production_fk FOREIGN KEY (production_batch_id) REFERENCES production_batches (id),
  CONSTRAINT inventory_batches_qty_ck CHECK (initial_quantity > 0 AND remaining_quantity >= 0 AND remaining_quantity <= initial_quantity),
  CONSTRAINT inventory_batches_source_ck CHECK (
    (source = 'purchase'   AND purchase_item_id IS NOT NULL AND production_batch_id IS NULL) OR
    (source = 'production' AND production_batch_id IS NOT NULL AND purchase_item_id IS NULL) OR
    (source IN ('adjustment','initial') AND purchase_item_id IS NULL AND production_batch_id IS NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7. Catálogo: productos, tamaños, sabores, extras y recetas
-- ---------------------------------------------------------------------

CREATE TABLE product_categories (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(80) NOT NULL,
  sort_order  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  active      TINYINT(1) NOT NULL DEFAULT 1,
  created_at  DATETIME NULL,
  updated_at  DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY product_categories_name_unique (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Producto: "Pizza tradicional", "Alitas", "Refresco".
CREATE TABLE products (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  category_id   BIGINT UNSIGNED NOT NULL,
  name          VARCHAR(120) NOT NULL,
  description   VARCHAR(500) NULL,
  image_path    VARCHAR(255) NULL COMMENT 'Archivo en almacenamiento; v1 guardaba la imagen en la BD',
  sort_order    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  active        TINYINT(1) NOT NULL DEFAULT 1,
  created_at    DATETIME NULL,
  updated_at    DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY products_name_unique (name),
  KEY products_category_idx (category_id, active, sort_order),
  CONSTRAINT products_category_fk FOREIGN KEY (category_id) REFERENCES product_categories (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tamaño o presentación que se vende y tiene precio: "Grande", "Orden de 10".
-- Si el producto no tiene tamaños, se crea uno solo ("Única").
CREATE TABLE product_sizes (
  id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id              BIGINT UNSIGNED NOT NULL,
  name                    VARCHAR(80) NOT NULL,
  price                   DECIMAL(12,2) NOT NULL,
  min_flavors             TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = no se elige sabor',
  max_flavors             TINYINT UNSIGNED NOT NULL DEFAULT 0,
  included_flavors        TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Sabores que ya incluye el precio (ej. 24 alitas = 3)',
  extra_flavor_price      DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'Costo por cada sabor después de los incluidos (ej. alitas)',
  allows_half_and_half    TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Precio en branch_settings.half_and_half_price',
  sort_order              SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  active                  TINYINT(1) NOT NULL DEFAULT 1,
  created_at              DATETIME NULL,
  updated_at              DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY product_sizes_unique (product_id, name),
  CONSTRAINT product_sizes_product_fk FOREIGN KEY (product_id) REFERENCES products (id),
  CONSTRAINT product_sizes_price_ck CHECK (price >= 0 AND extra_flavor_price >= 0 AND included_flavors >= 1),
  CONSTRAINT product_sizes_flavors_ck CHECK (min_flavors <= max_flavors AND (allows_half_and_half = 0 OR max_flavors >= 2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sabor: "Hawaiana", "BBQ". Pertenece a un producto y vale para todos sus tamaños.
CREATE TABLE flavors (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  product_id    BIGINT UNSIGNED NOT NULL,
  name          VARCHAR(80) NOT NULL,
  description   VARCHAR(255) NULL COMMENT 'Ingredientes que ve el cliente',
  image_path    VARCHAR(255) NULL COMMENT 'Foto de la especialidad (disco public)',
  base_only     TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = no lleva ingredientes extra (ej. "Queso"); la receta es solo la base',
  sort_order    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  active        TINYINT(1) NOT NULL DEFAULT 1,
  created_at    DATETIME NULL,
  updated_at    DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY flavors_unique (product_id, name),
  CONSTRAINT flavors_product_fk FOREIGN KEY (product_id) REFERENCES products (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Receta base de un tamaño: lo que lleva siempre (masa, salsa, queso, caja).
CREATE TABLE size_recipe_items (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  size_id        BIGINT UNSIGNED NOT NULL,
  ingredient_id  BIGINT UNSIGNED NOT NULL,
  quantity       DECIMAL(14,3) NOT NULL,
  created_at     DATETIME NULL,
  updated_at     DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY size_recipe_items_unique (size_id, ingredient_id),
  KEY size_recipe_items_ingredient_idx (ingredient_id),
  CONSTRAINT size_recipe_items_size_fk FOREIGN KEY (size_id) REFERENCES product_sizes (id) ON DELETE CASCADE,
  CONSTRAINT size_recipe_items_ingredient_fk FOREIGN KEY (ingredient_id) REFERENCES ingredients (id),
  CONSTRAINT size_recipe_items_qty_ck CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ingredientes propios de un sabor en un tamaño. En mitad y mitad la API
-- multiplica estas cantidades por order_item_flavors.fraction (0.5).
CREATE TABLE flavor_recipe_items (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  flavor_id      BIGINT UNSIGNED NOT NULL,
  size_id        BIGINT UNSIGNED NOT NULL,
  ingredient_id  BIGINT UNSIGNED NOT NULL,
  quantity       DECIMAL(14,3) NOT NULL,
  created_at     DATETIME NULL,
  updated_at     DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY flavor_recipe_items_unique (flavor_id, size_id, ingredient_id),
  KEY flavor_recipe_items_size_idx (size_id),
  KEY flavor_recipe_items_ingredient_idx (ingredient_id),
  CONSTRAINT flavor_recipe_items_flavor_fk FOREIGN KEY (flavor_id) REFERENCES flavors (id) ON DELETE CASCADE,
  CONSTRAINT flavor_recipe_items_size_fk FOREIGN KEY (size_id) REFERENCES product_sizes (id) ON DELETE CASCADE,
  CONSTRAINT flavor_recipe_items_ingredient_fk FOREIGN KEY (ingredient_id) REFERENCES ingredients (id),
  CONSTRAINT flavor_recipe_items_qty_ck CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Extras: "Orilla rellena", "Extra queso" (add), "Sin cebolla" (remove), "Bien dorada" (note).
CREATE TABLE extras (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name        VARCHAR(80) NOT NULL,
  kind        ENUM('add','remove','note') NOT NULL DEFAULT 'add',
  sort_order  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  active      TINYINT(1) NOT NULL DEFAULT 1,
  created_at  DATETIME NULL,
  updated_at  DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY extras_name_unique (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- En qué tamaños se ofrece cada extra y a qué precio (la orilla rellena de
-- una grande cuesta distinto que la de una mediana).
CREATE TABLE size_extras (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  size_id     BIGINT UNSIGNED NOT NULL,
  extra_id    BIGINT UNSIGNED NOT NULL,
  price       DECIMAL(12,2) NOT NULL DEFAULT 0,
  active      TINYINT(1) NOT NULL DEFAULT 1,
  created_at  DATETIME NULL,
  updated_at  DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY size_extras_unique (size_id, extra_id),
  KEY size_extras_extra_idx (extra_id),
  CONSTRAINT size_extras_size_fk FOREIGN KEY (size_id) REFERENCES product_sizes (id) ON DELETE CASCADE,
  CONSTRAINT size_extras_extra_fk FOREIGN KEY (extra_id) REFERENCES extras (id) ON DELETE CASCADE,
  CONSTRAINT size_extras_price_ck CHECK (price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Insumos que gasta un extra en ese tamaño (ej. queso de la orilla rellena).
CREATE TABLE size_extra_recipe_items (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  size_extra_id  BIGINT UNSIGNED NOT NULL,
  ingredient_id  BIGINT UNSIGNED NOT NULL,
  quantity       DECIMAL(14,3) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY size_extra_recipe_items_unique (size_extra_id, ingredient_id),
  KEY size_extra_recipe_items_ingredient_idx (ingredient_id),
  CONSTRAINT size_extra_recipe_items_size_extra_fk FOREIGN KEY (size_extra_id) REFERENCES size_extras (id) ON DELETE CASCADE,
  CONSTRAINT size_extra_recipe_items_ingredient_fk FOREIGN KEY (ingredient_id) REFERENCES ingredients (id),
  CONSTRAINT size_extra_recipe_items_qty_ck CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 8. Paquetes y promociones
-- ---------------------------------------------------------------------

CREATE TABLE combos (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name            VARCHAR(120) NOT NULL,
  description     VARCHAR(500) NULL,
  price           DECIMAL(12,2) NOT NULL,
  image_path      VARCHAR(255) NULL,
  available_days  SET('mon','tue','wed','thu','fri','sat','sun') NOT NULL DEFAULT 'mon,tue,wed,thu,fri,sat,sun',
  starts_on       DATE NULL COMMENT 'Promoción con vigencia; NULL = siempre',
  ends_on         DATE NULL,
  sort_order      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  active          TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME NULL,
  updated_at      DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY combos_name_unique (name),
  CONSTRAINT combos_price_ck CHECK (price >= 0),
  CONSTRAINT combos_dates_ck CHECK (starts_on IS NULL OR ends_on IS NULL OR starts_on <= ends_on),
  CONSTRAINT combos_days_ck CHECK (available_days <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Qué incluye el paquete: "2 × Pizza grande", "1 × Refresco 2 L".
-- Cada pieza lleva un solo sabor.
CREATE TABLE combo_items (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  combo_id              BIGINT UNSIGNED NOT NULL,
  size_id               BIGINT UNSIGNED NOT NULL,
  quantity              TINYINT UNSIGNED NOT NULL DEFAULT 1,
  restrict_flavors      TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = solo los sabores de combo_item_flavors',
  allows_extras         TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Los extras se cobran aparte',
  sort_order            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at            DATETIME NULL,
  updated_at            DATETIME NULL,
  PRIMARY KEY (id),
  KEY combo_items_combo_idx (combo_id),
  KEY combo_items_size_idx (size_id),
  CONSTRAINT combo_items_combo_fk FOREIGN KEY (combo_id) REFERENCES combos (id) ON DELETE CASCADE,
  CONSTRAINT combo_items_size_fk FOREIGN KEY (size_id) REFERENCES product_sizes (id),
  CONSTRAINT combo_items_qty_ck CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE combo_item_flavors (
  combo_item_id  BIGINT UNSIGNED NOT NULL,
  flavor_id      BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (combo_item_id, flavor_id),
  KEY combo_item_flavors_flavor_idx (flavor_id),
  CONSTRAINT combo_item_flavors_item_fk FOREIGN KEY (combo_item_id) REFERENCES combo_items (id) ON DELETE CASCADE,
  CONSTRAINT combo_item_flavors_flavor_fk FOREIGN KEY (flavor_id) REFERENCES flavors (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 9. Clientes, zonas de reparto y puntos
-- ---------------------------------------------------------------------

CREATE TABLE delivery_zones (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id   BIGINT UNSIGNED NOT NULL,
  name        VARCHAR(100) NOT NULL COMMENT 'Colonia o zona',
  fee         DECIMAL(12,2) NOT NULL DEFAULT 0,
  sort_order  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  active      TINYINT(1) NOT NULL DEFAULT 1,
  created_at  DATETIME NULL,
  updated_at  DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY delivery_zones_unique (branch_id, name),
  CONSTRAINT delivery_zones_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT delivery_zones_fee_ck CHECK (fee >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- El cliente se identifica por teléfono (10 dígitos, sin espacios ni guiones;
-- la API lo normaliza antes de guardar o buscar).
CREATE TABLE customers (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  phone           VARCHAR(15) NOT NULL,
  name            VARCHAR(120) NOT NULL,
  notes           VARCHAR(500) NULL,
  points_balance  DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'Saldo actual; el detalle está en loyalty_movements',
  orders_count    INT UNSIGNED NOT NULL DEFAULT 0,
  last_order_at   DATETIME NULL,
  active          TINYINT(1) NOT NULL DEFAULT 1,
  created_at      DATETIME NULL,
  updated_at      DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY customers_phone_unique (phone),
  KEY customers_name_idx (name),
  CONSTRAINT customers_phone_ck CHECK (phone REGEXP '^[0-9]{10,15}$'),
  CONSTRAINT customers_points_ck CHECK (points_balance >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE customer_addresses (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  customer_id       BIGINT UNSIGNED NOT NULL,
  delivery_zone_id  BIGINT UNSIGNED NULL,
  label             VARCHAR(40)  NOT NULL DEFAULT 'Casa',
  address           VARCHAR(255) NOT NULL,
  `references`      VARCHAR(255) NULL COMMENT 'Ej. "Portón negro, frente a la tienda"',
  map_url           VARCHAR(500) NULL,
  is_default        TINYINT(1) NOT NULL DEFAULT 0,
  active            TINYINT(1) NOT NULL DEFAULT 1,
  created_at        DATETIME NULL,
  updated_at        DATETIME NULL,
  PRIMARY KEY (id),
  KEY customer_addresses_customer_idx (customer_id, is_default),
  KEY customer_addresses_zone_idx (delivery_zone_id),
  CONSTRAINT customer_addresses_customer_fk FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE,
  CONSTRAINT customer_addresses_zone_fk FOREIGN KEY (delivery_zone_id) REFERENCES delivery_zones (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 10. Caja
-- ---------------------------------------------------------------------

-- Turno de caja: se abre con un fondo y se cierra contando el efectivo.
-- Solo puede haber una caja abierta por sucursal (open_marker).
CREATE TABLE cash_sessions (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id        BIGINT UNSIGNED NOT NULL,
  business_date    DATE NOT NULL,
  status           ENUM('open','closed') NOT NULL DEFAULT 'open',
  open_marker      TINYINT(1) AS (IF(status = 'open', 1, NULL)) PERSISTENT,
  opened_by        BIGINT UNSIGNED NOT NULL,
  opened_at        DATETIME NOT NULL,
  opening_amount   DECIMAL(12,2) NOT NULL DEFAULT 0,
  closed_by        BIGINT UNSIGNED NULL,
  closed_at        DATETIME NULL,
  expected_cash    DECIMAL(12,2) NULL COMMENT 'Calculado al cerrar: fondo + efectivo cobrado + entradas - salidas',
  counted_cash     DECIMAL(12,2) NULL,
  difference       DECIMAL(12,2) NULL COMMENT 'counted_cash - expected_cash',
  closing_notes    VARCHAR(500) NULL,
  created_at       DATETIME NULL,
  updated_at       DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY cash_sessions_one_open (branch_id, open_marker),
  KEY cash_sessions_branch_date_idx (branch_id, business_date),
  KEY cash_sessions_opened_by_idx (opened_by),
  KEY cash_sessions_closed_by_idx (closed_by),
  CONSTRAINT cash_sessions_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT cash_sessions_opened_by_fk FOREIGN KEY (opened_by) REFERENCES users (id),
  CONSTRAINT cash_sessions_closed_by_fk FOREIGN KEY (closed_by) REFERENCES users (id),
  CONSTRAINT cash_sessions_amounts_ck CHECK (opening_amount >= 0 AND (counted_cash IS NULL OR counted_cash >= 0)),
  CONSTRAINT cash_sessions_closed_ck CHECK (status = 'open' OR (closed_by IS NOT NULL AND closed_at IS NOT NULL AND counted_cash IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Entradas y salidas de efectivo que no son cobros de pedidos.
CREATE TABLE cash_movements (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  cash_session_id  BIGINT UNSIGNED NOT NULL,
  user_id          BIGINT UNSIGNED NOT NULL,
  direction        ENUM('in','out') NOT NULL,
  category         ENUM('purchase','expense','withdrawal','deposit','other') NOT NULL,
  amount           DECIMAL(12,2) NOT NULL,
  description      VARCHAR(255) NOT NULL,
  purchase_id      BIGINT UNSIGNED NULL,
  voided_by        BIGINT UNSIGNED NULL,
  voided_at        DATETIME NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY cash_movements_purchase_unique (purchase_id),
  KEY cash_movements_session_idx (cash_session_id),
  KEY cash_movements_user_idx (user_id),
  KEY cash_movements_voided_by_idx (voided_by),
  CONSTRAINT cash_movements_session_fk FOREIGN KEY (cash_session_id) REFERENCES cash_sessions (id),
  CONSTRAINT cash_movements_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT cash_movements_purchase_fk FOREIGN KEY (purchase_id) REFERENCES purchases (id),
  CONSTRAINT cash_movements_voided_by_fk FOREIGN KEY (voided_by) REFERENCES users (id),
  CONSTRAINT cash_movements_amount_ck CHECK (amount > 0),
  CONSTRAINT cash_movements_purchase_ck CHECK (purchase_id IS NULL OR (category = 'purchase' AND direction = 'out'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 11. Pedidos
-- ---------------------------------------------------------------------
-- Flujo: el carrito vive en la app hasta "Confirmar". Al confirmar se crea el
-- pedido, se descuenta inventario y se avisa a cocina.
--   status:          confirmed → preparing → ready → out_for_delivery → completed
--                    (para llevar: ready → completed). cancelled desde cualquiera.
--   payment_status:  independiente del estado (se puede cobrar al entregar).
-- Los pedidos programados (scheduled_for) quedan en "confirmed" y cocina los ve
-- cuando faltan kitchen_lead_minutes.

CREATE TABLE orders (
  id                       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id                BIGINT UNSIGNED NOT NULL,
  business_date            DATE NOT NULL,
  daily_number             SMALLINT UNSIGNED NOT NULL COMMENT 'Número que se dice en voz alta: #1, #2… se reinicia cada día',
  idempotency_key          VARCHAR(100) NOT NULL,
  user_id                  BIGINT UNSIGNED NOT NULL COMMENT 'Quién tomó el pedido',
  customer_id              BIGINT UNSIGNED NULL,
  type                     ENUM('pickup','delivery') NOT NULL,
  channel                  ENUM('counter','phone','whatsapp','other') NOT NULL DEFAULT 'counter',
  status                   ENUM('confirmed','preparing','ready','out_for_delivery','completed','cancelled') NOT NULL DEFAULT 'confirmed',
  payment_status           ENUM('unpaid','partial','paid','courtesy') NOT NULL DEFAULT 'unpaid',
  scheduled_for            DATETIME NULL,
  contact_name             VARCHAR(120) NULL,
  contact_phone            VARCHAR(15)  NULL,
  subtotal                 DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount                 DECIMAL(12,2) NOT NULL DEFAULT 0,
  discount_reason          VARCHAR(255) NULL,
  points_discount          DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'Valor de los puntos canjeados',
  delivery_fee             DECIMAL(12,2) NOT NULL DEFAULT 0,
  total                    DECIMAL(12,2) NOT NULL DEFAULT 0,
  paid_total               DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'Suma de pagos vigentes',
  notes                    VARCHAR(500) NULL,
  courtesy_authorized_by   BIGINT UNSIGNED NULL,
  stock_override_by        BIGINT UNSIGNED NULL COMMENT 'Administrador que autorizó vender sin insumo suficiente',
  confirmed_at             DATETIME NOT NULL,
  kitchen_notified_at      DATETIME NULL COMMENT 'Cuándo se avisó a cocina (los programados se avisan después)',
  preparing_at             DATETIME NULL,
  ready_at                 DATETIME NULL,
  completed_at             DATETIME NULL,
  cancelled_at             DATETIME NULL,
  cancelled_by             BIGINT UNSIGNED NULL,
  cancel_reason            VARCHAR(255) NULL,
  created_at               DATETIME NULL,
  updated_at               DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY orders_daily_number_unique (branch_id, business_date, daily_number),
  UNIQUE KEY orders_idempotency_unique (branch_id, idempotency_key),
  KEY orders_board_idx (branch_id, status, scheduled_for),
  KEY orders_customer_idx (customer_id, created_at),
  KEY orders_user_idx (user_id),
  KEY orders_courtesy_idx (courtesy_authorized_by),
  KEY orders_stock_override_idx (stock_override_by),
  KEY orders_cancelled_by_idx (cancelled_by),
  CONSTRAINT orders_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT orders_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT orders_customer_fk FOREIGN KEY (customer_id) REFERENCES customers (id),
  CONSTRAINT orders_courtesy_fk FOREIGN KEY (courtesy_authorized_by) REFERENCES users (id),
  CONSTRAINT orders_stock_override_fk FOREIGN KEY (stock_override_by) REFERENCES users (id),
  CONSTRAINT orders_cancelled_by_fk FOREIGN KEY (cancelled_by) REFERENCES users (id),
  CONSTRAINT orders_money_ck CHECK (subtotal >= 0 AND discount >= 0 AND points_discount >= 0 AND delivery_fee >= 0 AND total >= 0 AND paid_total >= 0),
  CONSTRAINT orders_total_ck CHECK (total = GREATEST(subtotal - discount - points_discount, 0) + delivery_fee),
  CONSTRAINT orders_delivery_fee_ck CHECK (type = 'delivery' OR delivery_fee = 0),
  CONSTRAINT orders_cancel_ck CHECK (status <> 'cancelled' OR (cancelled_at IS NOT NULL AND cancelled_by IS NOT NULL AND cancel_reason IS NOT NULL)),
  CONSTRAINT orders_courtesy_ck CHECK (payment_status <> 'courtesy' OR courtesy_authorized_by IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Datos de entrega (solo pedidos a domicilio). Copia de la dirección al
-- momento del pedido para que no cambie si el cliente edita su dirección.
CREATE TABLE order_deliveries (
  order_id            BIGINT UNSIGNED NOT NULL,
  customer_address_id BIGINT UNSIGNED NULL,
  delivery_zone_id    BIGINT UNSIGNED NULL,
  zone_name           VARCHAR(100) NULL,
  address             VARCHAR(255) NOT NULL,
  `references`        VARCHAR(255) NULL,
  map_url             VARCHAR(500) NULL,
  collect_on_delivery TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = el repartidor cobra al entregar',
  cash_to_bring       DECIMAL(12,2) NULL COMMENT 'Con cuánto va a pagar el cliente, para llevar cambio',
  driver_id           BIGINT UNSIGNED NULL,
  dispatched_at       DATETIME NULL,
  delivered_at        DATETIME NULL,
  PRIMARY KEY (order_id),
  KEY order_deliveries_driver_idx (driver_id, delivered_at),
  KEY order_deliveries_address_idx (customer_address_id),
  KEY order_deliveries_zone_idx (delivery_zone_id),
  CONSTRAINT order_deliveries_order_fk FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
  CONSTRAINT order_deliveries_address_fk FOREIGN KEY (customer_address_id) REFERENCES customer_addresses (id) ON DELETE SET NULL,
  CONSTRAINT order_deliveries_zone_fk FOREIGN KEY (delivery_zone_id) REFERENCES delivery_zones (id) ON DELETE SET NULL,
  CONSTRAINT order_deliveries_driver_fk FOREIGN KEY (driver_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Renglones del pedido. Un paquete es un renglón "combo" y sus piezas son
-- renglones hijos (parent_item_id) con precio 0, para que cocina vea cada pieza
-- y el inventario se descuente por pieza.
CREATE TABLE order_items (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id              BIGINT UNSIGNED NOT NULL,
  parent_item_id        BIGINT UNSIGNED NULL,
  line_type             ENUM('product','combo','combo_part') NOT NULL,
  size_id               BIGINT UNSIGNED NULL,
  combo_id              BIGINT UNSIGNED NULL,
  combo_item_id         BIGINT UNSIGNED NULL,
  name                  VARCHAR(200) NOT NULL COMMENT 'Ej. "Pizza tradicional grande"',
  quantity              SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  unit_price            DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'Precio del tamaño o del paquete',
  half_and_half_price   DECIMAL(12,2) NOT NULL DEFAULT 0,
  extra_flavors_price   DECIMAL(12,2) NOT NULL DEFAULT 0,
  extras_price          DECIMAL(12,2) NOT NULL DEFAULT 0,
  line_total            DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT '(unit_price + recargos) × quantity',
  notes                 VARCHAR(255) NULL,
  sort_order            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at            DATETIME NULL,
  updated_at            DATETIME NULL,
  PRIMARY KEY (id),
  KEY order_items_order_idx (order_id, sort_order),
  KEY order_items_parent_idx (parent_item_id),
  KEY order_items_size_idx (size_id),
  KEY order_items_combo_idx (combo_id),
  KEY order_items_combo_item_idx (combo_item_id),
  CONSTRAINT order_items_order_fk FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
  CONSTRAINT order_items_parent_fk FOREIGN KEY (parent_item_id) REFERENCES order_items (id),
  CONSTRAINT order_items_size_fk FOREIGN KEY (size_id) REFERENCES product_sizes (id),
  CONSTRAINT order_items_combo_fk FOREIGN KEY (combo_id) REFERENCES combos (id),
  CONSTRAINT order_items_combo_item_fk FOREIGN KEY (combo_item_id) REFERENCES combo_items (id),
  CONSTRAINT order_items_qty_ck CHECK (quantity > 0 AND unit_price >= 0 AND half_and_half_price >= 0 AND extra_flavors_price >= 0 AND extras_price >= 0 AND line_total >= 0),
  CONSTRAINT order_items_shape_ck CHECK (
    (line_type = 'product'    AND size_id IS NOT NULL AND combo_id IS NULL     AND parent_item_id IS NULL) OR
    (line_type = 'combo'      AND combo_id IS NOT NULL AND size_id IS NULL     AND parent_item_id IS NULL) OR
    (line_type = 'combo_part' AND size_id IS NOT NULL AND parent_item_id IS NOT NULL AND combo_item_id IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sabores elegidos. fraction = 1 (entera), 0.5 (mitad y mitad).
CREATE TABLE order_item_flavors (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_item_id  BIGINT UNSIGNED NOT NULL,
  flavor_id      BIGINT UNSIGNED NOT NULL,
  name           VARCHAR(80) NOT NULL,
  fraction       DECIMAL(5,4) NOT NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY order_item_flavors_unique (order_item_id, flavor_id),
  KEY order_item_flavors_flavor_idx (flavor_id),
  CONSTRAINT order_item_flavors_item_fk FOREIGN KEY (order_item_id) REFERENCES order_items (id) ON DELETE CASCADE,
  CONSTRAINT order_item_flavors_flavor_fk FOREIGN KEY (flavor_id) REFERENCES flavors (id),
  CONSTRAINT order_item_flavors_fraction_ck CHECK (fraction > 0 AND fraction <= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_item_extras (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_item_id  BIGINT UNSIGNED NOT NULL,
  size_extra_id  BIGINT UNSIGNED NULL,
  name           VARCHAR(80) NOT NULL,
  kind           ENUM('add','remove','note') NOT NULL,
  price          DECIMAL(12,2) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY order_item_extras_item_idx (order_item_id),
  KEY order_item_extras_size_extra_idx (size_extra_id),
  CONSTRAINT order_item_extras_item_fk FOREIGN KEY (order_item_id) REFERENCES order_items (id) ON DELETE CASCADE,
  CONSTRAINT order_item_extras_size_extra_fk FOREIGN KEY (size_extra_id) REFERENCES size_extras (id) ON DELETE SET NULL,
  CONSTRAINT order_item_extras_price_ck CHECK (price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pagos. Un pedido puede tener varios (efectivo + transferencia).
-- Un pago no se borra: se anula con quién y cuándo.
CREATE TABLE order_payments (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id         BIGINT UNSIGNED NOT NULL,
  cash_session_id  BIGINT UNSIGNED NULL COMMENT 'Obligatorio para efectivo',
  user_id          BIGINT UNSIGNED NOT NULL,
  method           ENUM('cash','transfer','courtesy') NOT NULL,
  amount           DECIMAL(12,2) NOT NULL COMMENT 'Lo que se aplica al pedido',
  received_amount  DECIMAL(12,2) NULL COMMENT 'Efectivo entregado por el cliente',
  change_amount    DECIMAL(12,2) NULL,
  reference        VARCHAR(100) NULL COMMENT 'Referencia de transferencia',
  voided_by        BIGINT UNSIGNED NULL,
  voided_at        DATETIME NULL,
  void_reason      VARCHAR(255) NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY order_payments_order_idx (order_id),
  KEY order_payments_session_idx (cash_session_id, method),
  KEY order_payments_user_idx (user_id),
  KEY order_payments_voided_by_idx (voided_by),
  CONSTRAINT order_payments_order_fk FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT order_payments_session_fk FOREIGN KEY (cash_session_id) REFERENCES cash_sessions (id),
  CONSTRAINT order_payments_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT order_payments_voided_by_fk FOREIGN KEY (voided_by) REFERENCES users (id),
  CONSTRAINT order_payments_amount_ck CHECK (amount >= 0 AND (received_amount IS NULL OR received_amount >= amount)),
  CONSTRAINT order_payments_cash_ck CHECK (method <> 'cash' OR cash_session_id IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_status_history (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id     BIGINT UNSIGNED NOT NULL,
  user_id      BIGINT UNSIGNED NULL,
  from_status  VARCHAR(30) NULL,
  to_status    VARCHAR(30) NOT NULL,
  note         VARCHAR(255) NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY order_status_history_order_idx (order_id, created_at),
  KEY order_status_history_user_idx (user_id),
  CONSTRAINT order_status_history_order_fk FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
  CONSTRAINT order_status_history_user_fk FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 12. Puntos de lealtad (libro de movimientos)
-- ---------------------------------------------------------------------

CREATE TABLE loyalty_movements (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  customer_id     BIGINT UNSIGNED NOT NULL,
  order_id        BIGINT UNSIGNED NULL,
  user_id         BIGINT UNSIGNED NULL,
  type            ENUM('earn','redeem','reverse_earn','reverse_redeem','expire','adjust') NOT NULL,
  points          DECIMAL(12,2) NOT NULL COMMENT 'Positivo suma, negativo resta',
  balance_after   DECIMAL(12,2) NOT NULL,
  expires_on      DATE NULL COMMENT 'Solo para type = earn',
  note            VARCHAR(255) NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY loyalty_movements_order_type_unique (order_id, type) COMMENT 'Un pedido gana o canjea puntos una sola vez',
  KEY loyalty_movements_customer_idx (customer_id, created_at),
  KEY loyalty_movements_user_idx (user_id),
  CONSTRAINT loyalty_movements_customer_fk FOREIGN KEY (customer_id) REFERENCES customers (id),
  CONSTRAINT loyalty_movements_order_fk FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT loyalty_movements_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT loyalty_movements_balance_ck CHECK (balance_after >= 0),
  CONSTRAINT loyalty_movements_sign_ck CHECK (
    (type IN ('earn','reverse_redeem') AND points > 0) OR
    (type IN ('redeem','reverse_earn','expire') AND points < 0) OR
    (type = 'adjust' AND points <> 0)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 13. Movimientos de inventario (kárdex)
-- ---------------------------------------------------------------------
-- Toda entrada o salida queda aquí. quantity es positiva (entra) o negativa
-- (sale). Las referencias son columnas con llave foránea real, no polimórficas.

CREATE TABLE inventory_movements (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id            BIGINT UNSIGNED NOT NULL,
  ingredient_id        BIGINT UNSIGNED NOT NULL,
  batch_id             BIGINT UNSIGNED NULL,
  user_id              BIGINT UNSIGNED NULL,
  type                 ENUM('purchase','purchase_cancel','sale','sale_cancel','production_use','production_output',
                            'waste','expired','internal_use','count_correction','initial') NOT NULL,
  quantity             DECIMAL(14,3) NOT NULL,
  stock_after          DECIMAL(14,3) NOT NULL COMMENT 'Existencia total del insumo después del movimiento',
  unit_cost            DECIMAL(14,6) NOT NULL DEFAULT 0,
  order_item_id        BIGINT UNSIGNED NULL,
  purchase_item_id     BIGINT UNSIGNED NULL,
  production_batch_id  BIGINT UNSIGNED NULL,
  note                 VARCHAR(255) NULL,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY inventory_movements_kardex_idx (branch_id, ingredient_id, created_at),
  KEY inventory_movements_type_idx (branch_id, type, created_at),
  KEY inventory_movements_ingredient_idx (ingredient_id),
  KEY inventory_movements_batch_idx (batch_id),
  KEY inventory_movements_user_idx (user_id),
  KEY inventory_movements_order_item_idx (order_item_id),
  KEY inventory_movements_purchase_item_idx (purchase_item_id),
  KEY inventory_movements_production_idx (production_batch_id),
  CONSTRAINT inventory_movements_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT inventory_movements_ingredient_fk FOREIGN KEY (ingredient_id) REFERENCES ingredients (id),
  CONSTRAINT inventory_movements_batch_fk FOREIGN KEY (batch_id) REFERENCES inventory_batches (id),
  CONSTRAINT inventory_movements_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT inventory_movements_order_item_fk FOREIGN KEY (order_item_id) REFERENCES order_items (id),
  CONSTRAINT inventory_movements_purchase_item_fk FOREIGN KEY (purchase_item_id) REFERENCES purchase_items (id),
  CONSTRAINT inventory_movements_production_fk FOREIGN KEY (production_batch_id) REFERENCES production_batches (id),
  CONSTRAINT inventory_movements_qty_ck CHECK (quantity <> 0),
  CONSTRAINT inventory_movements_ref_ck CHECK (
    (type IN ('sale','sale_cancel')                     AND order_item_id IS NOT NULL) OR
    (type IN ('purchase','purchase_cancel')             AND purchase_item_id IS NOT NULL) OR
    (type IN ('production_use','production_output')     AND production_batch_id IS NOT NULL) OR
    (type IN ('waste','expired','internal_use','count_correction','initial') AND user_id IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Alertas abiertas de inventario: evitan mandar el mismo aviso push una y otra vez.
CREATE TABLE stock_alerts (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id      BIGINT UNSIGNED NOT NULL,
  ingredient_id  BIGINT UNSIGNED NOT NULL,
  batch_id       BIGINT UNSIGNED NULL,
  type           ENUM('low','out','expiring','expired') NOT NULL,
  open_marker    TINYINT(1) AS (IF(resolved_at IS NULL, 1, NULL)) PERSISTENT,
  batch_key      BIGINT UNSIGNED AS (IFNULL(batch_id, 0)) PERSISTENT,
  opened_at      DATETIME NOT NULL,
  notified_at    DATETIME NULL,
  resolved_at    DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY stock_alerts_one_open (branch_id, ingredient_id, batch_key, type, open_marker),
  KEY stock_alerts_ingredient_idx (ingredient_id),
  KEY stock_alerts_batch_idx (batch_id),
  CONSTRAINT stock_alerts_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT stock_alerts_ingredient_fk FOREIGN KEY (ingredient_id) REFERENCES ingredients (id),
  CONSTRAINT stock_alerts_batch_fk FOREIGN KEY (batch_id) REFERENCES inventory_batches (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 14. Auditoría
-- ---------------------------------------------------------------------

CREATE TABLE audit_logs (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  branch_id    BIGINT UNSIGNED NULL,
  user_id      BIGINT UNSIGNED NULL,
  action       VARCHAR(60)  NOT NULL COMMENT 'Ej. product.price_changed, order.cancelled',
  entity_type  VARCHAR(60)  NOT NULL,
  entity_id    BIGINT UNSIGNED NULL,
  old_values   JSON NULL,
  new_values   JSON NULL,
  ip           VARCHAR(45)  NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY audit_logs_entity_idx (entity_type, entity_id),
  KEY audit_logs_branch_date_idx (branch_id, created_at),
  KEY audit_logs_user_idx (user_id),
  CONSTRAINT audit_logs_branch_fk FOREIGN KEY (branch_id) REFERENCES branches (id),
  CONSTRAINT audit_logs_user_fk FOREIGN KEY (user_id) REFERENCES users (id),
  CONSTRAINT audit_logs_json_ck CHECK ((old_values IS NULL OR JSON_VALID(old_values)) AND (new_values IS NULL OR JSON_VALID(new_values)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 15. Tablas que necesita Laravel
-- ---------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS migrations (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  migration  VARCHAR(255) NOT NULL,
  batch      INT NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE personal_access_tokens (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tokenable_type  VARCHAR(255) NOT NULL,
  tokenable_id    BIGINT UNSIGNED NOT NULL,
  name            TEXT NOT NULL,
  token           VARCHAR(64) NOT NULL,
  abilities       TEXT NULL,
  last_used_at    TIMESTAMP NULL,
  expires_at      TIMESTAMP NULL,
  created_at      TIMESTAMP NULL,
  updated_at      TIMESTAMP NULL,
  PRIMARY KEY (id),
  UNIQUE KEY personal_access_tokens_token_unique (token),
  KEY personal_access_tokens_tokenable_index (tokenable_type, tokenable_id),
  KEY personal_access_tokens_expires_at_index (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sessions (
  id             VARCHAR(255) NOT NULL,
  user_id        BIGINT UNSIGNED NULL,
  ip_address     VARCHAR(45) NULL,
  user_agent     TEXT NULL,
  payload        LONGTEXT NOT NULL,
  last_activity  INT NOT NULL,
  PRIMARY KEY (id),
  KEY sessions_user_id_index (user_id),
  KEY sessions_last_activity_index (last_activity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cache (
  `key`       VARCHAR(255) NOT NULL,
  value       MEDIUMTEXT NOT NULL,
  expiration  INT NOT NULL,
  PRIMARY KEY (`key`),
  KEY cache_expiration_index (expiration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cache_locks (
  `key`       VARCHAR(255) NOT NULL,
  owner       VARCHAR(255) NOT NULL,
  expiration  INT NOT NULL,
  PRIMARY KEY (`key`),
  KEY cache_locks_expiration_index (expiration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE jobs (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  queue         VARCHAR(255) NOT NULL,
  payload       LONGTEXT NOT NULL,
  attempts      TINYINT UNSIGNED NOT NULL,
  reserved_at   INT UNSIGNED NULL,
  available_at  INT UNSIGNED NOT NULL,
  created_at    INT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  KEY jobs_queue_index (queue)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE job_batches (
  id              VARCHAR(255) NOT NULL,
  name            VARCHAR(255) NOT NULL,
  total_jobs      INT NOT NULL,
  pending_jobs    INT NOT NULL,
  failed_jobs     INT NOT NULL,
  failed_job_ids  LONGTEXT NOT NULL,
  options         MEDIUMTEXT NULL,
  cancelled_at    INT NULL,
  created_at      INT NOT NULL,
  finished_at     INT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE failed_jobs (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  uuid        VARCHAR(255) NOT NULL,
  connection  TEXT NOT NULL,
  queue       TEXT NOT NULL,
  payload     LONGTEXT NOT NULL,
  exception   LONGTEXT NOT NULL,
  failed_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY failed_jobs_uuid_unique (uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
