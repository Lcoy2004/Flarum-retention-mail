import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import type Mithril from 'mithril';
import { endpoint, setSuppressed, type CampaignChoice } from '../api';

interface HistoryRow {
  id: number;
  userId: number;
  username: string;
  email: string;
  campaign: CampaignChoice;
  status: 'sent' | 'failed';
  error: string | null;
  sentAt: string | null;
}

interface HistoryPayload {
  rows: HistoryRow[];
  total: number;
  page: number;
  pageCount: number;
}

const trans = (key: string, params: Record<string, unknown> = {}) => app.translator.trans(`lcoy-retention-mail.admin.reports.${key}`, params);

/**
 * 后台「发送历史」：send_log 的分页列表。
 *
 * 每行可以提供"取消该用户推送"——取消的是这一行对应的那一类邮件，
 * 而不是一刀切两类，避免管理员为了停掉召回把周报也搭进去。
 * 历史本身只增不改，取消后已发生的记录仍然保留，这正是审计的意义。
 */
export default class SendHistory extends Component {
  private rows: HistoryRow[] = [];
  private total = 0;
  private page = 1;
  private pageCount = 1;
  private campaign = '';
  private status = '';
  private loading = true;
  private loadFailed = false;
  private busyUser = 0;
  /** 本次浏览中已取消的「用户:活动」组合，避免同一个按钮被重复点击。 */
  private cancelled = new Set<string>();

  oninit(vnode: Mithril.Vnode): void {
    super.oninit(vnode);
    void this.load();
  }

  private async load(): Promise<void> {
    this.loading = true;
    this.loadFailed = false;

    try {
      const data = (await app.request({
        method: 'GET',
        url: endpoint('history', { page: this.page, campaign: this.campaign, status: this.status }),
      })) as unknown as HistoryPayload;

      this.rows = data.rows;
      this.total = data.total;
      this.page = data.page;
      this.pageCount = data.pageCount;
    } catch {
      this.loadFailed = true;
      this.rows = [];
    } finally {
      this.loading = false;
      m.redraw();
    }
  }

  private filter(key: 'campaign' | 'status', value: string): void {
    this[key] = value;
    this.page = 1;
    void this.load();
  }

  private goto(page: number): void {
    if (page < 1 || page > this.pageCount || page === this.page) return;

    this.page = page;
    void this.load();
  }

  private async cancel(row: HistoryRow): Promise<void> {
    this.busyUser = row.userId;
    m.redraw();

    try {
      await setSuppressed(row.userId, row.campaign, true);
      this.cancelled.add(row.userId + ':' + row.campaign);
      app.alerts.show({ type: 'success' }, trans('cancelled'));
    } catch {
      // 失败提示由 Flarum 的请求层统一弹出。
    } finally {
      this.busyUser = 0;
      m.redraw();
    }
  }

  view(): Mithril.Children {
    return (
      <div className="RetentionMailReports">
        <h3 className="RetentionMailSettings-heading">{trans('history_title')}</h3>
        <p className="helpText">{trans('history_help')}</p>

        <div className="RetentionMailReports-filters">
          <select className="FormControl" value={this.campaign} onchange={(e: Event) => this.filter('campaign', (e.target as HTMLSelectElement).value)}>
            <option value="">{trans('filter_all_campaigns')}</option>
            <option value="inactive">{trans('campaign_inactive')}</option>
            <option value="digest">{trans('campaign_digest')}</option>
          </select>

          <select className="FormControl" value={this.status} onchange={(e: Event) => this.filter('status', (e.target as HTMLSelectElement).value)}>
            <option value="">{trans('filter_all_status')}</option>
            <option value="sent">{trans('status_sent')}</option>
            <option value="failed">{trans('status_failed')}</option>
          </select>

          <span className="RetentionMailReports-count">{trans('history_total', { count: this.total })}</span>
        </div>

        {this.loading ? <div className="RetentionMailReports-empty">{trans('loading')}</div> : null}

        {!this.loading && this.loadFailed ? <div className="RetentionMailReports-empty">{trans('load_failed')}</div> : null}

        {!this.loading && !this.loadFailed && this.rows.length === 0 ? <div className="RetentionMailReports-empty">{trans('history_empty')}</div> : null}

        {!this.loading && !this.loadFailed && this.rows.length > 0 ? (
          <div className="RetentionMailReports-scroll">
            <table className="RetentionMailTable">
              <thead>
                <tr>
                  <th>{trans('col_time')}</th>
                  <th>{trans('col_campaign')}</th>
                  <th>{trans('col_recipient')}</th>
                  <th>{trans('col_status')}</th>
                  <th>{trans('col_actions')}</th>
                </tr>
              </thead>
              <tbody>
                {this.rows.map((row) => (
                  <tr key={row.id}>
                    <td className="RetentionMailTable-time">{row.sentAt ?? '—'}</td>
                    <td>
                      <span className={'RetentionMailBadge RetentionMailBadge--' + row.campaign}>
                        {row.campaign === 'digest' ? trans('campaign_digest') : trans('campaign_inactive')}
                      </span>
                    </td>
                    <td>
                      <div className="RetentionMailTable-name">{row.username || '#' + row.userId}</div>
                      <div className="RetentionMailTable-email">{row.email}</div>
                    </td>
                    <td>
                      <span className={'RetentionMailBadge RetentionMailBadge--' + row.status}>
                        {row.status === 'sent' ? trans('status_sent') : trans('status_failed')}
                      </span>
                      {row.error ? <div className="RetentionMailTable-error">{row.error}</div> : null}
                    </td>
                    <td>
                      {this.cancelled.has(row.userId + ':' + row.campaign) ? (
                        <span className="RetentionMailTable-cancelState">{trans('cancelled_state')}</span>
                      ) : (
                        <Button
                          className="Button Button--text RetentionMailTable-cancel"
                          loading={this.busyUser === row.userId}
                          disabled={this.busyUser !== 0}
                          onclick={() => this.cancel(row)}
                        >
                          {trans('cancel_user')}
                        </Button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : null}

        {this.pageCount > 1 ? (
          <div className="RetentionMailReports-pagination">
            <Button className="Button Button--text" disabled={this.page <= 1} onclick={() => this.goto(this.page - 1)}>
              {trans('prev_page')}
            </Button>
            <span>{trans('page_of', { page: this.page, total: this.pageCount })}</span>
            <Button className="Button Button--text" disabled={this.page >= this.pageCount} onclick={() => this.goto(this.page + 1)}>
              {trans('next_page')}
            </Button>
          </div>
        ) : null}
      </div>
    );
  }
}
