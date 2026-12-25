<?php
/**
 * Manage users (FR-18), in the desktop kit.
 *
 * Two columns describe the same account, and the split is deliberate:
 *
 *   Access level   — role_label(), the NEUTRAL label. `Student` and `Staff` confer IDENTICAL
 *                    permissions (nothing in the application branches on either; authorization
 *                    only ever asks is_admin() or is_security()) and the signup form no longer
 *                    asks which a person is, so both read "Member". Printing a stored default
 *                    as if it were a checked affiliation would state something this system has
 *                    never verified about anybody. {@see Auth::PUBLIC_SIGNUP_ROLE}
 *   Stored value   — the raw database string, kept because support genuinely needs it: the
 *                    grant/revoke buttons in the same row act on exactly this value, so an
 *                    officer's row has to be able to say `Security`. Its heading names it as
 *                    the internal value, which is what stops it being read as a fact.
 *
 * Behaviour is untouched: the same POST to the same route, the same CSRF field, the same four
 * `action` values, and the same data-confirm questions on the two role buttons (this project's
 * content security policy blocks inline onclick, so app.js binds the confirmation from that
 * attribute — moving it would silently drop the confirmation).
 *
 * @var array $users
 */
$title = t('admin.manage_users');
?>

<div class="meu-page-head">
  <div>
    <h1 class="meu-title"><?= e(t('admin.manage_users')) ?></h1>
    <p class="meu-muted"><?= e(t('admin.users_lead')) ?></p>
  </div>
  <div class="meu-tools">
    <a class="meu-button meu-button--soft" href="<?= e(url('admin')) ?>">
      <?= meu_icon('chevron-left', 'meu-directional') ?><span><?= e(t('admin.title')) ?></span>
    </a>
  </div>
</div>

<div class="meu-note meu-admin-note">
  <?= meu_icon('info') ?>
  <div>
    <p class="mb-0"><?= e(t('admin.users_role_note')) ?></p>
    <p class="meu-muted mb-0"><?= e(t('admin.users_note')) ?></p>
  </div>
</div>

<?php if (!$users): ?>
  <?php /* A real state, not an oversight — and the only honest thing to show when the query
           came back empty. */ ?>
  <div class="meu-note">
    <?= meu_icon('inbox') ?>
    <div><strong><?= e(t('admin.users_empty')) ?></strong></div>
  </div>
<?php else: ?>
  <?php /* The wrapper scrolls, so a wide table never pushes the page sideways. */ ?>
  <div class="meu-table-wrap">
    <table>
      <caption class="visually-hidden"><?= e(t('admin.users_caption')) ?></caption>
      <thead>
        <tr>
          <th scope="col">#</th>
          <th scope="col"><?= e(t('common.name')) ?></th>
          <th scope="col"><?= e(t('common.email')) ?></th>
          <th scope="col"><?= e(t('admin.users_access')) ?></th>
          <th scope="col"><?= e(t('admin.users_role_raw')) ?></th>
          <th scope="col"><?= e(t('common.status')) ?></th>
          <th scope="col"><span class="visually-hidden"><?= e(t('common.actions')) ?></span></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($users as $u): ?>
        <?php
        // The account status is stored in English and translated only here. The role is NOT
        // translated for display any more: role_label() decides what the access column says,
        // and the stored column shows the database value as it is.
        $elevated = in_array($u['Role'], ['Admin', 'Security'], true);
        $roleIcon = match ($u['Role']) {
            'Admin'    => 'settings',
            'Security' => 'shield-check',
            default    => 'user-round',
        };
        $statusBadge = match ($u['Account_Status']) {
            'Active'    => 'meu-badge meu-good',
            'Suspended' => 'meu-badge',
            default     => 'meu-badge meu-wait',
        };
        $statusIcon = match ($u['Account_Status']) {
            'Active'    => 'circle-check',
            'Suspended' => 'circle-alert',
            default     => 'clock-3',
        };
        ?>
        <tr>
          <td class="meu-muted"><?= e(num((int)$u['User_ID'])) ?></td>
          <?php /* A name a person typed may be Arabic or Latin: dir="auto" lets the browser
                   follow its first letter, so neither is re-ordered in the other language. */ ?>
          <td dir="auto"><strong><?= e($u['Full_Name']) ?></strong></td>
          <?php /* A Latin-script address keeps its own direction inside an Arabic page. */ ?>
          <td><span dir="ltr"><?= e($u['Email']) ?></span></td>
          <td>
            <?php /* A pill marks the two roles that carry extra powers, so a privileged
                     account is findable at a glance; an ordinary member is plain text. The
                     word and the icon carry the meaning either way — never the colour. */ ?>
            <?php if ($elevated): ?>
              <span class="meu-badge"><?= meu_icon($roleIcon) ?><?= e(role_label($u['Role'])) ?></span>
            <?php else: ?>
              <span class="meu-card-meta"><?= meu_icon($roleIcon) ?><span><?= e(role_label($u['Role'])) ?></span></span>
            <?php endif; ?>
          </td>
          <?php /* The stored string itself, in a monospace face and left-to-right because it
                   is a database value rather than prose in either language. */ ?>
          <td><span class="meu-value-raw" dir="ltr"><?= e($u['Role']) ?></span></td>
          <td><span class="<?= e($statusBadge) ?>"><?= meu_icon($statusIcon) ?><?= e(t('status.' . $u['Account_Status'])) ?></span></td>
          <td>
            <?php if ($u['Role'] !== 'Admin'): ?>
              <form method="post" action="<?= e(url('admin/users')) ?>" class="meu-row-actions">
                <?= Csrf::field() ?>
                <input type="hidden" name="user_id" value="<?= (int)$u['User_ID'] ?>">
                <?php if ($u['Account_Status'] === 'Suspended'): ?>
                  <button name="action" value="activate" class="meu-button meu-button--soft meu-button--sm">
                    <?= meu_icon('circle-check') ?><span><?= e(t('admin.activate')) ?></span>
                  </button>
                <?php else: ?>
                  <button name="action" value="suspend" class="meu-button meu-button--soft meu-button--sm">
                    <?= meu_icon('lock-keyhole') ?><span><?= e(t('admin.suspend')) ?></span>
                  </button>
                <?php endif; ?>
                <?php /* Granting Campus Security is an administrator action and the only way
                         the role is ever obtained: public registration cannot produce it. */ ?>
                <?php if ($u['Role'] === 'Security'): ?>
                  <button name="action" value="revoke_security" class="meu-button meu-button--soft meu-button--sm" data-confirm="<?= e(t('admin.confirm_revoke_security')) ?>">
                    <?= meu_icon('shield-alert') ?><span><?= e(t('admin.revoke_security')) ?></span>
                  </button>
                <?php else: ?>
                  <button name="action" value="grant_security" class="meu-button meu-button--soft meu-button--sm" data-confirm="<?= e(t('admin.confirm_grant_security')) ?>">
                    <?= meu_icon('shield-check') ?><span><?= e(t('admin.grant_security')) ?></span>
                  </button>
                <?php endif; ?>
              </form>
            <?php else: ?><span class="meu-muted" aria-hidden="true">&mdash;</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
