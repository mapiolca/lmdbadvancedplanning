<?php
/* Copyright (C) 2026 Pierre Ardoin <developpeur@lesmetiersdubatiment.fr> */

/** Resolve the authorized project site once. Never expose addresses or coordinates in forecast responses. */
final class LmdbSiteWeather
{
	private $db;
	private $user;
	private int $entity;
	private array $points = [];
	private array $forecasts = [];

	public function __construct($db, $user, int $entity)
	{
		$this->db = $db;
		$this->user = $user;
		$this->entity = $entity;
	}

	/** @return array{latitude:float,longitude:float}|null */
	private function location(int $id, ?string $place): ?array
	{
		$user = $this->user;
		if ($id < 1 || !isModEnabled('lmdbzoning') || !isModEnabled('societe') || !isModEnabled('projet')
			|| !$user->hasRight('lmdbzoning','lmdbzoning','read') || !$user->hasRight('societe','lire')
			|| !$user->hasRight('societe','contact','lire') || (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))) return null;
		require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
		require_once __DIR__.'/projectsite.class.php';
		if (!dol_include_once('/lmdbzoning/class/geocoder.class.php') || !method_exists('LmdbZoningGeocoder','getCachedCoordinates')) return null;
		$project = new Project($this->db);
		if ($project->fetch($id) <= 0 || (int) $project->entity !== $this->entity || $project->restrictedProjectArea($user,'read') <= 0) return null;
		$site = LmdbProjectSite::read($project,$user,$this->entity)['source'];
		if (!$site || (!$site->address && !$site->town)) return null;
		if ($place !== null && $place !== dol_trunc(str_replace([chr(10),chr(13)],' ',$site->getFullAddress(0, ', ')),60)) return null;
		$address = ['address'=>$site->address,'town'=>$site->town,'zip'=>$site->zip,'country_code'=>$site->country_code];
		$geo = new LmdbZoningGeocoder($this->db);
		$key = $geo->getAddressHash($address);
		if (!array_key_exists($key,$this->points)) {
			$point = $geo->getCachedCoordinates($address,$this->entity);
			if (!$point && $user->hasRight('lmdbzoning','lmdbzoning','geocode') && getDolGlobalInt('LMDBZONING_GEOCODER_ENABLED')) {
				$resolved = $geo->geocode($address,$this->entity);
				if ($resolved['status'] === LmdbZoningGeocoder::STATUS_OK && $geo->hasValidCoordinates($resolved)) $point = $resolved;
			}
			$this->points[$key] = $point;
		}
		return $this->points[$key];
	}

	/** Coordinates of an authorized, validated visit, for a frozen monitoring window. */
	public function watchPoint(array $job): ?array
	{
		global $conf;
		$user = $this->user;
		if ($this->entity < 1 || $this->entity !== (int) $conf->entity || !$user->id || $user->socid
			|| !isModEnabled('lmdbweather') || !$user->hasRight('lmdbweather','forecast','read')) return null;
		return $this->mapPoint($job);
	}

	/** Same authorised project resolution for maps, independent of the forecast module. */
	public function mapPoint(array $job): ?array
	{
		global $conf;
		if ($this->entity<1 || $this->entity!==(int) $conf->entity || !$this->user->id || $this->user->socid) return null;
		if (isset($job['latitude'],$job['longitude'])) return ['latitude'=>$job['latitude'],'longitude'=>$job['longitude']];
		if (!isset($job['latitude']) && !isset($job['longitude']) && is_int($job['projectId'] ?? null)) {
			return $this->location($job['projectId'],$job['place'] ?? null);
		}
		return null;
	}

	/** @return array<string,mixed> */
	public function forecast(array $job, int $from, int $to): array
	{
		global $conf;
		$user = $this->user;
		$missing = ['reason'=>'noForecast','hours'=>[]];
		if ($this->entity < 1 || $this->entity !== (int) $conf->entity || !$user->id || $user->socid
			|| !isModEnabled('lmdbweather') || !$user->hasRight('lmdbweather','forecast','read')) return $missing;
		try {
			$now = dol_now();
			if ($to <= $now || $from >= $now+30*86400 || !dol_include_once('/lmdbweather/class/lmdbweather.class.php')
				|| !method_exists('LmdbWeather','getForecast') || !LmdbWeather::capabilities()['Forecast']) return $missing;
			$point = $this->watchPoint($job);
			if (!$point) return ['reason'=>'noLocation','hours'=>[]];
			$key = sprintf('%.4F:%.4F:%d:%d',$point['latitude'],$point['longitude'],$from,$to);
			if (!isset($this->forecasts[$key])) {
				$this->forecasts[$key] = (new LmdbWeather($this->db))->getForecast($user,(float) $point['latitude'],(float) $point['longitude'],
					max($from,$now-86390),min($to,$now+30*86400));
			}
			return $this->forecasts[$key];
		} catch (Throwable $e) {
			dol_syslog('LMDB planning weather unavailable',LOG_WARNING);
			return $missing;
		}
	}

	/** @return array<string,array<string,mixed>> */
	public function prepare(array $day): array
	{
		$forecasts = [];
		$start = new DateTimeImmutable($day['date'],new DateTimeZone($day['timezone']));
		foreach ($day['jobs'] as $job) {
			if (!in_array('forecast',array_column($job['services'] ?? [],'weather'),true)) continue;
			$f = $this->forecast($job,$start->getTimestamp(),$start->modify('+1 day')->getTimestamp());
			$f['hours'] = array_column($f['hours'],null,'time');
			$forecasts[$job['id']] = $f;
		}
		return $forecasts;
	}

	/** Local workday or exact visit interval [start, end), including partial hours. No inference of sunshine from missing rain. */
	public static function days(array $forecast, DateTimeZone $zone, ?int $start = null, ?int $end = null): array
	{
		$days = [];
		foreach ($forecast['hours'] as $hour) {
			$local = (new DateTimeImmutable('@'.$hour['time']))->setTimezone($zone);
			if ($start !== null && $end !== null) {
				if ($hour['time'] + 3600 <= $start || $hour['time'] >= $end) continue;
			} elseif ((int) $local->format('G') < 8 || (int) $local->format('G') >= 18) {
				continue;
			}
			$date = $local->format('Y-m-d');
			$code = $hour['weatherCode'] ?? null;
			$kind = match (true) {
				($hour['thunder'] ?? null) === true => 8,
				in_array($code,[71,73,75,77,85,86],true) => 7,
				($hour['precipitationMm'] ?? 0)>0 || ($code >= 51 && $code <= 82) => 6,
				in_array($code,[45,48],true) => 5,
				$code === 3 => 4,
				$code === 1 || $code === 2 => 3,
				$code === 0 => 2,
				default => 1,
			};
			$days[$date]['slots'][] = [$local->format('H:i'), $hour['temperatureC'] ?? null,
				$hour['precipitationMm'] ?? null, $hour['windKmh'] ?? null, $hour['gustKmh'] ?? null];
			$days[$date]['kind'] = max($days[$date]['kind'] ?? 0,$kind);
			foreach (['temperatureC','precipitationMm','windKmh','gustKmh'] as $measure) {
				if (isset($hour[$measure])) $days[$date][$measure][] = $hour[$measure];
			}
		}
		return $days;
	}

	/** Freeze only the forecast overlapping each visit, never client-supplied values. */
	public static function attachForecasts(array &$route, array $day, array $forecasts): void
	{
		$zone = new DateTimeZone($day['timezone']);
		$midnight = new DateTimeImmutable($day['date'],$zone);
		foreach ($route['stops'] as $i=>$stop) {
			if (!isset($forecasts[$stop['id']])) continue;
			$start = $midnight->setTime(intdiv($stop['begin'],60),$stop['begin']%60)->getTimestamp();
			$end = $start+60*($stop['time']-$stop['begin']);
			$summary = self::days($forecasts[$stop['id']],$zone,$start,$end);
			$route['stops'][$i]['forecast'] = $summary[$day['date']] ?? null;
		}
	}
}
