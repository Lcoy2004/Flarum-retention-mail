import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import type Mithril from 'mithril';
import { endpoint, setSuppressed } from '../api';

interface AudienceUser {
  userId: number;
  username: string;
  email: string;
  joinedAt: string | null;
  lastSeenAt: string | null;
}

interface CampaignReport {
  enabled: boolean;
  total: number;
  page: number;
  pageCount: number;
  users: AudienceUser[];
  nextSendPoint?: string;
}

interface SuppressedRow {
  userId: number;
  username: string;
  email: string;
  inactiveOptOut: boolean;
  digestDisabled: boolean;
}

interface AudiencePayload {
  inactive: CampaignReport;
  digest: CampaignReport;
  suppressed: SuppressedRow[];
}

const trans = (key: string, params: Record<string, unknown> = {}) => app.translator.trans(`lcoy-retention-mail.admin.reports.${key}`, params);

/**
 * 后台「预计推送人群」：下次运行会命中谁，以及已被取消的名单。
 *
 * 人数和名单都来自活动真实的资格查询，不是抽样估算——因此在这里取消
 * 某人后，它会从名单中消失，下一次发送也确实不会包含他。
 */
export default class AudiencePreview extends Component {
  private data: AudiencePayload | null = null;
  private loading = true;
  private loadFailed = false;
  private busy = '';
  /** 两个活动的收件人名单各自独立分页；后端按这些页码返回对应一页。 */
  private pages: Record<'inactive' | 'digest', number> = { inactive: 1, digest: 1 };

  oninit(vnode: Mithril.Vnode): void {
    super.oninit(vnode);
    void this.load();
  }

  private async load(silent = false): Promise<void> {
    // 取消/恢复、翻页后的刷新走静默模式：不把整块面板换成"加载中…"，
    // 管理员刚点的那一行不会在视野里消失一下再回来。
    if (!silent) {
      this.loading = true;
      this.loadFailed = false;
    }

    try {
      this.data = (await app.request({
        method: 'GET',
        url: endpoint('audience', { inactivePage: this.pages.inactive, digestPage: this.pages.digest }),
      })) as unknown as AudiencePayload;

      // 服务端会把越界页码回落到最后一页（名单在翻页间隙变化时会出现），
      // 回传修正值同步到本地，避免本地页码与显示内容脱节。
      this.pages.inactive = this.data.inactive.page;
      this.pages.digest = this.data.digest.page;
    } catch {
      this.loadFailed = true;
      this.data = null;
    } finally {
      this.loading = false;
      m.redraw();
    }
  }

  /**
   * 翻动某个活动的名单页，静默刷新。
   */
  private async gotoPage(scope: 'inactive' | 'digest', page: number): Promise<void> {
    this.pages[scope] = page;
    await this.load(true);
  }

  private async change(userId: number, scope: 'inactive' | 'digest', suppressed: boolean): Promise<void> {
    const key = scope + ':' + userId;
    this.busy = key;
    m.redraw();

    try {
      await setSuppressed(userId, scope, suppressed);
      app.alerts.show({ type: 'success' }, trans(suppressed ? 'cancelled' : 'restored'));
      await this.load(true);
    } catch {
      // 失败提示由 Flarum 的请求层统一弹出。
    } finally {
      this.busy = '';
      m.redraw();
    }
  }

  view(): Mithril.Children {
    return (
      <div className="RetentionMailReports">
        <h3 className="RetentionMailSettings-heading">{trans('audience_title')}</h3>
        <p className="helpText">{trans('audience_help')}</p>

        {this.loading ? <div className="RetentionMailReports-empty">{trans('loading')}</div> : null}
        {!this.loading && this.loadFailed ? <div className="RetentionMailReports-empty">{trans('load_failed')}</div> : null}

        {!this.loading && this.data ? (
          <>
            {this.campaignCard('inactive', trans('campaign_inactive'), this.data.inactive)}
            {this.campaignCard('digest', trans('campaign_digest'), this.data.digest)}
            {this.suppressedCard(this.data.suppressed)}
          </>
        ) : null}
      </div>
    );
  }

