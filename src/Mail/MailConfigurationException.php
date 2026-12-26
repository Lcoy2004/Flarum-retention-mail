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

use RuntimeException;

/**
 * 扩展独立 SMTP 配置缺失或非法时抛出。
 *
 * 开启独立 SMTP 后绝不静默回退到 Flarum 默认发信通道：否则管理员以为在用
 * 专用邮箱，邮件却仍从站点的公共 SMTP 发出，反而更容易触发共享账号限流。
 */
class MailConfigurationException extends RuntimeException
{
}
