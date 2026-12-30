-- 046: 商城税费（订单税额快照）
-- 税率/含税开关存 shop_settings（tax_enabled / tax_rate / tax_inclusive）；下单时把税额写入订单。
-- 幂等：Migrator::guardAlterColumns 对重复加列自动跳过。
ALTER TABLE shop_orders ADD COLUMN tax_cents INTEGER NOT NULL DEFAULT 0;