  private campaignCard(scope: 'inactive' | 'digest', title: Mithril.Children, report: CampaignReport): Mithril.Children {
    return (
      <div className="RetentionMailReports-card" key={scope}>
        <div className="RetentionMailReports-cardHead">
          <strong>{title}</strong>
          <span className={'RetentionMailBadge RetentionMailBadge--' + (report.enabled ? 'sent' : 'off')}>
            {report.enabled ? trans('enabled_on') : trans('enabled_off')}
          </span>
          <span className="RetentionMailReports-count">{trans('due_count', { count: report.total })}</span>
          {scope === 'digest' && report.nextSendPoint ? (
            <span className="RetentionMailReports-next">{trans('next_send', { time: report.nextSendPoint })}</span>
          ) : null}
        </div>

        {!report.enabled ? <p className="helpText">{trans('campaign_disabled_hint')}</p> : null}

        {report.users.length === 0 ? (
          <div className="RetentionMailReports-empty">{trans('audience_empty')}</div>
        ) : (
          <div className="RetentionMailReports-scroll">
            <table className="RetentionMailTable">
              <thead>
                <tr>
                  <th>{trans('col_recipient')}</th>
                  <th>{trans(scope === 'digest' ? 'col_joined' : 'col_last_seen')}</th>
                  <th>{trans('col_actions')}</th>
                </tr>
              </thead>
              <tbody>
                {report.users.map((user) => (
                  <tr key={user.userId}>
                    <td>
                      <div className="RetentionMailTable-name">{user.username || '#' + user.userId}</div>
                      <div className="RetentionMailTable-email">{user.email}</div>
                    </td>
                    <td className="RetentionMailTable-time">{(scope === 'digest' ? user.joinedAt : user.lastSeenAt) ?? '—'}</td>
                    <td>
                      <Button
                        className="Button Button--text RetentionMailTable-cancel"
                        loading={this.busy === scope + ':' + user.userId}
                        disabled={this.busy !== ''}
                        onclick={() => this.change(user.userId, scope, true)}
                      >
                        {trans(scope === 'digest' ? 'cancel_digest' : 'cancel_inactive')}
                      </Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        {report.pageCount > 1 ? (
          <div className="RetentionMailReports-pagination">
            <Button
              className="Button Button--text"
              disabled={report.page <= 1 || this.busy !== ''}
              onclick={() => this.gotoPage(scope, report.page - 1)}
            >
              {trans('prev_page')}
            </Button>
            <span>{trans('page_of', { page: report.page, total: report.pageCount })}</span>
            <Button
              className="Button Button--text"
              disabled={report.page >= report.pageCount || this.busy !== ''}
              onclick={() => this.gotoPage(scope, report.page + 1)}
            >
              {trans('next_page')}
            </Button>
          </div>
        ) : null}
      </div>
    );
  }

  private suppressedCard(rows: SuppressedRow[]): Mithril.Children {
    return (
      <div className="RetentionMailReports-card" key="suppressed">
        <div className="RetentionMailReports-cardHead">
          <strong>{trans('suppressed_title')}</strong>
          <span className="RetentionMailReports-count">{trans('history_total', { count: rows.length })}</span>
        </div>
        <p className="helpText">{trans('suppressed_help')}</p>

        {rows.length === 0 ? (
          <div className="RetentionMailReports-empty">{trans('suppressed_empty')}</div>
        ) : (
          <div className="RetentionMailReports-scroll">
            <table className="RetentionMailTable">
              <thead>
                <tr>
                  <th>{trans('col_recipient')}</th>
                  <th>{trans('col_scope')}</th>
                  <th>{trans('col_actions')}</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <tr key={row.userId}>
                    <td>
                      <div className="RetentionMailTable-name">{row.username || '#' + row.userId}</div>
                      <div className="RetentionMailTable-email">{row.email}</div>
                    </td>
                    <td>
                      {row.inactiveOptOut ? <span className="RetentionMailBadge RetentionMailBadge--inactive">{trans('campaign_inactive')}</span> : null}
                      {row.digestDisabled ? <span className="RetentionMailBadge RetentionMailBadge--digest">{trans('campaign_digest')}</span> : null}
                    </td>
                    <td>
                      {row.inactiveOptOut ? (
                        <Button
                          className="Button Button--text"
                          loading={this.busy === 'inactive:' + row.userId}
                          disabled={this.busy !== ''}
                          onclick={() => this.change(row.userId, 'inactive', false)}
                        >
                          {trans('restore_inactive')}
                        </Button>
                      ) : null}
                      {row.digestDisabled ? (
                        <Button
                          className="Button Button--text"
                          loading={this.busy === 'digest:' + row.userId}
                          disabled={this.busy !== ''}
                          onclick={() => this.change(row.userId, 'digest', false)}
                        >
                          {trans('restore_digest')}
                        </Button>
                      ) : null}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    );
  }
}
