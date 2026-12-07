# WP Domain Mapping v3.0

WordPress 多站点子站自定义域名映射与站群 URL 治理组件，隶属 [WPMultisite.com](https://wpmultisite.com/) 产品线。

## v3.0 核心特性

1. **向下兼容 `sunrise.php` 与既有映射表**：无缝兼容存量多站点 `domain_mapping` 数据表与 `wp-content/sunrise.php` 引导协议。
2. **Public / Admin 双主机路由策略**：支持在网络级或单子站配置专属后台域名 `admin_host`，前台访客流量走 `public_host`，未备案公开域访问后台或登录页自动安全跳转至 `admin_host`。
3. **批量域名后缀与协议改写（带快照回滚）**：吸收多站点批量 URL 改写服务，强制默认 `dry_run: true` 输出逐站前后对照与冲突检测，执行写入前自动保存可还原快照。
4. **可注入预检服务**：支持域名 RFC 语法校验（拦截 IP 与内网保留域）、网内冲突检测、`sunrise.php` 加载状态检测，以及可注入 stub 的 DNS A/CNAME 与 HTTPS 探测。
5. **5 只双通 `wpmu/*` 域名 Abilities**：原生对接 WordPress 6.9+ Core Abilities API 与 WPBee Connect v0.4（`wpbee_connect_external_tools`），强制 `manage_network_options` 鉴权与 `WPBEE_Connect_Confirm` 两阶段确认门：
   - `wpmu/list-domains`
   - `wpmu/check-domain`
   - `wpmu/bind-domain`
   - `wpmu/unbind-domain`
   - `wpmu/batch-rewrite-urls`
