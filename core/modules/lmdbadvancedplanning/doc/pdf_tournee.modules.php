<?php
require_once __DIR__.'/../modules_lmdbplanningroute.php';
require_once __DIR__.'/../../../../class/routesource.class.php';
require_once __DIR__.'/../../../../class/siteweather.class.php';
require_once __DIR__.'/../../../../class/routeavailability.class.php';
require_once __DIR__.'/../../../../class/routeprintmap.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/pdf.lib.php';

class pdf_tournee extends ModelePDFLmdbPlanningRoute
{
	public $name = 'tournee';
	public $type = 'pdf';

	public function write_file($object, $outputlangs, $srctemplatepath = '', $hidedetails = 0, $hidedesc = 0, $hideref = 0)
	{
		global $user,$conf,$mysoc;
		if (!$object instanceof LmdbPlanningRoute || $user->socid || !$user->id || !isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet')
			|| (!$user->hasRight('projet','creer') && !$user->hasRight('projet','all','creer'))
			|| (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))
			|| !isset(self::liste_modeles($this->db)['tournee'])) return -1;
		$entity = (int) $conf->entity;
		$availability = new LmdbRouteAvailability($this->db,$user,$entity);
		$people = $availability->candidates();
		$data = $object->loadDraft((int) $object->id,$user,$entity,$people);
		$day = (new LmdbManualRouteV1($data,$entity,date_default_timezone_get()))->day();
		$siteWeather = new LmdbSiteWeather($this->db,$user,$entity);
		if ((int) $object->status === 1) {
			$route = $data['confirmedRoute'];
			$result = ['jobs'=>array_column($data['jobs'],null,'id')];
		} else {
			$day['staff'] = $availability->apply($day['staff'],$day['date'],$people);
			$forecasts = $siteWeather->prepare($day);
			$result = (new LmdbDailyRoute($day,$entity,6000,$forecasts))->solve($data['order'] ?? null);
			$route = $result['routes'][0] ?? null;
			if ($route) LmdbSiteWeather::attachForecasts($route,$day,$forecasts);
		}
		if (!$route || !$route['stops']) return -1;

