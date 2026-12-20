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

use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 后台可见的「内置默认模板」。
 *
 * 设置留空表示跟随内置默认，但管理员此前无从知道默认长什么样——文本框
 * 是空的，默认模板只存在于翻译文件里。这里按当前界面语言返回实际会被
 * 发送的那份内容，供后台查看与复制。
 *
 * 返回的是模板原文：其中的 {username} 等占位符保持原样，因为管理员看到
 * 的应当就是模板本身，而不是某个收件人渲染后的结果。
 */
class TemplatesController implements RequestHandlerInterface
{
    /**
     * 模板键 => [分组, 字段]。
     */
    private const SLOTS = [
        'inactiveSubject' => ['inactive', 'subject_default'],
        'inactiveBody' => ['inactive', 'body_default'],
        'digestSubject' => ['digest', 'subject_default'],
        'digestIntro' => ['digest', 'intro_default'],
        'digestFooter' => ['digest', 'footer_default'],
    ];

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $templates = [];

        foreach (self::SLOTS as $name => [$section, $key]) {
            $templates[$name] = (string) $this->translator->trans('lcoy-retention-mail.mail.'.$section.'.'.$key);
        }

        return Json::respond([
            'locale' => $this->translator->getLocale(),
            'templates' => $templates,
        ]);
    }
}
