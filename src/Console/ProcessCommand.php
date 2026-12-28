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

namespace Lcoy\RetentionMail\Console;

use Flarum\Console\AbstractCommand;
use Illuminate\Contracts\Queue\Queue;
use Lcoy\RetentionMail\BatchExecutor;
use Lcoy\RetentionMail\Campaign\Campaign;
use Lcoy\RetentionMail\CampaignType;
use Lcoy\RetentionMail\Job\CampaignQueueMarker;
use Lcoy\RetentionMail\Job\ProcessCampaign;
use Lcoy\RetentionMail\Mail\SmtpGuard;
use Lcoy\RetentionMail\RateLimiter;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * 两个活动的统一处理入口——由 Flarum 内置调度器触发（extend.php 中每个活动
 * 一个每 5 分钟槽位），也可手动执行：
 *
 *   php flarum retention-mail:process                    # 入队到期的活动
 *   php flarum retention-mail:process --sync             # 本进程立即发送
 *   php flarum retention-mail:process --sync --campaign=inactive
 *   php flarum retention-mail:process --reset-cooldown   # 解除 SMTP 被锁冷却
 *
 * 保持轻薄：每个活动一次 exists() 判断是否有活，然后为到期活动推入一个任务。
 * 所有配额逻辑都在执行器内部，因此队列里积压任务也不会超限——每个任务都会
 * 重新读取发送日志，用掉当时剩余的配额。
 */
class ProcessCommand extends AbstractCommand
{
    protected function configure(): void
    {
        $this
            ->setName('retention-mail:process')
            ->setDescription('检查并派发留存邮件（召回邮件与每周周报）')
            ->addOption('sync', null, InputOption::VALUE_NONE, '在当前进程内直接发送，不入队')
            ->addOption('campaign', 'c', InputOption::VALUE_REQUIRED, '只处理指定活动：inactive 或 digest（调度器会自动传入）')
            ->addOption('reset-cooldown', null, InputOption::VALUE_NONE, '清除 SMTP 发送保护冷却，立即恢复正常发送');
    }

    protected function fire(): int
    {
        $option = $this->input->getOption('campaign');
        $option = is_string($option) && $option !== '' ? $option : null;
        $only = CampaignType::fromOption($option);

        if ($option !== null && $only === null) {
            $this->error(sprintf(
                '未知的活动：%s（可选：%s）',
                $option,
                implode('、', array_map(static fn (CampaignType $type): string => $type->value, CampaignType::cases()))
            ));

            return 1;
        }

        $guard = resolve(SmtpGuard::class);

        // 管理员在修复 SMTP 凭据或解除服务商锁定后，可立即解除全局冷却，
        // 不必等待自动升级的冷却时长走完。
        if ((bool) $this->input->getOption('reset-cooldown')) {
            $guard->reset();
            $this->info('已清除 SMTP 发送保护状态，冷却立即解除。');

            return 0;
        }

        // 被锁/限流后的冷却期：连队列任务都不推，彻底不碰 SMTP。
        $guardStatus = $guard->status();

        if ($guardStatus['active'] && $guardStatus['until'] !== null) {
            $this->info(sprintf(
                'SMTP 发送保护冷却中（%s，已连续触发 %d 次），将于 %s 自动恢复；修复后可执行 php flarum retention-mail:process --reset-cooldown 立即解除。',
                $this->reasonLabel($guardStatus['reason']),
                $guardStatus['trips'],
                $guardStatus['until']->toDateTimeString()
            ));

            return 0;
        }

        $campaigns = $this->pendingCampaigns($only);

        if ($campaigns === []) {
            $this->info('没有待发送的留存邮件。');

            return 0;
        }

        $sync = (bool) $this->input->getOption('sync');
        $executor = null;

        // 仅队列模式：日/小时配额已用完时，不必在每个槽位把任务推入队列再
        // 让它发现无配额可发——下一个槽位会在窗口重新打开时接手。--sync
        // 直接放行，由执行器自己的配额核算决定。
        if (! $sync && resolve(RateLimiter::class)->remaining() <= 0) {
            $this->info('发送配额已用尽，等待下个周期。');

            return 0;
        }

        foreach ($campaigns as $campaign) {
            if ($sync) {
                $executor ??= resolve(BatchExecutor::class);
                $totals = $executor->run($campaign);

                $this->info(sprintf(
                    '%s：已发送 %d 封，失败 %d 封。',
                    $campaign->type()->value,
                    $totals['sent'],
                    $totals['failed']
                ));
            } else {
                /** @var Queue $queue */
                $queue = resolve(Queue::class);
                /** @var CampaignQueueMarker $markers */
                $markers = resolve(CampaignQueueMarker::class);
                $type = $campaign->type();
                $token = $markers->reserve($type);

                // 排队/执行标记：上一轮任务还没结束（单轮最长 540 秒）时，
                // 后续 5 分钟槽位直接跳过，避免重复入队把队列越堆越长。
                if ($token === null) {
                    $this->info(sprintf('%s：已有任务正在排队或执行，跳过重复入队。', $type->value));

                    continue;
                }

                try {
                    $queue->push(new ProcessCampaign($type, $token));
                } catch (Throwable $e) {
                    $markers->release($type, $token);

                    throw $e;
                }

                $this->info(sprintf('%s：任务已入队。', $type->value));
            }
        }

        return 0;
    }

    /**
     * 冷却原因的中文说明（写进命令输出，方便管理员判断要修什么）。
     */
    private function reasonLabel(string $reason): string
    {
        return match ($reason) {
            SmtpGuard::KIND_AUTH => 'SMTP 认证失败或账号被锁定',
            SmtpGuard::KIND_RATE_LIMIT => 'SMTP 服务商限流或行为反垃圾拦截（发送过于频繁）',
            SmtpGuard::KIND_CONTENT => '邮件被服务商内容审核拒收',
            SmtpGuard::KIND_CONFIG => 'SMTP 发件身份/中继配置被拒绝',
            default => '连续投递失败（SMTP 不可达）',
        };
    }

    /**
     * @return Campaign[]
     */
    private function pendingCampaigns(?CampaignType $only): array
    {
        $pending = [];

        foreach ($only !== null ? [$only] : CampaignType::cases() as $type) {
            $campaign = resolve($type->campaignClass());

            if ($campaign->isPending()) {
                $pending[] = $campaign;
            }
        }

        return $pending;
    }
}
