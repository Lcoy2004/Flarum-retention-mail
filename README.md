# Retention Mail / 留存邮件

Two automated mailings for [Flarum](https://flarum.org) 2.x: a **win-back
email** for users who have drifted away, and a **weekly forum digest** for
subscribers — both with admin-editable templates, per-campaign suppression
and one shared, quota-aware sender.

一个面向 [Flarum](https://flarum.org) 2.x 的邮件自动化扩展：向超过阈值天数未登录的用户发送**召回邮件**，向订阅用户发送**每周论坛周报**。邮件模板、时间阈值与发送速率全部可在后台自定义，两类邮件共享同一套限流配额。

[English](#english) · [中文](#中文)

---

# English

- **Package:** `lcoy/retention-mail`
- **Extension ID:** `lcoy-retention-mail`
- **Namespace:** `Lcoy\RetentionMail`
- **Author:** lcoy

## What it does

### Win-back emails

On Flarum's scheduler, a 5-minute slot runs a sweep (and exits immediately
when nothing is due): users whose `last_seen_at` is older than
**Inactive threshold (days)** — or who never logged in and registered that
long ago — receive a "we miss you" mail.

- Recipients must have confirmed their email, be older than **Minimum account
  age**, not belong to an **Excluded groups** entry, and not have opted out.
- One reminder per user per full threshold period (`last_inactive_reminder_at`
  in the companion table decides re-eligibility).
- Changing the threshold in the admin panel applies to the very next run.

### Weekly digest

Every week on **Send day** at **Send hour**, subscribed users receive one mail
summarising the forum:

- **Followed discussions** (the ones the recipient subscribes to, bumped this
  week), **Active discussions**, **Your week in numbers** (likes received and
  new followers) and **Community stats** — each block can be switched on or off
  via **Digest sections**.
- Content is always anchored on the week's send point; the community-wide
  blocks are scoped to what a *guest* may see, while the per-recipient blocks
  are scoped to what that recipient may see, so hidden or permission-restricted
  discussions never leak into anyone's list.
- **Subscribe users by default** decides the state for users who never made a
  choice; every user has a switch in their account settings (notifications
  section). Sending re-checks each subscription right before the mail goes
  out, so a mid-batch opt-out is honoured mid-run, and a user who switched
  every email checkbox off in Flarum's notification grid is skipped too.
- Dispatch uses Flarum's built-in scheduler: one targeted, 5-minute slot per
  campaign (registered in `extend.php` via `Extend\Console::schedule`, each
  guarded by `withoutOverlapping()`). The weekly cut point the digest is
  anchored on is recomputed from the settings on every run, so changing
  day/hour applies immediately — no cron changes, and a missed or
  quota-cut run catches up on the next slot within the same week, always
  with the same week's content.

### Sending engine (both campaigns)

- **One shared quota**: rolling 60-second / hour / day windows, counted from
  the `lcoy_retention_mail_send_log` table, `0 = unlimited` (the daily cap
  defaults to 500). Two campaigns firing in the same minute share the limits
  instead of stacking.
- **Matched pacing, no bursts per trigger**: the per-mail interval is the
  largest of `Pause between batches ÷ Batch size`, `60 ÷ max_per_minute`,
  `3600 ÷ max_per_hour` and `86400 ÷ max_per_day`. A daily cap therefore
  spreads the whole day's quota evenly across the day (500/day ≈ one mail
  every 2.88 min) instead of spending it in one triggered pass, so provider
  daily limits are never hit by a burst. Jitter is ±15% around the target and
  never drops below the hard safety interval. The last successful send time
  is honoured across runs, and a pass stops gracefully after a 540-second
  budget (inside the 900-second job timeout and 600-second lock TTL); leftover
  recipients continue on the next scheduled slot.
- **Serialised queue with per-campaign dedupe**: each campaign has a short-lived
  queue marker; while a pass is queued or running, the next 5-minute slot skips
  enqueueing a duplicate instead of building a backlog of ready jobs. A global
  executor lock also keeps only one pass active even with multiple workers, so
  the two campaigns never send in parallel. Combined with the cross-run
  interval check, two queued jobs cannot fire back-to-back mails.
- Every delivered mail writes its log row and dedup timestamp in one
  transaction the moment it is sent. Transient failures are retried with
  exponential backoff (1 s, 2 s); permanent recipient failures (unknown
  mailbox, 550-class rejects) fail once without retrying. Five consecutive
  failures abort the pass instead of burning through the whole list.
- **SMTP lock protection**: account-level failures — authentication errors or
  a locked mailbox (535/530, "login failed", "账号已被锁定"…), provider rate
  limits or behaviour-spam blocks (450/454/554 "too many", "too frequently
  sending", "Reject by behaviour spam", "频繁"), content-audit rejections
  ("554 Reject by content spam", "DT:SPM"…) and an invalid dedicated-SMTP
  setup — stop the pass immediately and set a persisted global cooldown
  (2 h for auth, 4 h for rate limits / behaviour-spam blocks, 1 h for content
  rejections, 30 min for repeated delivery failures, 1 h for invalid SMTP
  config; doubled on every consecutive trip, capped at 24 h). During the
  cooldown no slot enqueues or sends anything, so a temporary provider lock
  gets time to clear instead of being extended by retries; the first
  successful send after expiry resets the escalation. The status panel shows
  the configured local minute/hour/day limits and marks the local window as
  paused while the guard is active. Generic 450/451 greylisting and temporary
  rejections stay transient and are retried; only explicit
  rate-limit/content/config signals trip the guard.
  After fixing credentials/templates/unlocking the mailbox, run
  `php flarum retention-mail:process --reset-cooldown` to resume at once.
- **Dedicated SMTP (optional)**: switch on `Use dedicated SMTP` to give
  retention mail its own SMTP account (host, port, tls/ssl/none, username,
  password, From address/name, certificate verification) built as a separate
  Symfony transport + Flarum mailer. Flarum's core `mailer` singleton is never
  touched, so verification/password-reset mail keeps using the site's own
  mailbox. If enabled but incomplete/invalid, sending fails fast with a clear
  config cooldown instead of silently falling back to Flarum's mailbox. Host,
  port, address and From headers are validated; TLS peer verification is on by
  default and the socket has a 15-second timeout. With the switch off, mail
  goes through Flarum's mailer (SMTP/mailgun/postmark/log…), honouring the
  site's mail format setting.

### Unsubscribe

Every mail carries a signed (`HMAC`) unsubscribe link — clicking it opens a
confirmation page first, so scanners and prefetchers can never unsubscribe
anyone. Mail headers include `List-Unsubscribe` and
`List-Unsubscribe-Post: List-Unsubscribe=One-Click` (RFC 8058), so supporting
clients can unsubscribe with one click; that POST endpoint authenticates by
the link's signature. Each mailing is suppressed independently: unsubscribing
from the digest disables it (re-enable from the account settings switch),
while unsubscribing from win-back marks the user opted out of reminders.

### Admin reports

The extension page opens with a live **Runtime status** panel: an overall
badge (normal, cooling down, stopped, or rate limited), each campaign's
on/off switch and whether recipients are currently due, plus the SMTP
protection state (reason, automatic recovery time, consecutive trips) and the
remaining sending quota, with a refresh button. The same panel has a
**Send test email** button: pick win-back or digest, and the real template is
rendered and sent only to the current admin email through the configured
extension mailer. Test mail does not consume quotas or write send history, and
a successful test clears any active send cooldown.

Below the settings it ends with two more live panels:

- **Sending history** — every attempt from the send log, newest first,
  filterable by campaign and status, paginated. Any row can cancel that
  recipient's mailing straight from the list.
- **Upcoming recipients** — who the next run would mail, read from the same
  eligibility query the sender uses (an actual set, not an estimate), paged
  per campaign, plus the list of already-cancelled recipients where each one
  can be restored.

Cancelling writes the same subscription flags the user's own unsubscribe link
and account switch use, so it takes effect on the next run — no cache clearing,
no second source of truth. The two mailings are cancelled independently:
stopping win-back leaves the digest on, and vice versa.

## Requirements

- Flarum 2.1+, PHP 8.4+
- A working mail driver configured in Flarum's admin, and/or the extension's
  own dedicated SMTP account on the settings page
- The standard Flarum cron: `php flarum schedule:run` every minute, and a
  queue worker (`php flarum queue:work`) if the queue driver is not `sync`

> **务必确认 cron 已配置**：扩展依赖 `php flarum schedule:run` 每分钟执行。
> 请检查 crontab：`* * * * * cd /path/to/flarum && php flarum schedule:run >> /dev/null 2>&1`

## Installation

```bash
composer require lcoy/retention-mail
php flarum migrate
php flarum cache:clear
```

Enable it in the admin panel and configure the settings on its extension
page. Nothing else to set up: both campaigns are registered inside Flarum's
own scheduler via `Extend\Console::schedule()`, so `php flarum schedule:list`
shows the two 5-minute slots next to every other extension's — no separate cron
entry, no daemon, no manual trigger. As long as the standard
`php flarum schedule:run` runs every minute, sending is fully automatic.

## Placeholders

Template slots (subject/body/intro/footer) support:

| Placeholder | Value |
|---|---|
| `{username}` | the recipient's display name |
| `{forum_title}` | forum title |
| `{forum_url}` | forum base URL |
| `{login_url}` | login page URL |
| `{unsubscribe_url}` | the recipient's signed unsubscribe link (body slots) |
| `{theme_color}` | the forum's theme primary colour (for links and accents) |
| `{theme_color_contrast}` | that colour darkened until white text on it reaches 4.5:1 — use it as a solid button background |

Values are escaped for HTML; subjects receive them as plain text. Empty
template fields fall back to the built-in translated defaults — each locale
gets its own default mail, so a Chinese forum starts with Chinese mail without
touching anything.

## Data model

- `lcoy_retention_mail_subscriptions` — one row per user, created only when
  needed: `digest_enabled` (NULL = follow the default), `inactive_reminder_opted_out`,
  `unsubscribed_at` (audit timestamp of the last link unsubscribe),
  `last_digest_sent_at`, `last_inactive_reminder_at`.
- `lcoy_retention_mail_send_log` — one row per attempt: campaign, email,
  status, error, timestamp. Used for rate-limit accounting, dedup, retries
  and auditing.
- Uninstall drops both tables. The `users` table is never touched.

## Behaviour guarantees

1. Changing `inactive.days_threshold` affects the very next recipients query.
2. Changing a mail template affects the very next mail rendered.
3. With `rate.max_per_minute = 2`, no rolling 60-second window ever contains
   more than 2 `sent` rows — counted from the log, so it holds across
   campaigns and processes.
4. Both campaigns firing in the same minute share one quota and one lock.
5. A user won't receive a second win-back mail within a full threshold period.
6. Uninstall removes the companion tables; `users` keeps no residue.
7. Mails carry valid `List-Unsubscribe`/`List-Unsubscribe-Post` headers; the
   GET link is inert (confirmation page), the POST authenticates via HMAC.

---

# 中文

- **扩展 ID：** `lcoy-retention-mail`
- **命名空间：** `Lcoy\RetentionMail`
- **设置前缀：** `lcoy-retention-mail.`

## 功能

### 召回邮件

由 Flarum 内置调度器每 5 分钟触发一次清扫（无待办时立即退出，真正的发送在队列任务里按配额截断）：`last_seen_at` 超过「不活跃阈值」天数的用户（从未登录者按注册时间计），且邮箱已确认、邮箱非空、注册超过「最低注册天数」、不在「排除用户组」、未退订，将收到一封召回邮件。每个完整阈值周期内最多一封（`last_inactive_reminder_at` 记录）。

### 每周周报

每周「发送日」的「发送小时」向订阅用户发送周报：关注的主题（本人订阅且本周有新回复）、活跃讨论、本周互动（收到赞与新增关注者）、社区统计四个区块可在后台启停。内容锚定本周发送点；论坛级区块仅取**游客可见**范围，个人级区块按收件人可见范围判定，隐藏/受限讨论不会出现在任何人的邮件里。默认订阅状态由「默认订阅周报」决定；用户可在账户设置页（通知区块）自行开关；发送前逐个复查订阅状态，中途退订即时生效；若用户在 Flarum 通知网格中关闭了全部邮件通知，同样跳过。周报按用户语言渲染，其中「关注的主题」「本周互动」因人而异（正文按人构建，论坛级区块每次运行只查一次）；派发时机完全通过 Flarum 内置调度器注册（`extend.php` 中每个活动一个每 5 分钟槽位，带 `withoutOverlapping` 防重入）；每周锚点每次运行时按设置重算，修改发送时间无需调整 cron，错过或被配额截断的发送会在周内下一个槽位自动补齐，且始终使用同一周的周报内容。资格查询排除邮箱为空或未验证的账户。

### 发送引擎（两个活动共用）

- **共享配额**：分钟/小时/天三档滚动窗口，均由发送日志表实时聚合，0 = 不限（每日上限默认 500）；两个任务同分钟触发时合并计数，不会叠加超限。
- **节奏与后台设置严格匹配，不在每次触发时突发**：单封最小间隔取「批间暂停 ÷ 每批数量」「60 ÷ 每分钟上限」「3600 ÷ 每小时上限」「86400 ÷ 每天上限」中的最大值。设置每日上限后，当天配额会被均匀铺开到全天（例如 500 封/天 ≈ 约 2.88 分钟一封），而不是每次调度触发就把可用额度集中打完，从源头避免撞到服务商日限额。间隔在目标值上下 ±15% 抖动且不低于硬安全间隔；同时参考上一封成功发送时间跨触发延续间隔。单次运行最多 540 秒（小于任务超时 900 秒与锁 TTL 600 秒），到点有序收尾，剩余收件人由下个 5 分钟槽位继续。
- 执行流程：全局 cache lock 防并发 → 按日志核算剩余配额 → 取一批收件人 → 逐封按安全间隔节奏发送，送达后**同一事务**写入发送日志与活动去重时间戳 → 轮内按本地扣除额度 → 配额、预算或收件人耗尽退出，剩余下个周期继续。
- **队列串行且按活动去重**：每个活动入队前写入带 TTL 的缓存标记，任务排队或执行期间后续每 5 分钟槽位直接跳过，不再重复入队堆积；任务结束（或异常退出后标记过期）自动放行下一轮。全局执行锁保证即使有多个 worker 也只有一个发送轮次在运行，两个活动不会并行发信；跨轮次参考上一封发送时间，队列里相邻任务也不会连续发两封。
- 失败处理：临时性投递故障按指数退避重试（1 秒、2 秒，至多 3 次）；收件人不存在/550 类永久错误只失败一次、不重试；连续 5 位失败（SMTP 不可达、模板损坏等系统性故障）立即中止本轮，不把整份名单逐个重试并写成失败日志。450/451 灰名单与临时拒绝仍按瞬时错误重试，只有明确的限流/内容/配置信号才触发全局保护。
- **SMTP 被锁保护**：识别账号级故障——认证失败/账号被锁（535/530、"登录失败"、"账号已被锁定"等）、服务商限流/行为反垃圾拦截（450/454/554 的 "too many"、"too frequently sending"、"Reject by behaviour spam"、"频率"等）、内容审核拒收（"554 Reject by content spam"、"DT:SPM"等）、发件人/中继配置被拒以及独立 SMTP 配置无效——立即中止本轮并写入持久化的全局冷却（认证类 2 小时、限流/行为反垃圾类 4 小时、内容拒收 1 小时、连续投递失败 30 分钟、配置错误 1 小时；连续触发按 ×2 指数升级，封顶 24 小时）。冷却期内任何槽位都不入队、不连接 SMTP，给服务商临时锁定留出自动解除的时间，而不是反复重试把它拖成长期封禁；冷却结束后第一封成功送达即清零升级计数。后台面板会同时展示本地每分钟/每小时/每天上限，并在冷却期间明确标注本地配额暂停使用。修复 SMTP 凭据/模板内容或手动解锁后，可执行 `php flarum retention-mail:process --reset-cooldown` 立即恢复。默认模板不使用隐藏 preheader 等易触发内容审核的结构，纯文本版与 HTML 版都包含收信原因与退订方式。
- **独立 SMTP（可选）**：开启「使用独立 SMTP 发送留存邮件」后，召回与周报改走单独配置的 SMTP 账号（服务器、端口、tls/ssl/none、用户名、密码/授权码、发件人邮箱与名称、是否校验证书），使用独立的 Symfony 传输与 Flarum Mailer 实例，不碰 Flarum 核心 `mailer` 单例——注册验证、密码重置等核心邮件仍走站点原来的邮箱，不与留存邮件共用账号。开启后若配置缺失或非法会立即报错并进入配置冷却，不会静默回退到 Flarum 默认邮箱；服务器地址、端口、发件人邮箱与邮件头均经过校验，证书校验默认开启，连接超时 15 秒。未开启时沿用 Flarum mailer，遵循站点邮件格式设置。
- 其他保护：执行锁按时间续期（不逐封访问缓存）；队列任务失败/超时后延迟 60 秒重试；每轮产出写入应用日志。

### 退订

每封邮件带 HMAC 签名退订链接，点击先到确认页（GET 无副作用，扫描器/预取不会误退订）；邮件头含 `List-Unsubscribe` 与 `List-Unsubscribe-Post: List-Unsubscribe=One-Click`（RFC 8058），支持的邮件客户端可一键退订（POST 由签名鉴权）。两类邮件各自独立抑制：退订周报仅关闭周报（可在账户设置页重新开启），退订召回则标记该用户不再接收召回邮件。

### 后台管理面板

设置页顶部有一块实时**运行状态**面板：整体状态徽章（正常 / 冷却中 / 已停止 / 配额受限）、两个活动的开关与当前是否有到期收件人、SMTP 保护状态（触发原因、自动恢复时间、连续触发次数）与剩余发送配额，并带刷新按钮。面板内还有**发送测试邮件**按钮：选择召回或周报后，用真实模板渲染并经扩展当前发信通道（独立 SMTP 或 Flarum 默认邮箱）只发给当前管理员邮箱；测试邮件不占每日配额、不写发送历史，发送成功会解除当前发信冷却。

设置页底部还有两块实时面板：

- **发送历史**：发送日志里的每一次尝试，最新在前，可按活动与状态筛选、分页；任意一行可直接取消该收件人的这类推送。
- **预计推送人群**：下一次运行会发给谁——数据取自发送时使用的同一份资格查询（是实际名单，不是估算），按活动各自分页翻看；下方另列已取消接收的收件人，可在此恢复。

取消写入的是与用户退订链接、账户开关完全相同的订阅标记，因此下一次运行立即生效，无需清缓存，也不存在第二套状态。两类邮件各自独立：停掉召回不影响周报，反之亦然。

## 安装

```bash
composer require lcoy/retention-mail
php flarum migrate
php flarum cache:clear
```

> **务必确认 cron 已配置**：`* * * * * cd /path/to/flarum && php flarum schedule:run >> /dev/null 2>&1`。
> 队列驱动非 `sync` 时还需 `php flarum queue:work`。

装好后无需为本扩展做任何额外配置：两个活动已通过 `Extend\Console::schedule()`
注册进 Flarum 内置调度器，`php flarum schedule:list` 可以看到两个每 5 分钟槽位与
其他扩展并列。不需要另设 cron、不需要守护进程、也不需要人为触发——只要上面那条
标准的 `php flarum schedule:run` 在跑，发送就完全自动进行。

## 数据模型

- `lcoy_retention_mail_subscriptions`：按需创建的用户订阅行（`digest_enabled` 为 NULL 表示跟随默认值；`unsubscribed_at` 记录最近一次链接退订时间）。
- `lcoy_retention_mail_send_log`：每次发送的记录，用于限流、去重、重试与审计。
- 卸载即删表，`users` 表零改动、无残留列。
