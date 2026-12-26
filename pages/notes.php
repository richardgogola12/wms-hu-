<?php
declare(strict_types=1);
defined('WMS_BOOTSTRAPPED') || exit;   /* len cez index.php, nie priamo */
/**
 * Obsluha príloh a komentárov.
 *
 * Nemá vlastnú obrazovku – iba prijme formulár z panela `views/notes.php`
 * a vráti sa tam, odkiaľ prišiel. Návratová adresa sa prijíma len ako
 * cesta v rámci aplikácie, nikdy ako celá adresa; inak by sa dal
 * odkazom poslať používateľ na cudzí web.
 */
$act = post_str('act') ?: get_str('act');

/* stiahnutie prílohy */
if ($act === 'file') {
    Auth::require('attach.view');
    Notes::send(get_int('id'));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(url('dashboard'));
}
csrf_verify();

/** Vráti bezpečnú návratovú adresu – len v rámci tejto aplikácie. */
$back = static function (): string {
    $b = post_str('back');
    if ($b === '' || $b[0] !== '/' || str_starts_with($b, '//') || str_contains($b, '\\') || preg_match('/[\x00-\x1F]/', $b)) {
        return url('dashboard');
    }
    return $b;
};

/* podvrhnutý druh záznamu či iná chyba vstupu = hlásenie, nie chybová stránka */
try {
    switch ($act) {
        case 'addfile':
            Auth::require('attach.edit');
            $r = Notes::addFile(post_str('entity'), post_int('entity_id'),
                                (array)($_FILES['file'] ?? []), post_str('note'));
            flash($r['ok'] ? 'success' : 'danger', $r['message']);
            break;

        case 'delfile':
            Auth::require('attach.edit');
            $r = Notes::removeFile(post_int('id'));
            flash($r['ok'] ? 'success' : 'danger', $r['message']);
            break;

        case 'addcomment':
            Auth::require('attach.edit');
            $r = Notes::addComment(post_str('entity'), post_int('entity_id'),
                                   post_str('body'), post_int('pinned') === 1);
            flash($r['ok'] ? 'success' : 'warning', $r['message']);
            break;

        case 'delcomment':
            Auth::require('attach.view');
            $r = Notes::removeComment(post_int('id'));
            flash($r['ok'] ? 'success' : 'danger', $r['message']);
            break;

        case 'pin':
            Auth::require('attach.edit');
            Notes::pinComment(post_int('id'));
            break;

        default:
            flash('warning', 'Neznáma akcia.');
    }
} catch (RuntimeException | InvalidArgumentException $e) {
    flash('danger', h($e->getMessage()));
}

redirect($back());