		$dir = $object->documentDirectory();
		if (dol_mkdir($dir)<0 || !is_dir($dir)) return -1;
		$file = $dir.'/'.dol_sanitizeFileName($object->ref).'.pdf';
		$preview = $file.'_preview.png';
		if (is_link($file) || is_link($preview)) return -1;
		$outputlangs->loadLangs(array('lmdbadvancedplanning@lmdbadvancedplanning','main','other'));
		$tr = static fn($key) => $outputlangs->transnoentities('LmdbRoute_'.$key);
		$clock = static fn($m) => sprintf('%02d:%02d',intdiv($m,60),$m%60);
		$pdf = pdf_getInstance('A4');
		$pdf->setPrintHeader(false);
		$pdf->setPrintFooter(false);
		$pdf->SetMargins(14,14,14);
		$pdf->SetAutoPageBreak(true,40);
		$font = pdf_getPDFFont($outputlangs);
		$foot = static function ($intermediate) use ($pdf,$outputlangs,$mysoc,$object) {
			// The native footer writes inside the margin reserved for it.
			$pdf->SetAutoPageBreak(false,0);
			try {
				pdf_pagefoot($pdf,$outputlangs,'',$mysoc,12,14,297,$object,0,$intermediate,210);
			} finally {
				$pdf->SetAutoPageBreak(true,40);
			}
		};
		$page = static function () use ($pdf,$font,$outputlangs,$object,$mysoc) {
			$pdf->AddPage();
			$pdf->SetFont($font,'B',14);
			$pdf->MultiCell(182,9,$outputlangs->convToOutputCharset($outputlangs->transnoentities('LmdbRouteCard').' '.$object->ref.' · '.$outputlangs->transnoentities((int) $object->status === 1 ? 'LmdbValidated' : 'Draft').' · '.dol_print_date($object->route_date,'day',false,$outputlangs)),0,'L');
			$pdf->SetFont($font,'',10);
			$pdf->MultiCell(182,6,$outputlangs->convToOutputCharset($mysoc->name.' · '.$pdf->getPage()),0,'L');
		};
		$page();
		$line = static function ($text,$bold=false) use ($pdf,$font,$page,$foot,$outputlangs) {
			foreach (explode("\n",$text) as $part) {
				$pdf->SetFont($font,$bold ? 'B' : '',10);
				$content = $outputlangs->convToOutputCharset($part);
				if ($pdf->GetY()+max(7,$pdf->getStringHeight(182,$content))>254) {
					$foot(1);
					$page();
					$pdf->SetFont($font,$bold ? 'B' : '',10);
				}
				$pdf->MultiCell(182,6,$content,0,'L');
			}
		};
		if (!(int) $object->status) $line($tr('notice'));
		$line($tr('depot').' · '.$day['depot'],true);
		$line($tr('team').' · '.implode(', ',$route['team']));
		$line($tr('start').' '.$day['start'].'    '.$tr('return').' '.$clock($route['return']).'    '.$tr('travel').' '.$clock($route['travel']).'    '.$tr('site').' '.$clock($route['site']),true);
		$credits = [];
		$conditions = [1=>'unknownWeather',2=>'sunny',3=>'partly',4=>'cloud',5=>'fog',6=>'rain',7=>'snow',8=>'storm'];
		$jobs = array_column($day['jobs'],null,'id');
		$points = [null];
		if (!$hidedetails) {
			try {
				if (isset($day['depotId']) && isModEnabled('lmdbzoning') && $user->hasRight('lmdbzoning','lmdbzoning','read')
					&& dol_include_once('/lmdbzoning/class/geocoder.class.php') && method_exists('LmdbZoningGeocoder','getCachedCoordinates')) {
					$address = explode(' — ',$day['depot'],2)[1] ?? '';
					if ($address !== '') {
						$geo = new LmdbZoningGeocoder($this->db);
						$point = $geo->getCachedCoordinates(['address'=>$address],$entity);
						if ($point === null && getDolGlobalInt('LMDBZONING_GEOCODER_ENABLED') && $user->hasRight('lmdbzoning','lmdbzoning','geocode')) {
							$point = $geo->geocode(['address'=>$address],$entity);
							if ($point['status']!==LmdbZoningGeocoder::STATUS_OK || ($point['confidence_score'] ?? 0)<0.65) $point = null;
						}
						$points[0] = $point;
					}
				}
			} catch (Throwable $e) {
				dol_syslog('LMDB depot location unavailable',LOG_WARNING);
			}
			foreach ($route['stops'] as $stop) {
				try {
					$points[] = $siteWeather->mapPoint($jobs[$stop['id']]);
				} catch (Throwable $e) {
					$points[] = null;
				}
			}
			if (array_filter(array_slice($points,1))) {
				$paths = LmdbRoutePrintMap::roads($points,$this->db,$user);
				if ($pdf->GetY()+83>254) {
					$foot(1);
					$page();
				}
				$line($tr('routeMap'),true);
				$top = $pdf->GetY();
				LmdbRoutePrintMap::draw($pdf,$font,$top,$points,$paths);
				$pdf->SetFont($font,'B',9);
				$pdf->SetXY(120,$top);
				$pdf->Cell(76,6,$outputlangs->convToOutputCharset($tr('weather').' · '.$tr('arrival')));
				$pdf->SetFont($font,'',8);
				foreach (array_slice($route['stops'],0,10) as $i=>$stop) {
					$f = $stop['forecast'] ?? [];
					$label = $tr($conditions[$f['kind'] ?? 1]);
					$temp = isset($f['temperatureC']) ? round(max($f['temperatureC'])).' °C' : '—';
					$pdf->SetXY(120,$top+6+5*$i);
					$pdf->Cell(76,5,$outputlangs->convToOutputCharset(($i+1).'    '.$clock($stop['arrive']).'    '.$label.'    '.$temp),0,0,'L',false,'',1);
				}
				$pdf->SetXY(120,$top+57);
				$pdf->SetFont($font,'',7);
				$pdf->MultiCell(76,4,$outputlangs->convToOutputCharset($tr('mapLegend')."\n".'IGN Admin Express 2018 · Licence ouverte'),0,'L');
				$pdf->SetXY(14,$top+69);
				if ($paths) $credits[] = getDolGlobalString('LMDBZONING_TRAVEL_PROVIDER','ign')==='ign' ? 'IGN' : 'openrouteservice.org · © OpenStreetMap contributors';
			}
			$missing = array_keys($points,null,true);
			if ($missing) $line($tr('noLocation').' · '.implode(', ',array_map(static fn($n)=>$n ?: $tr('depot'),$missing)));
		}
		foreach ($route['stops'] as $i=>$stop) {
			if ($pdf->GetY()+26>254) {
				$foot(1);
				$page();
			}
			$job = $result['jobs'][$stop['id']];
			$line(($i+1).'. '.$clock($stop['begin']).' – '.$clock($stop['time']).'   '.$job['name'],true);
			$line(($job['place'] ?? '').' · '.$tr('arrival').' '.$clock($stop['arrive']));
			if (!$hidedetails && !empty($stop['forecast'])) {
				$f = $stop['forecast'];
				$weather = [$tr($conditions[$f['kind']])];
				foreach (['temperatureC'=>['temperature','°C'],'precipitationMm'=>['rain','mm/h'],'windKmh'=>['wind','km/h'],'gustKmh'=>['gust','km/h']] as $metric=>[$key,$unit]) {
					if (isset($f[$metric])) $weather[] = $tr($key).' '.price(max($f[$metric]),0,$outputlangs,1,1,1,'').' '.$unit;
				}
				$line(implode(' · ',$weather));
			}
			if (!$hidedetails) foreach ($stop['weather'] as $entry) {
				$text = $entry[0].' · '.$tr($entry[1]);
				if (!empty($entry[2]['storm'])) $text .= ' · '.$tr('storm');
				if (!empty($entry[2]['missing'])) $text .= ' · '.$tr($entry[2]['reason']);
				if (!empty($entry[2]['source'])) $credits[] = $entry[2]['source'].' (CC BY 4.0)';
				$line($text);
			}
		}
		$line($tr('returnDrive').' '.$clock($route['back']),true);
		if (!isset($data['confirmedRoute'])) foreach ($route['excluded'] as $id=>$reason) $line($tr('excluded').' · '.$result['jobs'][$id]['name']);
		if (!$hidedesc && $object->note_public) $line(dol_string_nohtmltag($object->note_public));
		if ($credits) $line(implode(' · ',array_unique($credits)));
		$foot(0);
		$tmp = $file.'.'.bin2hex(random_bytes(10)).'.tmp';
		try {
			$pdf->Output($tmp,'F');
			if (!is_file($tmp) || !filesize($tmp) || !rename($tmp,$file)) return -1;
		} finally {
			if (is_file($tmp)) unlink($tmp);
		}
		if (is_file($preview)) unlink($preview);
		if ($object->indexFile($file,0)<0) return -1;
		if (!getDolGlobalString('MAIN_DISABLE_PDF_THUMBS') && class_exists('Imagick')) dol_convert_file($file,'png',$preview,'0');
		return 1;
	}
}
