<?php
/** Pure daily simulation. All times after normalisation are local minutes. */
final class LmdbDailyRoute
{
	/** @param array<string,mixed> $route Only an explicit choice may leave visits for another day. */
	public static function validationKey(array $route, bool $selected = false): string
	{
		if (empty($route['stops']) || (!$selected && !empty($route['excluded'])) || isset($route['error'])) return '';
		$plan = [$route['order'], $route['team'], $route['return'], $route['unknown'], $route['excluded'] ?? []];
		foreach ($route['stops'] as $stop) {
			$plan[] = [$stop['id'],$stop['arrive'],$stop['begin'],$stop['time'],$stop['risk']];
		}
		return hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));
	}

	const MODES = ['balanced'=>[40,40,20], 'travel'=>[70,20,10], 'due'=>[20,70,10]];
	private $day;
	private $jobs = [];
	private $locks = [];
	private $weights;
	private $limit;
	private $attempts = 0;
	private $partial = false;

	private static function check(bool $ok, string $field): void
	{
		if (!$ok) throw new InvalidArgumentException($field);
	}

	private static function number($value, string $field, int $min = 0, int $max = 1440): int
	{
		self::check(is_int($value) && $value >= $min && $value <= $max, $field);
		return $value;
	}

	private static function text($v, string $field): string
	{
		self::check(is_string($v) && trim($v) !== '' && strlen($v) <= 180 && !preg_match('/[[:cntrl:]<>]/', $v), $field);
		return trim($v);
	}

	private static function id($id): string
	{
		self::check(is_string($id) && preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,47}$/D', $id) === 1, 'id');
		return $id;
	}

	private static function date($date): string
	{
		self::check(is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]), 'date');
		return $date;
	}

	private static function clock($v): int
	{
		self::check(is_string($v) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/D', $v, $m), 'time');
		return (int)$m[1]*60+(int)$m[2];
	}

	private static function ranges($ranges): array
	{
		self::check(is_array($ranges) && count($ranges) <= 16, 'ranges');
		$out = [];
		foreach ($ranges as $pair) {
			self::check(is_array($pair) && count($pair) === 2, 'range');
			$a = self::clock($pair[0] ?? null);
			$b = self::clock($pair[1] ?? null);
			self::check($a < $b, 'range');
			$out[] = [$a,$b];
		}
		sort($out);
		return $out;
	}

	/** @var array<string,array<int,array<string,mixed>>> */
	private array $rules = [];
	private array $forecasts;
	private DateTimeImmutable $midnight;

	/** Forecasts are provided by the server, never by the submitted scenario. */
	public function __construct(array $data, int $entity, int $limit = 6000, array $forecasts = [])
	{
		self::check(($data['version'] ?? null) === 1 && $entity > 0 && ($data['entity'] ?? null) === $entity, 'entity');
		$this->limit = self::number($limit, 'limit', 1, 20000);
		$date = self::date($data['date'] ?? null);
		$zone = new DateTimeZone(self::text($data['timezone'] ?? null, 'timezone'));
		$today = new DateTimeImmutable($date, $zone);
		$this->midnight = $today;
		$this->forecasts = $forecasts;
		$start = self::clock($data['start'] ?? null);
		$end = self::clock($data['end'] ?? null);
		$tolerance = self::number($data['tolerance'] ?? 0, 'tolerance');
		self::check($tolerance%15 === 0, 'tolerance');
		self::check($start < $end && $end+$tolerance < 1440, 'hours');
		foreach ($zone->getTransitions($today->getTimestamp(), $today->modify('+1 day')->getTimestamp()) ?: [] as $i=>$transition) {
			if (!$i) continue;
			$minute = (int)(($transition['ts']-$today->getTimestamp())/60);
			self::check($end+$tolerance < $minute-60 || $start >= $minute+60, 'DST');
		}
		$breaks = self::ranges($data['breaks'] ?? []);
		$last = $start;
		foreach ($breaks as [$a,$b]) {
			self::check($a >= $last && $b <= $end, 'breaks');
			$last = $b;
		}
		$mode = self::text($data['mode'] ?? null, 'mode');
		$weights = $mode === 'custom' ? ($data['weights'] ?? null) : (self::MODES[$mode] ?? null);
		self::check(is_array($weights) && array_keys($weights) === [0,1,2], 'mode');
		foreach ($weights as $w) self::number($w, 'weights', 0, 100);
		self::check(array_sum($weights) === 100, 'weights');
		$this->weights = $weights;
		$staff = [];
		self::check(is_array($data['staff'] ?? null) && count($data['staff']) <= 80, 'staff');
		foreach ($data['staff'] as $member) {
			$id = self::id($member['id'] ?? null);
			self::check(!isset($staff[$id]), 'staff');
			$staff[$id] = ['name'=>self::text($member['name'] ?? null,'staff'), 'free'=>self::ranges($member['free'] ?? []), 'busy'=>self::ranges($member['busy'] ?? [])];
		}
		ksort($staff);
		$matrix = $data['matrix'] ?? null;
		self::check(is_array($matrix), 'matrix');
		foreach ($matrix as $from=>$line) {
			self::id($from);
			self::check(is_array($line), 'matrix');
			foreach ($line as $to=>$minutes) {
				self::id($to);
				if ($minutes !== null) self::number($minutes, 'matrix');
			}
		}
		$depot = self::text($data['depot'] ?? null, 'depot');
		$source = self::text($data['source'] ?? null, 'source');
		$this->day = compact('date','start','end','breaks','tolerance','matrix','staff','depot','source');
		self::check(is_array($data['jobs'] ?? null) && count($data['jobs']) <= 50, 'jobs');
		$seen = [];
		foreach ($data['jobs'] as $row) {
			$id = self::id($row['id'] ?? null);
			$origin = self::id($row['origin'] ?? 'manual');
			$key = $origin.':'.self::id($row['need'] ?? $id);
			self::check(!isset($this->jobs[$id]) && !isset($seen[$key]) && $id !== 'D' && ($row['entity'] ?? $entity) === $entity, 'identity');
			$seen[$key] = true;
			$name = self::text($row['name'] ?? null, 'name');
			$place = self::text($row['place'] ?? $name, 'place');
			$due = isset($row['due']) ? self::date($row['due']) : null;
			$late = $due ? (int)(new DateTimeImmutable($due,$zone))->diff($today)->format('%r%a') : null;
			$lock = isset($row['lock']) ? self::clock($row['lock']) : null;
			if ($lock !== null) $this->locks[$id] = $lock;
			$windows = self::ranges($row['windows'] ?? [[$data['start'],'23:59']]);
			$status = $row['status'] ?? 'due';
			self::check(in_array($status,['urgent','due','upcoming','ineligible'],true), 'status');
			$duration = isset($row['duration']) ? self::number($row['duration'],'duration',1) : null;
			$confidence = self::text($row['confidence'] ?? 'manual','confidence');
			$amount = $row['amount'] ?? null;
			self::check($amount === null || ((is_int($amount) || is_float($amount)) && $amount >= 0 && $amount < 1e12), 'amount');
			$package = self::id($row['package'] ?? $id);
			$included = $row['included'] ?? false;
			self::check(is_bool($included), 'included');
			foreach (['latitude'=>90,'longitude'=>180] as $axis=>$bound) {
				$v = $row[$axis] ?? null;
				self::check($v === null || ((is_int($v) || is_float($v)) && is_finite($v) && abs($v) <= $bound),'coordinates');
			}
			$services = $row['services'] ?? [];
			self::check(is_array($services) && count($services) <= 24, 'services');
			$required = 1;
			$risk = 0;
			$unknown = !$services;
			$blocked = false;
			$work = [];
			$weather = [];
			foreach ($services as $service) {
				self::check(is_array($service), 'service');
				$count = self::number($service['staff'] ?? 1, 'staff', 1, PHP_INT_MAX);
				$required = max($required,$count);
				$condition = $service['weather'] ?? 'unknown';
				self::check(in_array($condition,['unknown','safe','risk','blocked','indoor','forecast'],true), 'weather');
				if ($condition === 'forecast') {
					self::check(in_array($service['effect'] ?? 'blocked',['blocked','risk'],true),'weather');
					foreach (['rain','wind','gust'] as $metric) {
						$v = $service[$metric] ?? null;
						self::check($v === null || ((is_int($v) || is_float($v)) && is_finite($v) && $v>=0 && $v<=1000),'weather');
					}
					$this->rules[$id][count($weather)] = $service;
				}
				$unknown = $unknown || $condition === 'unknown';
				$blocked = $blocked || $condition === 'blocked';
				$risk = max($risk, $condition === 'risk' ? 100 : 0);
				$weather[] = [self::text($service['name'] ?? $name,'service'),$condition];
				if (isset($service['minutes'])) $work[] = [$count,self::number($service['minutes'],'minutes',1)];
			}
			// Schedule declared work only if every service has a duration and no validated total exists.
			if ($duration === null && $work && count($work) === count($services) && $required <= count($staff)) {
				$lanes = array_fill(0,$required,0);
				rsort($work);
				foreach ($work as [$people,$minutes]) {
					sort($lanes);
					$finish = $lanes[$people-1]+$minutes;
					for ($k=0;$k<$people;$k++) $lanes[$k] = $finish;
				}
				$duration = max($lanes)+self::number($row['prep'] ?? 0,'prep');
			}
			$reason = $status === 'ineligible' ? 'ineligible' : ($blocked ? 'weather' : ($required > count($staff) ? 'staff' : ($duration === null ? 'duration' : null)));
			$isolated = $row['isolated'] ?? false;
			self::check(is_bool($isolated),'isolated');
			$this->jobs[$id] = compact('id','key','name','place','due','late','lock','windows','status','duration','confidence','amount','package','included','required','risk','unknown','weather','reason','isolated');
		}
		ksort($this->jobs);
		asort($this->locks);
	}

	/** Earliest contiguous slot, skipping breaks even during driving. */
	private function slot(int $start, int $minutes): int
	{
		foreach ($this->day['breaks'] as [$a,$b]) {
			if ($start < $b && $start+$minutes > $a) $start = $b;
		}
		return $start;
	}

	private function available(int $until): array
	{
		$team = [];
		$start = $this->day['start'];
		foreach ($this->day['staff'] as $id=>$person) {
			foreach ($person['busy'] as [$a,$b]) {
				if ($a < $until && $b > $start) continue 2;
			}
			foreach ($person['free'] as [$a,$b]) {
				if ($a <= $start && $b >= $until) {
					$team[$id] = $person['name'];
					break;
				}
			}
		}
		return $team;
	}

	/** Shared evaluation for simulation and immutable watch windows. */
	public static function evaluateWeather(array $rule, array $forecast, int $start, int $end): array
	{
		$limits = array_intersect_key($rule,['rain'=>1,'wind'=>1,'gust'=>1]);
		$peak = [];
		$missing = $storm = $exceeded = false;
		for ($t = $start-$start%3600; $t<$end; $t+=3600) {
			$h = $forecast['hours'][$t] ?? [];
			if (!isset($h['thunder']) && !isset($h['weatherCode'])) $missing = true;
			if (($h['thunder'] ?? null) === true || in_array($h['weatherCode'] ?? null,[95,96,99],true)) $storm = true;
			foreach (['rain'=>'precipitationMm','wind'=>'windKmh','gust'=>'gustKmh'] as $metric=>$key) {
				if (!isset($h[$key])) {
					if (isset($rule[$metric])) $missing = true;
					continue;
				}
				$peak[$metric] = max($peak[$metric] ?? 0,$h[$key]);
				if (isset($rule[$metric]) && $h[$key]>$rule[$metric]) $exceeded = true;
			}
		}
		$status = $storm ? 'blocked' : ($exceeded ? ($rule['effect'] ?? 'blocked') : ($missing ? 'unknown' : 'safe'));
		return compact('status','peak','limits','storm','missing');
	}

	/** Assess each outdoor service over every UTC hour intersecting the visit. */
	private function assess(array &$job, int $begin): bool
	{
		$id = $job['id'];
		if (!isset($this->rules[$id])) return true;
		$forecast = $this->forecasts[$id] ?? [];
		$start = $this->midnight->setTime(intdiv($begin,60),$begin%60)->getTimestamp();
		$end = $start + 60*$job['duration'];
		$blocked = false;
		foreach ($this->rules[$id] as $index=>$rule) {
			$details = self::evaluateWeather($rule,$forecast,$start,$end);
			$status = $details['status'];
			$missing = $details['missing'];
			$blocked = $blocked || $status === 'blocked';
			$job['unknown'] = $job['unknown'] || $missing;
			if ($status === 'risk') $job['risk'] = 100;
			$source = $forecast['source'] ?? '';
			$reason = ($forecast['reason'] ?? '') === 'noLocation' ? 'noLocation' : ($source ? 'unknownWeather' : 'noForecast');
			$job['weather'][$index] = [$job['weather'][$index][0],$status,$details + compact('source','reason')];
		}
		return !$blocked;
	}

	/** @param list<string> $order */
	public function simulate(array $order): array
	{
		self::check(count($order) <= count($this->jobs), 'order');
		$day = $this->day;
		$time = $day['start'];
		$from = 'D';
		$travel = $site = $urgent = $delay = $risk = $size = $load = $deadline = 0;
		$unknown = false;
		$stops = $fees = $seen = [];
		foreach ($this->locks as $id=>$at) {
			if (!in_array($id,$order,true)) return ['error'=>'lock','id'=>$id];
		}
		if (!$order) return ['error'=>'empty'];
		foreach ($order as $id) {
			self::check(is_string($id) && isset($this->jobs[$id]) && !isset($seen[$id]), 'order');
			$seen[$id] = true;
			$j = $this->jobs[$id];
			if ($j['reason']) return ['error'=>$j['reason'],'id'=>$id];
			$drive = $day['matrix'][$from][$id] ?? null;
			if ($drive === null) return ['error'=>'road','id'=>$id];
			$leave = $this->slot($time,$drive);
			$arrive = $leave+$drive;
			$begin = null;
			foreach ($j['windows'] as [$a,$b]) {
				$candidate = $this->slot(max($a,$arrive,$j['lock'] ?? 0),$j['duration']);
				if ($candidate+$j['duration'] <= $b && ($j['lock'] === null || $j['lock'] === $candidate)) {
					$begin = $candidate;
					break;
				}
			}
			if ($begin === null) return ['error'=>$j['lock'] === null ? 'window' : 'lock','id'=>$id,'arrival'=>$arrive,'fixed'=>$j['lock']];
			$time = $begin+$j['duration'];
			if (!$this->assess($j,$begin)) return ['error'=>'weather','id'=>$id,'alerts'=>$j['weather'],'begin'=>$begin];
			$stops[] = compact('id','drive','leave','arrive','begin','time') + ['weather'=>$j['weather'],'risk'=>$j['risk']];
			$travel += $drive;
			$site += $j['duration'];
			$size = max($size,$j['required']);
			$load += $j['duration']*$j['required'];
			$urgent += (int)($j['status'] === 'urgent');
			$delay += max(0,$j['late'] ?? 0);
			$deadline += $j['late'] === null ? 0 : 1/(1+max(0,-$j['late']));
			$risk += $j['risk'];
			$unknown = $unknown || $j['unknown'];
			if (!$j['included']) {
				$old = $fees[$j['package']] ?? null;
				if (array_key_exists($j['package'],$fees) && ($old === null || $j['amount'] === null || $old != $j['amount'])) $fees[$j['package']] = null;
				else $fees[$j['package']] = $j['amount'];
			}
			$from = $id;
		}
		$back = $day['matrix'][$from]['D'] ?? null;
		if ($back === null) return ['error'=>'roadReturn','id'=>$from];
		$return = $this->slot($time,$back)+$back;
		$overtime = max(0,$return-$day['end']);
		if ($overtime > $day['tolerance']) return ['error'=>'end','id'=>$from,'return'=>$return,'overtime'=>$overtime];
		$people = $this->available($return);
		if (count($people) < $size) return ['error'=>'availability','id'=>$from,'return'=>$return];
		$team = array_slice($people,0,$size,true);
		$travel += $back;
		$total = $return-$day['start'];
		$pause = 0;
		foreach ($day['breaks'] as [$a,$b]) $pause += max(0,min($return,$b)-$a);
		$wait = $total-$travel-$site-$pause;
		$unused = $site*$size-$load;
		$personMinutes = $site*$size;
		$amount = in_array(null,$fees,true) ? null : array_sum($fees);
		$n = count($order);
		$span = $day['end']+$day['tolerance']-$day['start'];
		$parts = [100*(1-$travel/$span),100*$deadline/$n,$unknown ? null : 100-$risk/$n];
		$score = 0;
		foreach ($parts as $i=>$part) $score += ($part ?? 0)*$this->weights[$i]/100;
		$score -= 10*$unused/($span*$size);
		$rank = [-$urgent,-$delay,-$n,-round($score,8),implode('|',$order)];
		return compact('order','stops','team','travel','site','personMinutes','unused','total','back','return','overtime','wait','pause','amount','unknown','parts','score','rank');
	}

	private static function compare(array $a, array $b): int
	{
		return $a['rank'] <=> $b['rank'];
	}

	private function explain(array $route): array
	{
		$excluded = [];
		$excludedWeather = isset($route['alerts']) ? [$route['id']=>$route['alerts']] : [];
		$order = $route['order'] ?? [];
		foreach ($this->jobs as $id=>$job) {
			if (in_array($id,$order,true)) continue;
			$reason = $job['reason'] ?: ($route['error'] ?? 'priority');
			if (!$job['reason'] && (!isset($route['error']) || $route['error'] === 'empty')) {
				$errors = [];
				for ($pos=0;$pos<=count($order);$pos++) {
					$trial = $order;
					array_splice($trial,$pos,0,[$id]);
					$check = $this->simulate($trial);
					if (!isset($check['error'])) {
						$errors = [];
						break;
					}
					if (isset($check['alerts']) && $check['id'] === $id) $excludedWeather[$id] = $check['alerts'];
					$errors[] = $check['error'];
				}
				if (!$errors) unset($excludedWeather[$id]);
				$reason = $errors ? implode(',',array_unique($errors)) : 'priority';
			}
			$excluded[$id] = $reason;
		}
		return $route+compact('excluded','excludedWeather');
	}

	/** Beam of feasible insertions with deterministic local swaps and reversals. */
	public function solve(?array $manual = null): array
	{
		$this->attempts = 0;
		$this->partial = false;
		$best = [];
		$base = array_keys($this->locks);
		$fail = $this->simulate($base);
		if ($manual !== null) {
			$fail = $this->simulate($manual);
			if (!isset($fail['error'])) $best[] = $fail;
		} else {
			$beam = [$base];
			if (!isset($fail['error'])) $best[] = $fail;
			elseif (!$base) $fail = ['error'=>'empty'];
			$ids = array_keys($this->jobs);
			$priority = function ($id) {
				$j = $this->jobs[$id];
				return [$j['status'] !== 'urgent',-($j['late'] ?? -1000000),!$j['isolated'],$id];
			};
			usort($ids,static function ($a,$b) use ($priority) { return $priority($a) <=> $priority($b); });
			$seen = [];
			while ($beam && !$this->partial) {
				$pool = [];
				foreach ($beam as $order) {
					foreach ($ids as $id) {
						if (in_array($id,$order,true) || $this->jobs[$id]['reason']) continue;
						for ($p=0;$p<=count($order);$p++) {
							$trial = $order;
							array_splice($trial,$p,0,[$id]);
							$key = implode('|',$trial);
							if (isset($seen[$key])) continue;
							if ($this->attempts >= $this->limit) {
								$this->partial = true;
								break 3;
							}
							$seen[$key] = true;
							$this->attempts++;
							$r = $this->simulate($trial);
							if (!isset($r['error'])) $pool[$key] = $r;
						}
					}
				}
				if (!$pool) break;
				uasort($pool,[self::class,'compare']);
				$front = array_slice($pool,0,8,true);
				$near = $pool;
				uasort($near,static function ($a,$b) { return [$a['travel'],$a['rank']] <=> [$b['travel'],$b['rank']]; });
				$front += array_slice($near,0,2,true);
				$best = array_merge($best,array_values($front));
				usort($best,[self::class,'compare']);
				$best = array_slice($best,0,3);
				$beam = array_column($front,'order');
				if (count($front) < count($pool)) $pruned = true;
			}
			foreach ($best as $seed) {
				$n = count($seed['order']);
				for ($i=0;$i<$n;$i++) {
					for ($j=$i+1;$j<$n;$j++) {
						$trial = $seed['order'];
						array_splice($trial,$i,$j-$i+1,array_reverse(array_slice($trial,$i,$j-$i+1)));
						$key = implode('|',$trial);
						if (isset($seen[$key])) continue;
						if ($this->attempts >= $this->limit) {
							$this->partial = true;
							break 3;
						}
						$seen[$key] = true;
						$this->attempts++;
						$r = $this->simulate($trial);
						if (!isset($r['error'])) {
							$best[] = $r;
							usort($best,[self::class,'compare']);
							$best = array_slice($best,0,3);
						}
					}
				}
			}
		}
		$result = ['routes'=>array_map([$this,'explain'],$best),'jobs'=>$this->jobs,'weights'=>$this->weights,
			'attempts'=>$this->attempts,'limited'=>$this->partial || isset($pruned),'locks'=>$this->locks];
		if (!$best) $result['failure'] = $this->explain($fail);
		return $result;
	}
}
