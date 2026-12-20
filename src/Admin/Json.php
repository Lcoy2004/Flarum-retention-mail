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

use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * 后台只读/操作端点共用的 JSON 响应。
 *
 * 刻意不用 JSON-API 格式：这些数据只喂给本扩展自己的管理面板，不参与
 * Flarum 的资源图，套上 data/relationships 包装只会让前端多拆一层。
 */
final class Json
{
    /**
     * @param array<string, mixed> $payload
     */
    public static function respond(array $payload, int $status = 200): ResponseInterface
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $response = new Response();
        $response->getBody()->write($body === false ? '{}' : $body);

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($status);
    }
}
