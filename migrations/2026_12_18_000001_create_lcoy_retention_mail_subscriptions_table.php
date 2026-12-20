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

// 订阅状态伴随表。不向 users 表加任何列：只有用户选择偏离默认值（或已发过
// 邮件、点过退订链接）时才存在一行，从未操作过的用户零成本。
//
// 语义：
// - digest_enabled NULL = 跟随 digest.default_opt_in 设置；
//   1/0 = 用户明确选择（账户开关或退订链接）。
// - inactive_reminder_opted_out 1 = 不再接收召回邮件。
// - unsubscribed_at = 最近一次通过退订链接操作的时间（审计用；两类邮件各自
//   通过上面的标志抑制，退订一类不会误伤另一类）。
// - last_*_at 是各活动的去重时间戳。
//
// Migration::createTable 自动提供回滚（drop table）。
return Migration::createTable(
    'lcoy_retention_mail_subscriptions',
    function (Blueprint $table) {
        $table->increments('id');
        $table->unsignedInteger('user_id');
        // NULL 保留"继承默认"状态，使其与明确开启可区分——这样修改
        // digest.default_opt_in 才能作用于从未选择过的用户。
        $table->boolean('digest_enabled')->nullable();
        $table->boolean('inactive_reminder_opted_out')->default(false);
        $table->dateTime('unsubscribed_at')->nullable();
        $table->dateTime('last_digest_sent_at')->nullable();
        $table->dateTime('last_inactive_reminder_at')->nullable();
        $table->dateTime('created_at')->nullable();
        $table->dateTime('updated_at')->nullable();

        $table->unique('user_id');

        $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
    }
);
