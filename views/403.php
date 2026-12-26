<?php defined('WMS_BOOTSTRAPPED') || exit;
/* $DENY_REASON = dôvod z licencie; $DENY_PERM = chýbajúce právo roly (z index.php alebo stránky) */
$denyLic  = (string)($DENY_REASON ?? '');
$denyOther = (string)($DENIED_REASON ?? '');
$denyPerm = (string)($DENY_PERM ?? '');
$permName = '';
if ($denyPerm !== '') {
    try {
        $permName = (string)DB::val('SELECT name FROM permissions WHERE code = :c', ['c' => $denyPerm], '');
    } catch (Throwable) {
    }
}
?><div class="hx-panel">
  <div class="text-center p-5">
    <i class="fa-solid fa-<?= $denyLic !== '' ? 'file-contract' : 'shield-virus' ?>" style="font-size:56px;color:#c0392b"></i>
    <?php if ($denyLic !== ''): ?>
      <h4 class="mt-3">Nie je v licencii</h4>
      <p class="text-muted"><?= h($denyLic) ?></p>
    <?php elseif ($denyOther !== ''): ?>
      <h4 class="mt-3">Prístup zamietnutý</h4>
      <p class="text-muted"><?= h($denyOther) ?></p>
    <?php else: ?>
      <h4 class="mt-3">Prístup zamietnutý</h4>
      <p class="text-muted">Vaša rola <strong><?= h(Auth::roleName()) ?></strong> nemá
        <?= $denyPerm !== '' ? 'právo <strong>' . h($permName ?: $denyPerm) . '</strong> <code>' . h($denyPerm) . '</code>' : 'oprávnenie na túto operáciu' ?>.<br>
        Pridať ho môže správca v <em>Správa systému → Roly</em>.</p>
    <?php endif; ?>
    <a href="<?= url('dashboard') ?>" class="btn btn-sm btn-primary"><i class="fa-solid fa-house"></i> Späť na prehľad</a>
  </div>
</div>
