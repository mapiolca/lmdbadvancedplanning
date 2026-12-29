<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */
require_once __DIR__.'/dailyroute.class.php';

final class LmdbRouteWatch
{
	public string $output = '';
	public string $error = '';
	private DoliDB $db;
	private const WEEK = 604800;
	private const URGENT = 172800;

	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	public static function available(): bool
	{
		return isModEnabled('lmdbadvancedplanning') && isModEnabled('projet') && isModEnabled('cron')
			&& isModEnabled('lmdbweather') && dol_include_once('/lmdbweather/class/lmdbweather.class.php')
			&& method_exists('LmdbWeather','getScheduledForecast') && LmdbWeather::capabilities()['Forecast'];
	}

	public function registered(int $entity): ?bool
	{
		$res = $this->db->query("SELECT status FROM ".MAIN_DB_PREFIX."cronjob WHERE entity=".$entity." AND module_name='lmdbadvancedplanning' AND label='LmdbWatchJob'");
		if (!$res || !($row = $this->db->fetch_object($res))) return null;
		return (int) $row->status === 1;
	}

	/** Freeze only forecast rules of scheduled visits, never excluded alternatives. */
	public static function windows(array $day, array $stops, LmdbSiteWeather $sites, int $now): array
	{
		$jobs = array_column($day['jobs'],null,'id');
		$date = new DateTimeImmutable($day['date'],new DateTimeZone($day['timezone']));
		$windows = [];
		foreach ($stops as $stop) {
			$job = $jobs[$stop['id']];
			$start = $date->setTime(intdiv($stop['begin'],60),$stop['begin']%60)->getTimestamp();
			if ($start <= $now) continue;
			foreach ($job['services'] ?? [] as $i=>$rule) {
				if (($rule['weather'] ?? '') !== 'forecast') continue;
				$point = $sites->watchPoint($job);
				if (!$point) throw new RuntimeException('noLocation');
				$windows[] = [$job['id'],$i,$start,$start+60*($stop['time']-$stop['begin']),
					$point['latitude'],$point['longitude'],array_intersect_key($rule,['rain'=>1,'wind'=>1,'gust'=>1,'effect'=>1])];
			}
		}
		if (!$windows) throw new RuntimeException('noWindow');
		return $windows;
	}

