import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import type Mithril from 'mithril';
import { endpoint, sendTestEmail, type CampaignChoice } from '../api';

interface CampaignState {
  enabled: boolean;
  pending: boolean;
  pendingCount: number;
  nextSendPoint?: string;
}

interface StatusPayload {
  state: 'normal' | 'cooldown' | 'stopped' | 'limited';
  guard: {
    active: boolean;
    reason: string;
    until: string | null;
    trips: number;
    lastSuccessAt: string | null;
    lastFailureAt: string | null;
    lastFailure: string | null;
  };
  campaigns: {
    inactive: CampaignState;
    digest: CampaignState;
  };
  rate: {
    remaining: number | null;
    pending: number;
    intervalSeconds: number | null;
    limits: {
      minute: number;
      hour: number;
      day: number;
    };
  };
}

const trans = (key: string, params: Record<string, unknown> = {}) => app.translator.trans(`lcoy-retention-mail.admin.status.${key}`, params);

/**
 * 后台「运行状态」：一眼看清扩展当前是正常、冷却、停止还是配额受限。
 *
 * 判定全部在服务端完成（见 StatusController），这里负责展示、手动刷新与
 * 发送测试邮件；测试按钮用当前模板真实渲染并只发给当前管理员，便于确认
 * SMTP 配置与排版效果。
 */
export default class StatusPanel extends Component {
  private data: StatusPayload | null = null;
  private loading = true;
  private loadFailed = false;
  private testCampaign: CampaignChoice = 'inactive';
  private testing = false;

  oninit(vnode: Mithril.Vnode): void {
    super.oninit(vnode);
    void this.load();
  }

  private async load(): Promise<void> {
    this.loading = true;
    this.loadFailed = false;

    try {
      this.data = (await app.request({
        method: 'GET',
        url: endpoint('status'),
      })) as unknown as StatusPayload;
    } catch {
      this.loadFailed = true;
    } finally {
      this.loading = false;
      m.redraw();
    }
  }

  private async sendTest(): Promise<void> {
    if (this.testing) return;

    this.testing = true;
    m.redraw();

    try {
      const result = await sendTestEmail(this.testCampaign);
      app.alerts.show(
        { type: 'success' },
        trans('test_sent', {
          campaign: trans('campaign_' + result.campaign),
          email: result.sentTo,
        })
      );
      await this.load();
    } catch {
      // 失败详情（SMTP 响应、配置错误等）由 Flarum 请求层统一弹出。
    } finally {
      this.testing = false;
      m.redraw();
    }
  }

  private paceLabel(seconds: number): Mithril.Children {
    return seconds >= 60
      ? trans('pace_minutes', { value: (seconds / 60).toFixed(1) })
      : trans('pace_seconds', { value: seconds });
  }

  private limitLabel(value: number): Mithril.Children {
    return value > 0 ? trans('limit_count', { count: value }) : trans('limit_unlimited');
  }

  private campaignRow(scope: CampaignChoice, state: CampaignState): Mithril.Children {
    return (
      <tr key={scope}>
        <td>
          <span className={'RetentionMailBadge RetentionMailBadge--' + scope}>{trans('campaign_' + scope)}</span>
        </td>
        <td>
          <span className={'RetentionMailBadge RetentionMailBadge--' + (state.enabled ? 'sent' : 'off')}>
            {state.enabled ? trans('enabled_on') : trans('enabled_off')}
          </span>
        </td>
        <td>
          {state.pending ? trans('pending_count', { count: state.pendingCount }) : trans('pending_no')}
          {scope === 'digest' && state.nextSendPoint ? (
            <span className="RetentionMailReports-next RetentionMailStatus-next">
              {' · '}
              {trans('next_send', { time: state.nextSendPoint })}
            </span>
          ) : null}
        </td>
      </tr>
    );
  }

