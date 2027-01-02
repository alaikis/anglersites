-- 060: 订单收件地址补结构化省/州 + 国家（跨境/多市场配送）
ALTER TABLE shop_orders ADD COLUMN ship_province TEXT NOT NULL DEFAULT '';
ALTER TABLE shop_orders ADD COLUMN ship_country  TEXT NOT NULL DEFAULT '';
