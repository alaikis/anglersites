-- 24_template_layout.sql：模板页面 layout 预设（分栏骨架）
-- 模板层加 layout 列（default/hero-split/feature-grid/cta-band），条目 data.layout 可覆盖单页。
-- 只管结构（分栏），观感仍由 token 定；无 layout 键的条目走 default（纵向堆叠，兼容零回归）。
--
-- 幂等：ALTER ADD COLUMN（迁移器护栏跳过重复列）。

ALTER TABLE templates ADD COLUMN layout TEXT DEFAULT 'default';