	/** Called after loadDraft has checked the owner, linked projects and staff. */
	public function configure(LmdbPlanningRoute $draft, User $user, int $expected, array $windows): void
	{
		global $conf;
		$db = $this->db;
		$entity = (int) $conf->entity;
		$id = (int) $draft->id;
		if ($entity < 1 || $id < 1 || !$user->id || $user->socid || (int) $draft->entity !== $entity
			|| (int) $draft->revision !== $expected || (!$user->hasRight('projet','creer') && !$user->hasRight('projet','all','creer'))
			|| ($windows && (!self::available() || !$user->hasRight('lmdbweather','forecast','read')))) throw new RuntimeException('conflict');
		$table = MAIN_DB_PREFIX.'lmdbplanning_watch';
		$scope = 'entity='.$entity.' AND fk_route='.$id;
		if (!$db->begin()) throw new RuntimeException('draft');
		try {
			$res = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'lmdbplanning_route WHERE entity='.$entity.' AND rowid='.$id
				.' AND revision='.$expected.' AND status IN (0,1) AND fk_user_creat='.(int) $user->id.' FOR UPDATE');
			if (!$res || !$db->fetch_object($res)) throw new RuntimeException('conflict');
			$res = $db->query('SELECT revision FROM '.$table.' WHERE '.$scope.' FOR UPDATE');
			if (!$res) throw new RuntimeException('draft');
			$old = $db->fetch_object($res);
			if ($windows && $old && (int) $old->revision === $expected) throw new RuntimeException('conflict');
			if (!$db->query('DELETE FROM '.$table.' WHERE '.$scope)) throw new RuntimeException('draft');
			foreach ($windows as [$slot,$index,$start,$end,$lat,$lon,$rule]) {
				$sql = "INSERT INTO ".$table." (entity,fk_route,revision,slot_code,service_index,starts_at,ends_at,latitude,longitude,thresholds)"
					." VALUES (".$entity.",".$id.",".$expected.",'".$db->escape($slot)."',".(int) $index.",".(int) $start.",".(int) $end.","
					.sprintf('%.4F,%.4F',$lat,$lon).",'".$db->escape(json_encode($rule,JSON_THROW_ON_ERROR))."')";
				if (!$db->query($sql)) throw new RuntimeException('draft');
			}
			if (!$db->commit()) throw new RuntimeException('draft');
		} catch (Throwable $e) {
			$db->rollback();
			throw $e;
		}
	}

	/** Missing data cannot clear a known hazard. At most one event per evaluation. */
	public static function transition(int $now, int $start, array $reading, int $previous, bool $wasUrgent, bool $wasUncertain): ?array
	{
		if ($start <= $now || $start-$now > self::WEEK) return null;
		$urgent = $start-$now <= self::URGENT;
		$uncertain = $reading['missing'] || $reading['status'] === 'unknown';
		$severity = ['safe'=>0,'unknown'=>0,'risk'=>1,'blocked'=>2][$reading['status']];
		if ($uncertain) $severity = max($severity,$previous);
		$event = null;
		if ($severity > $previous) $event = $previous ? 'Worse' : 'New';
		elseif (!$severity && $previous) $event = 'Clear';
		elseif ($urgent && ((!$wasUrgent && $severity) || ($uncertain && (!$wasUrgent || !$wasUncertain)))) $event = 'Soon';
		return compact('severity','uncertain','urgent','event');
	}

	/** Native scheduler only. The tracing account does not authorize or filter jobs. */
	public function run(): int
	{
		global $conf,$langs;
		$entity = (int) ($conf->entity ?? 0);
		$this->output = $this->error = '';
		if ($entity < 1 || !self::available()) {
			$this->error = 'LMDB Weather unavailable';
			return 1;
		}
		$langs->load('lmdbadvancedplanning@lmdbadvancedplanning');
		$weather = new LmdbWeather($this->db);
		$now = dol_now();
		$last = $checked = $alerts = $unknown = $errors = 0;
		$join = MAIN_DB_PREFIX.'lmdbplanning_watch w INNER JOIN '.MAIN_DB_PREFIX.'lmdbplanning_route r'
			.' ON r.entity=w.entity AND r.rowid=w.fk_route AND r.revision=w.revision AND r.status IN (0,1)';
		$where = ' WHERE w.entity='.$entity.' AND w.starts_at>'.$now.' AND w.starts_at<='.($now+self::WEEK);
		do {
			$res = $this->db->query('SELECT w.*,r.fk_user_creat FROM ' .$join.$where.' AND w.rowid>'.$last.' ORDER BY w.rowid LIMIT 100');
			if (!$res) {
				$errors++;
				break;
			}
			$count = 0;
			while ($row = $this->db->fetch_object($res)) {
				$count++;
				$last = (int) $row->rowid;
				try {
					$start = (int) $row->starts_at;
					$end = (int) $row->ends_at;
					$f = $weather->getScheduledForecast((float) $row->latitude,(float) $row->longitude,$start,$end);
					$f['hours'] = array_column($f['hours'],null,'time');
					$reading = LmdbDailyRoute::evaluateWeather(json_decode($row->thresholds,true,8,JSON_THROW_ON_ERROR),$f,$start,$end);
					$state = self::transition($now,$start,$reading,(int) $row->severity,(bool) $row->urgent,(bool) $row->uncertain);
					if (!$state) continue;
					// Compare-and-set after the network call. Never deliver twice or on a stale revision.
					$set = 'w.checked_at='.$now.',w.severity='.$state['severity'].',w.urgent='.(int) $state['urgent'].',w.uncertain='.(int) $state['uncertain'];
					if ($state['event']) $set .= ",w.last_event='".$this->db->escape($state['event'])."',w.event_at=".$now;
					$sql = 'UPDATE '.$join.' SET '.$set.$where
						.' AND w.rowid='.$last.' AND w.checked_at='.(int) $row->checked_at.' AND w.checked_at<'.$now;
					$updated = $this->db->query($sql);
					if (!$updated) throw new RuntimeException('watch');
					if ($this->db->affected_rows($updated) !== 1) continue;
					$checked++;
					$unknown += (int) $state['uncertain'];
					if ($state['event']) {
						$alerts++;
						$this->notify($row,$state);
					}
				} catch (Throwable $e) {
					$errors++;
					dol_syslog('LMDB watch failed row '.$last,LOG_ERR);
				}
			}
		} while ($count === 100);
		$this->output = $langs->transnoentities('LmdbWatchResult',$checked,$alerts,$unknown,$errors);
		if ($errors) $this->error = $this->output;
		return $errors ? 1 : 0;
	}

	private function notify(object $row, array $state): void
	{
		global $langs;
		$owner = (int) $row->fk_user_creat;
		if ($owner < 1) throw new RuntimeException('owner');
		$urgent = $state['urgent'] && $state['event'] !== 'Clear';
		$title = $langs->transnoentities('LmdbWatchJob');
		$message = $langs->transnoentities('LmdbWatch'.$state['event']).($urgent ? ' · '.$langs->transnoentities('LmdbWatch48') : '');
		$path = '/lmdbadvancedplanning/routes.php';
		$query = '?id='.(int) $row->fk_route.'#visit-'.rawurlencode($row->slot_code);
		$failed = false;
		if (getDolGlobalInt('LMDBADVANCEDPLANNING_WATCH_HUB')) {
			$failed = !isModEnabled('notifhub') || !dol_include_once('/notifhub/class/notifhubapi.class.php') || !is_callable(['NotifHubApi','push'])
				|| NotifHubApi::push($this->db,'lmdbadvancedplanning',$state['event']==='Clear'?'success':'warning',$title,$message,
					dol_buildpath($path,1).$query,$owner,'fa-cloud',(int) $urgent) <= 0;
		}
		// Forecast changes are not route CRUD. Notify::send would broadcast to object subscribers.
		if (getDolGlobalInt('LMDBADVANCEDPLANNING_WATCH_MAIL')) {
			require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';
			$target = new User($this->db);
			$from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM');
			if ($target->fetch($owner)<=0 || !$target->statut || $target->socid || !$from || !isValidEmail($target->email)) throw new RuntimeException('recipient');
			$mail = new CMailFile($title,$target->email,$from,$message."\n".dol_buildpath($path,2).$query);
			if ($mail->error || !$mail->sendfile()) $failed = true;
		}
		if ($failed) throw new RuntimeException('delivery');
	}
}
