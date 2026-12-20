import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import DigestSubscriptionToggle from './components/DigestSubscriptionToggle';
import type SettingsPage from 'flarum/forum/components/SettingsPage';

app.initializers.add('lcoy-retention-mail', () => {
  // The digest switch lives with the user's other notification controls
  // (right after the notification grid), not in a section of its own — it
  // is an email preference like the rest of them.
  //
  // SettingsPage is a lazily loaded module, so it cannot be imported at the
  // top level (it is not registered yet when the extension boots). Passing the
  // module path as a string makes `extend` wait for it via flarum.reg.onLoad.
  extend<SettingsPage, 'notificationsItems'>('flarum/forum/components/SettingsPage', 'notificationsItems', function (items) {
    items.add('lcoy-retention-mail.digest', <DigestSubscriptionToggle />, 80);
  });
});
