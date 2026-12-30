-- 049: 优惠券扩展（适用范围 / 每客户限次 / 自动折扣 / 免邮券）
-- applies_to: all | product | category；applies_ids: JSON 数组（商品 id 或分类 id）。
-- auto=1：自动折扣（无需券码，结算时自动匹配最优）；code 仍唯一（自动折扣用 AUTO- 前缀内部码）。
ALTER TABLE shop_coupons ADD COLUMN applies_to TEXT NOT NULL DEFAULT 'all';
ALTER TABLE shop_coupons ADD COLUMN applies_ids TEXT NOT NULL DEFAULT '[]';
ALTER TABLE shop_coupons ADD COLUMN per_customer_limit INTEGER NOT NULL DEFAULT 0;
ALTER TABLE shop_coupons ADD COLUMN auto INTEGER NOT NULL DEFAULT 0;
