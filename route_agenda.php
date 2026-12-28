<?php
$res = @include __DIR__.'/../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../main.inc.php';
if (!$res) exit('Dolibarr unavailable');

if (!isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet') || (int) ($conf->entity ?? 0) <= 0 || (int) $user->id <= 0 || $user->socid
	|| (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))) {
	accessforbidden();
}
$tab = 'agenda';
require __DIR__.'/lib/route_tab.inc.php';
