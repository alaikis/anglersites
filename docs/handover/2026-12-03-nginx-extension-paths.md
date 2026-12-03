---
AIGC:
    Label: "1"
    ContentProducer: 001191440300708461136T1XGW3
    ProduceID: ccdb5f1afb85a6c9dc58ee10b06ac953_d9940d76eed811f1a20652540072b1e8
    ReservedCode1: FcDJr0Siq9gFRKctkvT3ldBzdc+yO3iv++V7x4QjDMwxT77WtLs4D02DnGZ+mVqDP33kZrZrSrgbX/IrB61YalVKiSVOMX1J/wUx759CNItsJiht6vj5c/TtjGw4QnHGGS4Pa6qhJYkBdjeF0CPrH3UIAcrAeGEYYNVFGWINc+E6ciICz/D71a/XJxI=
    ContentPropagator: 001191440300708461136T1XGW3
    PropagateID: ccdb5f1afb85a6c9dc58ee10b06ac953_d9940d76eed811f1a20652540072b1e8
    ReservedCode2: FcDJr0Siq9gFRKctkvT3ldBzdc+yO3iv++V7x4QjDMwxT77WtLs4D02DnGZ+mVqDP33kZrZrSrgbX/IrB61YalVKiSVOMX1J/wUx759CNItsJiht6vj5c/TtjGw4QnHGGS4Pa6qhJYkBdjeF0CPrH3UIAcrAeGEYYNVFGWINc+E6ciICz/D71a/XJxI=
---

# 2026-12-03 顶层路径 404 真因与 nginx 放行方案（extension 片段）

## 症状
上线后 `/healthz` `/login` `/admin` 正常，但 `/mcp` `/skills.md` `/docs` `/sitemap.xml` 一直 404。
响应头无应用自带的安全头，返回体是 Tengine 默认 404 页，说明请求根本没进 PHP。

## 真因（实测确认，别再猜）
1. `sites.elstella.net.conf` 的 443 server 里兜底规则是
   `location / { try_files $uri $uri/ /index.php?$args; }`。
2. 站点根 `/www/wwwroot/sites.elstella.net/` 下**没有 index.php**（应用在 `app/public`），
   根目录只有一个 `index.html.bak` 备份。
3. 于是任何未命中白名单正则
   `^/(login|register|logout|onboarding|admin|api|healthz)(/|$)` 的顶层路径，
   `try_files` 全部落到不存在的 `/index.php`，由 nginx 直接吐 404。
4. 上一版 `deploy/nginx-paths.conf` 想用 `try_files` 补丁解决，方向本身就错：
   它写的是 `location = /mcp { try_files $uri /index.php?$query_string; }`，
   最终还是回到同一个不存在的根 index.php。

## 上一版为什么连补丁都没装上
`remote-post-deploy.sh` 用 awk 找「第一个以 `}` 开头的行」当插入点，结果补丁被塞进了
`location ~ .*\.(js|css)?$ { ... }` 内部。location 嵌套在 regex location 里，既不生效，
配置里还留了一段含中文注释的垃圾块。本次已由脚本自动清理（`GENERATED-BY-ANGLERSITES` 标记）。

## 正确修法
把片段装到面板的 extension 目录，vhost 里本来就有 `include .../extension/<DOMAIN>/*.conf`：

```
/www/server/panel/vhost/nginx/extension/sites.elstella.net/anglersites-paths.conf
```

片段内每条路径都**显式 fastcgi_pass 到应用入口**（不能只写 try_files）：

```nginx
location = /mcp {
    include fastcgi.conf;
    fastcgi_pass unix:/tmp/php-cgi-85.sock;
    fastcgi_param SCRIPT_FILENAME /www/wwwroot/sites.elstella.net/app/public/index.php;
    fastcgi_param SCRIPT_NAME /index.php;
    fastcgi_param DOCUMENT_ROOT /www/wwwroot/sites.elstella.net/app/public;
}
```

放行范围：`/mcp`、`/skills.md`、`/docs`、`/sitemap.xml`（`/` 与白名单路径原有规则已覆盖）。

## 脚本与文件改动
- `deploy/nginx-paths.conf`：重写为 extension 片段模板，占位符 `__PHP_SOCK__`、`__DOC_ROOT__`。
- `deploy/remote-post-deploy.sh`：
  - 删掉「往 vhost 里插 location」的旧逻辑，改为清理旧标记块 + 安装 extension 片段；
  - PHP socket 不再用 `ls /tmp/php-cgi-*.sock | head -1`（本机同时有 81 与 85，会跑错版本），
    改为从 vhost 的 `enable-php-XX.conf` 反推版本号，缺 socket 才回退；
  - `nginx -t` 不通过则删片段并 reload 回滚。

## 复验结果（2026-12-03 12:3x）
源站 127.0.0.1（Host 头）与公网 `https://sites.elstella.net` 双向验证：

| 路径 | 源站 | 公网 |
| --- | --- | --- |
| `/healthz` | 200 | 200 |
| `/mcp` | 200 | 200 |
| `/skills.md` | 200 | 200 |
| `/docs` | 200 | 200 |
| `/sitemap.xml` | 200 | — |
| `/` `/login` `/register` | 200 | 200 |
| `/admin/s/rakreel/entries` | — | 303（未登录跳登录，路由存在） |

`/skills.md` 返回的是 anglersites 的 skill 描述（version 1.1.0）；
`POST /mcp` 的 `initialize` 返回 `serverInfo.name=anglersites`，JSON-RPC 正常。

## 回滚
```bash
rm -f /www/server/panel/vhost/nginx/extension/sites.elstella.net/anglersites-paths.conf
/www/server/nginx/sbin/nginx -t && /www/server/nginx/sbin/nginx -s reload
```

## 顺带确认
线上 `app/views/pages/entries.php`（md5 `03f5d882…`）与本地仓库一份不差，
`app/Controllers/Admin.php` 已调用 `Souls::listOf()` 注入 `souls`，
entries 页的「灵魂 · 分身条件组」「分身 · 条目级变体」「影分身池 · 跨条目粘性分身」三块入口都在代码里。
`/admin/s/rakreel/entries` 匿名访问 303 属预期（需登录）。
*（内容由AI生成，仅供参考）*