  view(): Mithril.Children {
    const data = this.data;

    return (
      <div className="RetentionMailReports RetentionMailStatus">
        <div className="RetentionMailStatus-head">
          <h3 className="RetentionMailSettings-heading">{trans('title')}</h3>
          {data ? (
            <span className={'RetentionMailBadge RetentionMailStatus-badge RetentionMailStatus-badge--' + data.state}>
              {trans('state_' + data.state)}
            </span>
          ) : null}
          <Button className="Button Button--text RetentionMailStatus-refresh" loading={this.loading} onclick={() => this.load()}>
            {trans('refresh')}
          </Button>
        </div>

        <div className="RetentionMailStatus-test">
          <select
            className="FormControl"
            value={this.testCampaign}
            onchange={(e: Event) => {
              this.testCampaign = (e.target as HTMLSelectElement).value === 'digest' ? 'digest' : 'inactive';
            }}
          >
            <option value="inactive">{trans('campaign_inactive')}</option>
            <option value="digest">{trans('campaign_digest')}</option>
          </select>
          <Button className="Button" loading={this.testing} onclick={() => this.sendTest()}>
            {trans('test_send')}
          </Button>
          <span className="helpText">{trans('test_help')}</span>
        </div>

        {!data && this.loading ? <div className="RetentionMailReports-empty">{trans('loading')}</div> : null}
        {!data && !this.loading && this.loadFailed ? <div className="RetentionMailReports-empty">{trans('load_failed')}</div> : null}

        {data ? (
          <>
            <p className="helpText">{trans('state_help_' + data.state)}</p>

            {this.loadFailed ? (
              <div className="RetentionMailReports-empty RetentionMailStatus-stale">{trans('load_failed')}</div>
            ) : null}

            <div className="RetentionMailReports-card">
              <div className="RetentionMailReports-cardHead">
                <strong>{trans('campaigns_title')}</strong>
              </div>
              <div className="RetentionMailReports-scroll">
                <table className="RetentionMailTable">
                  <thead>
                    <tr>
                      <th>{trans('col_campaign')}</th>
                      <th>{trans('col_enabled')}</th>
                      <th>{trans('col_pending')}</th>
                    </tr>
                  </thead>
                  <tbody>
                    {this.campaignRow('inactive', data.campaigns.inactive)}
                    {this.campaignRow('digest', data.campaigns.digest)}
                  </tbody>
                </table>
              </div>
            </div>

            <div className="RetentionMailReports-card">
              <div className="RetentionMailReports-cardHead">
                <strong>{trans('protection_title')}</strong>
                <span className={'RetentionMailBadge RetentionMailBadge--' + (data.guard.active ? 'failed' : 'sent')}>
                  {data.guard.active ? trans('protection_cooldown') : trans('protection_ok')}
                </span>
                <span className="RetentionMailReports-count">
                  {data.rate.remaining === null
                    ? trans(data.guard.active ? 'rate_unlimited_paused' : 'rate_unlimited')
                    : trans(data.guard.active ? 'rate_remaining_paused' : 'rate_remaining', { count: data.rate.remaining })}
                </span>
              </div>

              {data.guard.active && data.guard.until ? (
                <p className="helpText RetentionMailStatus-cooldown">
                  {trans('cooldown_reason_' + data.guard.reason)} {trans('cooldown_until', { until: data.guard.until })}{' '}
                  {trans('cooldown_trips', { trips: data.guard.trips })}
                </p>
              ) : data.rate.pending > 0 && data.rate.intervalSeconds !== null ? (
                <p className="helpText">
                  {trans('rate_plan', {
                    pending: data.rate.pending,
                    pace: this.paceLabel(data.rate.intervalSeconds),
                  })}
                </p>
              ) : (
                <p className="helpText">{trans('protection_help')}</p>
              )}

              <p className="helpText">
                {trans('rate_limits', {
                  minute: this.limitLabel(data.rate.limits.minute),
                  hour: this.limitLabel(data.rate.limits.hour),
                  day: this.limitLabel(data.rate.limits.day),
                })}
              </p>

              <div className="RetentionMailStatus-history">
                <p className="helpText">
                  {data.guard.lastSuccessAt
                    ? trans('last_success', { time: data.guard.lastSuccessAt })
                    : trans('last_success_none')}
                </p>
                <p className={'helpText' + (data.guard.lastFailureAt ? ' RetentionMailStatus-error' : '')}>
                  {data.guard.lastFailureAt
                    ? trans('last_failure', {
                        time: data.guard.lastFailureAt,
                        error: data.guard.lastFailure || trans('last_failure_unknown'),
                      })
                    : trans('last_failure_none')}
                </p>
              </div>
            </div>
          </>
        ) : null}
      </div>
    );
  }
}
