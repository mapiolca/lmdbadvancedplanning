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
$taskUrl = DOL_URL_ROOT.'/projet/tasks/task.php?id=';
$projectUrl = DOL_URL_ROOT.'/projet/card.php?id=';
$langs->load('lmdbadvancedplanning@lmdbadvancedplanning');
llxHeader('', 'Planning des chantiers', '', '', 0, 0,
    array('/lmdbadvancedplanning/js/planning.js?v='.filemtime(__DIR__.'/js/planning.js')),
    array('/lmdbadvancedplanning/css/planning.css?v='.filemtime(__DIR__.'/css/planning.css')));
?>
<section class="lmdb-planning" id="lmdb-planning"
    data-api="<?php echo dol_escape_htmltag($api); ?>"
    data-task-url="<?php echo dol_escape_htmltag($taskUrl); ?>"
    data-project-url="<?php echo dol_escape_htmltag($projectUrl); ?>"
    data-today="<?php echo dol_print_date(dol_now(), '%Y-%m-%d', 'tzuser'); ?>">
    <header class="lmdb-header">
        <h1>Planning des chantiers</h1>
        <div class="lmdb-actions">
            <a href="<?php echo dol_escape_htmltag($list); ?>">Liste des tâches</a>
            <button type="button" class="button" id="lmdb-fullscreen" aria-controls="lmdb-planning"
                data-exit="<?php echo dol_escape_htmltag($langs->transnoentities('LmdbPlanningExitFullscreen')); ?>"><?php echo $langs->trans('LmdbPlanningFullscreen'); ?></button>
        </div>
    </header>
    <div class="lmdb-toolbar">
        <div class="lmdb-period" aria-label="Période affichée">
            <button type="button" class="button" data-shift="-28" aria-label="Période précédente">‹</button>
            <label for="lmdb-from">À partir du</label>
            <input id="lmdb-from" type="date">
            <button type="button" class="button" data-shift="28" aria-label="Période suivante">›</button>
            <button type="button" class="button" id="lmdb-today">Aujourd’hui</button>
        </div>
        <div class="lmdb-actions">
            <button type="button" class="button" id="lmdb-discard" disabled>Annuler les modifications</button>
            <button type="button" class="button button-save" id="lmdb-save" disabled>Enregistrer</button>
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
