import Extend from 'flarum/common/extenders';
import app from 'flarum/admin/app';
import SendHistory from './components/SendHistory';
import AudiencePreview from './components/AudiencePreview';
import PrefillDefaultTemplate from './components/PrefillDefaultTemplate';
import StatusPanel from './components/StatusPanel';

// Priorities (ItemList, high to low) give the settings page its three groups:
// win-back campaign, weekly digest, sending limits. The `_label` and `_help`
// keys live in locale/{en,zh-Hans}.yml under lcoy-retention-mail.admin.settings.

// All five template slots accept the placeholders {username} {forum_title}
// {forum_url} {login_url} — and {unsubscribe_url} in the body slots. Empty
// template values fall back to the translated defaults server-side, which is
// why the subject fields show the default as a placeholder instead.
//
// Flarum's translator runs every message through ICU MessageFormat, where
// {foo} is an interpolation placeholder and an unresolved one renders as
// `{undefined}`. Passing the placeholder names back as their own literal
// values makes the help text display `{username}` etc. as intended.
const PLACEHOLDERS: Record<string, string> = {
  username: '{username}',
  forum_title: '{forum_title}',
  forum_url: '{forum_url}',
  login_url: '{login_url}',
  unsubscribe_url: '{unsubscribe_url}',
  theme_color: '{theme_color}',
  theme_color_contrast: '{theme_color_contrast}',
};

const t = (key: string) => app.translator.trans(`lcoy-retention-mail.admin.settings.${key}`, PLACEHOLDERS);
// MultiSelect/Select options need plain strings, not rich-text Vnode arrays.
const tText = (key: string): string => app.translator.trans(`lcoy-retention-mail.admin.settings.${key}`, PLACEHOLDERS, true);

const extender = new Extend.Admin();

// -- Runtime status --------------------------------------------------------
// 面板置顶：管理员打开设置页第一眼就能确认扩展是正常、冷却、停止还是配额受限。
extender.customSetting(() => <StatusPanel />, 110);

// -- Win-back campaign ---------------------------------------------------
extender.customSetting(() => <h3 className="RetentionMailSettings-heading">{t('group_inactive_label')}</h3>, 100);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.inactive.enabled',
    type: 'bool',
    label: t('inactive_enabled_label'),
    help: t('inactive_enabled_help'),
  }),
  99
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.inactive.days_threshold',
    type: 'number',
    label: t('inactive_days_threshold_label'),
    help: t('inactive_days_threshold_help'),
    min: 1,
  }),
  98
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.inactive.min_registered_days',
    type: 'number',
    label: t('inactive_min_registered_days_label'),
    help: t('inactive_min_registered_days_help'),
    min: 0,
  }),
  97
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.inactive.exclude_groups',
    type: 'text',
    label: t('inactive_exclude_groups_label'),
    help: t('inactive_exclude_groups_help'),
    placeholder: '1,3',
  }),
  96
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.inactive.subject',
    type: 'text',
    label: t('inactive_subject_label'),
    help: t('inactive_subject_help'),
  }),
  95
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.inactive.body_html',
    type: 'textarea',
    label: t('inactive_body_html_label'),
    help: t('inactive_body_html_help'),
    rows: 6,
  }),
  94
);
// 留空时实际发送的是内置默认模板；把它直接填进编辑框（不额外占栏位），
// 否则管理员只看到一个空文本框，无从判断默认长什么样。
extender.customSetting(function (this: any) {
  return <PrefillDefaultTemplate adminPage={this} setting="lcoy-retention-mail.inactive.body_html" slot="inactiveBody" />;
}, 93);

