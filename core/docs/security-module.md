# 模块 0 · Security（安全中间件套件）

> 文档版本：`1.0.0` · 最后更新：`2026-10-05`

## 状态

| 部分 | 状态 |
|---|---|
| 配置中心 `config/security.php` | ✅ |
| `SecurityService`（检测核心） | ✅ |
| `IpMatcher`（IP / CIDR 匹配） | ✅ |
| 五个中间件 | ✅ **已注册别名，默认不挂任何路由** |
| 自动化测试 | ⛔ **未写**（本轮只做了手工实测，见下"已验证"） |

## 这个模块是什么

**纯 PHP 的请求侧安全防护** —— 不依赖前端，不改任何页面，也不新建数据表。
它存在的意义是给"接口被扫、被注入、被爆破"这类**与业务无关**的攻击上一道统一的闸。

⚠️ **它默认不生效**：五个中间件都只在 `bootstrap/app.php` 注册了别名，
**没有挂到任何路由上**。启用要按下面的清单逐条评估 —— 尤其 `security.input`。

## 五个中间件

| 别名 | 类 | 干什么 | 建议挂在哪 |
|---|---|---|---|
| `security.headers` | `SecurityHeaders` | 加安全响应头 | **全局**（最安全，不改请求行为） |
| `security.body` | `EnforceBodySizeLimit` | 请求体上限 | 写接口；**绝不挂上传路由** |
| `security.input` | `BlockSuspiciousInput` | 扫可疑参数名/值 | 写接口；**启用前先只开日志** |
| `security.ua` | `BlockMaliciousUserAgent` | 拦扫描器 UA | 写接口（读接口没必要） |
| `security.bruteforce` | `DetectBruteforce` | 登录失败锁定 | **登录接口**；挂上后必须配套记失败 |

## ⚠️ 启用前的五条硬提醒

### 1. `security.input` 会误伤 —— 先观察再拦

它会对**正常请求做正则匹配**。已知会误伤的：

- **技术文章正文**里天然带 `<script>` 字样（代码示例）→ **正文类字段名默认豁免**
  （`config/security.input.allow_fields`）
- **搜索关键词**可能含引号或连字符（"C++ 的 `--` 参数"）→ 需要时把 `keyword` 加进豁免

⚠️ **`keyword` / `search` / `q` 我刻意没有默认豁免** ——
搜索框是最常被注入的地方，默认豁免等于给注入开一个标准入口。
但如果你发现搜索被拦了，**正确做法是把字段名加进 `allow_fields`，
而不是把整个中间件关掉** —— 关掉等于全站不设防。

**推荐启用顺序**：
```
① 先只把 security.response.log 打开、input.enabled = false，挂上去跑一段时间
② 观察日志里有没有正常请求被日志记录（日志只记命中，不记放行）
③ 确认干净 → 再把 input.enabled = true
```

### 2. `security.body` **不要挂在上传路由上**

附件上传走 `config/upload.php` 的 20MB 上限，而这条是 2MB ——
挂上去会把所有上传挡掉，而报错是"请求被安全策略拒绝"，排查时很难想到是这里。

### 3. `security.bruteforce` 挂上后**必须**配套记失败

**只挂中间件而不在登录控制器里调 `SecurityService::recordLoginFailure()`，
它永远不会锁** —— 因为中间件在 `$next` 之前拿不到"密码对不对"的答案。
这是本模块最容易出现的"挂上了却完全不生效"，所以单独列一条。

```php
// 登录控制器里
try {
    // 验密码…
} catch (ApiException $e) {
    $security->recordLoginFailure($request, 'admin', $request->input('username'));
    throw $e;
}
// 成功路径**一定要清**，否则偶尔打错几次密码会一直累积到被锁
$security->clearLoginFailures($request, 'admin', $request->input('username'));
```

### 4. 别在登录接口上挂 IP 白名单

那等于把"账号密码"换成"IP"当凭证；运营手机切网、家里重拨都会变 IP，第二天就进不去了。

### 5. HSTS 默认关闭是**有意的**

它一旦被浏览器记住，在过期之前该域名的 **HTTP 会被硬拒** ——
在本地/内网打开会让"http://192.168.x.x"直接打不开，连排查入口都没了。
只有确知全站已上 HTTPS 时才开。

## 设计要点（为什么这么做）

### 阈值全在 `config/security.php`

中间件里**不出现任何魔数**。安全阈值是要按线上情况反复调的，
散在五个文件里必然漏掉一处 —— 而"一半生效"的防护比没有更危险。

### 命中原因**只进日志，不回给请求方**

对外一律"请求被安全策略拒绝"。把规则名字回给攻击者等于给他一份绕过指南
（"原来只拦 union select，那我换大小写"）。

### IP 默认**不信** `X-Forwarded-For`

```php
// 默认（正确的）
$ip = $request->ip();                   // 真实来源
// 只有确知在可信代理后面才读伪造头
```

直接读 `X-Forwarded-For` 的话，**任何人加一个这个头就能伪装成白名单里的 IP** ——
整套 IP 防护原地失效，而且从代码上看不出来。
（已实测：伪造 `XFF=10.0.0.1` 时取到的仍是真实 `REMOTE_ADDR`。）

### 锁的粒度是"账号 **+** IP"

只看账号 → 攻击者用错密码就能把**别人的账号**锁死（拒绝服务）；
只看 IP → 换个 IP 继续。

### 跨协议 IP 不互相匹配

`::ffff:203.0.113.7` **不会**匹配 `203.0.113.7`。混着比会让人以为
"配一个网段就全包住了"，实际漏了一半。

## 已验证（手工实测，非自动化）

```
① 安全头四个都发出；HSTS 与 CSP 均未发出（符合设计）
② 可疑输入：SQL 注入 / 联合查询 / 路径穿越 / XSS(script) / XSS(事件属性) 全被拦
   而"正文里带 script 字样"被放行 ← 关键的正向用例
③ 恶意 UA：sqlmap 拦；正常浏览器与 curl 放行
④ 伪造 X-Forwarded-For 骗不到（取到真实 REMOTE_ADDR）
⑤ 超大请求 413（不是 500）
⑥ 爆破 key 稳定、换 IP 与换场景都不同、不含明文账号
⑦ IpMatcher 20 个边界用例通过（含 /28 非整字节掩码、/31、/0、IPv6、畸形输入不抛异常）
   并与 PHP 原生 ip2long 算法交叉验证一致
```

## 待办

- ⛔ **写自动化测试**（本轮只做了手工实测）—— 尤其是 `IpMatcher` 的边界，
  那些用例值得固化成 `Unit` 测试（现在换个手就会退化）
- ⛔ 逐条评估并启用（按上面的清单）
- ⛔ 命中记录落审计表（等审计模块 05 落地后接 `SecurityService::logBlock()`）
- ⛔ 验证码 / 人机校验（防自动化的更根本手段，本模块不含）

## 与其它模块的边界

| 事项 | 归谁 |
|---|---|
| 能不能做某个操作（权限） | 模块 01 Rbac 的 `EnsurePermission`（**不是本模块**） |
| HTML 消毒 / XSS 过滤 | 模块 0 Support 的 `Html`（**不是本模块**） |
| 限流（按次数） | Laravel `throttle:` + `AppServiceProvider`（与本模块**互补**） |
| 令牌有效性 | Sanctum |
| 附件大小上限 | `config/upload.php`（本模块的 `security.body` 与之**冲突，见提醒 2**） |
