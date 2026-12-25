<?php

require __DIR__.'/../../main.inc.php';
require_once __DIR__.'/class/planningboard.class.php';

try {
    $mine = GETPOST('mode', 'aZ09') === 'mine';
    $board = new LmdbPlanningBoard($db, $user, (int) $conf->entity, GETPOSTINT('id'), (string) GETPOST('ref', 'alphanohtml'), $mine);
} catch (RuntimeException $error) {
    if ($error->getCode() === 403) {
        accessforbidden($error->getMessage());
    }
    http_response_code(500);
    exit('Le planning est indisponible.');
}

$projectId = $board->projectId();
$api = dol_buildpath('/lmdbadvancedplanning/api.php', 1).'?id='.$projectId.($mine ? '&mode=mine' : '');
$list = DOL_URL_ROOT.'/projet/tasks.php'.($projectId ? '?id='.$projectId : '');
$langs->load('lmdbadvancedplanning@lmdbadvancedplanning');
llxHeader('', 'Planning des chantiers', '', '', 0, 0,
    array('/lmdbadvancedplanning/js/planning.js?v='.filemtime(__DIR__.'/js/planning.js')),
    array('/lmdbadvancedplanning/css/planning.css?v='.filemtime(__DIR__.'/css/planning.css')));
?>
<section class="lmdb-planning" id="lmdb-planning"
    data-root="<?php echo dol_escape_htmltag(DOL_URL_ROOT); ?>"
    data-api="<?php echo dol_escape_htmltag($api); ?>"
    data-today="<?php echo dol_print_date(dol_now(), '%Y-%m-%d', 'tzuser'); ?>">
    <header class="lmdb-header">
        <h1><?php echo img_picto('', 'project', 'class="pictofixedwidth"').$langs->trans('LmdbPlanning'); ?></h1>
        <div class="lmdb-actions">
            <a href="<?php echo dol_escape_htmltag($list); ?>">Liste des tâches</a>
            <button type="button" class="button lmdb-icon" id="lmdb-fullscreen" aria-controls="lmdb-planning"
                aria-label="<?php echo $langs->trans('LmdbPlanningFullscreen'); ?>" title="<?php echo $langs->trans('LmdbPlanningFullscreen'); ?>"
                data-exit="<?php echo $langs->trans('LmdbPlanningExitFullscreen'); ?>"><span class="fas fa-expand" aria-hidden="true"></span></button>
        </div>
    </header>
    <div class="lmdb-toolbar">
        <div class="lmdb-period" aria-label="Période affichée">
            <button type="button" class="button lmdb-icon" data-shift="-28"
                aria-label="<?php echo $langs->trans('PreviousPeriod'); ?>" title="<?php echo $langs->trans('PreviousPeriod'); ?>"><span class="fas fa-chevron-left" aria-hidden="true"></span></button>
            <label for="lmdb-from">À partir du</label>
            <input id="lmdb-from" type="date">
            <button type="button" class="button lmdb-icon" data-shift="28"
                aria-label="<?php echo $langs->trans('LmdbNextPeriod'); ?>" title="<?php echo $langs->trans('LmdbNextPeriod'); ?>"><span class="fas fa-chevron-right" aria-hidden="true"></span></button>
            <button type="button" class="button" id="lmdb-today"><?php echo $langs->trans('Today'); ?></button>
        </div>
        <div class="lmdb-actions">
            <button type="button" class="button" id="lmdb-discard" disabled title="<?php echo $langs->trans('LmdbDiscardChanges'); ?>"><?php echo $langs->trans('Cancel'); ?></button>
            <button type="button" class="button button-save lmdb-icon" id="lmdb-save" disabled
                aria-label="<?php echo $langs->trans('Save'); ?>" title="<?php echo $langs->trans('Save'); ?>"><span class="fas fa-save" aria-hidden="true"></span></button>
        </div>
    </div>
    <div class="lmdb-presence">
        <strong>Sur le planning</strong>
        <span id="lmdb-online" aria-live="polite">Connexion…</span>
    </div>
    <div id="lmdb-status" role="status" aria-live="polite"></div>
    <div id="lmdb-conflict" class="lmdb-conflict" role="alert" hidden>
        <span id="lmdb-conflict-message"></span>
        <button type="button" class="button" id="lmdb-reload">Recharger les tâches en conflit</button>
    </div>
    <div class="lmdb-scroll" tabindex="0" aria-label="Grille journalière">
        <table class="lmdb-grid" id="lmdb-grid" aria-label="Planning journalier prévu et réalisé"></table>
    </div>
    <p class="lmdb-help">L’effectif requis est repris les jours ouvrés de la tâche. Une valeur saisie dans une case « Prévu »
        le remplace pour ce jour. Effacez la case pour revenir à l’effectif par défaut. Les heures réalisées proviennent des temps saisis dans Dolibarr.</p>
    <noscript>Activez JavaScript pour afficher et modifier le planning.</noscript>
</section>
<?php
llxFooter();
$db->close();