// -- Weekly digest --------------------------------------------------------
extender.customSetting(() => <h3 className="RetentionMailSettings-heading">{t('group_digest_label')}</h3>, 90);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.digest.enabled',
    type: 'bool',
    label: t('digest_enabled_label'),
    help: t('digest_enabled_help'),
  }),
  89
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.digest.send_day',
    type: 'select',
    label: t('digest_send_day_label'),
    help: t('digest_send_day_help'),
    options: {
      0: tText('day_0'),
      1: tText('day_1'),
      2: tText('day_2'),
      3: tText('day_3'),
      4: tText('day_4'),
      5: tText('day_5'),
      6: tText('day_6'),
    },
    default: '1',
  }),
  88
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.digest.send_hour',
    type: 'number',
    label: t('digest_send_hour_label'),
    help: t('digest_send_hour_help'),
    min: 0,
    max: 23,
  }),
  87
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.digest.default_opt_in',
    type: 'bool',
    label: t('digest_default_opt_in_label'),
    help: t('digest_default_opt_in_help'),
  }),
  86
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.digest.sections',
    type: 'select',
    multiple: true,
    json: true,
    label: t('digest_sections_label'),
    help: t('digest_sections_help'),
    options: {
      followed_discussions: tText('section_followed_discussions'),
      active_discussions: tText('section_active_discussions'),
      interactions: tText('section_interactions'),
      stats: tText('section_stats'),
    },
    default: '["followed_discussions","active_discussions","interactions","stats"]',
  }),
  85
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.digest.max_discussions',
    type: 'number',
    label: t('digest_max_discussions_label'),
    help: t('digest_max_discussions_help'),
    min: 1,
  }),
  84
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.digest.subject',
    type: 'text',
    label: t('digest_subject_label'),
    help: t('digest_subject_help'),
  }),
  83
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.digest.intro_html',
    type: 'textarea',
    label: t('digest_intro_html_label'),
    help: t('digest_intro_html_help'),
    rows: 3,
  }),
  82
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.digest.footer_html',
    type: 'textarea',
    label: t('digest_footer_html_label'),
    help: t('digest_footer_html_help'),
    rows: 3,
  }),
  81
);

// -- Shared sending limits --------------------------------------------------
extender.customSetting(() => <h3 className="RetentionMailSettings-heading">{t('group_rate_label')}</h3>, 80);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.rate.batch_size',
    type: 'number',
    label: t('rate_batch_size_label'),
    help: t('rate_batch_size_help'),
    min: 1,
  }),
  79
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.rate.seconds_between_batches',
    type: 'number',
    label: t('rate_seconds_between_batches_label'),
    help: t('rate_seconds_between_batches_help'),
    min: 0,
  }),
  78
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.rate.max_per_minute',
    type: 'number',
    label: t('rate_max_per_minute_label'),
    help: t('rate_max_per_minute_help'),
    min: 0,
  }),
  77
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.rate.max_per_hour',
    type: 'number',
    label: t('rate_max_per_hour_label'),
    help: t('rate_max_per_hour_help'),
    min: 0,
  }),
  76
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.rate.max_per_day',
    type: 'number',
    label: t('rate_max_per_day_label'),
    help: t('rate_max_per_day_help'),
    min: 0,
  }),
  75
);

// -- Dedicated SMTP ---------------------------------------------------------
// 开启后召回/周报改走这里配置的独立 SMTP 账号，Flarum 核心邮件仍使用
// 站点自己的发信配置，两套通道互不影响。
extender.customSetting(() => <h3 className="RetentionMailSettings-heading">{t('group_smtp_label')}</h3>, 74);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.smtp.enabled',
    type: 'bool',
    label: t('smtp_enabled_label'),
    help: t('smtp_enabled_help'),
  }),
  73
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.smtp.host',
    type: 'text',
    label: t('smtp_host_label'),
    help: t('smtp_host_help'),
  }),
  72
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.smtp.port',
    type: 'number',
    label: t('smtp_port_label'),
    help: t('smtp_port_help'),
    min: 1,
    max: 65535,
  }),
  71
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.smtp.encryption',
    type: 'select',
    label: t('smtp_encryption_label'),
    help: t('smtp_encryption_help'),
    options: {
      tls: tText('smtp_encryption_tls'),
      ssl: tText('smtp_encryption_ssl'),
      none: tText('smtp_encryption_none'),
    },
    default: 'tls',
  }),
  70
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.smtp.username',
    type: 'text',
    label: t('smtp_username_label'),
    help: t('smtp_username_help'),
  }),
  69
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.smtp.password',
    type: 'password',
    label: t('smtp_password_label'),
    help: t('smtp_password_help'),
  }),
  68
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.smtp.from_address',
    type: 'text',
    label: t('smtp_from_address_label'),
    help: t('smtp_from_address_help'),
  }),
  67
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.smtp.from_name',
    type: 'text',
    label: t('smtp_from_name_label'),
    help: t('smtp_from_name_help'),
  }),
  66
);
extender.setting(
  () => ({
    setting: 'lcoy-retention-mail.smtp.verify_peer',
    type: 'bool',
    label: t('smtp_verify_peer_label'),
    help: t('smtp_verify_peer_help'),
  }),
  65
);

// -- Reports ----------------------------------------------------------------
// 两个只读面板挂在设置项之后。它们各自通过扩展的 api 端点取数，因此不参与
// 设置表单的保存流程——"保存"按钮只负责上面的设置，这里的数据是实时的。
extender.customSetting(() => <SendHistory />, 60);
extender.customSetting(() => <AudiencePreview />, 59);

export default [extender];
