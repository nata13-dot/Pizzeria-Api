-- =====================================================================
-- Pizzería v1 → v2 · Eliminar TODAS las tablas del sistema actual (v1)
--
-- ESTO BORRA TODA LA INFORMACIÓN DE v1 Y NO SE PUEDE DESHACER.
-- Antes ejecuta 01_respaldo_v1.sh y comprueba que el respaldo se creó.
-- Ejecútalo solo el día del cambio a v2 (la app v1 deja de funcionar).
--
-- La lista es explícita (no borra "todo lo que haya" en la base), por si
-- la misma base tiene tablas de otro sistema.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Pedidos y ventas
DROP TABLE IF EXISTS order_item_components, order_item_flavors, order_item_ingredients,
  order_item_modifiers, order_items, order_payments, order_delivery_details,
  order_status_histories, order_documents, stock_reservations, orders;

-- Clientes y puntos
DROP TABLE IF EXISTS loyalty_redemptions, loyalty_transactions, loyalty_rules,
  customer_addresses, customers;

-- Catálogo y recetas
DROP TABLE IF EXISTS combo_allowed_options, combo_items, combos, product_modifier_rules,
  modifier_recipe_items, modifiers, recipe_items, recipes, product_flavors,
  product_variants, product_configuration_operations, products, product_categories;

-- Producción
DROP TABLE IF EXISTS production_batch_outputs, production_batches,
  production_recipe_items, production_recipes;

-- Inventario y compras
DROP TABLE IF EXISTS alerts, inventory_adjustments, inventory_movements, inventory_batches,
  purchase_items, purchases, suppliers, ingredient_presentations, ingredients,
  ingredient_types, units;

-- Caja, reportes y administración
DROP TABLE IF EXISTS cash_movements, cash_days, daily_reports, report_snapshots,
  audit_logs, settings, business_profiles;

-- Usuarios, permisos y notificaciones
DROP TABLE IF EXISTS notifications, user_devices, permission_role, permissions,
  personal_access_tokens, password_reset_tokens, sessions, users, roles, branches;

-- Tablas internas de Laravel
DROP TABLE IF EXISTS cache, cache_locks, jobs, job_batches, failed_jobs, migrations;

SET FOREIGN_KEY_CHECKS = 1;

-- Debe devolver 0 filas de v1. Si aparece alguna, avísame antes de seguir.
SELECT table_name AS tabla_que_sigue_existiendo
FROM information_schema.tables
WHERE table_schema = DATABASE();
