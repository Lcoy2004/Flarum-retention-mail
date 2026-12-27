<?php

declare(strict_types=1);

/*
 * This file is part of lcoy/retention-mail.
 *
 * Copyright (c) 2026 Lcoy.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Lcoy\RetentionMail;

use Flarum\Api\Resource\UserResource;
use Flarum\Extend;
use Illuminate\Console\Scheduling\Event;
use Lcoy\RetentionMail\Admin\AudienceController;
use Lcoy\RetentionMail\Admin\HistoryController;
use Lcoy\RetentionMail\Admin\StatusController;
use Lcoy\RetentionMail\Admin\SuppressionController;
use Lcoy\RetentionMail\Admin\TemplatesController;
use Lcoy\RetentionMail\Admin\TestEmailController;
use Lcoy\RetentionMail\Api\UserResourceFields;
use Lcoy\RetentionMail\Console\ProcessCommand;
use Lcoy\RetentionMail\Forum\Controller\UnsubscribeActionController;
use Lcoy\RetentionMail\Forum\Controller\UnsubscribeViewController;

// 两个活动共用的调度槽位：每 5 分钟触发一次，而不是每小时。限流按滚动
// 分钟窗口统计，槽位过稀会把默认的 60 封/分钟实际压成 60 封/小时——大站点
// 的周报要发几十个小时。槽位本身只做一次 exists + 余量判断后入队，真正的
// 发送在队列任务里按配额截断，因此 5 分钟一槽不会阻塞进程。
// withoutOverlapping 是缓存互斥锁，防止上一轮尚未退出时被再次触发；默认
// 过期 24 小时，进程被强杀（OOM/SIGKILL）会静默停摆一整天，这里收紧到
// 4 分钟（小于槽位间隔），最坏错过本次、下一个槽位自动恢复。
$slot = static function (Event $event): void {
    $event->everyFiveMinutes()->withoutOverlapping(4);
};

return [
    // 论坛前端：周报订阅开关位于账户设置的「通知」区。
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/less/forum.less'),

    // 管理前端：全部设置通过 Extend.Admin() 声明式注册（无命令式页面钩子）。
    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/less/admin.less'),

    new Extend\Locales(__DIR__.'/locale'),

    // 退订确认页的 Blade 视图：GET 渲染确认页（对预取安全），POST 执行修改。
    (new Extend\View())
        ->namespace('lcoy-retention-mail', __DIR__.'/views'),

    (new Extend\Routes('forum'))
        ->get('/retention-mail/unsubscribe', 'lcoy-retention-mail.unsubscribe', UnsubscribeViewController::class)
        ->post('/retention-mail/unsubscribe', 'lcoy-retention-mail.unsubscribe.confirm', UnsubscribeActionController::class),

    // POST 即邮件客户端通过 List-Unsubscribe-Post 使用的一键退订端点：
    // 没有 session，认证由签名 HMAC 令牌完成，因此豁免 CSRF。
    (new Extend\Csrf())
        ->exemptRoute('lcoy-retention-mail.unsubscribe.confirm'),

    // 周报订阅状态通过 Flarum 原生 users API 的 retentionMailDigest 字段
    // 读写（仅本人可见、可写），不再自建订阅端点。
    (new Extend\ApiResource(UserResource::class))
        ->fields(UserResourceFields::class),

    // 管理面板的数据端点：运行状态、发送历史、预计推送人群、手动取消/恢复
    // 某人的推送。挂在 api 应用下，因而自动获得 CSRF 校验与标准错误处理；
    // 权限在控制器内用 assertAdmin() 收紧到管理员。
    (new Extend\Routes('api'))
        ->get('/retention-mail/status', 'lcoy-retention-mail.status', StatusController::class)
        ->get('/retention-mail/history', 'lcoy-retention-mail.history', HistoryController::class)
        ->get('/retention-mail/audience', 'lcoy-retention-mail.audience', AudienceController::class)
        ->get('/retention-mail/templates', 'lcoy-retention-mail.templates', TemplatesController::class)
        ->post('/retention-mail/suppression', 'lcoy-retention-mail.suppression', SuppressionController::class)
        ->post('/retention-mail/test-email', 'lcoy-retention-mail.test-email', TestEmailController::class),

    // 后台设置默认值：主题/正文/导语/页脚留空表示使用当前语言的默认模板。
    (new Extend\Settings())
        // 把「周报总开关」暴露给前端 app.forum.attribute()，用于隐藏开关。
        ->serializeToForum('retentionMailDigestEnabled', 'lcoy-retention-mail.digest.enabled', static fn (mixed $value): bool => (bool) $value)
        // -- 召回（唤回）活动 ------------------------------------------------
        ->default('lcoy-retention-mail.inactive.enabled', false)
        ->default('lcoy-retention-mail.inactive.days_threshold', 30)
        ->default('lcoy-retention-mail.inactive.subject', '')
        ->default('lcoy-retention-mail.inactive.body_html', '')
        ->default('lcoy-retention-mail.inactive.exclude_groups', '')
        ->default('lcoy-retention-mail.inactive.min_registered_days', 7)
        // -- 每周周报 --------------------------------------------------------
        ->default('lcoy-retention-mail.digest.enabled', false)
        // Carbon 的星期取值：0 = 周日 … 6 = 周六。
        ->default('lcoy-retention-mail.digest.send_day', 1)
        ->default('lcoy-retention-mail.digest.send_hour', 9)
        ->default('lcoy-retention-mail.digest.subject', '')
        ->default('lcoy-retention-mail.digest.intro_html', '')
        ->default('lcoy-retention-mail.digest.footer_html', '')
        // JSON 数组，直接对应多选控件的值。
        ->default('lcoy-retention-mail.digest.sections', '["followed_discussions","active_discussions","interactions","stats"]')
        ->default('lcoy-retention-mail.digest.max_discussions', 8)
        ->default('lcoy-retention-mail.digest.default_opt_in', false)
        // -- 共用发送限流 ----------------------------------------------------
        ->default('lcoy-retention-mail.rate.batch_size', 20)
        ->default('lcoy-retention-mail.rate.seconds_between_batches', 15)
        // 0 表示该窗口不限；日上限默认 500（多数服务商的保守值），
        // 折算为硬安全间隔；实际节奏由 SendPacer 按当天积压平滑分配。
        ->default('lcoy-retention-mail.rate.max_per_minute', 60)
        ->default('lcoy-retention-mail.rate.max_per_hour', 0)
        ->default('lcoy-retention-mail.rate.max_per_day', 500)
        // -- 扩展独立 SMTP（不使用 Flarum 核心发信账号） ----------------------
        ->default('lcoy-retention-mail.smtp.enabled', false)
        ->default('lcoy-retention-mail.smtp.host', '')
        ->default('lcoy-retention-mail.smtp.port', 587)
        ->default('lcoy-retention-mail.smtp.encryption', 'tls')
        ->default('lcoy-retention-mail.smtp.username', '')
        ->default('lcoy-retention-mail.smtp.password', '')
        ->default('lcoy-retention-mail.smtp.from_address', '')
        ->default('lcoy-retention-mail.smtp.from_name', '')
        ->default('lcoy-retention-mail.smtp.verify_peer', true),

    // 所有派发时机均通过 Flarum 内置调度器（Extend\Console::schedule，即
    // `php flarum schedule:run`）声明：每个活动一个定向槽位，各自带
    // withoutOverlapping 缓存互斥锁。命令自身只判断"是否有活要干"，不计算
    // 何时运行。
    //
    // 两个槽位都是每 5 分钟一次：命令只入队，执行器按剩余配额截断每次运行
    // 后退出，受配额限制的批次会在下一个槽位继续，而不是阻塞一个进程。
    // "是否到期"按活动各自锚定——召回按每个用户的不活跃阈值，周报按后台配置
    // 的周切点（见 src/Digest/DigestAnchor.php）——因此空转的槽位只是一次
    // 廉价的 exists() 查询，错过的槽位由下一个槽位吸收（周内不丢）。
    //
    // 也可手动执行：
    //
    //   php flarum retention-mail:process                    # 入队（推荐）
    //   php flarum retention-mail:process --sync             # 本进程立即发送
    //   php flarum retention-mail:process --campaign=digest  # 只处理一个活动
    (new Extend\Console())
        ->command(ProcessCommand::class)
        ->schedule(ProcessCommand::class, $slot, ['--campaign=inactive'])
        ->schedule(ProcessCommand::class, $slot, ['--campaign=digest']),
];
