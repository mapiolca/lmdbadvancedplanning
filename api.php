<?php

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET') {
    define('NOTOKENRENEWAL', 1);
}
require __DIR__.'/../../main.inc.php';
require_once __DIR__.'/class/planningboard.class.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    if ($method !== 'GET' && $method !== 'POST') {
        header('Allow: GET, POST');
        throw new RuntimeException('Méthode non autorisée.', 405);
    }
    if ($method === 'POST' && (!is_string($_POST['token'] ?? null) || $_POST['token'] === ''
        || !hash_equals((string) currentToken(), $_POST['token']))) {
        throw new RuntimeException('La session du planning a changé.', 403);
    }

    $board = new LmdbPlanningBoard($db, $user, (int) $conf->entity, GETPOSTINT('id'), '', GETPOST('mode', 'aZ09') === 'mine');
    $result = array('token' => newToken());
    $op = GETPOST('op', 'aZ09');
    if ($method === 'POST' && $op === 'save') {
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
