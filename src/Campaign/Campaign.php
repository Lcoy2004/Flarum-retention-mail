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

namespace Lcoy\RetentionMail\Campaign;

use Flarum\User\User;
use Illuminate\Database\Eloquent\Collection;
use Lcoy\RetentionMail\CampaignType;
use Lcoy\RetentionMail\Mail\MailPayload;

/**
 * 一类自动邮件。批量执行器以同一套流程驱动所有活动：
 * 找出到期收件人 → 渲染邮件 → 记录已发送。
 */
interface Campaign
{
    public function type(): CampaignType;

    /**
     * 后台总开关当前是否打开。关闭时不会产生任何收件人。
     */
    public function isEnabled(): bool;

    /**
     * 活动已启用且至少有一位到期收件人。保持廉价（在带索引的资格查询上
     * 做 exists()），调度命令每次触发都能先调用它决定是否入队。
     */
    public function isPending(): bool;

    /**
     * 当前到期收件人的准确数量，用于自适应发信节奏（把积压平滑摊到当天
     * 剩余时间）。调度热路径只做 exists()，只有真正开始发送时才统计一次。
     */
    public function pendingCount(): int;

    /**
     * 后台「预计推送人群」预览：当前全部到期收件人的总数，以及第 $page 页
     * 的 $limit 位样本（发货顺序与真实发送一致）。
     *
     * 与 recipients() 共用同一份资格查询，因此预览里看到的名单就是
     * 下一次运行会命中的名单——取消某人后立即从这里消失。
     *
     * @return array{total: int, page: int, pageCount: int, users: Collection<int, User>}
     */
    public function audience(int $limit, int $page = 1): array;

    /**
     * 下一批到期收件人，越早到期越靠前。
     *
     * @param int[] $excludeUserIds 本次执行中已尝试过的用户——排除它们，
     *        否则发送失败（且不消耗配额）的收件人会被后续每一批反复选中，
     *        在单次运行内死循环。
     * @return Collection<int, User>
     */
    public function recipients(int $limit, array $excludeUserIds = [], int $offset = 0): Collection;

    /**
     * 为一位收件人渲染邮件。实现可缓存与收件人无关的部分（例如周报正文）：
     * 一次任务运行解析一个实例，后续多位收件人共用。
     */
    public function compose(User $user): MailPayload;

    /**
     * 发送前即时复查资格：批次进行中发生的退订必须在本次运行内生效。
     */
    public function shouldStillReceive(User $user): bool;

    /**
     * 记录一次成功发送（本活动的去重时间戳），立即写入——绝不批量延迟。
     */
    public function recordSent(User $user): void;
}
