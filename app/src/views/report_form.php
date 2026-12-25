<?php
$title = t('report.new_title');
/**
 * The one report form, for both kinds of report (FR-37 desktop restyle).
 *
 * The radio values stay English ("Lost"/"Found") because the database stores them that way
 * and public/assets/js/app.js matches on value === 'Found' to show the clue box. For the
 * same reason the wrapper below keeps its id — app.js finds it by #clue-wrap.
 *
 * @var array $categories @var array $locations
 */
// The limit is interpolated into the label so the figure the server really enforces is
// the one the student sees, in whichever language the page is rendered.
$maxUpload = UploadService::humanBytes(UploadService::effectiveMaxBytes());
?>
<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('report.new_title')) ?></h1>
    <p class="meu-muted"><?= e(t('report.form_lead')) ?></p>
  </div>
  <div class="meu-tools">
    <a class="meu-button meu-button--soft" href="<?= e(url('search')) ?>">
      <?= meu_icon('search') ?><span><?= e(t('nav.search')) ?></span>
    </a>
  </div>
</div>

<?php if (!empty($errors)): ?>
  <?php /* The controller has already translated each message through t('val.…'). */ ?>
  <div class="meu-note mb-4" role="alert">
    <?= meu_icon('triangle-alert') ?>
    <div class="meu-row-body">
      <strong><?= e(t('report.fix_errors')) ?></strong>
      <?php foreach ($errors as $er): ?><p class="meu-error mb-0"><?= e($er) ?></p><?php endforeach; ?>
    </div>
  </div>
<?php endif; ?>

<?php /* clf-once, as every other submit form that matters carries. Filing a report was
         the one form without it, so a double-click — or Back then resubmit — filed the
         same report twice, and nothing downstream deduplicates a report. */ ?>
<form class="meu-panel meu-stack clf-once" method="post" action="<?= e(url('reports/new')) ?>"
      enctype="multipart/form-data">
  <?= Csrf::field() ?>

  <fieldset>
    <legend class="meu-label"><?= e(t('report.type')) ?></legend>
    <?php /* Two real radios dressed as cards: the label wraps the input, so the whole card
             is the hit area and the arrow keys still move between the two. */ ?>
    <div class="meu-grid">
      <label class="meu-panel meu-row" for="t_lost">
        <input class="meu-checkbox" type="radio" name="report_type" id="t_lost" value="Lost" <?= (($old['report_type'] ?? '') !== 'Found') ? 'checked' : '' ?>>
        <span class="meu-tile"><?= meu_icon('scan-search') ?></span>
        <span class="meu-row-body"><strong><?= e(t('type.Lost')) ?></strong></span>
      </label>
      <label class="meu-panel meu-row" for="t_found">
        <input class="meu-checkbox" type="radio" name="report_type" id="t_found" value="Found" <?= (($old['report_type'] ?? '') === 'Found') ? 'checked' : '' ?>>
        <span class="meu-tile"><?= meu_icon('package-check') ?></span>
        <span class="meu-row-body"><strong><?= e(t('type.Found')) ?></strong></span>
      </label>
    </div>
  </fieldset>

  <?php /* dir="auto" lets the browser take the direction from what the student
           actually typed, so an Arabic title in the English interface (or the
           reverse) still shows its punctuation on the correct side. */ ?>
  <div>
    <label class="meu-label" for="title"><?= e(t('report.item_title')) ?></label>
    <div class="meu-field">
      <?= meu_icon('file-text') ?>
      <input id="title" name="title" maxlength="150" required dir="auto" value="<?= e($old['title'] ?? '') ?>">
    </div>
  </div>

  <div class="meu-grid">
    <div>
      <label class="meu-label" for="category_id"><?= e(t('common.category')) ?></label>
      <div class="meu-field">
        <?= meu_icon('package-search') ?>
        <select id="category_id" name="category_id" required>
          <option value=""><?= e(t('common.choose')) ?></option>
          <?php foreach ($categories as $c): ?>
            <option value="<?= (int)$c['Category_ID'] ?>" <?= (($old['category_id'] ?? '') == $c['Category_ID']) ? 'selected' : '' ?>><?= e(ref_name($c)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div>
      <label class="meu-label" for="location_id"><?= e(t('common.location')) ?></label>
      <div class="meu-field">
        <?= meu_icon('map-pin') ?>
        <?php /* The campus area travels with the location name so "M1" is identifiable;
                 the 16 seeded locations and their ids are untouched. */ ?>
        <select id="location_id" name="location_id" required>
          <option value=""><?= e(t('common.choose')) ?></option>
          <?php foreach ($locations as $l): ?>
            <option value="<?= (int)$l['Location_ID'] ?>" <?= (($old['location_id'] ?? '') == $l['Location_ID']) ? 'selected' : '' ?>><?= e(ref_name($l)) ?> &mdash; <?= e(ref_name($l, 'Campus_Area')) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
  </div>

  <div>
    <label class="meu-label" for="description"><?= e(t('report.public_description')) ?></label>
    <textarea class="meu-input" id="description" name="description" rows="3" required dir="auto" maxlength="<?= MatchingService::DESCRIPTION_MAX ?>"
              aria-describedby="description-help"><?= e($old['description'] ?? '') ?></textarea>
    <p class="meu-help" id="description-help"><?= e(t('report.public_hint')) ?></p>
  </div>

  <?php /* app.js shows and hides this wrapper by id, so the id must not change. The clue
           is the ownership secret: it is written here and never shown back on a card, in
           search or to an administrator, which is why it sits in its own guidance box. */ ?>
  <div id="clue-wrap">
    <div class="meu-note">
      <?= meu_icon('lock-keyhole') ?>
      <div class="meu-row-body meu-stack">
        <p class="mb-0"><?= e(t('report.clue_section')) ?></p>
        <div>
          <label class="meu-label" for="secret_clue"><?= e(t('report.secret_clue')) ?></label>
          <div class="meu-field">
            <?= meu_icon('key-round') ?>
            <input id="secret_clue" name="secret_clue" maxlength="255" dir="auto" autocomplete="off"
                   aria-describedby="secret_clue-help" value="<?= e($old['secret_clue'] ?? '') ?>">
          </div>
          <p class="meu-help" id="secret_clue-help"><?= e(t('report.secret_clue_hint')) ?></p>
        </div>
        <div>
          <label class="meu-label" for="clue_prompt"><?= e(t('report.clue_prompt')) ?></label>
          <div class="meu-field">
            <?= meu_icon('badge-help') ?>
            <input id="clue_prompt" name="clue_prompt" maxlength="150" dir="auto"
                   placeholder="<?= e(t('report.clue_prompt_ph')) ?>" value="<?= e($old['clue_prompt'] ?? '') ?>">
          </div>
        </div>
      </div>
    </div>
  </div>

  <div>
    <label class="meu-label" for="image"><?= e(t('report.image', ['max' => $maxUpload])) ?></label>
    <div class="meu-field">
      <?= meu_icon('image-plus') ?>
      <input type="file" id="image" name="image" accept="image/png,image/jpeg,image/webp"
             aria-describedby="image-help">
    </div>
    <p class="meu-help" id="image-help"><?= e(t('report.image_hint')) ?></p>
  </div>

  <div class="meu-tools">
    <button class="meu-button" type="submit">
      <?= meu_icon('send') ?><span><?= e(t('report.submit')) ?></span>
    </button>
  </div>
</form>
