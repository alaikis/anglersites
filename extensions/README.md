# extensions/ —— 第三方扩展

每个扩展一个目录：`extensions/<vendor>/<name>/`，至少包含 `plugin.json` 和入口文件。

自带示例：`example/hello`（默认停用，演示前台 HTML / 后台导航 / 访问日志 / MCP 四个扩展点）。

```bash
php bin/plugin.php list
php bin/plugin.php enable example/hello
php bin/plugin.php disable example/hello
```

接入方式、扩展点清单、边界与安全说明见 `docs/conventions/project-layout.md`。

扩展是受信任的 PHP 代码，没有沙箱：只安装自己能审阅的扩展。
