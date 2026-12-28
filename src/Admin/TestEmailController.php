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

namespace Lcoy\RetentionMail\Admin;

use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Lcoy\RetentionMail\Campaign\DigestCampaign;
use Lcoy\RetentionMail\Campaign\InactiveCampaign;
use Lcoy\RetentionMail\CampaignType;
use Lcoy\RetentionMail\Mail\CampaignMailer;
use Lcoy\RetentionMail\Mail\SmtpGuard;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * 后台「发送测试邮件」：用所选活动的真实模板渲染，经当前配置的扩展发信
 * 通道（独立 SMTP 或 Flarum 默认 mailer）只发给当前登录管理员。
 *
 * 测试邮件不占用每日配额、不写入发送记录、也不更新活动去重时间戳，因此
 * 不会影响正式调度；但发送失败会按账号级故障触发全局冷却保护，发送成功
 * 则清零冷却与升级计数，方便管理员修复配置后立即验证并恢复自动发送。
 */
class TestEmailController implements RequestHandlerInterface
{
    public function __construct(
        private readonly InactiveCampaign $inactive,
        private readonly DigestCampaign $digest,
        private readonly CampaignMailer $mailer,
        private readonly SmtpGuard $guard,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $rawCampaign = $body['campaign'] ?? CampaignType::Inactive->value;
        $type = is_string($rawCampaign) ? CampaignType::tryFrom($rawCampaign) : null;

        if ($type === null) {
            throw new ValidationException(['campaign' => '活动类型无效，应为 inactive 或 digest。']);
        }

        $email = trim((string) $actor->email);

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException(['email' => '当前管理员账号未配置有效邮箱，无法发送测试邮件。']);
        }

        $campaign = match ($type) {
            CampaignType::Inactive => $this->inactive,
            CampaignType::Digest => $this->digest,
        };

        try {
            $payload = $campaign->compose($actor);
            $this->mailer->send($actor, $payload);
        } catch (Throwable $error) {
            $classified = $this->guard->classifyDetailed($error);
            $kind = $classified['kind'];

            if (SmtpGuard::shouldTrip($kind)) {
                $this->guard->trip($kind);
            }

            $detail = SmtpGuard::summarize($classified['detail'], $error::class);
            $hint = match ($kind) {
                SmtpGuard::KIND_CONTENT => '（邮件被服务商内容审核拒收，请检查主题、正文、模板和链接；修正后可直接重新发送测试邮件）',
                SmtpGuard::KIND_RATE_LIMIT => '（服务商判定发送过于频繁或触发行为反垃圾，请等待冷却结束后再试，并建议调低本地每日/每小时上限）',
                SmtpGuard::KIND_AUTH => '（请检查 SMTP 用户名、密码/授权码以及服务器配置）',
                SmtpGuard::KIND_CONFIG => '（请检查 SMTP 发件地址、用户名与中继权限配置）',
                default => '',
            };

            throw new ValidationException(['testEmail' => '测试邮件发送失败：'.$detail.$hint]);
        }

        // 手动测试成功即确认当前通道可用：解除既有冷却与累计升级次数。
        $this->guard->recordSuccess();

        return Json::respond([
            'ok' => true,
            'campaign' => $type->value,
            'sentTo' => $email,
        ]);
    }
}
