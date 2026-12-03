-- 013 模板源文本（template-tags）
-- 原 templates 只能存 token（颜色/字号）+ css，改不了内容结构。
-- 这里补两列：body 存模板源（带 [[tag:ref]] 标签的 HTML 片段），format 预留格式（目前只用 html）。
-- 编号说明：设计文档写的是 012_template_body.sql，但 012 已被 soul-unify（variant 目标索引）占用，顺延为 013。
ALTER TABLE templates ADD COLUMN body TEXT NOT NULL DEFAULT '';
ALTER TABLE templates ADD COLUMN format TEXT NOT NULL DEFAULT 'html';
