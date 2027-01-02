-- 线上支付网关（S9 续）：退款记录补网关退款 id
ALTER TABLE shop_order_refunds ADD COLUMN gateway_ref TEXT NOT NULL DEFAULT '';
