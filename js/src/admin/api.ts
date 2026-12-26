import app from 'flarum/admin/app';

/**
 * 管理面板数据端点的薄封装（状态、发送历史、预计推送人群、模板等）。
 *
 * 都挂在 api 应用下（app.forum.attribute('apiUrl') 前缀），因此 CSRF 令牌、
 * 错误提示与重定向处理全部由 Flarum 的请求层负责——这里只做 URL 拼接与
 * 取消/恢复推送这一个写操作。
 */

export type CampaignScope = 'inactive' | 'digest' | 'all';

export function endpoint(path: string, query: Record<string, string | number> = {}): string {
  const params = new URLSearchParams();

  Object.entries(query).forEach(([key, value]) => {
    if (value !== '' && value !== undefined && value !== null) {
      params.set(key, String(value));
    }
  });

  const search = params.toString();

  return app.forum.attribute<string>('apiUrl') + '/retention-mail/' + path + (search ? '?' + search : '');
}

/**
 * 取消或恢复某位用户的推送。写入落在订阅伴随表，下一次运行立即生效。
 */
export async function setSuppressed(userId: number, scope: CampaignScope, suppressed: boolean): Promise<void> {
  await app.request({
    method: 'POST',
    url: endpoint('suppression'),
    body: { userId, scope, suppressed },
  });
}
