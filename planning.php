<?php

$res = @include __DIR__.'/../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../main.inc.php';
if (!$res) exit;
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
$canProvision = isModEnabled('projet') && $user->admin && !$user->socid && $user->hasRight('user', 'user', 'write')
	&& $user->hasRight('projet', 'all', 'creer') && $user->hasRight('projet', 'time') && !getDolGlobalInt(LmdbAgencyTime::SETTING);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$token = GETPOST('token', 'alpha', 2);
	if (!$canProvision || !is_string($token) || !$token || !hash_equals((string) currentToken(), $token)
		|| GETPOST('agency', 'alpha', 2) !== 'create' || GETPOSTINT('target', 2) !== (int) $conf->entity) accessforbidden();
	try {
		LmdbAgencyTime::provision($db, $conf, $user, $langs->transnoentities('LmdbAgency'));
		setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
	} catch (Throwable $e) {
		setEventMessages($langs->trans('LmdbAgencyUnavailable'), null, 'errors');
	}
	header('Location: '.dol_buildpath('/lmdbadvancedplanning/planning.php', 1).'?id='.$projectId.($mine ? '&mode=mine' : ''));
	exit;
}
llxHeader('', $langs->trans('LmdbPlanning'), '', '', 0, 0,
    array('/lmdbadvancedplanning/js/planning.js?v='.filemtime(__DIR__.'/js/planning.js')),
    array('/lmdbadvancedplanning/css/planning.css?v='.filemtime(__DIR__.'/css/planning.css')));
?>
<section class="lmdb-planning" id="lmdb-planning"
    data-weather="<?php if (!$user->socid && isModEnabled('lmdbweather') && isModEnabled('lmdbzoning') && $user->hasRight('lmdbweather','forecast','read') && $user->hasRight('lmdbzoning','lmdbzoning','read')) {
		echo dol_escape_htmltag(json_encode(array_map(static fn($key)=>$langs->transnoentities('LmdbRoute_'.$key),
			['forecast','temperature','sunny','partly','cloud','fog','rain','snow','storm','wind','gust','noLocation','noForecast','weatherPeriod']),JSON_UNESCAPED_UNICODE));
	} ?>"
    data-agency="<?php echo dol_escape_htmltag($langs->transnoentities('LmdbAgency')); ?>"
    data-clear="<?php echo dol_escape_htmltag($langs->transnoentities('LmdbAgencyClear')); ?>"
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
        <a href="#" id="lmdb-expand" class="notasortlink" aria-label="<?php echo $langs->trans('ExpandAll'); ?>"><?php echo img_picto($langs->trans('ExpandAll'), 'folder-open', 'class="paddingright"'); ?><span class="hideonsmartphone"><?php echo $langs->trans('ExpandAll'); ?></span></a>
        <a href="#" id="lmdb-collapse" class="notasortlink" aria-label="<?php echo $langs->trans('UndoExpandAll'); ?>"><?php echo img_picto($langs->trans('UndoExpandAll'), 'folder', 'class="paddingright"'); ?><span class="hideonsmartphone"><?php echo $langs->trans('UndoExpandAll'); ?></span></a>
        <strong>Sur le planning</strong>
        <span id="lmdb-online" aria-live="polite">Connexion…</span>
    </div>
    <div id="lmdb-status" role="status" aria-live="polite"></div>
    <div id="lmdb-conflict" class="lmdb-conflict" role="alert" hidden>
        <span id="lmdb-conflict-message"></span>
        <button type="button" class="button" id="lmdb-reload">Recharger les tâches en conflit</button>
    </div>
    <div class="lmdb-scroll div-table-responsive-no-min" role="region" tabindex="0" aria-label="Grille journalière">
        <table class="lmdb-grid" id="lmdb-grid" aria-label="Planning journalier prévu et réalisé"></table>
    </div>
    <p class="lmdb-help">L’effectif requis est repris les jours ouvrés de la tâche. Une valeur saisie dans une case « Prévu »
        le remplace pour ce jour. Effacez la case pour revenir à l’effectif par défaut. Les heures réalisées proviennent des temps saisis dans Dolibarr.</p>
    <?php if ($canProvision) { ?>
    <form method="post" id="lmdb-provision">
        <input type="hidden" name="token" value="<?php echo newToken(); ?>">
        <input type="hidden" name="target" value="<?php echo (int) $conf->entity; ?>">
        <button class="button" type="submit" name="agency" value="create"><?php echo $langs->trans('LmdbAgencyCreate'); ?></button>
    </form>
    <?php } ?>
    <dialog id="lmdb-agency" aria-labelledby="lmdb-agency-heading">
        <form method="dialog">
            <h2 id="lmdb-agency-heading"><?php echo $langs->trans('LmdbAgency'); ?></h2>
            <p id="lmdb-agency-task"></p>
            <table class="noborder centpercent">
                <tr class="oddeven"><td><?php echo $langs->trans('LmdbEmployees'); ?></td><td class="right" id="lmdb-employees"></td></tr>
                <tr class="oddeven"><td><label for="lmdb-hours"><?php echo $langs->trans('LmdbAgency'); ?></label></td>
                    <td class="right"><input type="number" id="lmdb-hours" class="width50 right" min="0" max="9999" required> h
                    <input type="number" id="lmdb-minutes" class="width50 right" aria-label="<?php echo $langs->trans('Minutes'); ?>" min="0" max="59" required> min</td></tr>
                <tr class="liste_total"><td><?php echo $langs->trans('Total'); ?></td><td class="right" id="lmdb-worked"></td></tr>
            </table>
            <p class="warning" id="lmdb-agency-message" role="alert"></p>
            <div class="center">
                <button type="button" class="button button-cancel"><?php echo $langs->trans('Cancel'); ?></button>
                <button type="submit" class="button button-save"><?php echo $langs->trans('Save'); ?></button>
            </div>
        </form>
    </dialog>
    <noscript>Activez JavaScript pour afficher et modifier le planning.</noscript>
</section>
<?php if (isModEnabled('lmdbweather') && $user->hasRight('lmdbweather','forecast','read')) print '<small class="opacitymedium"><a href="https://open-meteo.com/en/docs/meteofrance-api" target="_blank" rel="noreferrer">Open-Meteo · Météo-France</a> / <a href="https://api.met.no/" target="_blank" rel="noreferrer">MET Norway</a> · <a href="https://creativecommons.org/licenses/by/4.0/" target="_blank" rel="noreferrer">CC BY 4.0</a></small>'; ?>
<?php
llxFooter();
$db->close();
