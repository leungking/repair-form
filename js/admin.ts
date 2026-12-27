import app from 'flarum/admin/app';

app.initializers.add('leungking-repair-form-admin', () => {
  const t = (key: string) => {
    try {
      return (app as any).translator.trans('leungking-repair-form.admin.settings.' + key);
    } catch (e) {
      return key;
    }
  };

  try {
    (app as any).registry
      .for('leungking-repair-form')
      .registerSetting({ setting: 'hooey-repair-form.parent_tag_slug', label: t('parent_tag_slug_label'), help: t('parent_tag_slug_help'), type: 'text' })
      .registerSetting({ setting: 'hooey-repair-form.status_pending_slug', label: t('status_pending_slug_label'), type: 'text' })
      .registerSetting({ setting: 'hooey-repair-form.status_processing_slug', label: t('status_processing_slug_label'), type: 'text' })
      .registerSetting({ setting: 'hooey-repair-form.status_done_slug', label: t('status_done_slug_label'), type: 'text' })
      .registerSetting({ setting: 'hooey-repair-form.handler_group_name', label: t('handler_group_name_label'), help: t('handler_group_name_help'), type: 'text' })
      .registerSetting({ setting: 'hooey-repair-form.handler_group_id', label: t('handler_group_id_label'), help: t('handler_group_id_help'), type: 'text' })
      .registerSetting({ setting: 'hooey-repair-form.require_verified', label: t('require_verified_label'), help: t('require_verified_help'), type: 'bool' })
      .registerSetting({ setting: 'hooey-repair-form.public_progress', label: t('public_progress_label'), help: t('public_progress_help'), type: 'bool' })
      .registerSetting({ setting: 'hooey-repair-form.public_guest', label: t('public_guest_label'), help: t('public_guest_help'), type: 'bool' });
  } catch (e) {
    // Settings still exist with defaults; self-check endpoint shows
    // the resolved values even if this registration API changes.
  }
});
