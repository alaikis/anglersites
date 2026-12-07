# block-editor-design delta spec

## REMOVED Requirements

### Requirement: 沉浸式编辑画布
**Reason**: 重构后块编辑器不再进入沉浸模式；后台侧栏/顶栏保持显示，页面通过统一 `page-head` 与整页预览浮层提供编辑体验，避免与后台外壳冲突。

**Migration**: 无需数据迁移。移除 `blk-immersive` 注入、`.blk-site-head`、`.blk-site-foot` 及相关样式；需要整页查看时使用「整页预览」浮层（`#blk-fp`）。
