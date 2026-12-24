<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Panel príloh a komentárov.
 *
 * Vkladá sa na koniec detailu dokladu, karty, partnera či objednávky:
 *
 *   $NOTES_ENTITY = 'DOCUMENT';
 *   $NOTES_ID     = $id;
 *   include __DIR__ . '/../views/notes.php';
 *
 * Obsluhu POSTu rieši `pages/notes.php`, aby ju nemusela mať každá
 * obrazovka zvlášť; po uložení sa vráti presne tam, odkiaľ odišla.
 *
 * Premenné majú predponu `ntX`, lebo šablóna beží v premenných stránky
 * a nesmie jej žiadnu prepísať.
 */
$ntEntity = (string)($NOTES_ENTITY ?? '');
$ntId     = (int)($NOTES_ID ?? 0);
if ($ntEntity === '' || $ntId <= 0 || !Auth::can('attach.view')) {
    return;
}

$ntFiles = Notes::attachments($ntEntity, $ntId);
$ntComs  = Notes::comments($ntEntity, $ntId);
$ntBack  = $_SERVER['REQUEST_URI'] ?? url('dashboard');
$ntEdit  = Auth::can('attach.edit');
?>
<div class="row g-2 mt-2">
  <div class="col-lg-6">
    <div class="hx-panel h-100">
      <div class="hx-panel-head">
        <i class="fa-solid fa-paperclip"></i> Prílohy
        <?php if ($ntFiles): ?><span class="badge bg-secondary ms-1"><?= count($ntFiles) ?></span><?php endif; ?>
      </div>
      <div class="hx-panel-body">
        <?php if (!$ntFiles): ?>
          <div class="text-muted" style="font-size:12px">
            Zatiaľ nič priložené. Patrí sem dodací list, atest, faktúra od dopravcu
            alebo fotka poškodeného tovaru.
          </div>
        <?php else: ?>
          <table class="hx-grid" style="margin-bottom:8px">
            <tbody>
            <?php foreach ($ntFiles as $ntF): ?>
              <tr>
                <td style="width:26px">
                  <i class="fa-solid fa-<?= h(Notes::icon((string)$ntF['mime_type'])) ?>"></i></td>
                <td>
                  <a href="<?= url('notes', ['act' => 'file', 'id' => (int)$ntF['id']]) ?>">
                    <?= h((string)$ntF['file_name']) ?></a>
                  <?php if ((string)$ntF['note'] !== ''): ?>
                    <div style="font-size:11px;color:#6f726e"><?= h((string)$ntF['note']) ?></div>
                  <?php endif; ?>
                </td>
                <td style="width:80px" class="hx-num"><?= h(Notes::human((int)$ntF['size_bytes'])) ?></td>
                <td style="width:150px" title="<?= h(fmt_datetime($ntF['created_at'])) ?>">
                  <span style="font-size:11px;color:#6f726e">
                    <?= h((string)($ntF['author'] ?? '')) ?>,
                    <?= h(fmt_date($ntF['created_at'])) ?></span></td>
                <td style="width:34px">
                  <?php if ($ntEdit): ?>
                    <form method="post" action="<?= url('notes') ?>" class="d-inline">
                      <?= csrf_field() ?>
                      <input type="hidden" name="act" value="delfile">
                      <input type="hidden" name="id" value="<?= (int)$ntF['id'] ?>">
                      <input type="hidden" name="back" value="<?= h($ntBack) ?>">
                      <button class="btn btn-sm btn-outline-danger py-0 px-1" title="Odobrať prílohu"
                              data-confirm="Naozaj odobrať prílohu <?= h((string)$ntF['file_name']) ?>?">
                        <i class="fa-solid fa-xmark"></i></button>
                    </form>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>

        <?php if ($ntEdit): ?>
          <form method="post" action="<?= url('notes') ?>" enctype="multipart/form-data"
                class="row g-1 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="addfile">
            <input type="hidden" name="entity" value="<?= h($ntEntity) ?>">
            <input type="hidden" name="entity_id" value="<?= $ntId ?>">
            <input type="hidden" name="back" value="<?= h($ntBack) ?>">
            <div class="col-md-6"><input type="file" name="file" class="form-control" required></div>
            <div class="col-md-4"><input name="note" class="form-control" maxlength="200"
                                         placeholder="krátky popis (nepovinné)"></div>
            <div class="col-md-2">
              <button class="btn btn-outline-primary w-100"><i class="fa-solid fa-upload"></i> Priložiť</button>
            </div>
            <div class="col-12">
              <div class="text-muted" style="font-size:11px">
                Najviac 10 MB. PDF, obrázky, Office, CSV, XML a ZIP.
              </div>
            </div>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="hx-panel h-100">
      <div class="hx-panel-head">
        <i class="fa-solid fa-comments"></i> Komentáre
        <?php if ($ntComs): ?><span class="badge bg-secondary ms-1"><?= count($ntComs) ?></span><?php endif; ?>
      </div>
      <div class="hx-panel-body">
        <?php if ($ntEdit): ?>
          <form method="post" action="<?= url('notes') ?>" class="mb-2">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="addcomment">
            <input type="hidden" name="entity" value="<?= h($ntEntity) ?>">
            <input type="hidden" name="entity_id" value="<?= $ntId ?>">
            <input type="hidden" name="back" value="<?= h($ntBack) ?>">
            <textarea name="body" class="form-control" rows="2" maxlength="4000"
                      placeholder="Odkaz pre kolegu – čo sa stalo, na čo si dať pozor…"></textarea>
            <div class="d-flex gap-2 align-items-center mt-1">
              <button class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-plus"></i> Pridať</button>
              <label style="font-size:12px"><input type="checkbox" name="pinned" value="1">
                pripnúť navrch</label>
            </div>
          </form>
        <?php endif; ?>

        <?php if (!$ntComs): ?>
          <div class="text-muted" style="font-size:12px">Zatiaľ bez komentárov.</div>
        <?php endif; ?>

        <?php foreach ($ntComs as $ntC): ?>
          <div class="hx-note<?= (int)$ntC['is_pinned'] ? ' pinned' : '' ?>">
            <div class="hx-note-head">
              <?php if ((int)$ntC['is_pinned']): ?><i class="fa-solid fa-thumbtack"></i><?php endif; ?>
              <strong><?= h((string)($ntC['author'] ?? 'neznámy')) ?></strong>
              <span><?= h(fmt_datetime($ntC['created_at'])) ?></span>
              <?php if ($ntEdit || (int)$ntC['created_by'] === Auth::id()): ?>
                <span class="ms-auto d-flex gap-1">
                  <?php if ($ntEdit): ?>
                    <form method="post" action="<?= url('notes') ?>" class="d-inline">
                      <?= csrf_field() ?>
                      <input type="hidden" name="act" value="pin">
                      <input type="hidden" name="id" value="<?= (int)$ntC['id'] ?>">
                      <input type="hidden" name="back" value="<?= h($ntBack) ?>">
                      <button class="btn btn-sm btn-outline-secondary py-0 px-1"
                              title="<?= (int)$ntC['is_pinned'] ? 'Odopnúť' : 'Pripnúť navrch' ?>">
                        <i class="fa-solid fa-thumbtack"></i></button>
                    </form>
                  <?php endif; ?>
                  <form method="post" action="<?= url('notes') ?>" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="delcomment">
                    <input type="hidden" name="id" value="<?= (int)$ntC['id'] ?>">
                    <input type="hidden" name="back" value="<?= h($ntBack) ?>">
                    <button class="btn btn-sm btn-outline-danger py-0 px-1" title="Zmazať komentár"
                            data-confirm="Zmazať komentár?">
                      <i class="fa-solid fa-xmark"></i></button>
                  </form>
                </span>
              <?php endif; ?>
            </div>
            <div class="hx-note-body"><?= nl2br(h((string)$ntC['body'])) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>
