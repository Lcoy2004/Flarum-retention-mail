import app from 'flarum/admin/app';

export { default as extend } from './extend';

app.initializers.add('lcoy-retention-mail', () => {
  // Every setting is registered declaratively via the Extend.Admin()
  // extender in ./extend.tsx — nothing to do imperatively here.
});
