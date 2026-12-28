<?php

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
    define('NOTOKENRENEWAL', 1);
}
$res = @include __DIR__.'/../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../main.inc.php';
if (!$res) exit;
require_once __DIR__.'/class/planningboard.class.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    if ($method !== 'GET' && $method !== 'POST') {
        header('Allow: GET, POST');
        throw new RuntimeException('Méthode non autorisée.', 405);
    }
    $postedToken = GETPOST('token', 'alpha', 2);
    if ($method === 'POST' && (!is_string($postedToken) || $postedToken === ''
        || !hash_equals((string) currentToken(), $postedToken))) {
        throw new RuntimeException('La session du planning a changé.', 403);
    }

    $board = new LmdbPlanningBoard($db, $user, (int) $conf->entity, GETPOSTINT('id'), '', GETPOST('mode', 'aZ09') === 'mine');
    $result = array('token' => newToken());
    $op = GETPOST('op', 'aZ09');
	if ($op === 'weather') {
		if ($method !== 'POST' || GETPOST('op','aZ09',2) !== 'weather') throw new RuntimeException('Weather',400);
		$ids = json_decode((string) GETPOST('tasks','none',2),true,3);
		if (!is_array($ids) || !$ids || count($ids)>3 || array_filter($ids,static fn($id)=>!is_int($id) || $id<=0)) {
			throw new RuntimeException('Weather',400);
		}
		$result['weather'] = $board->weather(array_values($ids));
	} elseif (in_array($op, ['agencyread', 'agencywrite'], true)) {
        $langs->loadLangs(['projects', 'lmdbadvancedplanning@lmdbadvancedplanning']);
        if ($method !== 'POST' || GETPOST('op', 'aZ09', 2) !== $op) throw new RuntimeException($langs->trans('LmdbAgencyInvalid'), 400);
        $minutes = null;
        if ($op === 'agencywrite') {
            $raw = GETPOST('minutes', 'none', 2);
            if (!is_string($raw) || !preg_match('/^[0-9]{1,6}$/D', $raw)) throw new RuntimeException($langs->trans('LmdbAgencyInvalid'), 400);
            $minutes = (int) $raw;
        }
        try {
            $result += $board->agencyTime(GETPOSTINT('task', 2), GETPOST('workday', 'alpha', 2), $minutes,
                GETPOST('revision', 'aZ09', 2), $langs->transnoentities('LmdbAgency'));
        } catch (RuntimeException $error) {
            if (strpos($error->getMessage(), 'LmdbAgency') !== 0) throw $error;
            throw new RuntimeException($langs->trans($error->getMessage()), $error->getCode() ?: 422);
        }
    } elseif ($method === 'POST' && $op === 'save') {
        $changes = json_decode((string) ($_POST['changes'] ?? ''), true);
        if (!is_array($changes)) {
            throw new RuntimeException('Modifications du planning invalides.', 400);
        }
        $board->save($changes);
        $result['saved'] = true;
    } else {
        $first = (string) GETPOST('from', 'alpha');
        if (!LmdbPlanningBoard::date($first)) {
            throw new RuntimeException('Période du planning invalide.', 400);
        }
        $last = (new DateTimeImmutable($first))->modify('+27 days')->format('Y-m-d');
        if (!LmdbPlanningBoard::date($last)) {
            throw new RuntimeException('Période du planning invalide.', 400);
        }
        if ($method === 'POST') {
            $editing = json_decode((string) ($_POST['editing'] ?? '[]'), true);
            if ($op !== 'presence' || !is_array($editing) || array_filter($editing, static function ($value) {
                return !is_int($value) || $value <= 0;
            })) {
                throw new RuntimeException('Présence de planning invalide.', 400);
            }
            $board->heartbeat((string) GETPOST('client', 'aZ09'), array_unique($editing));
        }
        $result += $board->snapshot($first, $last);
    }
} catch (LmdbPlanningConflict $error) {
    http_response_code(409);
    $result = array('error' => $error->getMessage(), 'conflicts' => $error->tasks, 'token' => newToken());
} catch (Throwable $error) {
    $code = $error instanceof RuntimeException ? (int) $error->getCode() : 0;
    if ($code >= 400 && $code < 500) {
        http_response_code($code);
        $result = array('error' => $error->getMessage(), 'token' => newToken());
    } else {
        http_response_code(500);
        dol_syslog((string) $error, LOG_ERR);
        $result = array('error' => 'Le planning est momentanément indisponible.');
    }
}

echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
$db->close();
