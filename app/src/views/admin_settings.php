<?php
/**
 * Administrator settings (FR-28).
 *
 * The Campus Security office name and the collection instructions, in both languages.
 * They live here rather than in a configuration file because they are facts about the
 * university that the university must be able to correct without a developer, and
 * because the shipped values are deliberately placeholders: this system invents no
 * building, room, gate or opening hours anywhere.
 *
 * That last point is why the placeholder warning is a meu-note at the top of the form
 * rather than a sentence somebody can scroll past: whoever opens this page has to know
 * that what is in these four boxes is a stand-in until Campus Security confirms the real
 * wording.
 *
 * @var array $values
 */
$title = t('admin.settings');
/**
 * Label, direction, and the field's OWN maximum.
 *
 * The maximum is per field because the controller's is: the two names are capped at 255 and
 * the two instruction boxes at 500. Every input here carried maxlength="500", so a 256-character
 * office name passed the browser and was then silently dropped by the controller — the page
 * came back saying it had saved, with the old value still in the box.
 */
$fields = [
    'security_office_name'            => ['admin.office_name', 'ltr', 255],
    'security_office_name_ar'         => ['admin.office_name_ar', 'rtl', 255],
    'security_office_instructions'    => ['admin.office_instructions', 'ltr', 500],
    'security_office_instructions_ar' => ['admin.office_instructions_ar', 'rtl', 500],
];

/**
 * The same four fields, grouped for the desktop layout: the two name boxes on one row,
 * the two instruction boxes on the next.
 *
 * Grouping is presentation only. Each field keeps its key, its label, its direction, its
 * id and its 500-character limit from $fields above, and the form still posts exactly the
 * same four names in the same order the controller reads them.
 */
$groups = [
    ['admin.settings_group_name',         'building-2',     ['security_office_name', 'security_office_name_ar']],
    ['admin.settings_group_instructions', 'clipboard-list', ['security_office_instructions', 'security_office_instructions_ar']],
];
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('admin.settings')) ?></h1>
    <p class="meu-muted"><?= e(t('admin.settings_intro')) ?></p>
  </div>
</div>

<div class="meu-note mb-3">
  <?= meu_icon('triangle-alert') ?>
  <div>
    <strong><?= e(t('admin.settings_placeholder_title')) ?></strong>
    <p class="meu-muted mb-0"><?= e(t('admin.settings_placeholder')) ?></p>
  </div>
</div>

<form method="post" action="<?= e(url('admin/settings')) ?>" class="meu-stack">
  <?= Csrf::field() ?>

  <?php foreach ($groups as [$groupLabel, $groupIcon, $keys]): ?>
    <section class="meu-panel meu-stack">
      <div class="meu-row">
        <span class="meu-tile"><?= meu_icon($groupIcon) ?></span>
        <div class="meu-row-body">
          <h2 class="meu-card-title"><?= e(t($groupLabel)) ?></h2>
        </div>
      </div>

      <div class="meu-grid">
        <?php foreach ($keys as $key): ?>
          <?php [$label, $dir, $max] = $fields[$key]; ?>
          <div>
            <label class="meu-label" for="f-<?= e($key) ?>"><?= e(t($label)) ?></label>
            <?php /* Each box keeps the direction of the language it holds, so the Arabic
                     value reads right-to-left even while the interface is in English and
                     the other way round. */ ?>
            <input class="meu-input" id="f-<?= e($key) ?>" name="<?= e($key) ?>" dir="<?= e($dir) ?>"
                   maxlength="<?= (int)$max ?>" value="<?= e($values[$key] ?? '') ?>">
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endforeach; ?>

  <div class="meu-tools">
    <button class="meu-button" type="submit">
      <?= meu_icon('save') ?><span><?= e(t('common.save')) ?></span>
    </button>
    <a class="meu-button meu-button--soft" href="<?= e(url('admin')) ?>">
      <?= meu_icon('arrow-left', 'meu-directional') ?><span><?= e(t('common.back')) ?></span>
    </a>
  </div>
</form>
