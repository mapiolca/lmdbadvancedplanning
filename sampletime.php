<?php
// One-shot Develop fixture. No input data from the browser, no notification triggers.
$res = @include __DIR__.'/../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../main.inc.php';
if (!$res) exit;
if (($_SERVER['HTTP_HOST'] ?? '') !== 'develop.lesmetiersdubatiment.fr' || (int)$conf->entity !== 1
	|| !isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet') || !$user->admin || $user->socid
	|| $user->login !== 'codex' || !$user->hasRight('projet','all','lire') || !$user->hasRight('projet','all','creer')
	|| !$user->hasRight('projet','creer') || !$user->hasRight('projet','time')
	|| !$user->hasRight('user','user','write') || !$user->hasRight('user','user','read')) accessforbidden();
require_once __DIR__.'/class/planningsnapshot.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/timespent.class.php';
$langs->loadLangs(['projects','users','lmdbadvancedplanning@lmdbadvancedplanning']);
$post = $_SERVER['REQUEST_METHOD']==='POST';
if ($post) {
	$token=GETPOST('token','alpha',2);
	if (!is_string($token) || !$token || !hash_equals((string)currentToken(),$token) || GETPOST('seed','alpha',2)!=='apply') accessforbidden();
}
$transaction=false;
$stage='source';
$ready=false;
$prefix=MAIN_DB_PREFIX;
$rows=function (string $sql) use ($db): array {
	$resql=$db->query($sql);
	if (!$resql) throw new RuntimeException();
	$list=[];
	while ($o=$db->fetch_object($resql)) $list[]=$o;
	$db->free($resql);
	return $list;
};
try {
	$snapshot=LmdbPlanningSnapshot::read(1);
	$day=28080;
	$times=$teams=$tasks=$used=$dates=[];
	foreach ($snapshot['years'] as $year=>[$start,$length,$totals,$jobs]) {
		$base=new DateTimeImmutable($start);
		foreach ($jobs as [$row,$name,$pair]) {
			[$pid,$tid]=$snapshot['links'][$year][$row];
			if (!is_int($pid) || !is_int($tid) || isset($tasks[$tid])) throw new RuntimeException();
			$tasks[$tid]=[$pid,$year.' · '.trim($name)];
			$teams[$tid]=[];
			foreach ($pair[1][5] as $i=>$v) {
				if (!is_numeric($v) || $v<=0) continue;
				$date=$base->modify('+'.(int)$i.' days')->format('Y-m-d');
				$left=(int)round($day*$v);
				$dates[$tid][$date]=$left;
				$order=array_unique(array_merge(array_keys($teams[$tid]),range(1,10)));
				foreach ($order as $worker) {
					$free=$day-($used[$date][$worker] ?? 0);
					if (!$free) continue;
					$seconds=min($left,$free);
					$times[$tid][$date][$worker]=$seconds;
					$used[$date][$worker]=$day-$free+$seconds;
					$teams[$tid][$worker]=true;
					$left-=$seconds;
					if (!$left) break;
				}
				if ($left) throw new RuntimeException();
			}
			$need=max(1,(int)ceil(max(array_merge([0],array_filter($pair[0][5],'is_numeric')))));
			for ($i=0;count($teams[$tid])<$need && $i<10;$i++) $teams[$tid][1+(count($tasks)+$i)%10]=true;
		}
	}
	$seconds=array_sum(array_map('array_sum',$dates));
	$count=array_sum(array_map('count',$dates));
	if (count($tasks)!==54 || $count!==284 || $seconds!==20827779) throw new RuntimeException();
	$stage='scope';
	$in=$db->sanitize(implode(',',array_keys($tasks)));
	if ($post) {
		if (!$db->begin()) throw new RuntimeException();
		$transaction=true;
	}
	$records=$rows("SELECT t.rowid,t.label,t.fk_projet,t.duration_effective FROM ".$prefix."projet_task t JOIN ".$prefix."projet p ON p.rowid=t.fk_projet WHERE t.entity=1 AND p.entity=1 AND p.public=0 AND p.fk_soc IS NULL AND t.rowid IN (".$in.") ORDER BY t.rowid".($post?' FOR UPDATE':''));
	if (count($records)!==54) throw new RuntimeException();
	foreach ($records as $r) {
		if ($tasks[$r->rowid]!==[(int)$r->fk_projet,$r->label]) throw new RuntimeException();
	}
	$stage='check';
	$logins=[];
	for ($i=1;$i<=10;$i++) $logins[($i+4).'.utilisateur']=$i;
	$accounts="SELECT rowid,login,statut,admin FROM ".$prefix."user WHERE entity=1 AND login IN ('".implode("','",array_keys($logins))."')";
	$entries="SELECT e.fk_element,e.element_date,e.element_duration,e.fk_user FROM ".$prefix."element_time e JOIN ".$prefix."projet_task t ON t.rowid=e.fk_element WHERE t.entity=1 AND e.elementtype='task' AND t.rowid IN (".$in.")";
	$contacts="SELECT c.element_id,c.fk_socpeople FROM ".$prefix."element_contact c JOIN ".$prefix."c_type_contact k ON k.rowid=c.fk_c_type_contact JOIN ".$prefix."projet_task t ON t.rowid=c.element_id WHERE t.entity=1 AND k.element='project_task' AND k.source='internal' AND k.code='TASKCONTRIBUTOR' AND c.statut=4 AND t.rowid IN (".$in.")";
	$existing=$rows($accounts);
	if (!$existing) {
		$stage='check-'.count($rows($entries)).'-'.getDolGlobalInt('PROJECT_TIMESHEET_PREVENT_AFTER_MONTHS').'-'.(int)(getDolGlobalString('MAIN_DEFAULT_WAREHOUSE_USER') && getDolGlobalString('STOCK_USERSTOCK_AUTOCREATE'));
		require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
		$limit=getDolGlobalInt('PROJECT_TIMESHEET_PREVENT_AFTER_MONTHS');
		if ($limit && dol_stringtotime(min(array_keys($used)).' 12:00:00')<dol_time_plus_duree(dol_now(),-$limit,'m')) throw new RuntimeException();
		if ($rows($entries) || (getDolGlobalString('MAIN_DEFAULT_WAREHOUSE_USER') && getDolGlobalString('STOCK_USERSTOCK_AUTOCREATE'))) throw new RuntimeException();
		foreach ($records as $r) if ((float)$r->duration_effective!==0.0) throw new RuntimeException();
		$ready=true;
		$stage='ready';
	}
	if ($post && $ready) {
		$ids=[];
		for ($i=1;$i<=10;$i++) {
			$stage='profile-'.$i;
			$u=new User($db);
			$u->entity=1;
			$u->login=($i+4).'.utilisateur';
			$u->lastname='Utilisateur';
			$u->firstname=(string)($i+4);
			$u->weeklyhours=39;
			$u->admin=0;
			if (getDolGlobalInt('USER_MAIL_REQUIRED')) $u->email=$u->login.'@example.invalid';
			if ($u->create($user,1)<=0 || $u->setValueFrom('statut',0,'user',$u->id,'int','rowid',$user,'','')<=0) throw new RuntimeException();
			$ids[$i]=(int)$u->id;
		}
		foreach ($teams as $tid=>$members) {
			$stage='task';
			$task=new Task($db);
			if ($task->fetch($tid)<=0 || (int)$task->entity!==1) throw new RuntimeException();
			$stage='contact';
			foreach ($members as $w=>$flag) if ($task->add_contact($ids[$w],'TASKCONTRIBUTOR','internal',1)<=0) throw new RuntimeException();
			$stage='time';
			foreach ($times[$tid] ?? [] as $date=>$parts) {
				foreach ($parts as $w=>$duration) {
					$entry=new TimeSpent($db);
					$entry->elementtype='task';
					$entry->fk_element=$tid;
					$entry->fk_user=$ids[$w];
					$entry->element_date=$entry->element_datehour=dol_stringtotime($date.' 12:00:00');
					$entry->element_date_withhour=0;
					$entry->element_duration=$duration;
					$entry->datec=dol_now();
					$entry->note='[TEST PRO] 39 h / 5';
					if ($entry->create($user,1)<=0) throw new RuntimeException();
				}
			}
			$stage='total';
			if (isset($dates[$tid]) && $task->setValueFrom('duration_effective',array_sum($dates[$tid]),'projet_task',$tid,'int','rowid',$user,'','')<=0) throw new RuntimeException();
		}
	}
	if (!$ready || $post) {
		$stage='profiles';
		$people=[];
		foreach ($rows($accounts) as $u) {
			if ($u->admin || $u->statut) throw new RuntimeException();
			$people[$u->rowid]=$logins[$u->login];
		}
		if (count($people)!==10) throw new RuntimeException();
		$stage='links';
		$links=0;
		foreach ($rows($contacts) as $c) {
			if (!isset($people[$c->fk_socpeople])) continue;
			$w=$people[$c->fk_socpeople];
			if (!isset($teams[$c->element_id][$w])) throw new RuntimeException();
			unset($teams[$c->element_id][$w]);
			$links++;
		}
		if (array_filter($teams)) throw new RuntimeException();
		$stage='entries';
		$lines=0;
		foreach ($rows($entries) as $e) {
			$w=$people[$e->fk_user] ?? 0;
			if (($times[$e->fk_element][$e->element_date][$w] ?? null)!==(int)$e->element_duration) throw new RuntimeException();
			unset($times[$e->fk_element][$e->element_date][$w]);
			$lines++;
		}
		foreach ($times as $list) if (array_filter($list)) throw new RuntimeException();
		$stage='totals';
		foreach ($rows("SELECT rowid,duration_effective FROM ".$prefix."projet_task WHERE entity=1 AND rowid IN (".$in.")") as $t) {
			if ((int)$t->duration_effective!==array_sum($dates[$t->rowid] ?? [])) throw new RuntimeException();
		}
		if ($transaction) {
			$stage='commit';
			if (!$db->commit()) throw new RuntimeException();
			$transaction=false;
			header('Location: '.dol_buildpath('/lmdbadvancedplanning/sampletime.php',1));
			exit;
		}
		$stage='OK '.$links.' / '.$lines;
	}
} catch (Throwable $e) {
	if ($transaction) $db->rollback();
	$ready=false;
	$stage='STOP '.$stage.' '.basename($e->getFile()).' '.$e->getLine();
}
llxHeader();
print load_fiche_titre($langs->trans('LmdbCompare'));
print '<p>'.dol_escape_htmltag($stage).' · 54 / 284 / 20 827 779 s</p>';
if ($ready && !$post) {
	print '<form method="post"><input type="hidden" name="token" value="'.newToken().'"><button name="seed" value="apply" class="button">'.$langs->trans('LmdbTimeSeed').'</button></form>';
}
llxFooter();
$db->close();
