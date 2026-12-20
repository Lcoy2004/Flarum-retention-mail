import app from 'flarum/forum/app';
import Component from 'flarum/common/Component';
import Switch from 'flarum/common/components/Switch';
import type Mithril from 'mithril';

/**
 * 账户设置页的周报订阅开关。
 *
 * 完全走 Flarum 原生 users API：
 * - 初始状态来自当前会话用户的 retentionMailDigest 字段（UserResource 自定义
 *   字段，随论坛初始 payload 一并下发，无需额外请求；解析后的缺省值已在
 *   服务端按 digest.default_opt_in 计算）；
 * - 切换通过 user.save() 发起标准 PATCH /api/users/{id}；
 * - 周报在后台未启用时（forum 属性 retentionMailDigestEnabled 为 false）
 *   不显示该开关。
 */
export default class DigestSubscriptionToggle extends Component {
  saving = false;

  view(): Mithril.Children {
    if (!app.forum.attribute<boolean>('retentionMailDigestEnabled')) {
      return null;
    }

    return (
      <Switch
        className="RetentionMailDigestToggle"
        state={this.enabled()}
        onchange={this.toggle.bind(this)}
        loading={this.saving}
      >
        {app.translator.trans('lcoy-retention-mail.forum.digest_toggle_label')}
        <span className="helpText">{app.translator.trans('lcoy-retention-mail.forum.digest_toggle_help')}</span>
      </Switch>
    );
  }

  private enabled(): boolean {
    return Boolean(app.session.user?.attribute<boolean>('retentionMailDigest'));
  }

  private toggle(): void {
    const user = app.session.user;

    if (!user || this.saving) {
      return;
    }

    this.saving = true;

    user
      .save({ retentionMailDigest: !this.enabled() })
      .then(() => {
        // 保存成功且响应已写回 store（Model.save 内部处理）；这里只给反馈。
        app.alerts.show({ type: 'success' }, app.translator.trans('lcoy-retention-mail.forum.digest_toggle_saved'));
      })
      .catch(() => {
        // 失败提示由 Flarum 的请求层统一弹出，这里只负责恢复按钮状态。
      })
      .finally(() => {
        this.saving = false;
        m.redraw();
      });
  }
}
