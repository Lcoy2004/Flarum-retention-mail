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

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

// 发送日志：每次尝试一行。发送后立即写入（而不是批次结束后批量写），崩溃的
// 运行也保留进度；限流器把它当作唯一事实来源——按滚动窗口计数，使分钟/小时/
// 天限制对任意 60s/3600s/86400s 区间成立，而非仅日历桶。
//
// 行同时作为审计轨迹与重试台账：'failed' 行记录传输错误，只有 'sent' 才计入
// 配额。
return Migration::createTable(
    'lcoy_retention_mail_send_log',
    function (Blueprint $table) {
        $table->increments('id');
        $table->unsignedInteger('user_id');
        // 'inactive' | 'digest'
        $table->string('campaign_type', 20);
        $table->string('email', 190);
        // 'sent' | 'failed'
        $table->string('status', 10);
        $table->text('error_message')->nullable();
        $table->dateTime('sent_at');

        // 限流：统计滚动 sent_at 窗口内的 sent 行。
        // 显式短名：默认生成的名称加上 Flarum 表前缀后会超过 MySQL 64 字符限制。
        $table->index(['status', 'sent_at'], 'lcoy_rm_send_status_sent');
        // 按用户的活动历史（审计 / 支持排查）。
        $table->index(['user_id', 'campaign_type', 'sent_at'], 'lcoy_rm_send_user_campaign_sent');
    }
);
