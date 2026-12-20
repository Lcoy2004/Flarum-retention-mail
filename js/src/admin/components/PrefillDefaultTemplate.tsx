import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import type Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import { endpoint } from '../api';

interface TemplatesPayload {
  locale: string;
  templates: Record<string, string>;
}

/**
 * 把内置默认模板直接填进正文编辑框，不额外占据任何栏位。
 *
 * 设置留空表示跟随内置默认，但空文本框让管理员无从判断默认长什么样。
 * 这里在该字段为空时填入默认原文，并把 `app.data.settings` 的基线一并
 * 更新：Flarum 用「当前值 vs app.data.settings」判断哪些设置被改动过，
 * 不同步基线的话，管理员只改一个阈值也会把预填内容一并写进数据库，
 * 模板从此不再跟随内置默认。
 *
 * 管理员清空编辑框即回到「跟随内置默认」；修改内容则照常作为自定义模板
 * 保存。本组件不渲染任何 DOM。
 */
export default class PrefillDefaultTemplate extends Component<{ adminPage: any; setting: string; slot: string }> {
  oninit(vnode: Mithril.Vnode<any, this>): void {
    super.oninit(vnode);

    const { adminPage, setting, slot } = this.attrs;
    const stream: Stream<string> = adminPage.setting(setting);

    // 已有自定义内容或管理员正在编辑时不动它。
    if (stream() !== '') {
      return;
    }

    app
      .request({ method: 'GET', url: endpoint('templates') })
      .then((data) => {
        const html = (data as unknown as TemplatesPayload).templates[slot];

        // 请求期间管理员可能已经开始输入，此时放弃填充。
        if (!html || stream() !== '') {
          return;
        }

        (app.data.settings as Record<string, string>)[setting] = html;
        stream(html);
      })
      .catch(() => {
        // 取不到默认模板时保持空框，与之前的行为一致。
      })
      .finally(() => m.redraw());
  }

  view(): Mithril.Children {
    return null;
  }
}
