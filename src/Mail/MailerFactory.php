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

namespace Lcoy\RetentionMail\Mail;

use Flarum\Mail\Mailer as FlarumMailer;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\UserRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Mail\Mailer as MailerContract;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * 为留存邮件选择发信通道：
 *
 *   - 未开启独立 SMTP：沿用 Flarum 默认 mailer（与站点其他通知共用配置）；
 *   - 开启独立 SMTP：单独构建一套 Symfony SMTP 传输 + Flarum Mailer，只服务
 *     于本扩展的召回/周报邮件，不碰 Flarum 的 `mailer` 单例，因此不会影响
 *     注册验证、密码重置等核心邮件，也不会与核心邮件共用同一个发信账号。
 *
 * 独立通道仍然复用 Flarum 的 Mailer 包装层与事件（MessageSending 等），所以
 * List-Unsubscribe 头、邮件格式设置与失败事件的行为和核心邮件一致。
 */
class MailerFactory
{
    private const PREFIX = 'lcoy-retention-mail.smtp.';

    /** SMTP 连接/读写超时（秒）：避免对端无响应时长时间占住队列任务 */
    private const CONNECT_TIMEOUT_SECONDS = 15;

    private const ENCRYPTIONS = ['none', 'tls', 'ssl'];

    private ?MailerContract $resolved = null;

    public function __construct(
        private readonly Container $container,
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    /**
     * 本次运行使用的 mailer（首次调用时解析并缓存）。
     *
     * @throws MailConfigurationException 开启独立 SMTP 但配置不完整/非法
     */
    public function mailer(): MailerContract
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        if (! $this->usesCustomSmtp()) {
            $mailer = $this->container->make('mailer');

            if (! $mailer instanceof MailerContract) {
                throw new RuntimeException('Flarum 默认 mailer 不可用。');
            }

            return $this->resolved = $mailer;
        }

        return $this->resolved = $this->buildCustomMailer();
    }

    /**
     * 管理员是否开启了扩展独立 SMTP。
     */
    private function usesCustomSmtp(): bool
    {
        return (bool) $this->settings->get(self::PREFIX.'enabled', false);
    }

    private function buildCustomMailer(): FlarumMailer
    {
        $host = trim((string) $this->settings->get(self::PREFIX.'host', ''));

        // 主机名/IPv4/带方括号的 IPv6；拒绝空白、控制字符与 URL 分隔符，
        // 防止非法值进入 DSN 解析或被用来注入额外 DSN 片段。
        if ($host === '' || strlen($host) > 255 || preg_match('/[\s\/@\x00-\x1F\x7F]/', $host) === 1) {
            throw new MailConfigurationException('自定义 SMTP 服务器地址未填写或格式不正确。');
        }

        $encryption = strtolower(trim((string) $this->settings->get(self::PREFIX.'encryption', 'tls')));

        if (! in_array($encryption, self::ENCRYPTIONS, true)) {
            throw new MailConfigurationException('自定义 SMTP 加密方式无效，应为 none、tls 或 ssl。');
        }

        $defaultPort = $encryption === 'ssl' ? 465 : 587;
        $portRaw = trim((string) $this->settings->get(self::PREFIX.'port', (string) $defaultPort));

        if ($portRaw === '') {
            $port = $defaultPort;
        } else {
            if (! ctype_digit($portRaw) || (int) $portRaw < 1 || (int) $portRaw > 65535) {
                throw new MailConfigurationException('自定义 SMTP 端口无效，应为 1-65535 之间的整数。');
            }

            $port = (int) $portRaw;
        }

        $username = trim((string) $this->settings->get(self::PREFIX.'username', ''));
        $password = (string) $this->settings->get(self::PREFIX.'password', '');

        $options = [];

        // none 明确关闭 STARTTLS；tls 允许 STARTTLS 自动升级；ssl 走 smtps 隐式 TLS。
        if ($encryption === 'none') {
            $options['auto_tls'] = 'false';
        }

        // 默认校验证书，只有管理员显式关闭才放行自签名证书。
        if (! (bool) $this->settings->get(self::PREFIX.'verify_peer', true)) {
            $options['verify_peer'] = 'false';
        }

        $transport = (new EsmtpTransportFactory())->create(new Dsn(
            $encryption === 'ssl' ? 'smtps' : 'smtp',
            $host,
            $username === '' ? null : $username,
            $password === '' ? null : $password,
            $port,
            $options
        ));

        if ($transport instanceof EsmtpTransport) {
            // 与 Flarum 核心一致：短空闲阈值避免连接被 SMTP 中继提前断开。
            $transport->setPingThreshold(5);

            $stream = $transport->getStream();

            if ($stream instanceof SocketStream) {
                $stream->setTimeout((float) self::CONNECT_TIMEOUT_SECONDS);
            }
        }

        $from = trim((string) $this->settings->get(self::PREFIX.'from_address', ''));

        if ($from === '') {
            $from = trim((string) $this->settings->get('mail_from', ''));
        }

        if ($from === '' || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
            throw new MailConfigurationException('自定义 SMTP 发件人邮箱未填写或格式不正确。');
        }

        $fromName = $this->cleanHeaderText((string) $this->settings->get(self::PREFIX.'from_name', ''));

        if ($fromName === '') {
            $fromName = $this->cleanHeaderText((string) $this->settings->get('forum_title', 'Flarum'));
        }

        $mailer = new FlarumMailer(
            'lcoy-retention-mail',
            $this->container->make(ViewFactory::class),
            $transport,
            $this->container->make(Dispatcher::class),
            $this->settings,
            $this->container->make(LoggerInterface::class),
            $this->container->make(UserRepository::class),
        );

        $mailer->alwaysFrom($from, $fromName);

        return $mailer;
    }

    /**
     * 清理邮件头中的名字片段：去掉控制字符（含 CR/LF），避免邮件头注入。
     */
    private function cleanHeaderText(string $value): string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);

        return trim(is_string($cleaned) ? $cleaned : '');
    }
}
