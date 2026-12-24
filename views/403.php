<?php defined('WMS_BOOTSTRAPPED') || exit; ?><div class="hx-panel">
  <div class="text-center p-5">
    <i class="fa-solid fa-shield-virus" style="font-size:56px;color:#c0392b"></i>
    <h4 class="mt-3">Prístup zamietnutý</h4>
    <p class="text-muted">Na túto operáciu nemáte pridelené oprávnenie.<br>
       Vaša rola: <strong><?= h(Auth::roleName()) ?></strong>. Obráťte sa na administrátora systému.</p>
    <a href="<?= url('dashboard') ?>" class="btn btn-sm btn-primary"><i class="fa-solid fa-house"></i> Späť na prehľad</a>
  </div>
</div>
